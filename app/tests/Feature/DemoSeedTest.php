<?php

use App\Console\Commands\DemoSeedCommand;
use App\Demo\BitextPin;
use App\Demo\BitextSample;
use App\Enums\Role;
use App\Models\Import;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/*
 * The demo seed on a hand-written file in the Bitext column layout: the same upload, import and
 * masking path as a person's file, against the stub bridge on the synchronous queue.
 */

beforeEach(function () {
    // A wait that never ends runs to its deadline on a fake clock, so no test here can hang on it.
    Sleep::fake();
    Sleep::syncWithCarbon();

    $this->owner = User::factory()->create(['email' => 'demo-owner@example.test']);
    $this->fixture = base_path('tests/Fixtures/bitext-layout.csv');
    // The fixture stands in for the pinned file, by its own size and hash.
    $this->pin = new BitextPin((int) filesize($this->fixture), (string) hash_file('sha256', $this->fixture));
    app()->instance(BitextPin::class, $this->pin);
    // Each test names its runs' directory, so it never looks at or changes another run's.
    $this->runDirectory = sys_get_temp_dir().'/'.DemoSeedCommand::TEMPORARY_PREFIX.'test-'.bin2hex(random_bytes(8));
    $this->runFiles = fn (): array => array_values(array_diff(scandir($this->runDirectory) ?: [], ['.', '..']));
    $this->seed = function (array $options = []): array {
        $status = Artisan::call('demo:seed', $options + ['--owner' => 'demo-owner@example.test', '--file' => $this->fixture, '--temporary-directory' => $this->runDirectory]);

        return [$status, Artisan::output()];
    };
    // Every row the seed and the import could have made, in any workspace.
    $this->made = fn (): array => [
        'workspaces' => count(TestCase::workspaceIds()),
        'memberships' => everywhere('memberships')->count(),
        'sources' => everywhere('sources')->count(),
        'imports' => everywhere('imports')->count(),
        'import_rows' => everywhere('import_rows')->count(),
        'comments' => everywhere('comments')->count(),
        'audit' => everywhere('audit_log')->count(),
    ];
    $this->demoIds = fn (): array => array_values(array_filter(TestCase::workspaceIds(), fn (int $id): bool => app(WorkspaceContext::class)->run($id, fn (): bool => (bool) Workspace::query()->whereKey($id)->value('demo'))));
    // As the script runs it: the file on standard input, given as its text or as an open stream the caller closes.
    $this->seedFrom = function (mixed $content, array $options = [], BufferedOutput $output = new BufferedOutput): array {
        $stream = $content;

        if (is_string($content)) {
            $stream = fopen('php://memory', 'r+b');
            fwrite($stream, $content);
            rewind($stream);
        }

        $input = new ArrayInput(['command' => 'demo:seed', '--owner' => 'demo-owner@example.test', '--file' => '-', '--temporary-directory' => $this->runDirectory] + $options);
        $input->setStream($stream);

        try {
            $status = app(Kernel::class)->handle($input, $output);
        } finally {
            if (is_string($content)) {
                fclose($stream);
            }
        }

        return [$status, $output->fetch()];
    };
    // A directory as a run of the seed makes it, $age seconds old, with a file of rows and, unless null, the owner's process id.
    $this->leftDirectory = function (string $name, int $age, ?int $owner): string {
        $path = sys_get_temp_dir().'/'.DemoSeedCommand::TEMPORARY_PREFIX.'test-'.bin2hex(random_bytes(4)).'-'.$name;
        mkdir($path, 0700);
        file_put_contents("{$path}/sample", "instruction,category,intent\nleft behind,ORDER,cancel_order\n");

        if ($owner !== null) {
            file_put_contents("{$path}/".DemoSeedCommand::OWNER_FILE, (string) $owner);
        }

        touch($path, time() - $age);

        return $path;
    };
    // Runs $then once, just after the seed's write transaction number $at takes the workspace lock.
    $this->atWriteLock = function (int $at, Closure $then): object {
        $seen = (object) ['locks' => 0, 'ran' => false];
        DB::listen(function (QueryExecuted $query) use ($seen, $at, $then): void {
            if ($seen->ran || ! preg_match('/^select \* from "workspaces" where "workspaces"\."id" = \? limit 1 for update$/', $query->sql)) {
                return;
            }

            if (++$seen->locks === $at) {
                $seen->ran = true;
                $then();
            }
        });

        return $seen;
    };
    $this->demote = fn () => Membership::query()->where('user_id', $this->owner->id)->update(['role' => Role::Editor]);
});

// A test that failed part-way leaves its own directory; only that one is removed.
afterEach(function () {
    foreach (is_dir($this->runDirectory) ? array_diff(scandir($this->runDirectory) ?: [], ['.', '..']) : [] as $name) {
        $path = "{$this->runDirectory}/{$name}";
        is_dir($path) ? @rmdir($path) : @unlink($path);
    }

    @rmdir($this->runDirectory);
});

