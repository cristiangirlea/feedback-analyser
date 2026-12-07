<?php

use App\Enums\Role;
use App\Jobs\ImportFileJob;
use App\Support\WorkspaceContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/*
 * This slice stores no comment text anywhere but in the uploaded file. Sentences are planted
 * wherever a file or a request could carry one: in the text column, in a column nobody mapped,
 * in the name of the file, in a first row that is or is not column names, in a JSON property
 * name, in a mapping value and in a key among the labels. After a good import, a bad one and a
 * crashed one, every table, the queue, the failure record, the application's log, the worker's
 * output and every answer of the API in the flow are searched for all of them.
 *
 * The log of the database server is not something these tests can read. What they do show is
 * that a refused value never reaches the database in a statement (see ImportHardeningTest).
 */

const TEXT_SENTINEL = 'Ada Lovelace of 12 Example Road wrote this exact sentence';
const UNMAPPED_SENTINEL = 'ada.lovelace.private@example.test';
const FILE_NAME_SENTINEL = 'Ada Lovelace complaint about Example Road.csv';
// Each longer than a column name may be, as a sentence is.
const HEADER_SENTINEL = 'Ada Lovelace wrote in the first row that her parcel for Example Road never came';
const PROPERTY_SENTINEL = 'Ada Lovelace wrote in a property name that her parcel for Example Road never came';
const MAPPING_SENTINEL = 'Ada Lovelace wrote in a mapping that her parcel for Example Road never came at all';

/**
 * Every row of every table of the schema, as one text. The tables come from the catalogue, so
 * one added later is searched without being named.
 */
function everythingStored(): string
{
    $tables = DB::select(<<<'SQL'
        select c.relname as name, c.relname = 'workspaces' or exists (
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
            // The application role may not read this one.
            $table->name === 'migrations' => asOwner()->table('migrations')->get(),
            $table->of_a_workspace => everywhere($table->name)->get(),
            default => DB::table($table->name)->get(),
        };

        $dump .= "\n{$table->name}: ".json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    expect(count($tables))->toBeGreaterThan(20);

    return $dump;
}

/**
 * @return list<string> parts that would give any of the sentences away on their own
 */
function sentinelParts(): array
{
    return [TEXT_SENTINEL, UNMAPPED_SENTINEL, FILE_NAME_SENTINEL, HEADER_SENTINEL, PROPERTY_SENTINEL, MAPPING_SENTINEL, 'Lovelace', 'Example Road', 'lovelace.private', 'her parcel'];
}

beforeEach(function () {
    $this->editor = actor(Role::Editor);
    $this->source = sourceIn($this->editor->workspace);
    $this->base = "api/v1/workspaces/{$this->editor->workspace->id}";

    // A real log file at the most talkative level, and everything any logger is handed.
    $this->logPath = storage_path('logs/test-'.bin2hex(random_bytes(6)).'.log');
    config(['logging.default' => 'single', 'logging.channels.single.path' => $this->logPath, 'logging.channels.single.level' => 'debug']);
    Log::forgetChannel('single');
    $this->logged = collect();
    Log::listen(fn (MessageLogged $event) => $this->logged->push($event->message.' '.json_encode($event->context)));

    // The jobs go through the queue table and a worker, as in production; the cache is the database's.
    config(['queue.default' => 'database', 'cache.default' => 'database']);
    Cache::forgetDriver('database');

    $this->file = fn (array $rows): string => "ticket,comment,private note\n".implode("\n", $rows)."\n";
    $this->good = fn (int $n): string => "T-{$n},\"".TEXT_SENTINEL." {$n}\",".UNMAPPED_SENTINEL;
    $this->work = fn (array $options = []): int => Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0] + $options);

    // Every answer of the API in a test is kept here, whatever its status.
    $this->answers = [];
    $this->ask = function (string $method, string $uri, array $body = []) {
        $response = call($this->editor->token, $method, "{$this->base}/{$uri}", $body);
        $this->answers[] = $response->getContent();

        return $response;
    };
    $this->send = function (string $content, string $name = FILE_NAME_SENTINEL, ?bool $hasHeader = null) {
        $response = upload($this->editor, $this->source, $content, $name, $hasHeader);
        $this->answers[] = $response->getContent();

        return $response;
    };

    // Everything the slice could have written to, searched for every part of every sentence.
    $this->assertNothingKept = function (): void {
        $places = [
            'the tables, the queue and the failure record' => everythingStored(),
            'the log file' => is_file($this->logPath) ? (string) file_get_contents($this->logPath) : '',
            'what loggers were handed' => $this->logged->implode("\n"),
            'the worker\'s output' => Artisan::output(),
            'the answers of the API' => implode("\n", $this->answers),
        ];

        expect($this->answers)->not->toBe([]);

        foreach ($places as $place => $text) {
            foreach (sentinelParts() as $part) {
                expect(str_contains($text, $part))->toBeFalse("{$place} hold part of a comment: {$part}");
            }
        }
    };
});

