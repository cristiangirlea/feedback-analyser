<?php

use App\Enums\Role;
use App\Jobs\EmbedWorkspaceJob;
use App\Jobs\GroupWorkspaceJob;
use App\Jobs\ImportFileJob;
use App\Jobs\InvestigationJob;
use App\Jobs\MaskImportJob;
use App\Jobs\NameWorkspaceJob;
use App\Jobs\ProbeWorkspace;
use App\Jobs\RetainCommentsJob;
use App\Jobs\SentimentWorkspaceJob;
use App\Jobs\TrendWorkspaceJob;
use App\Jobs\WorkspaceJob;
use App\Models\AgentRun;
use App\Support\WorkspaceContext;
use App\Support\WorkspaceLocks;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

require_once __DIR__.'/server.php';
require_once __DIR__.'/../Support/tools.php';

beforeEach(function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();
    Storage::fake('uploads');
    $this->owner = actor();
    $this->id = $this->owner->workspace->id;
    $this->request = ['DELETE', "/api/v1/workspaces/{$this->id}", ['name' => $this->owner->workspace->name, 'password' => UserFactory::PASSWORD]];
    $this->erase = fn () => call($this->owner->token, ...$this->request)->assertNoContent();
    $this->errors = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) {
        if (in_array($event->level, ['error', 'critical', 'alert', 'emergency'], true) || str_starts_with($event->message, 'workspace probe')) {
            $this->errors[] = $event->message;
        }
    });
});

afterEach(function () {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    DB::disconnect('second');
    asOwner()->statement('truncate users, workspaces, models, jobs, failed_jobs, retrieval_searches, cache_locks restart identity cascade');
});

it('serialises two erases at the workspace and lets only the first commit', function () {
    $second = tokenFor($this->owner->workspace, $this->owner->user, canWrite: true);
    DB::beginTransaction();
    app(WorkspaceContext::class)->run($this->id, fn () => app(WorkspaceLocks::class)->workspace());
    reviewWorker($second->plainText, $this->request, function ($pid, $line) {
        $until = microtime(true) + 10;
        do {
            $blocked = DB::scalar('select pg_backend_pid() = any(pg_blocking_pids(?))', [$pid]);
        } while (! $blocked && microtime(true) < $until);
        expect($blocked)->toBeTrue();
        ($this->erase)();
        DB::commit();
        expect($line())->toBe('404');
    });
    expect($this->errors)->toBe([]);
});

it('discards reserved and late jobs after an erase', function () {
    $id = $this->id;
    $import = upload($this->owner, sourceIn($this->owner->workspace), "comment\ntest\n")->json('data.id');
    withMasking();
    config(['queue.default' => 'database', 'cache.default' => 'database']);
    $jobs = [
        new ImportFileJob($id, $import), new MaskImportJob($id, $import),
        new EmbedWorkspaceJob($id), new SentimentWorkspaceJob($id),
        new GroupWorkspaceJob($id), new NameWorkspaceJob($id),
        new TrendWorkspaceJob($id), new RetainCommentsJob($id), new InvestigationJob($id, 1), new ProbeWorkspace($id),
    ];
    $classes = [];
    foreach (glob(app_path('Jobs/*.php')) as $file) {
        $class = 'App\\Jobs\\'.basename($file, '.php');
        if (is_subclass_of($class, WorkspaceJob::class) && ! (new ReflectionClass($class))->isAbstract()) {
            $classes[] = $class;
        }
    }
    expect(array_map(fn ($job) => $job::class, $jobs))->toEqualCanonicalizing($classes);
    $send = fn () => app(WorkspaceContext::class)->run($id, function () use ($jobs) {
        foreach ($jobs as $job) {
            dispatch($job);
        }
    });
    $send();
    $queue = Queue::connection('database');
    $reserved = [];
    foreach ($jobs as $job) {
        $reserved[] = $queue->pop();
    }
    expect(DB::table('jobs')->whereNotNull('reserved_at')->count())->toBe(count($jobs));
    app(WorkspaceContext::class)->run($id, function () use ($id) {
        ProbeWorkspace::dispatch($id);
        ProbeWorkspace::dispatch($id);
    });
    $retry = $queue->pop();
    $timeout = $queue->pop();
    DB::transaction(function () use ($id) {
        app(WorkspaceContext::class)->run($id, function () use ($id) {
            ProbeWorkspace::dispatch($id)->afterCommit();
        });
        ($this->erase)();
    });
    expect(DB::table('jobs')->count())->toBe(1);
    $retry->release(10);
    $timeout->fail(new RuntimeException('worker timeout'));
    expect(DB::table('jobs')->count())->toBe(2)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
    foreach ($reserved as $job) {
        app('queue.worker')->process('database', $job, new WorkerOptions);
        expect($job->hasFailed())->toBeFalse();
    }
    $send();
    $this->travel(11)->seconds();
    expect(workUntilEmpty(['--tries' => 3]))->toBe(0);
    expect($this->errors)->toBe([])
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('cache_locks')->count())->toBe(0);
});