it('stores the sample as masked comments with the category and the intent as labels, through the upload, import and masking stages', function () {
    withMasking();
    stubBridge();

    [$status, $output] = ($this->seed)(['--rows' => '36', '--wait' => true]);

    $comments = everywhere('comments')->orderBy('id')->get();
    $texts = $comments->pluck('masked_text')->all();
    [$workspace] = ($this->demoIds)();

    expect($status)->toBe(0)
        ->and($comments)->toHaveCount(36)
        ->and($comments->pluck('workspace_id')->unique()->all())->toBe([$workspace])
        ->and(array_map(fn (string $labels): array => collect(json_decode($labels, true))->keys()->sort()->values()->all(), $comments->pluck('labels')->all()))->each->toBe(['category', 'intent'])
        ->and(collect($comments->pluck('labels')->all())->map(fn (string $labels): string => json_decode($labels, true)['intent'])->unique()->sort()->values()->all())
        ->toBe(['cancel_order', 'change_order', 'check_invoice', 'delivery_period', 'get_refund', 'track_refund'])
        ->and($texts)->toContain('send the invoice to [EMAIL]')
        ->and($texts)->toContain('i need to cancel an order made by [PER]')
        ->and(implode("\n", $texts))->not->toContain('grace@example.test')
        ->and(implode("\n", $texts))->not->toContain('Ada Lovelace')
        ->and(rowsOf(everywhere('imports')->value('id')))->each->toBe(['stored', null])
        ->and(everywhere('imports')->value('status'))->toBe('finished')
        ->and(everywhere('sources')->value('name'))->toBe(DemoSeedCommand::SOURCE_NAME)
        ->and(everywhere('memberships')->where('workspace_id', $workspace)->get(['user_id', 'role'])->map(fn (object $m): array => [$m->user_id, $m->role])->all())->toBe([[$this->owner->id, Role::Owner->value]])
        ->and($output)->toContain("workspace {$workspace}, source ")
        ->and($output)->toContain('36 rows sent')
        ->and($output)->toContain('finished: stored 36, quarantined 0, duplicate 0, pending 0');

    // The upload went the way of any finished import: gone from the disk.
    expect(everywhere('imports')->value('stored_name'))->toBeNull();
});

it('prints ids, counts and codes, and no text of the file', function () {
    withMasking();
    stubBridge();

    [, $first] = ($this->seed)(['--rows' => '36', '--wait' => true]);
    [, $again] = ($this->seed)(['--rows' => '36', '--wait' => true]);

    $handle = fopen($this->fixture, 'rb');
    fgetcsv($handle, null, ',', '"', '');
    $values = [];
    while (($record = fgetcsv($handle, null, ',', '"', '')) !== false) {
        // The message and the reply are text; the codes (category, intent, flags) may be printed.
        $values[] = $record[0];
        $values[] = $record[4];
    }
    fclose($handle);

    expect($values)->toHaveCount(72);

    foreach ([$first, $again] as $output) {
        foreach ($values as $value) {
            expect(str_contains($output, $value))->toBeFalse();
        }

        expect($output)->not->toContain('grace@example.test')->and($output)->not->toContain('Ada Lovelace');
    }
});

it('adds nothing and queues nothing when it runs again with the same number of rows', function () {
    [$status] = ($this->seed)(['--rows' => '20']);
    $before = ($this->made)();
    $stored = Bus::getFacadeRoot();

    // Every job is held back and recorded from here: a second run must queue none.
    Bus::fake();
    [$again, $output] = ($this->seed)(['--rows' => '20']);

    expect($status)->toBe(0)
        ->and($again)->toBe(0)
        ->and(($this->made)())->toBe($before)
        ->and($before['imports'])->toBe(1)
        ->and($before['import_rows'])->toBe(20)
        ->and(($this->demoIds)())->toHaveCount(1)
        ->and($output)->toContain('import '.everywhere('imports')->value('id').': 20 rows sent')
        ->and($output)->toContain('nothing new was queued');

    Bus::assertNothingDispatched();
    Bus::swap($stored);
});

it('makes a second import in the same workspace and source for another number of rows', function () {
    ($this->seed)(['--rows' => '10']);
    [$status] = ($this->seed)(['--rows' => '12']);

    expect($status)->toBe(0)
        ->and(($this->demoIds)())->toHaveCount(1)
        ->and(everywhere('sources')->count())->toBe(1)
        ->and(everywhere('imports')->orderBy('id')->pluck('rows_read')->all())->toBe([10, 12]);
});

it('takes the same rows on every run, spread over the file rather than its first rows', function () {
    $rows = BitextSample::read($this->fixture);
    $sample = BitextSample::sample($rows, 10);
    $intents = fn (array $chosen): array => array_values(array_unique(array_column($chosen, 2)));

    expect($rows)->toHaveCount(36)
        ->and(BitextSample::sample($rows, 10))->toBe($sample)
        ->and($sample)->not->toBe(array_slice($rows, 0, 10))
        ->and(count($intents($sample)))->toBeGreaterThan(count($intents(array_slice($rows, 0, 10))))
        // In the order of the file: each chosen row is found after the one before it.
        ->and(array_map(fn (array $row): int => array_search($row, $rows, true), $sample))->toBe(collect($sample)->map(fn (array $row): int => array_search($row, $rows, true))->sort()->values()->all());

    // Through the command, the stored rows are the masked sample's, not the first ten.
    withMasking();
    stubBridge();
    ($this->seed)(['--rows' => '10', '--wait' => true]);

    $stored = everywhere('comments')->orderBy('id')->pluck('labels')->map(fn (string $labels): string => json_decode($labels, true)['intent'])->all();

    expect($stored)->toBe(array_column($sample, 2));
});

