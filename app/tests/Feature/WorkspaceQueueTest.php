<?php

use App\Exceptions\WorkspaceContextException;
use App\Jobs\DispatchGuard;
use App\Jobs\ProbeWorkspace;
use App\Jobs\WorkspaceJob;
use App\Models\Membership;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

/*
 * A queued job and its workspace: which workspace a job may be dispatched for, where it and its
 * failure hook run, and what a job that goes wrong leaves behind on the worker's one connection.
 */

const SENTINEL = 'sentinel-7f3a-a-customer-wrote-this';

// What a job, or its failure hook, can read: through the model, with bare SQL, and the context it is in.
function seenFromInsideAJob(): array
{
    return [
        'model' => Membership::query()->count(),
        'sql' => (int) DB::scalar('select count(*) from memberships'),
        'context' => app(WorkspaceContext::class)->id(),
    ];
}

final class FailsInWorkspace extends WorkspaceJob
{
    /** @var array<string, int|null>|null */
    public static ?array $seenByHook = null;

    public function handle(): void
    {
        throw new RuntimeException('stop: '.Membership::query()->count());
    }

    protected function whenFailed(Throwable $e): void
    {
        self::$seenByHook = seenFromInsideAJob();
    }
}

final class FailsThenBreaksItsHook extends WorkspaceJob
{
    public function handle(): void
    {
        throw new RuntimeException('stop');
    }

    protected function whenFailed(Throwable $e): void
    {
        DB::beginTransaction();
        DB::statement('select 1 / 0');
    }
}

final class FailsWithASentence extends WorkspaceJob
{
    public function handle(): void
    {
        throw new RuntimeException(SENTINEL);
    }
}

final class FailsThenItsHookThrows extends WorkspaceJob
{
    public function handle(): void
    {
        throw new RuntimeException('stop');
    }

    protected function whenFailed(Throwable $e): void
    {
        throw new RuntimeException(SENTINEL);
    }
}

final class FailsThenBreaksAnotherConnection extends WorkspaceJob
{
    public function handle(): void
    {
        throw new RuntimeException('stop');
    }

    protected function whenFailed(Throwable $e): void
    {
        // The same connection under another name: a session of its own.
        $other = DB::connection('pgsql::write');
        $other->beginTransaction();
        $other->statement('select 1 / 0');
    }
}

final class AcknowledgesItself extends WorkspaceJob
{
    use InteractsWithQueue;

    public function handle(): void
    {
        DB::transaction(function (): void {
            DB::table('models')->insert(['task' => 'embed', 'name' => 'kept-with-the-job', 'revision' => 'r1', 'file_hash' => 'abc']);
            $this->delete();
        });
    }
}

final class LeavesTransactionOpen extends WorkspaceJob
{
    public function handle(): void
    {
        DB::beginTransaction();
        DB::statement('select 1 / 0');
    }
}

final class CommitsNothing extends WorkspaceJob
{
    public function handle(): void
    {
        DB::beginTransaction();
        DB::table('models')->insert(['task' => 'embed', 'name' => 'left-open', 'revision' => 'r1', 'file_hash' => 'abc']);
    }
}

final class FailsWithText extends WorkspaceJob
{
    public function handle(): void
    {
        // In a transaction of its own, as the test around it is one too.
        DB::transaction(fn () => DB::select('select ?::int', [SENTINEL]));
    }
}

beforeEach(function () {
    $this->context = app(WorkspaceContext::class);
    $this->a = actor();
    $this->b = actor();
    $this->idA = $this->a->workspace->id;
    $this->idB = $this->b->workspace->id;
    $this->setting = fn (): ?string => DB::scalar("select current_setting('app.workspace_id', true)");
    $this->work = fn (array $options = []): int => workUntilEmpty($options);

    // Everything any logger is given, whichever channel is configured.
    $this->logged = collect();
    Log::listen(fn (MessageLogged $event) => $this->logged->push($event->message.' '.json_encode($event->context)));
    $this->probes = fn (): array => $this->logged->filter(fn (string $line): bool => str_starts_with($line, 'workspace probe'))->map(fn (string $line): string => substr($line, 0, -3))->values()->all();

    FailsInWorkspace::$seenByHook = null;
});

it('drains multiple jobs with unlimited PHP memory', function () {
    config(['queue.default' => 'database']);
    ProbeWorkspace::dispatch(null);
    ProbeWorkspace::dispatch(null);
    $before = ini_set('memory_limit', '-1');
    try {
        expect(($this->work)())->toBe(0)
            ->and(($this->probes)())->toHaveCount(2);
    } finally {
        ini_set('memory_limit', $before);
    }
});