it('skips a workspace erased after the schedule listed it', function (string $command) {
    config(['queue.default' => 'database']);
    $erased = false;
    DB::listen(function (QueryExecuted $query) use (&$erased) {
        if (! $erased && str_contains($query->sql, 'app_workspace_ids()')) {
            $erased = true;
            ($this->erase)();
        }
    });
    $this->artisan($command)->assertSuccessful();
    expect(workUntilEmpty())->toBe(0);
    expect($erased)->toBeTrue()
        ->and($this->errors)->toBe([])
        ->and(DB::table('jobs')->count())->toBe(0);
})->with(['themes:queue group', 'trends:queue', 'retention:queue', 'embeddings:resume', 'sentiment:resume']);

it('drops a bridge reply when erase commits during processing', function (string $stage) {
    // The worker can fail a job even when neither the log nor the failure table records it.
    Event::listen([JobExceptionOccurred::class, JobFailed::class], function ($event) {
        $this->errors[] = $event->exception::class;
    });
    stubBridge($transport);
    $id = $this->id;
    $import = importFile($this->owner, sourceIn($this->owner->workspace), "comment\nA late parcel\n");
    if ($stage !== 'masking') {
        config(["{$stage}.model_manifest_dir" => $stage === 'embedding' ? embeddingManifest() : sentimentManifest()]);
        maskImport($id, $import);
        expect(everywhere('comments')->count())->toBe(1);
    }
    releaseMaskingLock($import);
    $committed = false;
    $transport->afterFirstSubmission(function () use (&$committed, $id) {
        expect(DB::transactionLevel())->toBe(0);
        app(WorkspaceContext::class)->run($id, $this->erase);
        $committed = true;
    });

    withMasking();
    config(['queue.default' => 'database']);
    $job = match ($stage) {
        'embedding' => new EmbedWorkspaceJob($id),
        'sentiment' => new SentimentWorkspaceJob($id),
        default => new MaskImportJob($id, $import),
    };
    app(WorkspaceContext::class)->run($id, function () use ($job) {
        dispatch($job);
    });
    expect(DB::table('jobs')->count())->toBe(1);
    expect(workUntilEmpty(['--tries' => 1]))->toBe(0)
        ->and($committed)->toBeTrue()
        ->and($this->errors)->toBe([])
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(Storage::disk('uploads')->allFiles())->toBe([]);
    app(WorkspaceContext::class)->run($id, function () {
        foreach (['workspaces', 'comments', 'embeddings', 'sentiments', 'analysis_runs', 'audit_log'] as $table) {
            expect(DB::table($table)->count())->toBe(0, $table);
        }
    });
})->with(['masking', 'embedding', 'sentiment']);

it('drains a unique job released or delayed after the erase', function (string $when) {
    $id = $this->id;
    config(['queue.default' => 'database', 'cache.default' => 'database']);
    $queue = Queue::connection('database');
    $push = fn () => app(WorkspaceContext::class)->run($id, function () use ($id, $when) {
        EmbedWorkspaceJob::dispatch($id)->delay($when === 'delayed' ? 10 : 0);
    });
    if ($when === 'released') {
        $push();
        $job = $queue->pop();
        ($this->erase)();
        $job->release(10);
    } else {
        ($this->erase)();
        $push();
        expect(DB::table('cache_locks')->count())->toBe(1);
    }
    expect(DB::table('jobs')->count())->toBe(1)->and($queue->pop())->toBeNull();
    $this->travel(11)->seconds();
    expect(workUntilEmpty(['--tries' => 3]))->toBe(0)
        ->and($this->errors)->toBe([])
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('cache_locks')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
})->with(['released', 'delayed']);