it('refuses a number of rows below one, above the rows of the file, or not a whole number, and makes nothing', function (string $rows) {
    $before = ($this->made)();

    [$status, $output] = ($this->seed)(['--rows' => $rows]);

    expect($status)->toBe(2)
        ->and($output)->toMatch('/--rows/')
        ->and(($this->made)())->toBe($before);
})->with(['zero' => ['0'], 'negative' => ['-1'], 'text' => ['ten'], 'a fraction' => ['1.5'], 'more than the file' => ['37']]);

it('refuses an owner with no account, and makes nothing', function (string $email) {
    $before = ($this->made)();

    [$status, $output] = ($this->seed)(['--owner' => $email]);

    expect($status)->toBe(2)
        ->and($output)->toContain('--owner')
        ->and(($this->made)())->toBe($before);
})->with(['unknown' => ['nobody@example.test'], 'empty' => ['']]);

it('refuses a file without the Bitext columns, or that cannot be read, and makes nothing', function (string $content) {
    $file = tempnam(sys_get_temp_dir(), 'not-bitext-');
    file_put_contents($file, $content);
    $before = ($this->made)();

    try {
        [$status, $output] = ($this->seed)(['--file' => $file, '--rows' => '1']);
    } finally {
        unlink($file);
    }

    expect($status)->toBe(2)
        ->and($output)->not->toContain('a planted comment')
        ->and(($this->made)())->toBe($before);
})->with([
    'other columns' => ["comment,channel\na planted comment,email\n"],
    'a missing column' => ["instruction,category\na planted comment,ORDER\n"],
    'a row with other cells' => ["instruction,category,intent\na planted comment,ORDER\n"],
    'no rows' => ["instruction,category,intent\n"],
    'empty' => [''],
]);

it('refuses a file that is not there', function () {
    [$status, $output] = ($this->seed)(['--file' => sys_get_temp_dir().'/no-such-bitext-file.csv']);

    expect($status)->toBe(2)->and($output)->toContain('--file');
});

it('removes its directory after a run that succeeds, one it refuses and one that fails', function () {
    [$status] = ($this->seed)(['--rows' => '5']);

    expect($status)->toBe(0)->and(file_exists($this->runDirectory))->toBeFalse();

    // Refused once the directory is made: more rows than the file has.
    [$refused, $said] = ($this->seed)(['--rows' => '100000']);

    expect($refused)->toBe(2)
        ->and($said)->toContain('--rows is more than')
        ->and(file_exists($this->runDirectory))->toBeFalse();

    // Fails once the temporary file is written: larger than an upload may be.
    config(['imports.max_file_bytes' => 10]);
    [$failed, $output] = ($this->seed)(['--rows' => '6']);

    expect($failed)->toBe(1)
        ->and($output)->toContain('too_large')
        ->and(everywhere('imports')->count())->toBe(1)
        ->and(file_exists($this->runDirectory))->toBeFalse();
});

it('refuses a directory given to it that exists already, and leaves it and its files alone', function (int $age) {
    $made = ($this->made)();
    // With no owner file, so an old one is one the sweep would remove.
    mkdir($this->runDirectory, 0700);
    file_put_contents("{$this->runDirectory}/sample", 'kept');
    touch($this->runDirectory, time() - $age);

    [$status, $output] = ($this->seed)(['--rows' => '5']);

    clearstatcache();
    expect($status)->toBe(2)
        ->and($output)->toContain('exists already')
        ->and(($this->runFiles)())->toBe(['sample'])
        ->and(file_get_contents("{$this->runDirectory}/sample"))->toBe('kept')
        ->and(($this->made)())->toBe($made);
})->with(['a new one' => [0], 'one old enough for the sweep' => [4 * 3600]]);

it('refuses a directory given to it that the sweep would not find, and makes and removes nothing', function (string $path) {
    $path = sprintf($path, bin2hex(random_bytes(8)));
    $made = ($this->made)();
    // Old and with no owner file, so a sweep before the refusal would remove it.
    $old = ($this->leftDirectory)('old', 4 * 3600, null);

    try {
        [$status, $output] = ($this->seed)(['--rows' => '5', '--temporary-directory' => $path]);

        clearstatcache();
        expect($status)->toBe(2)
            ->and($output)->toContain('--temporary-directory must be directly in '.sys_get_temp_dir())
            ->and(file_exists($path))->toBeFalse()
            ->and(file_exists("{$old}/sample"))->toBeTrue()
            ->and(($this->made)())->toBe($made);
    } finally {
        @unlink("{$old}/sample");
        @rmdir($old);
    }
})->with([
    // Whichever of the two the system temporary directory is not, so the path is outside it under any TMPDIR.
    'outside the temporary directory' => [(realpath(sys_get_temp_dir()) === realpath('/var/tmp') ? '/tmp' : '/var/tmp').'/demo-seed-test-%s'],
    'without the prefix' => [sys_get_temp_dir().'/other-seed-test-%s'],
    'below another directory' => [sys_get_temp_dir().'/demo-seed-test-%s/inner'],
    'out of the temporary directory by dots' => [sys_get_temp_dir().'/../var/tmp/demo-seed-test-%s'],
    'a relative path' => ['demo-seed-test-%s'],
    'empty' => [''],
]);

