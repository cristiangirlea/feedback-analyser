<?php

use App\Jobs\DispatchGuard;
use App\Jobs\TrendWorkspaceJob;
use App\Models\Alert;
use App\Models\AnalysisRun;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

require_once __DIR__.'/../Support/trends.php';

beforeEach(function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();
    $this->travelTo(CarbonImmutable::parse('2027-02-10 12:00:00', 'UTC'));
    config(['database.connections.second' => config('database.connections.pgsql')]);
    TestCase::assertTestDatabase(TestCase::connectedDatabase($this->app, 'second'));
    $this->other = DB::connection('second');
    $this->owner = actor();
    $this->workspace = $this->owner->workspace;
    $this->theme = themeIn($this->workspace, axis(0));
    enterWorkspace($this->other, $this->workspace->id);
    trendWeek($this->workspace, '2027-01-25', 1, 0, $this->theme);
    trendWeek($this->workspace, '2027-02-01', 20, 20, $this->theme);
});

afterEach(function () {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    DB::disconnect('second');
    asOwner()->statement('truncate users, workspaces, models restart identity cascade');
    DB::table('jobs')->delete();
    DB::table('failed_jobs')->delete();
});

it('reads the trend from one snapshot while a comment arrives', function () {
    $written = false;
    DB::listen(function (QueryExecuted $query) use (&$written) {
        if (! $written && str_contains($query->sql, 'max("commented_at")')) {
            $written = true;
            $this->other->insert("insert into comments (workspace_id, source_id, dedup_key, masked_text, commented_at)
                select workspace_id, id, 'late', 'Late', '2027-02-01' from sources order by id limit 1");
        }
    });
    $url = themeUrl($this->owner, $this->theme).'/trend?weeks=1';
    call($this->owner->token, 'GET', $url)->assertOk()->assertJsonPath('data.weeks.0.comments', 20);
    expect($written)->toBeTrue();
    call($this->owner->token, 'GET', $url)->assertOk()->assertJsonPath('data.weeks.0.comments', 21);
});

it('holds the workspace lock through trend acknowledgement', function () {
    config(['queue.default' => 'database']);
    inWorkspace($this->workspace, fn () => Bus::dispatch(new TrendWorkspaceJob($this->workspace->id)));
    expect(DB::table('jobs')->value('payload'))->not->toContain('Parcel');
    $locked = [];
    DB::listen(function (QueryExecuted $query) use (&$locked) {
        if ($query->connectionName !== DB::getDefaultConnection() || ! str_starts_with($query->sql, 'delete from "jobs"')) {
            return;
        }
        try {
            $this->other->select('select id from workspaces where id = ? for update nowait', [$this->workspace->id]);
            $locked[] = false;
        } catch (QueryException $e) {
            $locked[] = $e->getCode() === '55P03';
        }
    });
    app('queue.worker')->process('database', Queue::pop(), new WorkerOptions);
    expect($locked)->toBe([true])->and(trendJobs())->toBe(0);
    call($this->owner->token, 'PATCH', "api/v1/workspaces/{$this->workspace->id}", ['trend_minimum' => 1])->assertOk();
    expect(trendJobs())->toBe(1);
});

it('preserves a settings change when a final trend attempt fails', function (bool $timeout) {
    config(['queue.default' => 'database']);
    inWorkspace($this->workspace, fn () => Bus::dispatch(new TrendWorkspaceJob($this->workspace->id)));
    DB::table('jobs')->update(['attempts' => 2]);
    $job = Queue::pop();
    $updated = false;
    DB::listen(function (QueryExecuted $query) use (&$updated) {
        if (! $updated && str_starts_with($query->sql, 'select * from "jobs"') && str_contains($query->sql, 'for update')) {
            $updated = true;
            $default = DB::getDefaultConnection();
            DB::setDefaultConnection('second');
            try {
                call($this->owner->token, 'PATCH', "api/v1/workspaces/{$this->workspace->id}", ['trend_minimum' => 1])->assertOk();
            } finally {
                DB::setDefaultConnection($default);
            }
        }
    });
    if ($timeout) {
        DB::beginTransaction();
        app(DispatchGuard::class)->whileRunning(new stdClass, fn () => $job->fail(new RuntimeException('Parcel')));
    } else {
        AnalysisRun::creating(function (AnalysisRun $run) {
            if ($run->status === 'succeeded') {
                throw new RuntimeException('Parcel');
            }
        });
        expect(fn () => app('queue.worker')->process('database', $job, new WorkerOptions))->toThrow(RuntimeException::class);
    }
    expect($updated)->toBeTrue()
        ->and(trendJobs())->toBe(1)
        ->and(everywhere('alerts')->count())->toBe(0)
        ->and(everywhere('analysis_runs')->where('kind', 'trend')->pluck('status')->all())->toBe(['failed'])
        ->and(json_encode(DB::table('failed_jobs')->get()))->not->toContain('Parcel');
})->with(['timeout' => true, 'recording success' => false]);

it('retries a failed trend check once and stores the alert', function () {
    config(['queue.default' => 'database']);
    inWorkspace($this->workspace, fn () => Bus::dispatch(new TrendWorkspaceJob($this->workspace->id)));
    $fail = true;
    Alert::created(function () use (&$fail) {
        if ($fail) {
            $fail = false;
            throw new RuntimeException('Parcel');
        }
    });
    $work = fn () => app('queue.worker')->process('database', Queue::pop(), new WorkerOptions);
    expect($work)->toThrow(RuntimeException::class);
    expect(trendJobs())->toBe(1)->and(everywhere('alerts')->count())->toBe(0);
    $work();
    $runs = inWorkspace($this->workspace, fn () => AnalysisRun::query()->where('kind', 'trend')->orderBy('id')->get());
    expect($runs->pluck('status')->all())->toBe(['failed', 'succeeded'])
        ->and($runs->pluck('counts')->all())->toBe([['alerts' => 0], ['alerts' => 1]])
        ->and(everywhere('alerts')->count())->toBe(1)->and(trendJobs())->toBe(0);
});

it('records a retryable trend timeout once and lets the reservation expire', function () {
    config(['queue.default' => 'database']);
    inWorkspace($this->workspace, fn () => Bus::dispatch(new TrendWorkspaceJob($this->workspace->id)));
    $job = Queue::pop();
    DB::beginTransaction();
    inWorkspace($this->workspace, fn () => DB::select('select id from workspaces where id = ? for update', [$this->workspace->id]));
    event(new JobTimedOut('database', $job, 60));
    expect(DB::transactionLevel())->toBe(0)
        ->and(trendJobs())->toBe(1)
        ->and(everywhere('analysis_runs')->where('kind', 'trend')->pluck('status')->all())->toBe(['failed']);
    $this->travel(2)->minutes();
    app('queue.worker')->process('database', Queue::pop(), new WorkerOptions);
    expect(everywhere('alerts')->count())->toBe(1)
        ->and(everywhere('analysis_runs')->where('kind', 'trend')->pluck('status')->all())->toBe(['failed', 'succeeded']);
});

it('recovers the pending check even when both run records fail', function () {
    config(['queue.default' => 'database']);
    inWorkspace($this->workspace, fn () => Bus::dispatch(new TrendWorkspaceJob($this->workspace->id)));
    DB::table('jobs')->update(['attempts' => 2]);
    $job = Queue::pop();
    call($this->owner->token, 'PATCH', "api/v1/workspaces/{$this->workspace->id}", ['trend_minimum' => 1])->assertOk();
    AnalysisRun::creating(fn () => throw new RuntimeException('Parcel'));
    expect(fn () => app('queue.worker')->process('database', $job, new WorkerOptions))->toThrow(RuntimeException::class);
    expect(trendJobs())->toBe(1)->and(everywhere('alerts')->count())->toBe(0)
        ->and(everywhere('workspaces')->value('trend_pending'))->toBeFalse();
});

it('clears a pending trend after the last attempt succeeds', function () {
    config(['queue.default' => 'database']);
    inWorkspace($this->workspace, fn () => Bus::dispatch(new TrendWorkspaceJob($this->workspace->id)));
    DB::table('jobs')->update(['attempts' => 2]);
    $job = Queue::pop();
    call($this->owner->token, 'PATCH', "api/v1/workspaces/{$this->workspace->id}", ['trend_minimum' => 1])->assertOk();
    app('queue.worker')->process('database', $job, new WorkerOptions);
    expect(trendJobs())->toBe(0)->and(everywhere('alerts')->count())->toBe(1)
        ->and(everywhere('workspaces')->value('trend_pending'))->toBeFalse();
});

it('records one terminal failure without queuing an unrequested trend', function () {
    config(['queue.default' => 'database']);
    inWorkspace($this->workspace, fn () => Bus::dispatch(new TrendWorkspaceJob($this->workspace->id)));
    DB::table('jobs')->update(['attempts' => 2]);
    $job = Queue::pop();
    $job->fail(new RuntimeException('Parcel'));
    event(new JobTimedOut('database', $job, 60));
    expect(trendJobs())->toBe(0)
        ->and(everywhere('analysis_runs')->where('kind', 'trend')->pluck('status')->all())->toBe(['failed']);
});

it('keeps the synchronous trend failure and the protected settings write', function () {
    config(['queue.default' => 'sync']);
    Alert::created(fn () => throw new RuntimeException('Parcel'));
    $locks = 0;
    DB::listen(function (QueryExecuted $query) use (&$locks) {
        if (str_starts_with($query->sql, 'select * from "workspaces"') && str_ends_with($query->sql, 'for update')) {
            $locks++;
        }
    });
    call($this->owner->token, 'PATCH', "api/v1/workspaces/{$this->workspace->id}", ['trend_minimum' => 1])->assertOk();
    expect(DB::table('failed_jobs')->count())->toBe(1)
        ->and(json_encode(DB::table('failed_jobs')->get()))->not->toContain('Parcel');
    expect($locks)->toBe(1)->and(everywhere('workspaces')->value('trend_minimum'))->toBe(1)
        ->and(everywhere('alerts')->count())->toBe(0)
        ->and(everywhere('analysis_runs')->where('kind', 'trend')->pluck('status')->all())->toBe(['failed']);
});

it('bounds the trend timeout handler when another writer holds the workspace', function () {
    config(['queue.default' => 'database']);
    inWorkspace($this->workspace, fn () => Bus::dispatch(new TrendWorkspaceJob($this->workspace->id)));
    $job = Queue::pop();
    $this->other->beginTransaction();
    try {
        $locked = $this->other->select('select id from workspaces where id = ? for update', [$this->workspace->id]);
        expect($locked)->toHaveCount(1);
        DB::statement("set statement_timeout = '4s'");
        $start = microtime(true);
        event(new JobTimedOut('database', $job, 60));
        expect(microtime(true) - $start)->toBeLessThan(3.0)
            ->and($this->other->transactionLevel())->toBe(1)
            ->and(DB::transactionLevel())->toBe(0)->and(trendJobs())->toBe(1);
    } finally {
        $this->other->rollBack();
        DB::statement('reset statement_timeout');
    }
});