afterEach(function () {
    @unlink($this->logPath);
});

it('finds its own sentinels when they are stored, so the search below proves something', function () {
    app(WorkspaceContext::class)->run($this->editor->workspace->id, fn () => DB::table('comments')->insert([
        'workspace_id' => $this->editor->workspace->id, 'source_id' => $this->source->id, 'masked_text' => TEXT_SENTINEL, 'dedup_key' => str_repeat('a', 64),
    ]));
    DB::table('jobs')->insert(['queue' => 'default', 'payload' => json_encode(['note' => UNMAPPED_SENTINEL]), 'attempts' => 0, 'available_at' => 0, 'created_at' => 0]);
    Log::info('A logger was handed '.HEADER_SENTINEL);

    expect(everythingStored())->toContain(TEXT_SENTINEL, UNMAPPED_SENTINEL, 'jobs: ', 'failed_jobs: ', 'audit_log: ', 'cache: ', 'import_rows: ', 'imports: ', 'sources: ')
        ->and((string) file_get_contents($this->logPath))->toContain(HEADER_SENTINEL)
        ->and($this->logged->implode("\n"))->toContain(HEADER_SENTINEL);
});

it('stores no text of a comment, and nothing of the name of the file, after a good import', function () {
    $content = ($this->file)([($this->good)(1), ($this->good)(2), ',"'.TEXT_SENTINEL.'",'.UNMAPPED_SENTINEL, ',"'.TEXT_SENTINEL.'",'.UNMAPPED_SENTINEL]);

    $import = ($this->send)($content)->assertCreated()->json('data.id');
    ($this->ask)('GET', "imports/{$import}/preview")->assertOk();
    ($this->ask)('POST', "imports/{$import}/start", ['column_mapping' => ['text' => 'comment', 'external_id' => 'ticket']])->assertStatus(202);

    // The queue holds the job now: ids and class names, searched before the worker takes it.
    expect(DB::table('jobs')->count())->toBe(1);
    ($this->assertNothingKept)();

    ($this->work)();

    ($this->ask)('GET', "imports/{$import}")->assertJsonPath('data.status', 'parsed')->assertJsonPath('data.rows.new', 4);
    ($this->ask)('GET', "imports/{$import}/rows?show=read")->assertOk()->assertJsonPath('meta.total', 4);
    ($this->ask)('GET', "sources/{$this->source->id}/imports")->assertOk();
    ($this->ask)('GET', "sources/{$this->source->id}")->assertOk();
    // The same file again, under the same telling name: answered with the first import.
    ($this->send)($content)->assertOk();

    ($this->assertNothingKept)();

    // The one place the text is: the upload on the private disk, kept while rows wait for masking.
    $files = Storage::disk('uploads')->allFiles();
    expect($files)->toHaveCount(1)
        ->and(Storage::disk('uploads')->get($files[0]))->toContain(TEXT_SENTINEL);
});