it('leaves a workspace a person made with the same name alone, and makes its own', function () {
    $theirs = Workspace::factory()->create(['name' => DemoSeedCommand::WORKSPACE_NAME]);
    joinWorkspace($theirs, $this->owner, Role::Owner);
    $theirSource = sourceIn($theirs, DemoSeedCommand::SOURCE_NAME);

    [$status] = ($this->seed)(['--rows' => '5']);
    [$demo] = ($this->demoIds)();

    expect($status)->toBe(0)
        ->and($demo)->not->toBe($theirs->id)
        ->and(app(WorkspaceContext::class)->run($theirs->id, fn (): array => Workspace::query()->findOrFail($theirs->id)->only(['name', 'demo'])))->toBe(['name' => DemoSeedCommand::WORKSPACE_NAME, 'demo' => false])
        ->and(everywhere('sources')->where('workspace_id', $theirs->id)->pluck('id')->all())->toBe([$theirSource->id])
        ->and(everywhere('imports')->where('workspace_id', $theirs->id)->count())->toBe(0)
        ->and(everywhere('imports')->where('workspace_id', $demo)->count())->toBe(1);
});

it('cannot be pointed at a workspace or a source by a request: no request sets or clears either marker', function () {
    $actor = actor(Role::Owner);
    $theirs = sourceIn($actor->workspace);
    $demoSources = fn (): array => everywhere('sources')->where('demo', true)->orderBy('id')->pluck('id')->all();

    call($actor->token, 'POST', 'api/v1/workspaces', ['name' => 'Mine', 'demo' => true])->assertCreated();
    call($actor->token, 'PATCH', "api/v1/workspaces/{$actor->workspace->id}", ['name' => 'Renamed', 'demo' => true])->assertOk();
    call($actor->token, 'POST', "api/v1/workspaces/{$actor->workspace->id}/sources", ['name' => 'Planted', 'demo' => true])->assertCreated();
    call($actor->token, 'PATCH', "api/v1/workspaces/{$actor->workspace->id}/sources/{$theirs->id}", ['name' => 'Renamed', 'demo' => true])->assertOk();

    expect(($this->demoIds)())->toBe([])
        ->and($demoSources())->toBe([]);

    // And the seed's own markers stay whatever its owner sends.
    ($this->seed)(['--rows' => '5']);
    [$demo] = ($this->demoIds)();
    $source = everywhere('sources')->where('workspace_id', $demo)->value('id');
    $token = tokenFor(app(WorkspaceContext::class)->run($demo, fn (): Workspace => Workspace::query()->findOrFail($demo)), $this->owner, canWrite: true)->plainText;

    call($token, 'PATCH', "api/v1/workspaces/{$demo}", ['name' => 'Renamed', 'demo' => false])->assertOk();
    call($token, 'PATCH', "api/v1/workspaces/{$demo}/sources/{$source}", ['name' => 'Renamed', 'demo' => false])->assertOk();

    expect(($this->demoIds)())->toBe([$demo])
        ->and($demoSources())->toBe([$source]);
});

it('finds its source again by the marker after a person renamed it, and adds nothing', function () {
    ($this->seed)(['--rows' => '5']);
    [$demo] = ($this->demoIds)();
    $source = everywhere('sources')->where('workspace_id', $demo)->value('id');
    $token = tokenFor(app(WorkspaceContext::class)->run($demo, fn (): Workspace => Workspace::query()->findOrFail($demo)), $this->owner, canWrite: true)->plainText;
    call($token, 'PATCH', "api/v1/workspaces/{$demo}/sources/{$source}", ['name' => 'Our sample'])->assertOk();
    $before = ($this->made)();

    [$status, $output] = ($this->seed)(['--rows' => '5']);

    expect($status)->toBe(0)
        ->and(($this->made)())->toBe($before)
        ->and(everywhere('sources')->pluck('name')->all())->toBe(['Our sample'])
        ->and($output)->toContain("source {$source}, ")
        ->and($output)->toContain('nothing new was queued');
});

it('reports a paused import and ends with its own status instead of waiting', function () {
    withMasking();
    stubBridge();
    // No model manifests: masking pauses at its first row.
    config(['masking.model_manifest_dir' => '']);

    [$status, $output] = ($this->seed)(['--rows' => '5', '--wait' => true]);

    expect($status)->toBe(DemoSeedCommand::PAUSED)
        ->and($output)->toContain('is paused: masking waits for the bridge')
        ->and($output)->toContain('It goes on by itself once the bridge answers')
        ->and($output)->not->toContain('is held')
        ->and($output)->toContain('pending 5');

    // Reported at the first look, not after waiting.
    Sleep::assertNeverSlept();
});

it('stops following after the time it was given, and says so, with its temporary files already gone', function () {
    $during = [];
    $overran = false;
    $stalled = false;
    Sleep::whenFakingSleep(function () use (&$during, &$overran): void {
        $during[] = ($this->runFiles)();

        // Three polls fit in the time given; a fourth means the deadline is not kept, and the run is stopped.
        if (count($during) > 3) {
            $overran = true;

            throw new RuntimeException('polled past the deadline');
        }
    });

    // A loop that never reaches the fake sleep is stopped by the clock instead of stalling the suite.
    $async = pcntl_async_signals(true);
    pcntl_signal(SIGALRM, function () use (&$stalled): void {
        $stalled = true;

        throw new RuntimeException('the seed ran past the time limit of the test');
    });
    pcntl_alarm(30);

    try {
        // Masking is held back by the tests' set-up, so the import stays parsed with every row pending.
        [$status, $output] = ($this->seedFrom)((string) file_get_contents($this->fixture), ['--rows' => '5', '--wait' => true, '--wait-seconds' => '12']);
    } finally {
        pcntl_alarm(0);
        pcntl_signal(SIGALRM, SIG_DFL);
        pcntl_async_signals($async);
    }

    expect($stalled)->toBeFalse()
        ->and($overran)->toBeFalse()
        ->and($status)->toBe(DemoSeedCommand::TIMED_OUT)
        ->and($output)->toContain('has not ended within 12 seconds (status parsed)')
        // While it waits, the sample is on the upload disk only, and the input nowhere.
        ->and($during)->toBe([[DemoSeedCommand::OWNER_FILE], [DemoSeedCommand::OWNER_FILE], [DemoSeedCommand::OWNER_FILE]])
        ->and(file_exists($this->runDirectory))->toBeFalse();

    Sleep::assertSequence([Sleep::for(5)->seconds(), Sleep::for(5)->seconds(), Sleep::for(2)->seconds()]);
});

