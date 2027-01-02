<?php

use App\Enums\Role;
use App\Jobs\MaskImportJob;
use App\Masking\MaskingProcessor;
use App\Masking\ModelProvenance;
use App\Models\Comment;
use App\Models\Import;
use App\Models\Invitation;
use App\Models\MaskSpan;
use App\Models\Membership;
use App\Models\Question;
use App\Models\Source;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ApiTokens;
use App\Services\Invitations;
use App\Services\IssuedToken;
use App\Support\WorkspaceContext;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Testing\Fakes\BusFake;
use Illuminate\Testing\TestResponse;
use PhpAiBridge\Client;
use PhpAiBridge\Transport;
use Tests\AcrossWorkspaces;
use Tests\RefreshDatabaseAsOwner;
use Tests\Support\StubBridge;
use Tests\Support\StubTransport;
use Tests\TestCase;

// The tables are migrated as the role that owns them; every test runs as the application's role.
pest()->extend(TestCase::class)->use(RefreshDatabaseAsOwner::class)->in('Feature', 'Unit', 'Bridge');

// These tests commit, on two connections or as the owning role, so they clean up themselves instead of rolling back.
pest()->extend(TestCase::class)->in('Concurrency', 'Database');

// Their rate-limit counts are committed too, and must not reach the next test.
pest()->afterEach(function (): void {
    if (asOwner()->selectOne("select to_regclass('rate_limits') is not null as present")->present) {
        asOwner()->statement('truncate table rate_limits');
    }
})->in('Concurrency', 'Database');

// Uploads go to a disk of the tests' own, emptied before each test.
pest()->beforeEach(fn () => Storage::fake('uploads'))->in('Feature', 'Bridge');

// Swept separately with run tokens, without a signed-in role or the test's outer transaction.
const TOOL_ROUTES = [
    'POST internal/v1/tools/compare_periods',
    'POST internal/v1/tools/get_comment',
    'POST internal/v1/tools/related_themes',
    'POST internal/v1/tools/search_comments',
    'POST internal/v1/tools/theme_stats',
];

// The routes that take no token. Every other registered route must refuse a request without one.
const PUBLIC_ROUTES = [
    'GET healthz',
    'GET readyz',
    'POST api/v1/register',
    'POST api/v1/login',
    // With a password instead of a token, for an account that has no workspace left to sign in to.
    'POST api/v1/invitations/accept',
];

/**
 * Every route the router knows, as "METHOD uri", so a new one cannot be missed.
 * HEAD is left out only where it shadows a GET; a route that answers HEAD alone stays in.
 *
 * @return list<string>
 */
function registeredRoutes(): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->flatMap(function (RoutingRoute $route): array {
            $methods = $route->methods();
            $methods = in_array('GET', $methods, true) ? array_diff($methods, ['HEAD']) : $methods;

            return array_map(fn (string $method): string => $method.' '.$route->uri(), array_values($methods));
        })
        ->sort()
        ->values()
        ->all();
}

// A bare query on a workspace table that sees the rows of every workspace of this test.
function everywhere(string $table): AcrossWorkspaces
{
    return new AcrossWorkspaces($table);
}

// The role that owns the tables, on a connection of the tests' own: for emptying them and for structure, never for a request.
function asOwner(): ConnectionInterface
{
    return DB::connection(TestCase::OWNER_CONNECTION);
}