function eraseConnection(int $id): Connection
{
    config(['database.connections.second' => config('database.connections.pgsql')]);
    TestCase::assertTestDatabase(TestCase::connectedDatabase(app(), 'second'));
    $other = DB::connection('second');
    enterWorkspace($other, $id);

    return $other;
}

it('records a search before its deadline while a writer holds the workspace', function () {
    config(['retrieval.timeout_ms' => 500]);
    $id = $this->id;
    $other = eraseConnection($id);
    $other->transaction(function () use ($id, $other) {
        expect($other->scalar('select id from workspaces where id = ? for update', [$id]))->toBe($id);
        $start = microtime(true);
        call($this->owner->token, 'GET', "api/v1/workspaces/{$id}/comments?q=late")->assertOk();
        expect(microtime(true) - $start)->toBeLessThan(0.5)
            ->and($other->table('retrieval_searches')->count())->toBe(1);
        $other->select('select pg_sleep(0.51)');
    });
});

it('leaves no search record when an erase and a search meet', function (string $path, string $first) {
    $case = investigation();
    $id = $case->workspace->id;
    $search = match ($path) {
        'comments' => fn () => call($case->owner->token, 'GET', "api/v1/workspaces/{$id}/comments?q=parcel"),
        'investigation' => fn () => invokeTool($case, 'search_comments', ['words' => 'parcel']),
        'assistant' => fn () => call($case->owner->token, 'POST', 'api/v1/mcp', [
            'jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call',
            'params' => ['name' => 'search_feedback', 'arguments' => ['words' => 'parcel']],
        ]),
    };
    $answer = eraseAround($case->owner, $first, 'insert into "retrieval_searches"', $search);
    if ($path === 'assistant') {
        $answer->assertOk()->assertJsonPath('result.isError', $first === 'erase');
        if ($first === 'erase') {
            $answer->assertJsonPath('result.content.0.text', 'Not found.');
        }
    } elseif ($first === 'erase') {
        $answer->assertNotFound();
    } else {
        // The erase goes on once the search ends, so a tool may no longer find the comments it read.
        expect($answer->status())->toBeIn($path === 'comments' ? [200] : [200, 404]);
    }
    inWorkspace($case->workspace, function () {
        expect(DB::table('workspaces')->count())->toBe(0)
            ->and(DB::table('retrieval_searches')->count())->toBe(0);
    });
    expect($this->errors)->toBe([])
        ->and(DB::scalar("select count(*) from pg_locks where locktype = 'advisory' and pid = pg_backend_pid()"))->toBe(0);
})->with(['comments', 'investigation', 'assistant'])->with(['erase', 'search']);

it('finds no workspace for an assistant whose call is logged after an erase', function (string $tool, array $arguments) {
    $case = investigation();
    competingErase($case->owner, function () use ($case, $tool, $arguments) {
        call($case->owner->token, 'POST', 'api/v1/mcp', [
            'jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => (object) $arguments],
        ])->assertOk()->assertJsonPath('result.isError', true)->assertJsonPath('result.content.0.text', 'Not found.');
    });
    expect($this->errors)->toBe([]);
})->with([['search_feedback', ['words' => 'parcel']], ['list_themes', []]]);

it('ends its session when the lock cannot be released', function () {
    $url = "api/v1/workspaces/{$this->id}/comments?q=late";
    $failed = false;
    DB::connection()->beforeExecuting(function (string $sql) use (&$failed) {
        if (! $failed && str_contains($sql, 'unlock_shared(')) {
            $failed = true;
            throw new RuntimeException;
        }
    });
    $session = DB::scalar('select pg_backend_pid()');
    call($this->owner->token, 'GET', $url)->assertOk();
    expect($failed)->toBeTrue()
        ->and(DB::scalar('select pg_backend_pid()'))->not->toBe($session);
    call($this->owner->token, 'GET', $url)->assertOk();
    expect(DB::scalar("select count(*) from pg_locks where locktype = 'advisory' and pid = pg_backend_pid()"))->toBe(0);
});