it('reports an import that masking holds for a person, and ends with its own status', function () {
    Sleep::whenFakingSleep(function (): void {
        // What masking writes when a row keeps timing out: the line and the code, all four columns or none.
        Import::query()->update(['mask_hold_id' => (string) Str::uuid(), 'mask_held_line' => 3, 'mask_held_reason' => 'mask_timed_out', 'mask_held_at' => now()->utc()]);
    });

    [$status, $output] = ($this->seed)(['--rows' => '5', '--wait' => true]);

    [$demo] = ($this->demoIds)();
    $import = everywhere('imports')->value('id');

    expect($status)->toBe(DemoSeedCommand::PAUSED)
        ->and($output)->toContain('is held: masking waits for a person to skip or resume line 3 (mask_timed_out), and does not go on by itself')
        ->and($output)->toContain("POST /workspaces/{$demo}/imports/{$import}/skip or /resume")
        ->and($output)->not->toContain('goes on by itself once');
});

it('reports an import that failed, with its reason and counts, and ends with a failure', function () {
    config(['imports.max_rows' => 2]);

    [$status, $output] = ($this->seed)(['--rows' => '5', '--wait' => true]);

    expect($status)->toBe(1)
        ->and(everywhere('imports')->value('status'))->toBe('failed')
        ->and($output)->toContain('failed (too_many_rows)')
        ->and($output)->toMatch('/stored \d+, quarantined \d+, duplicate \d+, pending \d+/');
});

it('starts an import an earlier run left uploaded, and leaves alone one another run started meanwhile', function () {
    // A new file takes the workspace lock for the source, the upload and the start; the account loses its role at the start.
    ($this->atWriteLock)(3, $this->demote);
    [$stopped] = ($this->seed)(['--rows' => '5']);

    // The demotion went with the refused start's transaction, so the account is an owner again.
    expect($stopped)->toBe(2)
        ->and(everywhere('imports')->pluck('status')->all())->toBe(['uploaded'])
        ->and(everywhere('memberships')->where('user_id', $this->owner->id)->value('role'))->toBe(Role::Owner->value);

    // A file met before is answered before any upload transaction, so the start takes the second lock.
    // Another run starts the import just then: this one follows the same import.
    ($this->atWriteLock)(2, fn () => Import::query()->update(['status' => 'queued', 'queued_at' => now()->utc()]));
    [$raced, $output] = ($this->seed)(['--rows' => '5']);

    // The other run's write is made inside this run's start, so the refused start rolls it back with its own.
    expect($raced)->toBe(0)
        ->and($output)->toContain('nothing new was queued')
        ->and(everywhere('imports')->pluck('status')->all())->toBe(['uploaded']);

    // And with no other run, the left-over upload is started by the next one.
    [$resumed, $output] = ($this->seed)(['--rows' => '5']);

    expect($resumed)->toBe(0)
        ->and($output)->not->toContain('nothing new was queued')
        ->and(everywhere('imports')->pluck('status')->all())->toBe(['parsed'])
        ->and(everywhere('import_rows')->count())->toBe(5);
});

it('follows an import another run started and finished, and whose upload is gone, before this run could preview it', function (string $other, int $expected, string $said) {
    ($this->atWriteLock)(3, $this->demote);
    ($this->seed)(['--rows' => '5']);
    $import = everywhere('imports')->first();
    $level = DB::transactionLevel();
    $committed = null;

    // Just after this run finds the import, and outside any transaction of this run: the other run's work is done.
    DB::listen(function (QueryExecuted $query) use ($import, $other, $level, &$committed): void {
        if ($committed !== null || ! preg_match('/^select \* from "imports" where .*"source_id" = \? and "file_hash" = \? and "status" != \?/', $query->sql)) {
            return;
        }

        $committed = DB::transactionLevel() === $level;
        Storage::disk('uploads')->delete("{$import->workspace_id}/{$import->stored_name}");

        if ($other === 'finished') {
            Import::query()->whereKey($import->id)->update(['status' => 'finished', 'stored_name' => null]);
        }
    });

    [$status, $output] = ($this->seed)(['--rows' => '5', '--wait' => true]);

    expect($committed)->toBeTrue()
        ->and($status)->toBe($expected)
        ->and($output)->toContain($said)
        ->and(everywhere('imports')->pluck('id')->all())->toBe([$import->id])
        ->and(everywhere('imports')->value('status'))->toBe($other === 'finished' ? 'finished' : 'uploaded');

    if ($other === 'finished') {
        // Followed to its end: the report of that import, not an early success.
        expect($output)->toContain("import {$import->id} finished: stored 0, quarantined 0, duplicate 0, pending 0");
    } else {
        expect($output)->not->toContain('finished:');
    }
})->with([
    'started and finished by the other run' => ['finished', 0, 'nothing new was queued'],
    'still waiting for its upload' => ['uploaded', 1, 'The import refused the sample (upload_missing).'],
]);

