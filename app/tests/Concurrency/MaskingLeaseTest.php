<?php

use App\Enums\Role;
use App\Masking\MaskingLease;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/*
 * Two masking runs take an import's lease truly at the same time: each in a process of its own
 * (lease_taker.php), each in a transaction begun before either commits. A second connection
 * holds the import's row meanwhile, so both reach the lease before either can have it; then it
 * lets go. A lease read in one statement and written in another would let both through.
 */

beforeEach(function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();

    config(['database.connections.second' => config('database.connections.pgsql')]);
    TestCase::assertTestDatabase(TestCase::connectedDatabase($this->app, 'second'));
    $this->other = DB::connection('second');
    Storage::fake('uploads');
    $this->takers = [];

    $this->owner = actor(Role::Owner);
    $this->workspace = $this->owner->workspace->id;
    $this->import = importFile($this->owner, sourceIn($this->owner->workspace), "comment\none\n");

    // A lock on random keys in this session, which a run in another process sees only in this same live database.
    $this->lock = [random_int(1, 2 ** 31 - 1), random_int(1, 2 ** 31 - 1)];
    DB::select('select pg_advisory_lock(?, ?)', $this->lock);

    // A run in a process of its own, given the keys of the lock to look for; its output pipe is kept to read its steps.
    $this->startTaker = function (?array $lock = null): mixed {
        [$high, $low] = $lock ?? $this->lock;
        $command = [PHP_BINARY, __DIR__.'/lease_taker.php', (string) $this->workspace, (string) $this->import, (string) $high, (string) $low];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), getenv());
        stream_set_timeout($pipes[1], 30);
        $this->takers[] = [$process, $pipes[1], $pipes[2]];

        return $pipes[1];
    };

    // The next line a run printed; fails when it ends or stalls first.
    $this->nextStep = function (mixed $output): string {
        $line = fgets($output);

        if ($line === false) {
            throw new RuntimeException('a lease taker ended or stalled');
        }

        return trim($line);
    };
});

afterEach(function () {
    DB::select('select pg_advisory_unlock(?, ?)', $this->lock);

    while ($this->other->transactionLevel() > 0) {
        $this->other->rollBack();
    }

    foreach ($this->takers as [$process]) {
        proc_terminate($process);
        proc_close($process);
    }

    asOwner()->statement('truncate table users, workspaces restart identity cascade');
    DB::disconnect('second');
});

it('refuses to take a lease unless it sees the lock the test\'s own session holds', function () {
    // Keys nobody holds: what a database other than the test's live one would show.
    $output = ($this->startTaker)([$this->lock[0], $this->lock[1] === 1 ? 2 : $this->lock[1] - 1]);

    expect(($this->nextStep)($output))->toBe('wrong-database')
        ->and(DB::scalar("select count(*) from pg_locks where locktype = 'advisory' and granted and pid = pg_backend_pid()"))->toBe(1)
        ->and(everywhere('imports')->where('id', $this->import)->value('mask_lease'))->toBeNull();
});

it('lets one of two runs that try at the same moment take the lease, for the job timeout plus its margin exactly', function () {
    expect(everywhere('imports')->where('id', $this->import)->value('status'))->toBe('parsed');

    // The import's row is held, so neither run can finish taking the lease yet.
    enterWorkspace($this->other, $this->workspace);
    $this->other->beginTransaction();
    $this->other->select('select id from imports where id = ? for update', [$this->import]);

    $outputs = [($this->startTaker)(), ($this->startTaker)()];

    foreach ($outputs as $output) {
        expect(($this->nextStep)($output))->toBe('begun');
    }

    // Both transactions are open and both runs wait on the row: each has read whatever it reads first.
    $waiting = 0;

    for ($i = 0; $i < 200 && $waiting < 2; $i++) {
        usleep(50_000);
        $waiting = (int) DB::scalar("select count(*) from pg_stat_activity where datname = current_database() and wait_event_type = 'Lock' and query like '%mask_lease%'");
    }

    expect($waiting)->toBe(2);

    $this->other->rollBack();
    $answers = array_map(fn (mixed $output): string => ($this->nextStep)($output), $outputs);
    sort($answers);

    expect($answers)->toBe(['refused', 'taken'])
        ->and(everywhere('imports')->where('id', $this->import)->value('mask_lease'))->not->toBeNull();

    // Once that lease has ended, the next run takes it, until the job timeout plus the margin from now.
    $this->travelTo(now()->utc()->addSeconds(config('masking.job_timeout') + MaskingLease::MARGIN_SECONDS + 5)->startOfSecond());
    $token = app(WorkspaceContext::class)->run($this->workspace, fn (): ?string => app(MaskingLease::class)->take($this->import));
    $lease = everywhere('imports')->where('id', $this->import)->first(['mask_lease', 'mask_lease_until']);

    expect($token)->not->toBeNull()
        ->and($lease->mask_lease)->toBe($token)
        ->and($lease->mask_lease_until)->toBe(now()->utc()->addSeconds(config('masking.job_timeout') + 5)->format('Y-m-d H:i:s'));
});