it('runs a queued job in the workspace its payload names, and the next one in none', function () {
    config(['queue.default' => 'database']);

    $this->context->run($this->idA, function (): void {
        ProbeWorkspace::dispatch($this->idA);
    });
    ProbeWorkspace::dispatch(null);
    $this->context->run($this->idB, function (): void {
        ProbeWorkspace::dispatch($this->idB);
    });

    $payloads = DB::table('jobs')->orderBy('id')->pluck('payload')->map(fn (string $payload): array => json_decode($payload, true));
    expect($payloads->pluck('workspaceId')->all())->toBe([$this->idA, null, $this->idB]);

    // One worker, one connection, three jobs in a row. A workspace is still set when it starts,
    // as it would be if the job before had left one behind.
    $this->context->set($this->idB);
    expect(($this->work)())->toBe(0);

    // The worker gives every job a new context, and the last job left the session with no workspace.
    expect(($this->probes)())->toBe([
        "workspace probe: workspace={$this->idA} members=1 rows=1",
        'workspace probe: workspace=none members=0 rows=0',
        "workspace probe: workspace={$this->idB} members=1 rows=1",
    ])
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(app(WorkspaceContext::class)->id())->toBeNull()
        ->and(($this->setting)())->toBe('')
        ->and(DB::scalar('select count(*) from memberships'))->toBe(0);
});

it('dispatches a job only for the workspace that is set, or for none', function (string $queue) {
    config(['queue.default' => $queue]);

    // With a workspace set, a job that names another one is refused before anything is queued or run.
    $this->context->set($this->idA);
    expect(fn () => ProbeWorkspace::dispatch($this->idB))->toThrow(WorkspaceContextException::class, 'can only be dispatched for the workspace that is set');

    // With none set, a job that names one is refused the same way.
    $this->context->clear();
    expect(fn () => ProbeWorkspace::dispatch($this->idA))->toThrow(WorkspaceContextException::class, 'can only be dispatched for the workspace that is set')
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(($this->probes)())->toBe([]);

    // Code that entered the workspace can dispatch for it, and a job for no workspace goes from anywhere.
    $this->context->run($this->idA, function (): void {
        ProbeWorkspace::dispatch($this->idA);
    });
    $this->context->run($this->idB, function (): void {
        ProbeWorkspace::dispatch(null);
    });
    ($this->work)();

    expect(($this->probes)())->toBe([
        "workspace probe: workspace={$this->idA} members=1 rows=1",
        'workspace probe: workspace=none members=0 rows=0',
    ]);
})->with(['the synchronous queue' => ['sync'], 'the database queue' => ['database']]);

it('does not take the workspace of the code that dispatched a job', function () {
    $this->context->run($this->idA, function (): void {
        ProbeWorkspace::dispatch(null);
    });

    expect(($this->probes)())->toBe(['workspace probe: workspace=none members=0 rows=0'])
        ->and(($this->setting)())->toBe('');
});

it('runs the failure hook of a job run at once in the job\'s own workspace, then gives the caller its own back', function () {
    // A job for no workspace, dispatched by code that is inside one: neither the job nor its hook may read it.
    $this->context->set($this->idA);
    expect(fn () => FailsInWorkspace::dispatch(null))->toThrow(RuntimeException::class, 'stop: 0');

    expect(FailsInWorkspace::$seenByHook)->toBe(['model' => 0, 'sql' => 0, 'context' => null])
        ->and($this->context->id())->toBe($this->idA)
        ->and(($this->setting)())->toBe((string) $this->idA);

    // A job for a workspace: its hook reads that workspace, and afterwards there is none.
    $this->context->clear();
    expect(fn () => $this->context->run($this->idB, function (): void {
        FailsInWorkspace::dispatch($this->idB);
    }))->toThrow(RuntimeException::class, 'stop: 1');

    expect(FailsInWorkspace::$seenByHook)->toBe(['model' => 1, 'sql' => 1, 'context' => $this->idB])
        ->and($this->context->id())->toBeNull()
        ->and(($this->setting)())->toBe('')
        ->and(DB::scalar('select count(*) from memberships'))->toBe(0);
});