// Every row of every table of the schema, as one text, the tables read from the catalogue. Search records show in their workspace's context only.
function storedEverywhere(): string
{
    $tables = DB::select(<<<'SQL'
        select c.relname as name, c.relrowsecurity or c.relname = 'workspaces' or exists (
            select 1 from pg_attribute a where a.attrelid = c.oid and a.attname = 'workspace_id' and not a.attisdropped
        ) as of_a_workspace
        from pg_class c
        join pg_namespace n on n.oid = c.relnamespace
        where c.relkind in ('r', 'p') and n.nspname = current_schema()
        order by c.relname
        SQL);
    $dump = '';

    foreach ($tables as $table) {
        $rows = match (true) {
            in_array($table->name, ['migrations', 'test_pushed_jobs'], true) => asOwner()->table($table->name)->get(),
            $table->of_a_workspace => everywhere($table->name)->get(),
            default => DB::table($table->name)->get(),
        };
        $dump .= "\n{$table->name}: ".json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    expect(count($tables))->toBeGreaterThan(20);

    return $dump;
}

// Rate-limit windows run on the database's clock, which a test cannot move: each window is moved back instead, as waiting would.
function passRateLimitTime(float $seconds, ?ConnectionInterface $connection = null): void
{
    ($connection ?? DB::connection())->update('update rate_limits set resets_at = resets_at - make_interval(secs => ?)', [$seconds]);
}

/**
 * Takes the database's layer away for one test, so the application's scope and write guard
 * stand alone: a policy that lets the application role see and write every row, made before
 * the test touches a table and dropped once its transaction has ended. With it, a guard that
 * stopped guarding lets the foreign row through, and the test fails.
 *
 * @param  list<string>  $tables
 */
function withoutDatabasePolicies(array $tables = ['workspaces', 'memberships', 'api_tokens', 'invitations']): void
{
    $role = '"'.config('database.connections.pgsql.username').'"';
    $drop = function () use ($tables): void {
        foreach ($tables as $table) {
            asOwner()->statement("drop policy if exists test_scope_only on {$table}");
        }
    };

    // Before any policy changes, so a set-up that fails part way leaves no permissive policy for later tests.
    test()->beforeApplicationDestroyed(function () use ($drop): void {
        AcrossWorkspaces::$everyRowIsVisible = false;
        $drop();
    });

    $drop();

    foreach ($tables as $table) {
        asOwner()->statement("create policy test_scope_only on {$table} for all to {$role} using (true) with check (true)");
    }

    AcrossWorkspaces::$everyRowIsVisible = true;
}

// A workspace row can only be changed inside that workspace.
function renameWorkspace(Workspace $workspace, string $name): void
{
    app(WorkspaceContext::class)->run($workspace->id, fn () => $workspace->update(['name' => $name]));
}

// What the application does for its own connection, done by hand for a second one.
function enterWorkspace(ConnectionInterface $connection, ?int $workspaceId): void
{
    $connection->select("select set_config('app.workspace_id', ?, false)", [(string) $workspaceId]);
}

function joinWorkspace(Workspace $workspace, User $user, Role $role): Membership
{
    return app(WorkspaceContext::class)->run(
        $workspace->id,
        fn (): Membership => Membership::query()->create(['user_id' => $user->id, 'role' => $role]),
    );
}

function tokenFor(Workspace $workspace, User $user, string $name = 'test token', ?DateTimeInterface $expiresAt = null, bool $canWrite = false): IssuedToken
{
    return app(WorkspaceContext::class)->run(
        $workspace->id,
        fn (): IssuedToken => app(ApiTokens::class)->issue($user, $name, $canWrite, $expiresAt),
    );
}

/**
 * @return array{invitation: Invitation, plainText: string}
 */
function inviteTo(Workspace $workspace, string $email, Role $role = Role::Editor): array
{
    return app(WorkspaceContext::class)->run(
        $workspace->id,
        fn (): array => app(Invitations::class)->issue($email, $role),
    );
}

/**
 * A person with a role in a workspace (a new one unless given) and a token for it.
 *
 * @param  array<string, mixed>  $userAttributes
 * @return object{user: User, workspace: Workspace, token: string, tokenId: int, prefix: string}
 */
function actor(Role $role = Role::Owner, ?Workspace $workspace = null, array $userAttributes = [], string $tokenName = 'test token'): object
{
    $workspace ??= Workspace::factory()->create();
    $user = User::factory()->create($userAttributes);
    joinWorkspace($workspace, $user, $role);
    $issued = tokenFor($workspace, $user, $tokenName, canWrite: true);

    return (object) [
        'user' => $user,
        'workspace' => $workspace,
        'token' => $issued->plainText,
        'tokenId' => $issued->token->id,
        'prefix' => $issued->token->prefix,
    ];
}

/**
 * One JSON request, with the given token or with none at all.
 *
 * @param  array<string, mixed>  $body
 */
function call(?string $token, string $method, string $uri, array $body = []): TestResponse
{
    $test = test();
    $test = $token === null ? $test->withoutToken() : $test->withToken($token);

    return $test->json($method, '/'.ltrim($uri, '/'), $body);
}

function questionIn(Workspace $workspace): int
{
    return app(WorkspaceContext::class)->run($workspace->id, fn () => Question::query()->create([
        'masked_question' => 'Why?', 'retrieval_mode' => 'fused', 'outcome' => 'nothing_found',
    ])->id);
}

function sourceIn(Workspace $workspace, string $name = 'Reviews'): Source
{
    return app(WorkspaceContext::class)->run($workspace->id, fn (): Source => Source::query()->create(['name' => $name]));
}

// A file as a browser would send it; the name and the type are the client's word and nothing more.
function uploadOf(string $content, string $name = 'feedback.csv', string $type = 'text/csv'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $content)->mimeType($type);
}

