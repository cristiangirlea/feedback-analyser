<?php

use App\Enums\Role;
use App\Jobs\MaskImportJob;
use App\Models\Comment;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\StubBridge;

/*
 * The masking stage in a real queue worker: `php artisan queue:work` in a process of its own,
 * on the database queue, talking over HTTP to the stub bridge served by PHP's built-in server.
 * Every comment carries a marker. The bridge fails in each way it can (busy, draining, a lost
 * answer, a job that times out, crashes or fails, a refusal, a server error, an answer that
 * gives the original text back, a span out of place, no bridge at all, a restart), a worker is
 * killed at its timeout, and a job fails for good with a database error that repeats the text.
 * Afterwards the marker is in no table, no queue payload as it was written, no failure record,
 * no line the worker printed or logged, and nothing the stub bridge printed. The app and the stub
 * serve no metrics, so there are none to search. The upload, where the text is meant to be, is the control.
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
            in_array($table->name, ['migrations', 'test_pushed_jobs'], true) => asOwner()->table($table->name)->get(),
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

    // Every payload the queue table is given, by any process, kept as it was written: a run's payload is gone once it has run.
    asOwner()->statement('create table test_pushed_jobs (payload text not null)');
    asOwner()->statement('create function test_keep_pushed_job() returns trigger language plpgsql security definer set search_path from current as $$ begin insert into test_pushed_jobs (payload) values (new.payload); return new; end $$');
    asOwner()->statement('create trigger test_keep_pushed_jobs after insert on jobs for each row execute function test_keep_pushed_job()');

    $this->editor = actor(Role::Editor);
    $this->source = sourceIn($this->editor->workspace);
    $this->state = tempnam(sys_get_temp_dir(), 'stub-bridge-');
    $this->bridge = StubBridge::create($this->state);
    $this->manifests = modelManifests();
    $this->outputs = [];
    $this->bridgeOutputs = [];
    $this->server = null;
    $this->settings = [];

    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $this->port = (int) substr((string) stream_socket_get_name($socket, false), strrpos((string) stream_socket_get_name($socket, false), ':') + 1);
    fclose($socket);

    // The stub bridge's own output (the built-in server's request lines) goes to a file, searched like the rest.
    $this->startBridge = function (int $workers = 4): void {
        $env = getenv() + [];
        $env['STUB_BRIDGE_STATE'] = $this->state;
        $env['STUB_BRIDGE_HOLD_MS'] = '1500';
        // A held answer must not keep the retry behind it waiting. One process alone stops for certain when it is told to.
        unset($env['PHP_CLI_SERVER_WORKERS']);

        if ($workers > 1) {
            $env['PHP_CLI_SERVER_WORKERS'] = (string) $workers;
        }

        $this->bridgeLog = tempnam(sys_get_temp_dir(), 'stub-bridge-out-');
        $env['STUB_BRIDGE_LOG'] = $this->bridgeLog;
        $router = base_path('tests/Support/stub_bridge_server.php');
        $this->server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$this->port}", $router], [1 => ['file', $this->bridgeLog, 'a'], 2 => ['file', $this->bridgeLog, 'a']], $pipes, base_path(), $env);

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

    $this->stopBridge = function (): void {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }

        $this->server = null;

        if (isset($this->bridgeLog)) {
            $this->bridgeOutputs[] = (string) file_get_contents($this->bridgeLog);
            @unlink($this->bridgeLog);
            unset($this->bridgeLog);
        }
    };

    // A worker process until the queue has nothing it may take now; what it printed is kept.
    $this->startWorker = function (): array {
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
            'MASK_MODEL_MANIFEST_DIR' => $this->manifests,
        ], $this->settings);
        $worker = proc_open(
            [PHP_BINARY, 'artisan', 'queue:work', '--stop-when-empty', '--sleep=0', '--tries=3', '--timeout=60', '--max-time=90'],
            [1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']],
            $pipes,
            base_path(),
            $env,
        );

        return [$worker, $out, $err];
    };

    $this->finishWorker = function (array $started): int {
        [$worker, $out, $err] = $started;
        $status = proc_close($worker);
        $this->outputs[] = file_get_contents($out)."\n".file_get_contents($err);
        @unlink($out);
        @unlink($err);

        return $status;
    };

    $this->work = function (): void {
        $status = ($this->finishWorker)(($this->startWorker)());

        expect($status)->toBe(0, 'the worker ended badly: '.end($this->outputs));
    };

    // Runs workers until the import has ended; a paused import waits for its delayed run.
    $this->workUntilEnded = function (int $import, int $rounds = 8): void {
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

    $this->bridgeOutput = fn (): string => implode("\n", $this->bridgeOutputs).(isset($this->bridgeLog) ? "\n".file_get_contents($this->bridgeLog) : '');

    $this->assertNoMarker = function (): void {
        $pushed = asOwner()->table('test_pushed_jobs')->pluck('payload')->all();
        $places = [
            'the tables, the queue, the pushed payloads and the failure record' => maskingStoredEverywhere(),
            'the payloads pushed to the queue' => implode("\n", $pushed),
            'the worker\'s output and log' => implode("\n", $this->outputs),
            'the stub bridge\'s output' => ($this->bridgeOutput)(),
        ];

        expect($this->outputs)->not->toBe([])
            ->and(implode("\n", $this->outputs))->toContain('MaskImportJob')
            ->and(implode("\n", $pushed))->toContain('MaskImportJob');

        foreach ($places as $place => $text) {
            foreach ([MASKING_MARKER, 'Lovelace', 'marker-7f3a9c'] as $part) {
                expect(str_contains($text, $part))->toBeFalse("{$place} hold part of a comment: {$part}");
            }
        }

        // A masked comment keeps its "note 1"; nothing else may.
        foreach (['the worker\'s output and log', 'the stub bridge\'s output', 'the payloads pushed to the queue'] as $place) {
            expect(str_contains($places[$place], 'note 1'))->toBeFalse("{$place} hold part of a comment: note 1");
        }
    };
});

afterEach(function () {
    ($this->stopBridge)();
    @unlink($this->state);
    asOwner()->statement('drop trigger if exists test_refuse_comments on comments');
    asOwner()->statement('drop function if exists test_refuse_comment()');
    asOwner()->statement('drop trigger if exists test_slow_comments on comments');
    asOwner()->statement('drop function if exists test_slow_comment()');
    asOwner()->statement('drop sequence if exists test_slow_once');
    asOwner()->statement('drop trigger if exists test_keep_pushed_jobs on jobs');
    asOwner()->statement('drop function if exists test_keep_pushed_job()');
    asOwner()->statement('drop table if exists test_pushed_jobs');
    asOwner()->statement('truncate table users, workspaces, jobs, failed_jobs, models restart identity cascade');
});

it('finds the marker where it is meant to be, so the searches below prove something', function () {
    $import = ($this->upload)(1);

    expect(Storage::disk('uploads')->get(Storage::disk('uploads')->allFiles()[0]))->toContain(MASKING_MARKER, MASKING_NAME)
        ->and(importOf($this->editor, $import)->status->value)->toBe('queued');
});

it('keeps the marker out of every table, every payload pushed, and the worker\'s and the bridge\'s output, whichever way the bridge fails', function () {
    // Two texts to a job, each row's comment and id: every job is one row's. A row's first failed job sends its
    // comment again alone, and every later try of that row sends its texts alone.
    $this->settings = ['MASK_TEXTS_PER_JOB' => '2'];
    ($this->startBridge)();
    $this->bridge->script([
        // The first run.
        'busy', 'draining', 'ok',   // line 2: stored after two refusals
        'lost_answer', 'ok',        // line 3: stored, sent again under its next number after the lost answer
        'timed_out', 'timed_out',   // line 4: left pending, its first ending without an answer
        'failed', 'failed',         // line 5: quarantined
        'unmasked', 'unmasked',     // line 6: the original text given back as if masked, quarantined
        'refuse', 'refuse',         // line 7: quarantined
        'error',                    // line 8: the import pauses
        // The second run, a second later: the rows not yet tried, then line 4.
        'ok',                       // line 8: stored
        'crashed', 'crashed',       // line 9: left pending
        'bad_span', 'bad_span',     // line 10: quarantined
        'crashed', 'crashed',       // line 11: left pending
        'timed_out',                // line 4: its second ending
        // The third run, at once since rows were stored; the rows that ended so, the least recently tried first.
        'ok', 'ok',                 // line 9: stored under a new key
        'crashed',                  // line 11: its second ending
        'timed_out',                // line 4: its third
        // The fourth run.
        'ok', 'ok',                 // line 11: stored
        'timed_out',                // line 4: past the retries, it holds the import
        // A person skips line 4, and the fifth run, queued by the skip, ends the import.
    ]);
    $import = ($this->upload)(10);

    ($this->workUntilEnded)($import, 4);

    expect(importOf($this->editor, $import)->mask_held_line)->toBe(4)
        ->and(importOf($this->editor, $import)->status->value)->toBe('parsed');

    call($this->editor->token, 'POST', "api/v1/workspaces/{$this->editor->workspace->id}/imports/{$import}/skip", holdOf($import))->assertOk();
    ($this->workUntilEnded)($import);

    expect(rowsOf($import))->toBe([
        2 => ['stored', null], 3 => ['stored', null], 4 => ['quarantined', 'mask_timed_out'], 5 => ['quarantined', 'mask_failed'],
        6 => ['quarantined', 'mask_invalid_answer'], 7 => ['quarantined', 'mask_refused'], 8 => ['stored', null],
        9 => ['stored', null], 10 => ['quarantined', 'mask_invalid_answer'], 11 => ['stored', null],
    ])
        ->and(everywhere('comments')->orderBy('id')->pluck('masked_text')->all())->toBe(['[PER] wrote from [EMAIL], note 1', '[PER] wrote from [EMAIL], note 2', '[PER] wrote from [EMAIL], note 7', '[PER] wrote from [EMAIL], note 8', '[PER] wrote from [EMAIL], note 10'])
        ->and(importOf($this->editor, $import)->status->value)->toBe('finished')
        ->and(Storage::disk('uploads')->allFiles())->toBe([])
        ->and(implode("\n", $this->outputs))->toContain('bridge_unavailable')
        ->and(DB::table('failed_jobs')->get(['job_class', 'exception_class'])->toArray())->toBe([])
        // The first run, the delayed one after the pause, the two queued at once after it, and the one the skip queued.
        ->and(asOwner()->table('test_pushed_jobs')->where('payload', 'like', '%MaskImportJob%')->count())->toBe(5)
        // A key of its own for every submission: refusals made no job, and the lost answer's retry made a second.
        ->and($this->bridge->made())->toBe(24)
        ->and(array_unique($this->bridge->sentKeys()))->toBe($this->bridge->sentKeys())
        // The stub printed its request lines, which the search below reads.
        ->and(($this->bridgeOutput)())->toContain('/v1/jobs');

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
        ->and(DB::table('failed_jobs')->get(['job_class', 'exception_class'])->toArray())->toBe([])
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

it('stores a row once its job comes back failed from a bridge restarted while the job was in flight', function () {
    ($this->startBridge)(1);
    $this->bridge->script(['slow']);
    $import = ($this->upload)(1);

    $worker = ($this->startWorker)();

    // The job is made and the worker waits on it; then the bridge goes down and starts again.
    for ($i = 0; $i < 200 && $this->bridge->made() === 0; $i++) {
        usleep(50_000);
    }

    expect($this->bridge->made())->toBe(1);
    ($this->stopBridge)();
    $this->bridge->restart();
    usleep(500_000);
    ($this->startBridge)(1);

    expect(($this->finishWorker)($worker))->toBe(0, 'the worker ended badly: '.end($this->outputs));
    ($this->workUntilEnded)($import);

    // Neither quarantined nor counted against the row: the restart said nothing about the text, and the next number made a new job.
    expect(rowsOf($import))->toBe([2 => ['stored', null]])
        ->and(everywhere('import_rows')->where('import_id', $import)->first(['mask_faults', 'mask_attempts']))->toEqual((object) ['mask_faults' => 0, 'mask_attempts' => 2])
        ->and($this->bridge->made())->toBe(2)
        ->and(importOf($this->editor, $import)->status->value)->toBe('finished')
        ->and(DB::table('failed_jobs')->get(['job_class', 'exception_class'])->toArray())->toBe([]);
    ($this->assertNoMarker)();
});

it('retries a run killed at its timeout after the bridge answered and before the commit, and stores the row once from the answer it saved', function () {
    ($this->startBridge)();
    // A short run, so the worker's alarm ends it while the database holds the comment's insert.
    // The embedding run's timeout follows the masking one's, so its task must fit the four seconds of waits that leaves, less the setup's half second.
    // Grouping and naming must each fit one analyst call before the queue retries.
    $this->settings = ['MASK_JOB_SECONDS' => '3', 'MASK_JOB_TIMEOUT' => '8', 'QUEUE_RETRY_AFTER' => '10', 'EMBED_TASK_TIMEOUT_MS' => '900', 'THEMES_JOB_SECONDS' => '1', 'THEMES_JOB_TIMEOUT' => '9', 'THEMES_TASK_TIMEOUT_MS' => '900', 'THEMES_NAME_JOB_SECONDS' => '1', 'THEMES_NAME_JOB_TIMEOUT' => '9', 'THEMES_NAME_TASK_TIMEOUT_MS' => '900', 'ANALYST_REQUEST_TIMEOUT_MS' => '500'];
    asOwner()->statement('create sequence test_slow_once');
    asOwner()->statement("create function test_slow_comment() returns trigger language plpgsql security definer as \$\$ begin if nextval('test_slow_once') = 1 then perform pg_sleep(12); end if; return new; end \$\$");
    asOwner()->statement('create trigger test_slow_comments before insert on comments for each row execute function test_slow_comment()');
    $import = ($this->upload)(1);

    $started = microtime(true);
    $killed = ($this->finishWorker)(($this->startWorker)());

    // Killed by its alarm, not ended: the run was reserved and nothing was committed.
    expect($killed)->not->toBe(0)
        ->and(microtime(true) - $started)->toBeLessThan(30)
        ->and(rowsOf($import))->toBe([2 => ['pending', null]])
        ->and(everywhere('comments')->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(1);

    // The bridge forgets the job: only the answer the killed run saved can spare a second submission.
    $this->bridge->forget();

    // The reserved run comes back after QUEUE_RETRY_AFTER, once the killed connection's transaction is gone.
    usleep(11_000_000);
    ($this->workUntilEnded)($import);

    expect(rowsOf($import))->toBe([2 => ['stored', null]])
        ->and(everywhere('comments')->count())->toBe(1)
        // The retry rebuilt the answer the killed run saved instead of sending the row again; one comment was stored.
        ->and($this->bridge->made())->toBe(1)
        ->and(everywhere('import_rows')->where('import_id', $import)->value('mask_attempts'))->toBe(1)
        ->and(importOf($this->editor, $import)->status->value)->toBe('finished')
        ->and(DB::table('failed_jobs')->get(['job_class', 'exception_class'])->toArray())->toBe([]);
    ($this->assertNoMarker)();
});

it('leaves a failure record and log lines without the marker when the job fails for good with an error that repeats the text', function () {
    ($this->startBridge)();
    // A bridge that finds nothing gives the text back as it was; the database refuses every comment
    // with an error that repeats the row it was given, so the exception carries the original text.
    $this->bridge->script(['leak']);
    asOwner()->statement("create function test_refuse_comment() returns trigger language plpgsql as \$\$ begin raise exception 'refused for the test: %', row_to_json(new); end \$\$");
    asOwner()->statement('create trigger test_refuse_comments before insert on comments for each row execute function test_refuse_comment()');
    $import = ($this->upload)(1);

    // The control: such an insert fails with the planted values in the exception's message.
    $message = '';

    try {
        app(WorkspaceContext::class)->run($this->editor->workspace->id, fn () => DB::transaction(fn () => Comment::query()->create(['source_id' => $this->source->id, 'masked_text' => MASKING_NAME.' '.MASKING_MARKER, 'dedup_key' => str_repeat('d', 64), 'labels' => '{}'])));
    } catch (QueryException $e) {
        $message = $e->getMessage();
    }

    expect($message)->toContain('refused for the test', MASKING_MARKER, MASKING_NAME);

    ($this->work)();

    $failures = DB::table('failed_jobs')->get();

    expect($failures->map(fn ($failure) => [$failure->job_class, $failure->exception_class])->all())->toBe([[MaskImportJob::class, QueryException::class]])
        ->and($failures->first()->job_class)->toBe(MaskImportJob::class)
        ->and($failures->first()->attempts)->toBe(3)
        ->and(importOf($this->editor, $import)->status->value)->toBe('failed')
        ->and(importOf($this->editor, $import)->report)->toBe(['reason' => 'job_failed'])
        // Three attempts, each rebuilding the one answer the bridge gave: one job, and none stored.
        ->and($this->bridge->made())->toBe(1)
        ->and(array_unique($this->bridge->sentKeys()))->toBe($this->bridge->sentKeys())
        // The database's error repeated the text it refused; neither it nor the text reached the output.
        ->and(implode("\n", $this->outputs))->not->toContain('refused for the test')
        ->and(implode("\n", $this->outputs))->toContain('A job failed.');
    ($this->assertNoMarker)();
});