it('refuses an account demoted to editor after the lookup, at every write, and writes nothing from there on', function (int $at, string $step) {
    ($this->seed)(['--rows' => '5']);
    $before = ($this->made)();
    $imports = everywhere('imports')->pluck('id')->all();

    $hook = ($this->atWriteLock)($at, $this->demote);
    [$status, $output] = ($this->seed)(['--rows' => '6']);
    $after = ($this->made)();

    expect($hook->ran)->toBeTrue()
        ->and($status)->toBe(2)
        ->and($output)->toContain('is not an owner of the demo workspace')
        // The demotion was written in that write's transaction, so it went with the refusal: that write refused.
        ->and(everywhere('memberships')->where('user_id', $this->owner->id)->value('role'))->toBe(Role::Owner->value);

    if ($step === 'start') {
        // The upload before it was the account's while it was an owner; nothing is started.
        expect(everywhere('imports')->whereNotIn('id', $imports)->pluck('status')->all())->toBe(['uploaded'])
            ->and($after['import_rows'])->toBe($before['import_rows'])
            ->and($after['sources'])->toBe($before['sources']);
    } else {
        expect($after)->toBe($before);
    }
})->with([
    'the source' => [1, 'source'],
    'the upload' => [2, 'upload'],
    'the start' => [3, 'start'],
]);

it('reads the file from standard input into a file of its own, and removes it with the sample', function () {
    [$status, $output] = ($this->seedFrom)((string) file_get_contents($this->fixture), ['--rows' => '5']);

    expect($status)->toBe(0)
        ->and($output)->toContain('5 rows sent')
        ->and(everywhere('import_rows')->count())->toBe(5)
        ->and(file_exists($this->runDirectory))->toBeFalse();
});

it('reports a temporary file it cannot remove, by its path, and fails', function (string $kind) {
    $blocked = null;

    // Once the upload disk has its copy, the file becomes a folder, which unlink cannot remove.
    DB::listen(function (QueryExecuted $query) use ($kind, &$blocked): void {
        if ($blocked !== null || ! str_starts_with($query->sql, 'insert into "imports"')) {
            return;
        }

        $blocked = "{$this->runDirectory}/{$kind}";
        unlink($blocked);
        mkdir($blocked);
    });

    try {
        [$status, $output] = ($this->seedFrom)((string) file_get_contents($this->fixture), ['--rows' => '5']);
    } finally {
        if (is_string($blocked) && is_dir($blocked)) {
            rmdir($blocked);
        }
    }

    expect($blocked)->toBeString()
        ->and($status)->toBe(1)
        ->and($output)->toContain("The temporary file {$blocked} could not be removed")
        ->and($output)->toContain('The temporary directory '.dirname($blocked).' could not be removed')
        ->and($output)->not->toContain('grace@example.test')
        // It stops there: the upload is kept for the next run, and nothing is started.
        ->and(everywhere('imports')->pluck('status')->all())->toBe(['uploaded']);
})->with(['input', 'sample']);

it('still removes its directory when the first removal of a file in it fails', function () {
    // The input becomes a folder, which unlink cannot remove, once it is refused, and a file again once that is reported.
    $output = new class("{$this->runDirectory}/input") extends BufferedOutput
    {
        /** @var list<string> */
        public array $done = [];

        public function __construct(private readonly string $path)
        {
            parent::__construct();
        }

        protected function doWrite(string $message, bool $newline): void
        {
            parent::doWrite($message, $newline);

            if ($this->done === [] && str_contains($message, 'not the pinned file')) {
                unlink($this->path);
                mkdir($this->path);
                $this->done[] = 'blocked';
            } elseif ($this->done === ['blocked'] && str_contains($message, "The temporary file {$this->path} could not be removed")) {
                rmdir($this->path);
                file_put_contents($this->path, 'a planted comment');
                $this->done[] = 'freed';
            }
        }
    };

    [$status] = ($this->seedFrom)("comment,channel\na planted comment,email\n", ['--rows' => '1'], $output);

    clearstatcache();
    expect($output->done)->toBe(['blocked', 'freed'])
        ->and($status)->toBe(1)
        ->and(file_exists($this->runDirectory))->toBeFalse();
});

it('keeps each run\'s files in a directory of its own, readable by nobody else and naming its process', function () {
    $seen = null;

    // Once the upload disk has its copy, the run's directory is looked at from outside.
    DB::listen(function (QueryExecuted $query) use (&$seen): void {
        if ($seen !== null || ! str_starts_with($query->sql, 'insert into "imports"')) {
            return;
        }

        clearstatcache();
        $seen = [
            'mode' => fileperms($this->runDirectory) & 0777,
            'files' => ($this->runFiles)(),
            'owner' => file_get_contents("{$this->runDirectory}/".DemoSeedCommand::OWNER_FILE),
        ];
    });

    [$status] = ($this->seedFrom)((string) file_get_contents($this->fixture), ['--rows' => '5']);

    expect($status)->toBe(0)
        ->and($seen)->toBe(['mode' => 0700, 'files' => ['input', DemoSeedCommand::OWNER_FILE, 'sample'], 'owner' => (string) getmypid()])
        ->and(file_exists($this->runDirectory))->toBeFalse();
});