it('gives up a search that waits too long for an erase, and lets the lock go after a failed search', function () {
    config(['retrieval.timeout_ms' => 300]);
    $url = "api/v1/workspaces/{$this->id}/comments?q=late";
    $other = eraseConnection($this->id);
    $other->transaction(function () use ($other, $url) {
        $other->select("select pg_advisory_xact_lock(hashtextextended('workspace-erasure', ?))", [$this->id]);
        call($this->owner->token, 'GET', $url)->assertStatus(503);
    });
    DB::connection()->beforeExecuting(function (string $sql) use (&$failed) {
        if (! $failed && str_contains($sql, 'insert into "retrieval_searches"')) {
            $failed = true;
            DB::select('select 1/0');
        }
    });
    call($this->owner->token, 'GET', $url)->assertStatus(503);
    expect($failed)->toBeTrue()
        ->and(DB::scalar("select count(*) from pg_locks where locktype = 'advisory'"))->toBe(0);
    call($this->owner->token, 'GET', $url)->assertOk();
});

it('records a repeatable read search after a concurrent workspace update', function () {
    $id = $this->id;
    $other = eraseConnection($id);
    $changed = false;
    DB::connection()->beforeExecuting(function ($sql) use ($id, $other, &$changed) {
        if (! $changed && str_contains($sql, 'insert into "retrieval_searches"')) {
            $changed = true;
            expect(DB::scalar('show transaction_isolation'))->toBe('repeatable read');
            $other->transaction(function () use ($id, $other) {
                $other->select('select id from workspaces where id = ? for update', [$id]);
                expect($other->update("update workspaces set name = 'Changed' where id = ?", [$id]))->toBe(1);
            });
        }
    });
    call($this->owner->token, 'GET', "api/v1/workspaces/{$id}/comments?q=late")->assertOk();
    expect($changed)->toBeTrue()->and($other->table('retrieval_searches')->count())->toBe(1);
});

it('pushes without waiting for a workspace writer', function () {
    config(['queue.default' => 'database']);
    DB::statement("set lock_timeout = '400ms'");
    $id = $this->id;
    $other = eraseConnection($id);
    $other->transaction(function () use ($id, $other) {
        expect($other->scalar('select id from workspaces where id = ? for update', [$id]))->toBe($id);
        app(WorkspaceContext::class)->run($id, function () use ($id) {
            ProbeWorkspace::dispatch($id);
        });
        expect(DB::table('jobs')->count())->toBe(1);
    });
});

it('gives the usual refusal when erasure wins after the account lookup', function (string $route) {
    $owner = $this->owner;
    $id = $this->id;
    $login = str_starts_with($route, 'login');
    $register = $route === 'register';
    $person = $login ? $owner : actor();
    $body = ['email' => $person->user->email, 'password' => UserFactory::PASSWORD];
    $token = null;
    if ($login) {
        $url = 'api/v1/login';
        if ($route === 'login with choice') {
            joinWorkspace(actor()->workspace, $owner->user, Role::Viewer);
            $body['workspace_id'] = $id;
        }
    } else {
        $secret = inviteTo($owner->workspace, $register ? 'new@example.test' : $person->user->email)['plainText'];
        $url = $register ? 'api/v1/register' : 'api/v1/invitations/accept';
        $token = $route === 'signed in' ? $person->token : null;
        $body = $register ? ['name' => 'New', 'invitation' => $secret, 'password' => 'long enough for a test'] : ['secret' => $secret] + $body;
    }

    $other = eraseConnection($id);
    $erased = false;
    DB::connection()->beforeExecuting(function ($sql) use ($other, $id, &$erased) {
        if (! $erased && str_contains($sql, 'from "workspaces"') && str_ends_with($sql, 'for update')) {
            $erased = true;
            expect($other->delete('delete from workspaces where id = ?', [$id]))->toBe(1);
        }
    });
    $answer = call($token, 'POST', $url, $body);
    expect($erased)->toBeTrue();
    $answer->assertStatus($route === 'login' ? 403 : 422)
        ->assertExactJson(call($token, 'POST', $url, $body)->json());
})->with(['signed in', 'with password', 'register', 'login', 'login with choice']);

