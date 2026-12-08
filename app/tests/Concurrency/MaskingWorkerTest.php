<?php

use App\Enums\Role;
use App\Jobs\MaskImportJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\StubBridge;

/*
 * The masking stage in a real queue worker: `php artisan queue:work` in a process of its own,
 * on the database queue, talking over HTTP to the stub bridge served by PHP's built-in server.
 * Every comment carries a marker. The bridge fails in each way it can (busy, draining, a lost
 * answer, a job that times out, crashes or fails, a refusal, a server error, an answer that
 * gives the original text back, a span out of place, no bridge at all), and a job fails for
 * good. Afterwards the marker is in no table, no queue or failed-job record, and no line the
 * worker printed or logged. The upload, where the text is meant to be, is the control.
 */

const MASKING_MARKER = 'marker-7f3a9c@example.test';
const MASKING_NAME = 'Ada Lovelace';

// Every row of every table of the schema, as one text, the tables read from the catalogue.
function maskingStoredEverywhere(): string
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
            $table->name === 'migrations' => asOwner()->table('migrations')->get(),
            $table->of_a_workspace => everywhere($table->name)->get(),
            default => DB::table($table->name)->get(),
        };
        $dump .= "\n{$table->name}: ".json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    expect(count($tables))->toBeGreaterThan(20);

    return $dump;
}

beforeEach(function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();
    Storage::fake('uploads');
    // The jobs go through the queue table, which the worker in the other process reads.
    config(['queue.default' => 'database', 'cache.default' => 'database']);
    Cache::forgetDriver('database');
    withMasking();

    $this->editor = actor(Role::Editor);
    $this->source = sourceIn($this->editor->workspace);
    $this->state = tempnam(sys_get_temp_dir(), 'stub-bridge-');
    $this->bridge = StubBridge::create($this->state);
    $this->outputs = [];
    $this->server = null;

    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $this->port = (int) substr((string) stream_socket_get_name($socket, false), strrpos((string) stream_socket_get_name($socket, false), ':') + 1);
    fclose($socket);

    $this->startBridge = function (): void {
        $env = getenv() + [];
        $env['STUB_BRIDGE_STATE'] = $this->state;
        $env['STUB_BRIDGE_HOLD_MS'] = '1500';
        // A held answer must not keep the retry behind it waiting.
        $env['PHP_CLI_SERVER_WORKERS'] = '4';
        $router = base_path('tests/Support/stub_bridge_server.php');
        $this->server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$this->port}", $router], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, base_path(), $env);

        for ($i = 0; $i < 100; $i++) {
            $probe = @fsockopen('127.0.0.1', $this->port, $code, $message, 0.1);

            if ($probe !== false) {
                fclose($probe);

                return;
            }

            usleep(50_000);
        }

        throw new RuntimeException('the stub bridge did not start');
    };

    // One worker process until the queue has nothing it may take now; what it printed is kept.
    $this->work = function (): void {
        // Two files: one file opened twice would let each stream write over the other.
        $out = tempnam(sys_get_temp_dir(), 'worker-out-');
        $err = tempnam(sys_get_temp_dir(), 'worker-err-');
        $env = array_merge(getenv(), [
            'QUEUE_CONNECTION' => 'database',
            'CACHE_STORE' => 'database',
            'LOG_CHANNEL' => 'stderr',
            'LOG_LEVEL' => 'debug',
            'UPLOAD_ROOT' => Storage::disk('uploads')->path(''),
            'BRIDGE_URL' => "http://127.0.0.1:{$this->port}",
            'BRIDGE_TOKEN' => StubBridge::TOKEN,
            'BRIDGE_REQUEST_TIMEOUT_MS' => '500',
            'MASK_RETRY_BASE_MS' => '1',
            'MASK_RETRY_MAX_MS' => '1500',
            'MASK_PAUSE_SECONDS' => '1',
        ]);
        $worker = proc_open(
            [PHP_BINARY, 'artisan', 'queue:work', '--stop-when-empty', '--sleep=0', '--tries=3', '--timeout=60', '--max-time=90'],
            [1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']],
            $pipes,
            base_path(),
            $env,
        );
        $status = proc_close($worker);
        $this->outputs[] = file_get_contents($out)."\n".file_get_contents($err);
        @unlink($out);
        @unlink($err);

        expect($status)->toBe(0, 'the worker ended badly: '.end($this->outputs));
    };

    // Runs workers until the import has ended; a paused import waits for its delayed run.
    $this->workUntilEnded = function (int $import, int $rounds = 6): void {
        for ($round = 0; $round < $rounds; $round++) {
            ($this->work)();

            if (in_array(importOf($this->editor, $import)->status->value, ['finished', 'failed'], true)) {
                return;
            }

            // The delayed run becomes available after a whole second; two leave room on a busy machine.
            usleep(2_000_000);
        }
    };

    $this->upload = function (int $rows): int {
        $lines = array_map(fn (int $n): string => 'T-'.$n.',"'.MASKING_NAME.' wrote from '.MASKING_MARKER.', note '.$n.'"', range(1, $rows));

        return importFile($this->editor, $this->source, "ticket,comment\n".implode("\n", $lines)."\n", ['text' => 'comment', 'external_id' => 'ticket']);
    };

    $this->assertNoMarker = function (): void {
        $places = [
            'the tables, the queue and the failure record' => maskingStoredEverywhere(),
            'the worker\'s output and log' => implode("\n", $this->outputs),
        ];

        expect($this->outputs)->not->toBe([])
            ->and(implode("\n", $this->outputs))->toContain('MaskImportJob');

        foreach ($places as $place => $text) {
            foreach ([MASKING_MARKER, 'Lovelace', 'marker-7f3a9c'] as $part) {
                expect(str_contains($text, $part))->toBeFalse("{$place} hold part of a comment: {$part}");
            }
        }
    };
});