it('removes the old directories of runs that are gone, and none of a running one, nor any young one or single file', function () {
    // A minute to either side of three hours, written out so a changed limit fails here.
    $old = 10860;
    $recent = 10740;
    // The kernel hands out process ids below this, so none runs with it.
    $gone = (int) (@file_get_contents('/proc/sys/kernel/pid_max') ?: 4194304);
    $stopped = ($this->leftDirectory)('stopped', $old, $gone);
    $ownerless = ($this->leftDirectory)('ownerless', $old, null);
    $running = ($this->leftDirectory)('running', $old, getmypid());
    $young = ($this->leftDirectory)('young', $recent, $gone);
    $single = sys_get_temp_dir().'/'.DemoSeedCommand::TEMPORARY_PREFIX.'test-'.bin2hex(random_bytes(4)).'-single';
    file_put_contents($single, "instruction,category,intent\nleft behind,ORDER,cancel_order\n");
    touch($single, time() - $old);

    try {
        [$status, $output] = ($this->seed)(['--rows' => '5']);

        clearstatcache();
        expect(posix_kill($gone, 0))->toBeFalse()
            ->and($status)->toBe(0, $output)
            ->and(file_exists($stopped))->toBeFalse()
            ->and(file_exists($ownerless))->toBeFalse()
            ->and(scandir($running))->toBe(['.', '..', DemoSeedCommand::OWNER_FILE, 'sample'])
            ->and(scandir($young))->toBe(['.', '..', DemoSeedCommand::OWNER_FILE, 'sample'])
            ->and(file_exists($single))->toBeTrue();
    } finally {
        foreach ([$stopped, $ownerless, $running, $young] as $path) {
            @unlink("{$path}/sample");
            @unlink("{$path}/".DemoSeedCommand::OWNER_FILE);
            @rmdir($path);
        }

        @unlink($single);
    }
});

it('refuses input on standard input larger than the pinned file, reads no further, and removes what it read', function () {
    $made = ($this->made)();
    $stream = fopen('php://temp/maxmemory:0', 'w+b');
    $line = str_repeat('x', 1023)."\n";

    for ($written = 0; $written < $this->pin->bytes + 4096; $written += strlen($line)) {
        fwrite($stream, $line);
    }

    rewind($stream);

    try {
        [$status, $output] = ($this->seedFrom)($stream, ['--rows' => '1']);
        $read = ftell($stream);
    } finally {
        fclose($stream);
    }

    expect($status)->toBe(2)
        ->and($output)->toContain("The input is not the pinned file of {$this->pin->bytes} bytes")
        ->and($read)->toBe($this->pin->bytes + 1)
        ->and(file_exists($this->runDirectory))->toBeFalse()
        ->and(($this->made)())->toBe($made);
});

// The pinned file stopped part-way, run on, or changed: each is another sample, so none is read.
dataset('not the pinned file', [
    'cut short' => [fn (string $pinned): string => substr($pinned, 0, -1)],
    'one byte longer' => [fn (string $pinned): string => $pinned."\n"],
    'one byte changed' => [fn (string $pinned): string => substr_replace($pinned, $pinned[intdiv(strlen($pinned), 2)] === 'a' ? 'b' : 'a', intdiv(strlen($pinned), 2), 1)],
]);

it('refuses input on standard input that is not the pinned file, and makes and leaves nothing', function (Closure $change) {
    $content = $change((string) file_get_contents($this->fixture));
    $made = ($this->made)();

    [$status, $output] = ($this->seedFrom)($content, ['--rows' => '5']);

    expect(strlen($content) === $this->pin->bytes ? hash('sha256', $content) !== $this->pin->sha256 : true)->toBeTrue()
        ->and($status)->toBe(2)
        ->and($output)->toContain("The input is not the pinned file of {$this->pin->bytes} bytes")
        ->and($output)->not->toContain('grace@example.test')
        ->and(file_exists($this->runDirectory))->toBeFalse()
        ->and(($this->made)())->toBe($made);
})->with('not the pinned file');

it('refuses a file given with --file that is not the pinned file, and makes and leaves nothing', function (Closure $change) {
    $file = tempnam(sys_get_temp_dir(), 'not-pinned-');
    file_put_contents($file, $change((string) file_get_contents($this->fixture)));
    $made = ($this->made)();

    try {
        [$status, $output] = ($this->seed)(['--file' => $file, '--rows' => '5']);
    } finally {
        unlink($file);
    }

    expect($status)->toBe(2)
        ->and($output)->toContain("The input is not the pinned file of {$this->pin->bytes} bytes")
        ->and($output)->not->toContain('grace@example.test')
        ->and(file_exists($this->runDirectory))->toBeFalse()
        ->and(($this->made)())->toBe($made);
})->with('not the pinned file');

it('refuses a FIFO given with --file at once, without waiting for a writer, and makes and leaves nothing', function () {
    $fifo = sys_get_temp_dir().'/not-pinned-fifo-'.bin2hex(random_bytes(8));
    expect(posix_mkfifo($fifo, 0600))->toBeTrue();
    // Nothing writes to the FIFO. Past the deadline this only opens and closes its write end, which ends an open that waits, so a blocking run fails on the clock instead of hanging the suite.
    $deadline = 4;
    $release = proc_open([PHP_BINARY, '-r', 'usleep((int) $argv[2] * 1000000); for ($i = 0; $i < 300; $i++) { if (($f = @fopen($argv[1], "wbn")) !== false) { fclose($f); } usleep(100000); }', $fifo, (string) $deadline], [], $pipes);
    $made = ($this->made)();
    $started = hrtime(true);

    try {
        [$status, $output] = ($this->seed)(['--file' => $fifo, '--rows' => '5']);
        $seconds = (hrtime(true) - $started) / 1e9;
    } finally {
        proc_terminate($release);
        proc_close($release);
        unlink($fifo);
    }

    expect($seconds)->toBeLessThan($deadline / 2)
        ->and($status)->toBe(2)
        ->and($output)->toContain('The file given with --file is not a regular file')
        ->and(file_exists($this->runDirectory))->toBeFalse()
        ->and(($this->made)())->toBe($made);
});