it('answers a competing import request after erasure and sweeps the folder', function (string $stage) {
    $id = $this->id;
    $source = sourceIn($this->owner->workspace);
    $first = upload($this->owner, $source, "comment\nFirst\n")->assertCreated()->json('data.id');
    $disk = Storage::disk('uploads');
    $committed = $written = false;
    DB::listen(function (QueryExecuted $query) use ($stage, &$committed, $disk) {
        if ($stage === 'upload' && ! $committed && str_contains($query->sql, 'from "imports"') && str_contains($query->sql, 'file_hash')) {
            competingErase($this->owner);
            expect($disk->directories())->toBe([]);
            $committed = true;
        }
    });
    DB::connection()->beforeExecuting(function ($sql) use ($stage, &$committed, &$written, $disk) {
        if (str_contains($sql, 'from "workspaces"') && str_ends_with($sql, 'for update')) {
            if ($stage === 'start') {
                competingErase($this->owner);
                $committed = true;
            } else {
                $written = $committed && count($disk->allFiles()) === 1;
            }
        }
    });
    $answer = $stage === 'upload' ? upload($this->owner, $source, "comment\nSecond\n")
        : call($this->owner->token, 'POST', "api/v1/workspaces/{$id}/imports/{$first}/start", ['column_mapping' => ['text' => 'comment']]);
    $answer->assertNotFound();
    expect($committed)->toBeTrue()->and($written)->toBe($stage === 'upload');
    $this->artisan('workspaces:sweep')->assertSuccessful();
    expect($disk->directories())->toBe([])->and(DB::table('jobs')->count())->toBe(0);
    inWorkspace($this->owner->workspace, function () {
        foreach (['workspaces', 'sources', 'imports', 'import_rows', 'audit_log'] as $table) {
            expect(DB::table($table)->count())->toBe(0, $table);
        }
    });
})->with(['upload', 'start']);

function jobForErase(object $owner, string $stage, ?Closure $afterCall = null): WorkspaceJob
{
    $workspace = $owner->workspace;
    $id = $workspace->id;
    if ($stage === 'import') {
        $import = upload($owner, sourceIn($workspace), "comment\nFirst\n")->assertCreated()->json('data.id');
        config(['queue.default' => 'database']);
        call($owner->token, 'POST', "api/v1/workspaces/{$id}/imports/{$import}/start", ['column_mapping' => ['text' => 'comment']])->assertStatus(202);

        return new ImportFileJob($id, $import);
    }
    if ($stage === 'masking') {
        stubBridge();
        $import = importFile($owner, sourceIn($workspace), "comment\nA late parcel\n");
        releaseMaskingLock($import);

        return new MaskImportJob($id, $import);
    }
    if ($stage === 'embedding') {
        return new EmbedWorkspaceJob($id);
    }
    if ($stage === 'sentiment') {
        return new SentimentWorkspaceJob($id);
    }
    if ($stage === 'retention') {
        return new RetainCommentsJob($id);
    }
    if ($stage === 'trends') {
        return new TrendWorkspaceJob($id);
    }

    $segment = segmentIn($workspace, 'A late parcel', axis(0));
    if ($stage === 'grouping') {
        $theme = themeIn($workspace, axis(0));
        $analyst = stubAnalyst(fn () => grouped([[(string) $segment, (string) $theme]]));
        $analyst->whileRunning = $afterCall;

        return new GroupWorkspaceJob($id);
    }
    $theme = themeFrom($workspace, [$segment]);
    if ($stage === 'naming') {
        $analyst = stubAnalyst(fn () => ['name' => 'Delivery delays', 'description' => 'Late parcels', 'exemplars' => [(string) $segment], 'model' => 'stub-1']);
        $analyst->whileRunning = $afterCall;

        return new NameWorkspaceJob($id);
    }
    $run = inWorkspace($workspace, fn () => AgentRun::query()->create([
        'theme_id' => $theme->id, 'started_by' => $owner->user->id, 'status' => 'queued',
    ]));
    $analyst = stubAnalyst(fn () => []);
    $analyst->afterSubmit = $afterCall;

    return new InvestigationJob($id, $run->id);
}