it('stores and shows nothing of a first row that is a sentence, whether the upload calls it column names or not', function () {
    $content = HEADER_SENTINEL.','.UNMAPPED_SENTINEL."\n\"".TEXT_SENTINEL.'",'.UNMAPPED_SENTINEL."\n";

    // Taken for column names, it is too long to be one: the file is refused, and the sentence is not repeated.
    ($this->send)($content)->assertUnprocessable()->assertJsonPath('reason', 'column_name_invalid');
    ($this->send)($content, hasHeader: true)->assertUnprocessable()->assertJsonPath('reason', 'column_name_invalid');

    expect(everywhere('imports')->count())->toBe(0)->and(Storage::disk('uploads')->allFiles())->toBe([]);
    ($this->assertNothingKept)();

    // Said to hold no column names, the same file is read with its first row as a row.
    $import = ($this->send)($content, hasHeader: false)->assertCreated()->json('data.id');
    $preview = ($this->ask)('GET', "imports/{$import}/preview")->assertOk();
    ($this->ask)('POST', "imports/{$import}/start", ['column_mapping' => ['text' => 'column_1']])->assertStatus(202);
    ($this->work)();
    ($this->ask)('GET', "imports/{$import}")->assertJsonPath('data.status', 'parsed')->assertJsonPath('data.rows', ['read' => 2, 'new' => 2, 'duplicate' => 0, 'rejected' => 0]);
    ($this->ask)('GET', "imports/{$import}/rows?show=new")->assertOk();
    ($this->ask)('GET', "sources/{$this->source->id}")->assertJsonPath('data.column_mapping.text', 'column_1');

    expect(array_column($preview->json('data.columns'), 'name'))->toBe(['column_1', 'column_2']);
    ($this->assertNothingKept)();
});

it('stores and shows nothing of a JSON property name that is a sentence, in the first record or deep in the file', function () {
    $first = '[{"'.PROPERTY_SENTINEL.'": "'.TEXT_SENTINEL.'"}]';
    $deep = '{"comment": "'.TEXT_SENTINEL.' 1"}'."\n".'{"comment": "'.TEXT_SENTINEL.' 2", "'.PROPERTY_SENTINEL.'": "'.UNMAPPED_SENTINEL.'"}'."\n";

    ($this->send)($first, 'export.json')->assertUnprocessable()->assertJsonPath('reason', 'column_name_invalid');
    expect(everywhere('imports')->count())->toBe(0);

    // Past the records an upload is looked at, the name is met by the job: the import fails, with a code.
    config(['imports.preview_rows' => 1]);
    $import = ($this->send)($deep, 'export.json')->assertCreated()->json('data.id');
    ($this->ask)('GET', "imports/{$import}/preview")->assertOk();
    ($this->ask)('POST', "imports/{$import}/start", ['column_mapping' => ['text' => 'comment']])->assertStatus(202);
    ($this->work)();
    ($this->ask)('GET', "imports/{$import}")->assertJsonPath('data.status', 'failed')->assertJsonPath('data.failure', 'column_name_invalid');
    ($this->ask)('GET', "imports/{$import}/rows?show=read")->assertOk();

    ($this->assertNothingKept)();
});

it('stores and repeats nothing of a mapping that carries a sentence as a value or as a key', function () {
    $import = ($this->send)(($this->file)([($this->good)(1)]))->assertCreated()->json('data.id');
    $mappings = [
        'as the text column' => ['text' => MAPPING_SENTINEL],
        'as another column' => ['text' => 'comment', 'rating' => MAPPING_SENTINEL],
        'as a label column' => ['text' => 'comment', 'labels' => [MAPPING_SENTINEL]],
        'as a key among the labels' => ['text' => 'comment', 'labels' => [MAPPING_SENTINEL => 'ticket']],
        'as a role' => ['text' => 'comment', MAPPING_SENTINEL => 'ticket'],
        'with a control character' => ['text' => 'Ada Lovelace'."\u{0000}".'of Example Road'],
    ];

    foreach ($mappings as $mapping) {
        ($this->ask)('POST', 'sources', ['name' => 'Another', 'column_mapping' => $mapping])->assertUnprocessable();
        ($this->ask)('PATCH', "sources/{$this->source->id}", ['column_mapping' => $mapping])->assertUnprocessable();
        ($this->ask)('POST', "imports/{$import}/start", ['column_mapping' => $mapping])->assertUnprocessable();
    }

    expect(everywhere('imports')->value('status'))->toBe('uploaded')
        ->and(everywhere('sources')->count())->toBe(1);

    ($this->assertNothingKept)();
});