it('refuses a --file that names a stream wrapper before opening it, says nothing of the value, and makes and leaves nothing', function (Closure $file) {
    $value = $file();
    $made = ($this->made)();

    [$status, $output] = ($this->seed)(['--file' => $value, '--rows' => '5']);

    expect($status)->toBe(2)
        ->and($output)->toContain('--file takes the path of a file, or -; a URL or another stream is not opened.')
        ->and($output)->not->toContain($value)
        ->and(file_exists($this->runDirectory))->toBeFalse()
        ->and(($this->made)())->toBe($made);
})->with([
    // A port just closed, so an attempt to connect would be refused at once rather than wait.
    'http' => [function (): string {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return "http://127.0.0.1:{$port}/bitext.csv";
    }],
    'php' => [fn (): string => 'php://stdin'],
    'data' => [fn (): string => 'data://text/plain;base64,'.base64_encode('instruction,category,intent')],
    'data without slashes' => [fn (): string => 'data:text/plain;base64,'.base64_encode('instruction,category,intent')],
    'phar' => [fn (): string => 'phar://'.sys_get_temp_dir().'/not-pinned.phar/bitext.csv'],
]);

it('takes the pinned file by a relative path', function () {
    $here = getcwd();
    chdir(dirname($this->fixture));

    try {
        [$status, $output] = ($this->seed)(['--file' => basename($this->fixture), '--rows' => '5']);
    } finally {
        chdir($here);
    }

    expect($status)->toBe(0, $output)
        ->and(file_exists($this->runDirectory))->toBeFalse();
});

it('refuses the pinned bytes against a pin one byte longer, and makes and leaves nothing', function () {
    // The same hash, so only the size can refuse it.
    app()->instance(BitextPin::class, new BitextPin($this->pin->bytes + 1, $this->pin->sha256));
    $made = ($this->made)();

    [$status, $output] = ($this->seed)(['--rows' => '5']);

    expect($status)->toBe(2)
        ->and($output)->toContain('The input is not the pinned file of '.($this->pin->bytes + 1).' bytes')
        ->and(file_exists($this->runDirectory))->toBeFalse()
        ->and(($this->made)())->toBe($made);
});

it('refuses a file of the pinned size and hash without the instruction column, at the column check, and makes and leaves nothing', function () {
    $content = "category,intent\nORDER,cancel_order\n";
    // Pinned to this very file, so only the column check can refuse it.
    app()->instance(BitextPin::class, new BitextPin(strlen($content), hash('sha256', $content)));
    $made = ($this->made)();

    [$status, $output] = ($this->seedFrom)($content, ['--rows' => '1']);

    expect($status)->toBe(2)
        ->and($output)->toContain('The file is not in the Bitext column layout: its first row must name the columns instruction, category, intent.')
        ->and(file_exists($this->runDirectory))->toBeFalse()
        ->and(($this->made)())->toBe($made);
});

it('refuses a directory given with --file, and makes and leaves nothing', function () {
    $directory = sys_get_temp_dir().'/not-pinned-directory-'.bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $made = ($this->made)();

    try {
        [$status, $output] = ($this->seed)(['--file' => $directory, '--rows' => '5']);
    } finally {
        rmdir($directory);
    }

    expect($status)->toBe(2)
        ->and($output)->toContain('The file given with --file is not a regular file')
        ->and(file_exists($this->runDirectory))->toBeFalse()
        ->and(($this->made)())->toBe($made);
});

it('makes its own demo workspace for an account that is only an editor or a viewer of another account\'s', function (Role $role) {
    User::factory()->create(['email' => 'other-owner@example.test']);
    ($this->seed)(['--owner' => 'other-owner@example.test', '--rows' => '5']);
    [$theirs] = ($this->demoIds)();
    joinWorkspace(app(WorkspaceContext::class)->run($theirs, fn (): Workspace => Workspace::query()->findOrFail($theirs)), $this->owner, $role);
    $theirImports = everywhere('imports')->where('workspace_id', $theirs)->pluck('id')->all();

    [$status] = ($this->seed)(['--rows' => '6']);
    $ids = ($this->demoIds)();
    $ours = array_values(array_diff($ids, [$theirs]));

    expect($status)->toBe(0)
        ->and($ids)->toHaveCount(2)
        ->and(everywhere('imports')->where('workspace_id', $theirs)->pluck('id')->all())->toBe($theirImports)
        ->and(everywhere('imports')->where('workspace_id', $ours[0])->pluck('rows_read')->all())->toBe([6])
        ->and(everywhere('memberships')->where('workspace_id', $ours[0])->get(['user_id', 'role'])->map(fn (object $m): array => [$m->user_id, $m->role])->all())->toBe([[$this->owner->id, Role::Owner->value]]);
})->with([Role::Editor, Role::Viewer]);