it('ends quietly when erasure commits while a job is working', function (string $stage, string $when) {
    Event::listen([JobExceptionOccurred::class, JobFailed::class], function ($event) {
        $this->errors[] = $event->exception::class;
    });
    $workspace = $this->owner->workspace;
    $committed = false;
    $afterCall = function () use ($workspace, &$committed) {
        expect(DB::transactionLevel())->toBe(0);
        inWorkspace($workspace, $this->erase);
        $committed = true;
    };
    $job = jobForErase($this->owner, $stage, $when === 'reply' ? $afterCall : null);
    withMasking();
    config(['queue.default' => 'database']);
    if ($stage !== 'import') {
        inWorkspace($workspace, function () use ($job) {
            dispatch($job);
        });
    }
    expect(DB::table('jobs')->count())->toBe(1);
    $reserved = Queue::connection('database')->pop();
    expect($reserved->resolveName())->toBe($job::class);
    $run = fn () => app('queue.worker')->process('database', $reserved, new WorkerOptions);
    if ($when === 'lock') {
        competingErase($this->owner, $run);
    } else {
        $run();
        expect($committed)->toBeTrue();
    }

    expect($reserved->hasFailed())->toBeFalse()
        ->and($this->errors)->toBe([])
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
    inWorkspace($workspace, function () {
        foreach (['workspaces', 'imports', 'comments', 'embeddings', 'sentiments', 'themes', 'theme_assignments', 'analysis_runs',
            'agent_runs', 'agent_run_tokens', 'drafts', 'audit_log'] as $table) {
            expect(DB::table($table)->count())->toBe(0, $table);
        }
    });
})->with([
    ['grouping', 'reply'], ['naming', 'reply'], ['investigation', 'reply'],
    ['import', 'lock'], ['masking', 'lock'], ['embedding', 'lock'], ['sentiment', 'lock'],
    ['grouping', 'lock'], ['naming', 'lock'], ['trends', 'lock'], ['retention', 'lock'], ['investigation', 'lock'],
]);

it('records a job failure without waiting for a workspace writer', function () {
    config(['queue.default' => 'database']);
    DB::statement("set lock_timeout = '400ms'");
    $id = $this->id;
    app(WorkspaceContext::class)->run($id, function () use ($id) {
        ProbeWorkspace::dispatch($id);
    });
    $job = Queue::connection('database')->pop();
    $other = eraseConnection($id);
    $other->transaction(function () use ($job, $id, $other) {
        expect($other->scalar('select id from workspaces where id = ? for update', [$id]))->toBe($id);
        $job->fail(new RuntimeException);
        expect(DB::table('failed_jobs')->sole()->job_workspace_id)->toBe($id)
            ->and($this->errors)->toBe([]);
    });
});

it('records no failure of a job whose workspace is being erased', function (string $first) {
    config(['queue.default' => 'database']);
    app(WorkspaceContext::class)->run($this->id, function () {
        ProbeWorkspace::dispatch($this->id);
    });
    $job = Queue::connection('database')->pop();
    eraseAround($this->owner, $first, 'insert into "failed_jobs"', fn () => $job->fail(new RuntimeException));
    expect(DB::table('failed_jobs')->count())->toBe(0)->and($this->errors)->toBe([]);
})->with(['erase', 'search']);

it('reads the retention setting again after a batch and tolerates erasure', function (string $change) {
    $this->travelTo(CarbonImmutable::parse('2027-03-31', 'UTC'));
    $w = $this->owner->workspace;
    $source = sourceIn($w);
    foreach (['2025-01-01', '2025-02-01', '2026-12-01'] as $date) {
        commentIn($w, $source, 'Old', attributes: ['commented_at' => $date]);
    }
    $save = fn ($months) => call($this->owner->token, 'PATCH', "/api/v1/workspaces/{$w->id}", ['retention_months' => $months])->assertOk();
    $save(1);
    config(['queue.default' => 'database', 'retention.batch_size' => 1]);
    $this->artisan('retention:queue')->assertSuccessful();
    expect(workUntilEmpty(['--max-jobs' => 1]))->toBe(0);
    expect(everywhere('comments')->count())->toBe(2)->and(DB::table('jobs')->count())->toBe(1);
    if ($change === 'erase') {
        ($this->erase)();
        expect(DB::table('jobs')->count())->toBe(0);
    } else {
        $save($change === 'off' ? null : 12);
    }
    expect(workUntilEmpty())->toBe(0);
    expect(everywhere('comments')->count())->toBe(['erase' => 0, 'off' => 2, 'raise' => 1][$change])
        ->and(DB::table('failed_jobs')->count())->toBe(0)->and($this->errors)->toBe([]);
})->with(['off', 'raise', 'erase']);