it('stores no text of a comment after a bad import, whose rows are quarantined or which fails as a whole', function () {
    config(['imports.max_text_chars' => 80, 'imports.max_line_bytes' => 400]);
    $sentence = TEXT_SENTINEL;
    $content = ($this->file)([
        ($this->good)(1),
        // Each kind of bad row carries the sentence, or the unmapped one, somewhere.
        "T-2,\"{$sentence} and so much more that it is longer than a comment may be\",".UNMAPPED_SENTINEL,
        "T-3,,{$sentence}",
        "T-4,\"{$sentence}\",".UNMAPPED_SENTINEL.',one column too many',
        "T-5,\"{$sentence} Caf\xE9\",".UNMAPPED_SENTINEL,
        "T-6,\"{$sentence}\",".str_repeat(UNMAPPED_SENTINEL.' ', 20),
        "T-7,\"{$sentence}",
    ]);

    $import = ($this->send)($content)->assertCreated()->json('data.id');
    ($this->ask)('GET', "imports/{$import}/preview")->assertOk();
    ($this->ask)('POST', "imports/{$import}/start", ['column_mapping' => ['text' => 'comment']])->assertStatus(202);
    ($this->work)();

    $report = ($this->ask)('GET', "imports/{$import}")->assertOk();
    $rows = ($this->ask)('GET', "imports/{$import}/rows")->assertOk();

    // Mostly bad, so it failed as a whole; the bad rows are listed by line and reason.
    expect($report->json('data.status'))->toBe('failed')
        ->and($report->json('data.failure'))->toBe('too_many_bad_rows')
        ->and($report->json('data.rows'))->toBe(['read' => 7, 'new' => 1, 'duplicate' => 0, 'rejected' => 6])
        ->and(array_column($rows->json('data'), 'reason', 'line'))->toBe([
            3 => 'text_too_long', 4 => 'missing_text', 5 => 'malformed_row', 6 => 'invalid_encoding', 7 => 'line_too_long', 8 => 'malformed_row',
        ]);

    ($this->assertNothingKept)();
});

it('stores no text of a comment after a crashed import, in the failure record or anywhere else', function () {
    $content = ($this->file)([($this->good)(1), ($this->good)(2), ($this->good)(3)]);
    $import = ($this->send)($content)->assertCreated()->json('data.id');
    ($this->ask)('POST', "imports/{$import}/start", ['column_mapping' => ['text' => 'comment']])->assertStatus(202);

    // The database fails under the job every time, with an error that repeats what a customer wrote.
    DB::listen(function (QueryExecuted $query): void {
        if (str_starts_with($query->sql, 'insert into "import_rows"')) {
            throw new RuntimeException('could not store: '.TEXT_SENTINEL.' / '.UNMAPPED_SENTINEL);
        }
    });

    ($this->work)();

    $report = ($this->ask)('GET', "imports/{$import}")->assertOk();
    $failures = DB::table('failed_jobs')->get()->map(fn (object $row): array => (array) $row);

    // The crash is on record: the job, its workspace, the class of the error, the import marked as failed.
    expect($report->json('data.status'))->toBe('failed')
        ->and($report->json('data.failure'))->toBe('job_failed')
        ->and($report->json('data.rows.read'))->toBe(0)
        ->and($failures)->toHaveCount(1)
        ->and($failures->first()['job_class'])->toBe(ImportFileJob::class)
        ->and($failures->first()['job_workspace_id'])->toBe($this->editor->workspace->id)
        ->and($failures->first()['exception_class'])->toBe(RuntimeException::class)
        // Tried as often as the job allows, and resumed nowhere: no row was ever written.
        ->and($failures->first()['attempts'])->toBe(3)
        ->and($this->logged->implode("\n"))->toContain('A job failed.', 'ImportFileJob')
        ->and(DB::table('jobs')->count())->toBe(0);

    ($this->assertNothingKept)();
});

it('keeps the secret the dedup keys are made with (IMPORT_DEDUP_KEY) out of every table, log and answer', function () {
    $secret = config('imports.dedup_key');
    $import = ($this->send)(($this->file)([($this->good)(1)]))->assertCreated()->json('data.id');
    ($this->ask)('POST', "imports/{$import}/start", ['column_mapping' => ['text' => 'comment']])->assertStatus(202);
    ($this->work)();
    ($this->ask)('GET', "imports/{$import}")->assertJsonPath('data.status', 'parsed');

    // The keys of the rows are stored, as they are meant to be; the secret behind them is not.
    expect(everywhere('import_rows')->whereNotNull('dedup_key')->count())->toBe(1)
        ->and(everythingStored())->not->toContain($secret)
        ->and($this->logged->implode("\n"))->not->toContain($secret)
        ->and((string) @file_get_contents($this->logPath))->not->toContain($secret)
        ->and(implode("\n", $this->answers))->not->toContain($secret);
});