it('rolls back the transaction a failed job left open, so the worker goes on to the next job', function () {
    config(['queue.default' => 'database']);
    $outside = DB::transactionLevel();

    $this->context->run($this->idA, function (): void {
        LeavesTransactionOpen::dispatch($this->idA);
    });
    ProbeWorkspace::dispatch(null);

    expect(($this->work)(['--tries' => 1]))->toBe(0);

    // The first job failed for good and was taken off the queue; the second ran.
    expect(($this->probes)())->toBe(['workspace probe: workspace=none members=0 rows=0'])
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::transactionLevel())->toBe($outside)
        ->and(($this->setting)())->toBe('')
        ->and(DB::table('failed_jobs')->get(['job_class', 'job_workspace_id', 'attempts', 'exception_class'])->map(fn (object $row): array => (array) $row)->all())->toBe([[
            'job_class' => LeavesTransactionOpen::class,
            'job_workspace_id' => $this->idA,
            'attempts' => 1,
            'exception_class' => QueryException::class,
        ]]);
});

it('rolls back what a job that ended well left uncommitted', function () {
    config(['queue.default' => 'database']);
    $outside = DB::transactionLevel();

    CommitsNothing::dispatch(null);
    expect(($this->work)())->toBe(0);

    expect(DB::transactionLevel())->toBe($outside)
        ->and(DB::table('models')->where('name', 'left-open')->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('keeps the text of a failure out of the worker\'s output, the log and the failure record', function () {
    config(['queue.default' => 'database']);

    $this->context->run($this->idA, function (): void {
        FailsWithText::dispatch($this->idA);
    });
    ($this->work)(['--tries' => 1]);

    $output = Artisan::output();
    $record = DB::table('failed_jobs')->get()->map(fn (object $row): array => (array) $row);

    // The failure is there to be seen, in all three places, without the text.
    expect($output)->toContain('FailsWithText')->not->toContain(SENTINEL)
        ->and($this->logged->implode("\n"))->toContain('QueryException')->not->toContain(SENTINEL)
        ->and($record)->toHaveCount(1)
        ->and($record->first()['exception_class'])->toBe(QueryException::class)
        ->and(array_keys($record->first()))->toBe(['id', 'job_class', 'job_workspace_id', 'attempts', 'exception_class', 'failed_at'])
        ->and(json_encode($record->all()))->not->toContain(SENTINEL);
});

it('refuses the worker output that would print exception text', function () {
    expect(fn () => Artisan::call('queue:work', ['--stop-when-empty' => true, '--json' => true]))
        ->toThrow(RuntimeException::class, 'does not run with --json');
});

it('judges a dispatch when it is called, also one that waits for the commit', function (string $queue) {
    config(['queue.default' => $queue]);

    // Named for another workspace: refused at the call, whichever workspace is set when the transaction commits.
    $this->context->set($this->idA);
    DB::transaction(function (): void {
        expect(function (): void {
            ProbeWorkspace::dispatch($this->idB)->afterCommit();
        })->toThrow(WorkspaceContextException::class, 'can only be dispatched for the workspace that is set');

        $this->context->set($this->idB);
    });
    ($this->work)();
    expect(DB::table('jobs')->count())->toBe(0)->and(($this->probes)())->toBe([]);

    // Named for the workspace that is set: sent at the commit, though none is set by then.
    // (The worker above gave the process a new context, as it does for every job.)
    $this->context = app(WorkspaceContext::class);
    $this->context->clear();
    DB::transaction(function (): void {
        $this->context->run($this->idA, function (): void {
            ProbeWorkspace::dispatch($this->idA)->afterCommit();
        });

        expect(DB::table('jobs')->count())->toBe(0)->and(($this->probes)())->toBe([]);
    });
    ($this->work)();

    expect(($this->probes)())->toBe(["workspace probe: workspace={$this->idA} members=1 rows=1"])
        ->and($this->context->id())->toBeNull();
})->with(['the synchronous queue' => ['sync'], 'the database queue' => ['database']]);

it('refuses a job pushed on a queue directly for another workspace', function () {
    config(['queue.default' => 'database']);
    $this->context->set($this->idA);

    expect(fn () => Queue::push(new ProbeWorkspace($this->idB)))->toThrow(WorkspaceContextException::class)
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('rolls back the transaction a failure hook left open, before the failure is recorded', function () {
    config(['queue.default' => 'database']);
    $outside = DB::transactionLevel();

    $this->context->run($this->idA, function (): void {
        FailsThenBreaksItsHook::dispatch($this->idA);
    });
    ProbeWorkspace::dispatch(null);

    ($this->work)(['--tries' => 1]);

    expect(($this->probes)())->toBe(['workspace probe: workspace=none members=0 rows=0'])
        ->and(DB::transactionLevel())->toBe($outside)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->pluck('job_class')->all())->toBe([FailsThenBreaksItsHook::class])
        ->and(($this->setting)())->toBe('');
});

it('runs the failure hook in the job\'s workspace when the job fails before it ever started', function () {
    config(['queue.default' => 'database']);

    $this->context->run($this->idA, function (): void {
        FailsInWorkspace::dispatch($this->idA);
    });

    // As when the queue cannot reserve a job it has read: it is failed without having been started.
    $this->context->set($this->idB);
    Queue::connection('database')->pop()->fail(new RuntimeException('not started'));

    expect(FailsInWorkspace::$seenByHook)->toBe(['model' => 1, 'sql' => 1, 'context' => $this->idA])
        ->and($this->context->id())->toBe($this->idB)
        ->and(($this->setting)())->toBe((string) $this->idB);
});

it('takes a job that timed out inside a failed transaction off the queue and records it', function () {
    config(['queue.default' => 'database']);
    $outside = DB::transactionLevel();

    $this->context->run($this->idA, function (): void {
        LeavesTransactionOpen::dispatch($this->idA);
    });
    $job = Queue::connection('database')->pop();

    // What the worker's alarm handler finds on a last attempt: the job stopped mid-transaction, and no job code runs again.
    DB::beginTransaction();
    try {
        DB::statement('select 1 / 0');
    } catch (QueryException) {
    }
    // The handler interrupts handle(), which is still on the stack: the job counts as running.
    app(DispatchGuard::class)->whileRunning(new stdClass, fn () => $job->fail(new MaxAttemptsExceededException('timed out')));

    expect(DB::transactionLevel())->toBe($outside)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->get(['job_class', 'job_workspace_id', 'exception_class'])->map(fn (object $row): array => (array) $row)->all())->toBe([[
            'job_class' => LeavesTransactionOpen::class,
            'job_workspace_id' => $this->idA,
            'exception_class' => MaxAttemptsExceededException::class,
        ]]);
});

it('logs a failed job as two class names, never the words of the exception', function () {
    config(['queue.default' => 'database']);

    $this->context->run($this->idA, function (): void {
        FailsWithASentence::dispatch($this->idA);
    });
    ($this->work)(['--tries' => 1]);

    expect(Artisan::output())->toContain('FailsWithASentence')->not->toContain(SENTINEL)
        ->and($this->logged->all())->toBe(['A job failed. '.json_encode(['job' => FailsWithASentence::class, 'exception' => RuntimeException::class])])
        ->and(json_encode(DB::table('failed_jobs')->get()->all()))->toContain('FailsWithASentence')->not->toContain(SENTINEL);
});

it('names a job by its class, which a job cannot change', function () {
    config(['queue.default' => 'database']);
    ProbeWorkspace::dispatch(null);

    expect(json_decode(DB::table('jobs')->value('payload'), true)['displayName'])->toBe(ProbeWorkspace::class)
        ->and((new ReflectionMethod(WorkspaceJob::class, 'displayName'))->isFinal())->toBeTrue()
        ->and((new ReflectionMethod(WorkspaceJob::class, 'failed'))->isFinal())->toBeTrue()
        ->and((new ReflectionMethod(WorkspaceJob::class, 'middleware'))->isFinal())->toBeTrue();
});

it('does not lose the caller\'s transaction when the failure record cannot be written', function () {
    $role = '"'.config('database.connections.pgsql.username').'"';
    asOwner()->statement("revoke insert on failed_jobs from {$role}");
    $this->beforeApplicationDestroyed(fn () => asOwner()->statement("grant insert on failed_jobs to {$role}"));

    $after = DB::transaction(function (): int {
        try {
            $this->context->run($this->idA, function (): void {
                FailsInWorkspace::dispatch($this->idA);
            });
        } catch (RuntimeException) {
        }

        // The statement after the failure: it must still be taken.
        return DB::scalar('select count(*) from memberships where workspace_id = ?', [$this->idA]);
    });

    expect($after)->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        // The lost record is itself reported, by its SQLSTATE and statement.
        ->and($this->logged->implode("\n"))->toContain('42501', 'failed_jobs');
});

it('runs a job that is dispatched at once in the job\'s own workspace, and asks on every call', function () {
    // A job for no workspace, run at once from inside one: it must not read the caller's rows.
    $this->context->set($this->idA);
    Bus::dispatchNow(new ProbeWorkspace(null));
    Bus::dispatchSync(new ProbeWorkspace(null));

    expect(($this->probes)())->toBe(array_fill(0, 2, 'workspace probe: workspace=none members=0 rows=0'))
        ->and($this->context->id())->toBe($this->idA)
        ->and(($this->setting)())->toBe((string) $this->idA);

    // One job object, twice: allowed where its workspace is set, refused where another is.
    $job = new ProbeWorkspace($this->idA);
    Bus::dispatchNow($job);
    $this->context->set($this->idB);

    expect(fn () => Bus::dispatchNow($job))->toThrow(WorkspaceContextException::class)
        ->and(fn () => Bus::dispatchSync($job))->toThrow(WorkspaceContextException::class)
        ->and(fn () => Bus::dispatch($job))->toThrow(WorkspaceContextException::class)
        ->and(($this->probes)())->toHaveCount(3)
        ->and(($this->probes)()[2])->toBe("workspace probe: workspace={$this->idA} members=1 rows=1");
});

it('judges a chain whole when it is dispatched, so its head never runs for nothing', function (string $queue) {
    config(['queue.default' => $queue]);
    $this->context->set($this->idA);

    $refused = [
        'a head for none and a tail for the workspace' => [new ProbeWorkspace(null), new ProbeWorkspace($this->idA)],
        'a head for the workspace and a tail for another' => [new ProbeWorkspace($this->idA), new ProbeWorkspace($this->idB)],
        'all for another workspace' => [new ProbeWorkspace($this->idB), new ProbeWorkspace($this->idB)],
    ];

    foreach ($refused as $what => $chain) {
        expect(fn () => Bus::chain($chain)->dispatch())->toThrow(WorkspaceContextException::class, null, $what);
    }

    ($this->work)();
    expect(DB::table('jobs')->count())->toBe(0)->and(($this->probes)())->toBe([]);

    // All for the workspace that is set: every member runs, in it.
    $this->context = app(WorkspaceContext::class);
    $this->context->run($this->idA, function (): void {
        Bus::chain([new ProbeWorkspace($this->idA), new ProbeWorkspace($this->idA)])->dispatch();
    });
    ($this->work)();

    expect(($this->probes)())->toBe(array_fill(0, 2, "workspace probe: workspace={$this->idA} members=1 rows=1"));
})->with(['the synchronous queue' => ['sync'], 'the database queue' => ['database']]);

it('lets a job acknowledge itself inside its own transaction and keep what it wrote', function () {
    config(['queue.default' => 'database']);
    AcknowledgesItself::dispatch(null);

    expect(($this->work)())->toBe(0);

    expect(DB::table('models')->where('name', 'kept-with-the-job')->count())->toBe(1)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('logs what a failure hook throws as class names too', function () {
    config(['queue.default' => 'database']);
    FailsThenItsHookThrows::dispatch(null);

    ($this->work)(['--tries' => 1]);

    expect($this->logged->all())->not->toBe([])
        ->and($this->logged->unique()->values()->all())->toBe(['A job failed. '.json_encode(['job' => FailsThenItsHookThrows::class, 'exception' => RuntimeException::class])])
        ->and(Artisan::output())->not->toContain(SENTINEL);
});

it('rolls back what a failure hook left open on the connection under another name', function () {
    config(['queue.default' => 'database']);
    FailsThenBreaksAnotherConnection::dispatch(null);

    try {
        ($this->work)(['--tries' => 1]);

        expect(DB::connection('pgsql::write')->transactionLevel())->toBe(0)
            // The next job to use it finds a session that takes statements.
            ->and(DB::connection('pgsql::write')->scalar('select 1'))->toBe(1)
            ->and(DB::table('failed_jobs')->pluck('job_class')->all())->toBe([FailsThenBreaksAnotherConnection::class]);
    } finally {
        DB::purge('pgsql::write');
    }
});

it('touches the heartbeat file on every turn of the worker\'s loop', function () {
    $file = sys_get_temp_dir().'/heartbeat-'.bin2hex(random_bytes(6));
    config(['queue.default' => 'database', 'queue.heartbeat.file' => $file]);

    try {
        expect(file_exists($file))->toBeFalse();
        ($this->work)();
        expect(file_exists($file))->toBeTrue()
            ->and(time() - filemtime($file))->toBeLessThan(5);
    } finally {
        @unlink($file);
    }
});