// With no word about the first row, the API takes it for the column names.
function upload(object $actor, Source|int $source, string $content, string $name = 'feedback.csv', ?bool $hasHeader = null): TestResponse
{
    $sourceId = $source instanceof Source ? $source->id : $source;
    $body = ['file' => uploadOf($content, $name)] + ($hasHeader === null ? [] : ['has_header' => $hasHeader ? '1' : '0']);

    return call($actor->token, 'POST', "api/v1/workspaces/{$actor->workspace->id}/sources/{$sourceId}/imports", $body);
}

/**
 * Uploads a file and starts its import; with the tests' queue the job has run when this returns.
 *
 * @param  array<string, mixed>  $mapping
 */
function importFile(object $actor, Source|int $source, string $content, array $mapping = ['text' => 'comment'], string $name = 'feedback.csv', ?bool $hasHeader = null): int
{
    $id = upload($actor, $source, $content, $name, $hasHeader)->assertCreated()->json('data.id');
    call($actor->token, 'POST', "api/v1/workspaces/{$actor->workspace->id}/imports/{$id}/start", ['column_mapping' => $mapping])->assertStatus(202);

    return $id;
}

/**
 * The rows of an import as line => [status, reason].
 *
 * @return array<int, array{string, string|null}>
 */
function rowsOf(int $importId): array
{
    return everywhere('import_rows')->where('import_id', $importId)->orderBy('line_number')->get()
        ->mapWithKeys(fn (object $row): array => [$row->line_number => [$row->status, $row->reason]])->all();
}

/**
 * The model of an import, read inside its workspace.
 */
function importOf(object $actor, int $importId): Import
{
    return app(WorkspaceContext::class)->run($actor->workspace->id, fn (): Import => Import::query()->findOrFail($importId));
}

/**
 * The body of a skip or a resume for the import's present hold, as the report names it.
 *
 * @return array{hold: string|null}
 */
function holdOf(int $importId): array
{
    return ['hold' => everywhere('imports')->where('id', $importId)->value('mask_hold_id')];
}

// A worker draining several jobs in this process shares the suite's memory allowance.
function workUntilEmpty(array $options = []): int
{
    return Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--memory' => '100%'] + $options);
}

// Lets the masking job be queued again, which the tests' set-up holds back.
function withMasking(): void
{
    // A test that fakes the bus again wraps one fake in another.
    while (($fake = Bus::getFacadeRoot()) instanceof BusFake) {
        Bus::swap($fake->dispatcher);
    }
}

// Lets go of the lock a queued masking run holds for its import, as the worker does when it takes the run.
function releaseMaskingLock(int $importId): void
{
    (new UniqueLock(app(CacheRepository::class)))->release(new MaskImportJob(null, $importId));
}

/**
 * A stub bridge for this test, with the client bound to it in this process, and short waits.
 * The state file is in the system's temporary folder and goes when the run ends.
 */
function stubBridge(?StubTransport &$transport = null): StubBridge
{
    $path = tempnam(sys_get_temp_dir(), 'stub-bridge-');
    $bridge = StubBridge::create($path);
    register_shutdown_function(fn () => @unlink($path));

    config(['masking.retry_base_ms' => 1, 'masking.retry_max_ms' => 20, 'masking.pause_seconds' => 30, 'masking.model_manifest_dir' => modelManifests()]);
    $transport = new StubTransport($bridge);
    app()->instance(Client::class, new Client('http://bridge.invalid:8090', StubBridge::TOKEN, 2000, $transport));
    // A client made for a budget of its own reaches the same stub.
    app()->instance(Transport::class, $transport);
    config(['ai_bridge.url' => 'http://bridge.invalid:8090', 'ai_bridge.token' => StubBridge::TOKEN]);

    return $bridge;
}

/**
 * A folder of model manifests as the bridge's model fetch writes them, with invented revisions
 * and hashes. It is in the system's temporary folder and goes when the run ends.
 */
function modelManifests(): string
{
    $folder = sys_get_temp_dir().'/model-manifests-'.bin2hex(random_bytes(6));

    foreach (array_keys(ModelProvenance::REDACT_FILES) as $index => $name) {
        mkdir("{$folder}/{$name}", 0700, true);
        file_put_contents("{$folder}/{$name}/manifest.json", json_encode([
            'repository' => "Example/stub-ner-{$index}",
            'revision' => str_repeat((string) ($index + 1), 40),
            'license' => 'none',
            'files' => ['tokenizer.json' => ['sha256' => str_repeat('a', 63).$index, 'bytes' => 1], 'model.onnx' => ['sha256' => str_repeat('b', 63).$index, 'bytes' => 1]],
        ], JSON_THROW_ON_ERROR));
    }

    register_shutdown_function(function () use ($folder): void {
        foreach (array_keys(ModelProvenance::REDACT_FILES) as $name) {
            @unlink("{$folder}/{$name}/manifest.json");
            @rmdir("{$folder}/{$name}");
        }

        @rmdir($folder);
    });

    return $folder;
}