afterEach(function () {
    if (is_resource($this->server ?? null)) {
        proc_terminate($this->server);
        proc_close($this->server);
    }

    @unlink($this->state);
    asOwner()->statement('drop trigger if exists test_refuse_comments on comments');
    asOwner()->statement('drop function if exists test_refuse_comment()');
    asOwner()->statement('truncate table users, workspaces, jobs, failed_jobs, models restart identity cascade');
});

it('finds the marker where it is meant to be, so the searches below prove something', function () {
    $import = ($this->upload)(1);

    expect(Storage::disk('uploads')->get(Storage::disk('uploads')->allFiles()[0]))->toContain(MASKING_MARKER, MASKING_NAME)
        ->and(importOf($this->editor, $import)->status->value)->toBe('queued');
});

it('keeps the marker out of every table, the queue and the worker\'s output, whichever way the bridge fails', function () {
    ($this->startBridge)();
    $this->bridge->script([
        'busy', 'draining', 'ok',                         // line 2: stored after two refusals
        'lost_answer', 'ok',                              // line 3: stored, the lost answer found again by its key
        'timed_out', 'timed_out', 'timed_out', 'timed_out', // line 4: quarantined
        'failed',                                         // line 5: quarantined
        'unmasked',                                       // line 6: the original text given back as if masked, quarantined
        'refuse',                                         // line 7: quarantined
        'error', 'ok',                                    // line 8: the import pauses, then the row is stored
        'crashed', 'ok',                                  // line 9: stored under a new key
        'bad_span',                                       // line 10: quarantined
    ]);
    $import = ($this->upload)(9);

    ($this->workUntilEnded)($import);

    expect(rowsOf($import))->toBe([
        2 => ['stored', null], 3 => ['stored', null], 4 => ['quarantined', 'mask_timed_out'], 5 => ['quarantined', 'mask_failed'],
        6 => ['quarantined', 'mask_invalid_answer'], 7 => ['quarantined', 'mask_refused'], 8 => ['stored', null],
        9 => ['stored', null], 10 => ['quarantined', 'mask_invalid_answer'],
    ])
        ->and(everywhere('comments')->orderBy('id')->pluck('masked_text')->all())->toBe(['[PER] wrote from [EMAIL], note 1', '[PER] wrote from [EMAIL], note 2', '[PER] wrote from [EMAIL], note 7', '[PER] wrote from [EMAIL], note 8'])
        ->and(importOf($this->editor, $import)->status->value)->toBe('finished')
        ->and(Storage::disk('uploads')->allFiles())->toBe([])
        ->and(implode("\n", $this->outputs))->toContain('bridge_unavailable')
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        // One job per key: refusals made none, the lost answer's retry found its job, and only an
        // ending a new key may cure made another (1 + 1 + 4 + 1 + 1 + 0 + 1 + 2 + 1).
        ->and($this->bridge->made())->toBe(12);

    ($this->assertNoMarker)();
});

it('pauses through an outage with the rows pending and the upload kept, and resumes when the bridge is back', function () {
    $import = ($this->upload)(2);

    // No bridge listens yet: the worker parses the file, then the masking pauses.
    ($this->work)();

    expect(importOf($this->editor, $import)->status->value)->toBe('parsed')
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['pending', null]])
        ->and(Storage::disk('uploads')->allFiles())->toHaveCount(1)
        ->and(DB::table('jobs')->count())->toBe(1)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(implode("\n", $this->outputs))->toContain('bridge_unreachable');
    ($this->assertNoMarker)();

    ($this->startBridge)();
    usleep(2_000_000);
    ($this->workUntilEnded)($import);

    expect(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['stored', null]])
        ->and(importOf($this->editor, $import)->status->value)->toBe('finished')
        ->and(Storage::disk('uploads')->allFiles())->toBe([])
        ->and(DB::table('jobs')->count())->toBe(0);
    ($this->assertNoMarker)();
});

it('leaves a failure record and log lines without the marker when the job fails for good', function () {
    ($this->startBridge)();
    // The database refuses every comment, with an error that repeats the row it was given.
    asOwner()->statement("create function test_refuse_comment() returns trigger language plpgsql as \$\$ begin raise exception 'refused for the test: %', row_to_json(new); end \$\$");
    asOwner()->statement('create trigger test_refuse_comments before insert on comments for each row execute function test_refuse_comment()');
    $import = ($this->upload)(1);

    ($this->work)();

    $failures = DB::table('failed_jobs')->get();

    expect($failures)->toHaveCount(1)
        ->and($failures->first()->job_class)->toBe(MaskImportJob::class)
        ->and($failures->first()->attempts)->toBe(3)
        ->and(importOf($this->editor, $import)->status->value)->toBe('failed')
        ->and(importOf($this->editor, $import)->report)->toBe(['reason' => 'job_failed'])
        // Three attempts, one job at the bridge: each retry asked for the job its key had made.
        ->and($this->bridge->made())->toBe(1)
        // The database's error repeated the row it refused; neither it nor the row reached the output.
        ->and(implode("\n", $this->outputs))->not->toContain('refused for the test')
        ->and(implode("\n", $this->outputs))->not->toContain('note 1')
        ->and(implode("\n", $this->outputs))->toContain('A job failed.');
    ($this->assertNoMarker)();
});
