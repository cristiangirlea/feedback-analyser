<?php

namespace App\Jobs;

use App\Models\Alert;
use App\Models\AnalysisRun;
use App\Models\Comment;
use App\Models\QueuedJob;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use App\Support\WorkspaceLocks;
use App\Trends\Trend;
use App\Trends\WeeklyCounts;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\Jobs\DatabaseJob;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Throwable;

final class TrendWorkspaceJob extends WorkspaceJob
{
    private const int WEEKS = 4;

    public int $tries = 3;

    private bool $underLock = false;

    public static function afterChange(int $workspaceId): void
    {
        $job = new self($workspaceId);
        $job->underLock = true;
        Bus::dispatch($job);
    }

    public function queue(Queue $queue, self $job): mixed
    {
        if ($job->workspaceId === null) {
            return false;
        }

        if (! $queue instanceof DatabaseQueue) {
            return Comment::query()->whereNotNull('commented_at')->exists() ? $queue->push($job) : false;
        }

        $underLock = $job->underLock;
        $job->underLock = false;

        return DB::transaction(function () use ($queue, $job, $underLock) {
            if (! $underLock) {
                app(WorkspaceLocks::class)->workspace();
            }
            if (! Comment::query()->whereNotNull('commented_at')->exists()) {
                return false;
            }
            $attempts = QueuedJob::attemptsFor(self::class, $job->workspaceId);
            if ($attempts !== null) {
                // A final attempt may be on its way out after a rollback.
                if ($attempts >= $job->tries) {
                    Workspace::query()->whereKey($job->workspaceId)->update(['trend_pending' => true]);
                }

                return false;
            }

            return $job->pushTo($queue);
        });
    }

    private function pushTo(Queue $queue): mixed
    {
        return $queue->push($this);
    }

    public function handle(): void
    {
        if ($this->workspaceId === null || $this->workspaceId !== app(WorkspaceContext::class)->id()) {
            return;
        }

        $started = now()->utc();
        try {
            DB::transaction(function () use ($started): void {
                if (! $this->underLock) {
                    app(WorkspaceLocks::class)->workspace();
                }
                $workspace = Workspace::query()->findOrFail($this->workspaceId);
                $stored = $this->judge($workspace);
                if ($stored > 0) {
                    AnalysisRun::query()->create(['kind' => 'trend', 'status' => 'succeeded', 'counts' => ['alerts' => $stored], 'started_at' => $started, 'finished_at' => now()->utc()]);
                }

                if ($workspace->trend_pending) {
                    $workspace->trend_pending = false;
                    $workspace->save();
                }
                // A writer waiting for the lock must be able to queue the next check.
                if ($this->job instanceof DatabaseJob) {
                    $this->job->delete();
                }
            });
        } catch (Throwable $failure) {
            if ($this->job instanceof SyncJob && $this->underLock) {
                $this->job->fail($failure);
                report($failure);

                return;
            }
            if ($this->job === null || ($this->job instanceof DatabaseJob && $this->attempts() < $this->tries)) {
                $this->recordFailure($started);
            }
            throw $failure;
        }
    }

    public static function timedOut(int $workspaceId): void
    {
        // The worker is about to exit and cannot finish the interrupted transaction.
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        app(WorkspaceContext::class)->run($workspaceId, fn () => (new self($workspaceId))->recordFailure(null, timedOut: true));
    }

    protected function whenFailed(Throwable $e): void
    {
        if ($this->workspaceId === null) {
            return;
        }

        $timedOut = $e instanceof TimeoutExceededException;
        $this->recordFailure(null, $timedOut);
        if ($this->underLock) {
            return;
        }

        DB::transaction(function () use ($timedOut): void {
            if ($timedOut) {
                DB::select("select set_config('lock_timeout', '1s', true)");
            }
            app(WorkspaceLocks::class)->workspace();
            $workspace = Workspace::query()->findOrFail($this->workspaceId);
            if ($workspace->trend_pending) {
                $workspace->trend_pending = false;
                $workspace->save();
                self::afterChange($workspace->id);
            }
        });
    }

    private function recordFailure(?Carbon $started, bool $timedOut = false): void
    {
        try {
            DB::transaction(function () use ($started, $timedOut): void {
                if ($timedOut) {
                    DB::select("select set_config('lock_timeout', '1s', true)");
                }
                if (! $this->underLock) {
                    app(WorkspaceLocks::class)->workspace();
                }
                AnalysisRun::query()->create(['kind' => 'trend', 'status' => 'failed', 'counts' => ['alerts' => 0], 'started_at' => $started, 'finished_at' => now()->utc()]);
            });
        } catch (Throwable $failure) {
            // A failed record must not prevent a pending check from running.
            app(JobFailures::class)->note($failure, self::class);
            report($failure);
        }
    }

    private function judge(Workspace $workspace): int
    {
        $now = CarbonImmutable::now('UTC');
        $last = WeeklyCounts::latest($now);
        if ($last === null) {
            return 0;
        }
        if ($last->addWeek()->gt($now)) {
            $last = $last->subWeek();
        }
        $first = $last->subWeeks(self::WEEKS - 1);
        $counts = WeeklyCounts::read($first->subWeeks(Trend::BASELINE), $last);
        $existing = Alert::query()->whereBetween('week_start', [$first->toDateString(), $last->toDateString()])
            ->get(['theme_id', 'week_start'])->groupBy('theme_id')->map(fn ($rows) => $rows->keyBy('week_start'));
        $stored = 0;
        foreach ($counts->mentionedThemes() as $theme) {
            for ($week = $first; $week->lte($last); $week = $week->addWeek()) {
                $date = $week->toDateString();
                $numbers = $counts->week($theme, $week);
                if ($numbers['mentions'] < $workspace->trend_minimum || isset($existing[$theme][$date])) {
                    continue;
                }
                $trend = Trend::forWeek($counts, $theme, $week);
                if ($trend->rises($workspace->trend_factor)) {
                    Alert::query()->create([
                        'theme_id' => $theme,
                        'week_start' => $date,
                        'figures' => [
                            'mentions' => $numbers['mentions'],
                            'comments' => $numbers['comments'],
                            'share' => $numbers['share'],
                            'factor' => (float) $workspace->trend_factor,
                            'minimum' => $workspace->trend_minimum,
                        ] + $trend->figures(),
                    ]);
                    $stored++;
                }
            }
        }

        return $stored;
    }
}