// Runs the masking of an import in its workspace, run after run, as the queue would, until it is done or paused.
function maskImport(int $workspaceId, int $importId, int $runs = 10): string
{
    $outcome = MaskingProcessor::MORE;

    for ($run = 0; $run < $runs && $outcome === MaskingProcessor::MORE; $run++) {
        [$outcome] = app(WorkspaceContext::class)->run($workspaceId, fn (): array => app(MaskingProcessor::class)->run($importId, microtime(true) + 30, microtime(true) + 50));
    }

    return $outcome;
}

/**
 * A stored comment: synthetic, already-masked text and the spans of its masked parts as
 * [start, end, label], in code points of the masked text. Written through the models; with no
 * original text behind it, the original pair repeats the masked one.
 *
 * @param  list<array{int, int, string}>  $spans
 * @param  array<string, mixed>  $attributes
 */
function commentIn(Workspace $workspace, Source|int $source, string $maskedText, array $spans = [], array $attributes = []): Comment
{
    $sourceId = $source instanceof Source ? $source->id : $source;

    return app(WorkspaceContext::class)->run($workspace->id, function () use ($sourceId, $maskedText, $spans, $attributes): Comment {
        // The given attributes win over the defaults.
        $comment = Comment::query()->create($attributes + [
            'source_id' => $sourceId,
            'masked_text' => $maskedText,
            'dedup_key' => bin2hex(random_bytes(32)),
        ]);

        foreach ($spans as [$start, $end, $label]) {
            MaskSpan::query()->create(['comment_id' => $comment->id, 'original_start' => $start, 'original_end' => $end, 'masked_start' => $start, 'masked_end' => $end, 'label' => $label, 'rule' => 'test_rule', 'score' => 0.99]);
        }

        return $comment;
    });
}
/**
 * A folder with the embedding model's manifest as the bridge's model fetch writes it, with an
 * invented revision and hashes that change with the digit given. It goes when the run ends.
 */
function embeddingManifest(string $digit = '1'): string
{
    $folder = sys_get_temp_dir().'/embed-manifests-'.bin2hex(random_bytes(6));
    mkdir("{$folder}/embed", 0700, true);
    file_put_contents("{$folder}/embed/manifest.json", json_encode([
        'repository' => 'Example/stub-embedder',
        'revision' => str_repeat($digit, 40),
        'license' => 'none',
        'files' => ['tokenizer.json' => ['sha256' => str_repeat('c', 63).$digit, 'bytes' => 1], 'model.onnx' => ['sha256' => str_repeat('d', 63).$digit, 'bytes' => 1]],
    ], JSON_THROW_ON_ERROR));

    register_shutdown_function(function () use ($folder): void {
        @unlink("{$folder}/embed/manifest.json");
        @rmdir("{$folder}/embed");
        @rmdir($folder);
    });

    return $folder;
}

/**
 * The texts of every embed job the transport carried, in order, one list per job.
 *
 * @return list<list<string>>
 */
function embedTextsSent(object $transport): array
{
    $sent = [];

    foreach ($transport->bodies as $body) {
        $request = json_decode($body, true);

        if (($request['task'] ?? null) === 'embed') {
            $sent[] = $request['input']['texts'];
        }
    }

    return $sent;
}

function sentimentManifest(string $digit = '1'): string
{
    $folder = sys_get_temp_dir().'/classify-'.bin2hex(random_bytes(6));
    mkdir("{$folder}/classify", 0700, true);
    $files = [];

    foreach (['config.json', 'model.onnx', 'tokenizer.json'] as $name) {
        $files[$name] = ['sha256' => hash('sha256', $name.$digit), 'bytes' => 1];
    }

    file_put_contents("{$folder}/classify/manifest.json", json_encode([
        'repository' => 'Example/stub-classifier',
        'revision' => str_repeat($digit, 40),
        'license' => 'none',
        'files' => $files,
    ], JSON_THROW_ON_ERROR));

    register_shutdown_function(function () use ($folder): void {
        @unlink("{$folder}/classify/manifest.json");
        @rmdir("{$folder}/classify");
        @rmdir($folder);
    });

    return $folder;
}
