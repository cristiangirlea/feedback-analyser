<?php

use App\Jobs\GroupWorkspaceJob;
use App\Jobs\TrendWorkspaceJob;
use App\Models\Alert;
use App\Models\AnalysisRun;
use App\Support\WorkspaceContext;
use App\Themes\GroupingProcessor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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

it('reads board counts and trends from one snapshot during an import', function () {
    judgeTrends($this->workspace);
    $written = false;
    DB::listen(function (QueryExecuted $query) use (&$written) {
        if (! $written && str_contains($query->sql, 'max("commented_at")')) {
            $written = true;
            $this->other->insert("insert into comments (workspace_id, source_id, dedup_key, masked_text, commented_at)
                select workspace_id, id, 'late', 'Late', '2027-02-01' from sources order by id limit 1");
            $this->other->delete('delete from theme_assignments where theme_id = ?', [$this->theme]);
            $this->other->delete('delete from alerts where theme_id = ?', [$this->theme]);
        }
    });
    $url = "api/v1/workspaces/{$this->workspace->id}/themes/board";
    call($this->owner->token, 'GET', $url)->assertOk()->assertJsonPath('data.comments', 21)->assertJsonPath('data.themes.0.mentions', 20)
        ->assertJsonPath('data.themes.0.week_start', '2027-02-01')->assertJsonPath('data.themes.0.ratio', 'new')
        ->assertJsonPath('data.themes.0.alert', true);
    expect($written)->toBeTrue();
    call($this->owner->token, 'GET', $url)->assertOk()->assertJsonPath('data.comments', 22)->assertJsonPath('data.themes.0.mentions', 0)
        ->assertJsonPath('data.themes.0.ratio', null)->assertJsonPath('data.themes.0.alert', false);
});

it('keeps theme ranges with their comment page during a move', function () {
    $changed = false;
    DB::listen(function (QueryExecuted $query) use (&$changed) {
        if (! $changed && str_contains($query->sql, 'list_total')) {
            $changed = true;
            $this->other->delete('delete from theme_assignments where theme_id = ?', [$this->theme]);
        }
    });
    $url = "api/v1/workspaces/{$this->workspace->id}/comments?theme={$this->theme}";
    call($this->owner->token, 'GET', $url)->assertOk()->assertJsonPath('meta.total', 20)
        ->assertJsonPath('data.0.theme_ranges', [['start' => 0, 'end' => 6]]);
    expect($changed)->toBeTrue();
    call($this->owner->token, 'GET', $url)->assertOk()->assertJsonPath('meta.total', 0);
});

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
    expect($runs->pluck('status')->all())->toBe(['succeeded'])
        ->and($runs->pluck('counts')->all())->toBe([['alerts' => 1]])
        ->and(everywhere('alerts')->count())->toBe(1)->and(trendJobs())->toBe(0);
});

it('keeps a committed change when its synchronous trend check fails', function (string $change) {
    config(['queue.default' => 'sync']);
    $target = themeIn($this->workspace, axis(1));
    $levels = [];
    Event::listen(JobProcessing::class, function (JobProcessing $event) use (&$levels) {
        if ($event->job->resolveName() === TrendWorkspaceJob::class) {
            $levels[] = DB::transactionLevel();
        }
    });
    Alert::created(fn () => throw new RuntimeException('Parcel'));

    if ($change === 'merge') {
        call($this->owner->token, 'POST', themeUrl($this->owner, $this->theme).'/merge', [
            'version' => 1, 'into' => $target, 'into_version' => 1,
        ])->assertOk();
        expect(everywhere('themes')->where('id', $this->theme)->value('merged_into_id'))->toBe($target);
    } else {
        call($this->owner->token, 'PATCH', "api/v1/workspaces/{$this->workspace->id}", ['trend_minimum' => 1])->assertOk();
        expect(everywhere('workspaces')->value('trend_minimum'))->toBe(1);
    }

    expect($levels)->toBe([0])
        ->and(DB::table('failed_jobs')->sole()->job_class)->toBe(TrendWorkspaceJob::class)
        ->and(json_encode(DB::table('failed_jobs')->get()))->not->toContain('Parcel')
        ->and(everywhere('alerts')->count())->toBe(0)
        ->and(everywhere('analysis_runs')->where('kind', 'trend')->count())->toBe(0);
})->with(['merge', 'settings']);

it('keeps the grouping pass when its synchronous trend check fails', function () {
    config(['queue.default' => 'sync']);
    $part = segmentIn($this->workspace, 'Parcel', axis(0));
    stubAnalyst(fn () => grouped([[(string) $part, (string) $this->theme]]));
    Alert::created(fn () => throw new RuntimeException('Parcel'));
    $job = new GroupWorkspaceJob($this->workspace->id, GroupingProcessor::GROUP);
    inWorkspace($this->workspace, fn () => $job->handle(app(GroupingProcessor::class)));

    expect(everywhere('theme_assignments')->where('segment_id', $part)->value('theme_id'))->toBe($this->theme)
        ->and(everywhere('workspaces')->value('theme_passes'))->toBeNull()
        ->and(DB::table('failed_jobs')->sole()->job_class)->toBe(TrendWorkspaceJob::class)
        ->and(everywhere('alerts')->count())->toBe(0);
});

it('dispatches in the original workspace after an outer commit', function () {
    config(['queue.default' => 'database']);
    $other = actor()->workspace;
    DB::beginTransaction();
    inWorkspace($this->workspace, fn () => TrendWorkspaceJob::dispatchAfterCommit($this->workspace->id));
    expect(trendJobs())->toBe(0);
    inWorkspace($other, function () use ($other) {
        DB::commit();
        expect(app(WorkspaceContext::class)->id())->toBe($other->id);
    });
    expect(trendJobs())->toBe(1)
        ->and(Queue::pop()->payload()['workspaceId'])->toBe($this->workspace->id);
});

it('discards the trend dispatch on rollback', function (string $change) {
    config(['queue.default' => 'sync']);
    $target = themeIn($this->workspace, axis(1));
    $part = segmentIn($this->workspace, 'Parcel', axis(0));
    $source = themeFrom($this->workspace, [$part, segmentIn($this->workspace, 'Late', axis(0))]);
    $url = themeUrl($this->owner, $source->id);
    $checks = 0;
    Event::listen(JobProcessing::class, function (JobProcessing $event) use (&$checks) {
        if ($event->job->resolveName() === TrendWorkspaceJob::class) {
            $checks++;
        }
    });

    DB::beginTransaction();
    if ($change === 'group') {
        $new = segmentIn($this->workspace, 'Box', axis(0));
        stubAnalyst(fn () => grouped([[(string) $new, (string) $this->theme]]));
        $job = new GroupWorkspaceJob($this->workspace->id, GroupingProcessor::GROUP);
        inWorkspace($this->workspace, fn () => $job->handle(app(GroupingProcessor::class)));
        expect(everywhere('theme_assignments')->where('segment_id', $new)->exists())->toBeTrue();
    } elseif ($change === 'settings') {
        call($this->owner->token, 'PATCH', "api/v1/workspaces/{$this->workspace->id}", ['trend_minimum' => 1])->assertOk();
    } else {
        $body = ['version' => $source->version] + match ($change) {
            'merge' => ['into' => $target, 'into_version' => 1],
            'move' => ['into' => $target, 'into_version' => 1, 'segments' => [$part]],
            'split' => ['groups' => [[$part]]],
        };
        call($this->owner->token, 'POST', $url.'/'.$change, $body)->assertOk();
    }
    DB::rollBack();
    expect($checks)->toBe(0)->and(trendJobs())->toBe(0)
        ->and(everywhere('workspaces')->value('trend_minimum'))->toBe(20)
        ->and(everywhere('theme_assignments')->where('segment_id', $part)->value('theme_id'))->toBe($source->id);
})->with(['group', 'merge', 'split', 'move', 'settings']);

it('leaves a final failure with the queue and tries again daily', function () {
    config(['queue.default' => 'database']);
    $this->artisan('trends:queue')->assertSuccessful();
    $fail = true;
    Alert::created(function () use (&$fail) {
        if ($fail) {
            throw new RuntimeException('Parcel');
        }
    });
    $work = fn () => app('queue.worker')->process('database', Queue::pop(), new WorkerOptions);
    foreach ([1, 2, 3] as $attempt) {
        expect($work)->toThrow(RuntimeException::class);
        expect(DB::table('failed_jobs')->count())->toBe($attempt === 3 ? 1 : 0)
            ->and(everywhere('analysis_runs')->where('kind', 'trend')->count())->toBe(0);
    }
    expect(trendJobs())->toBe(0)->and(everywhere('alerts')->count())->toBe(0);
    $fail = false;
    $this->artisan('trends:queue')->assertSuccessful();
    $work();
    expect(everywhere('alerts')->count())->toBe(1)
        ->and(everywhere('analysis_runs')->where('kind', 'trend')->pluck('status')->all())->toBe(['succeeded']);
});

it('limits the trend query and retries after a database timeout', function (bool $held) {
    config(['queue.default' => 'database']);
    $trend = new TrendWorkspaceJob($this->workspace->id);
    $trend->timeout = 2;
    inWorkspace($this->workspace, fn () => Bus::dispatch($trend));
    $work = fn () => app('queue.worker')->process('database', Queue::pop(), new WorkerOptions);
    $slow = ! $held;
    DB::beforeExecuting(function (string $sql) use (&$slow) {
        if ($slow && str_contains($sql, 'rollup(theme_id)')) {
            $slow = false;
            DB::select('select pg_sleep(3)');
        }
    });
    DB::statement("set statement_timeout = '4s'");
    $this->other->beginTransaction();
    try {
        if ($held) {
            $this->other->select('select id from workspaces where id = ? for update', [$this->workspace->id]);
        }
        $start = microtime(true);
        expect($work)->toThrow(QueryException::class, $held ? '55P03' : '57014');
        expect(microtime(true) - $start)->toBeLessThan(2.0)
            ->and(DB::transactionLevel())->toBe(0)
            ->and(DB::scalar('show statement_timeout'))->toBe('4s')
            ->and(DB::scalar('show lock_timeout'))->toBe('0')
            ->and(trendJobs())->toBe(1)
            ->and(everywhere('analysis_runs')->where('kind', 'trend')->count())->toBe(0);
    } finally {
        $this->other->rollBack();
        DB::statement('reset statement_timeout');
    }
    $work();
    expect(trendJobs())->toBe(0)->and(everywhere('alerts')->count())->toBe(1)
        ->and(everywhere('analysis_runs')->where('kind', 'trend')->pluck('status')->all())->toBe(['succeeded']);
})->with(['locked workspace' => true, 'slow count' => false]);

it('recovers a trend reservation left by a worker timeout', function () {
    config(['queue.default' => 'database']);
    inWorkspace($this->workspace, fn () => Bus::dispatch(new TrendWorkspaceJob($this->workspace->id)));
    $job = Queue::pop();
    expect($job->attempts())->toBe(1);
    $this->travel(2)->minutes();
    app('queue.worker')->process('database', Queue::pop(), new WorkerOptions);
    expect(trendJobs())->toBe(0)->and(everywhere('alerts')->count())->toBe(1)
        ->and(everywhere('analysis_runs')->where('kind', 'trend')->pluck('status')->all())->toBe(['succeeded']);
});
