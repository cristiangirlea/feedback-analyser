<?php

namespace App\Jobs;

use App\Analyst\AnalystCalls;
use App\Masking\MaskingClock;
use App\Models\Workspace;
use App\Support\WorkspaceLocks;
use App\Themes\GroupingProcessor;
use App\Themes\NamingProcessor;
use App\Themes\ThemesSettings;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * Places the segments of one workspace in themes through the analyst: `assign` offers new
 * segments to the existing themes, `group` (the scheduled run) groups the unassigned ones. The
 * payload holds the workspace id, the mode, optional starting ids and whether the schedule sent
 * it. The workspace holds the committed progress of each pass. A run works for a bounded time
 * and queues the next; a busy, unreachable or slow analyst, or data that changed under a run,
 * queues it with a delay. Any other failure queues nothing: the schedule tries again.
 */
final class GroupWorkspaceJob extends WorkspaceJob
{
    // Seconds a job waits after the analyst was busy, out of reach or slow.
    public const int RETRY_SECONDS = 60;

    public int $tries = 3;

    public int $timeout;

    private ?float $deadline = null;

    public function __construct(?int $workspaceId, public readonly string $mode = GroupingProcessor::ASSIGN, public readonly int $after = 0, public readonly ?int $passStart = null, public readonly bool $scheduled = false)
    {
        parent::__construct($workspaceId);

        $this->timeout = Config::integer('themes.job_timeout');
    }

    // The database keeps the row throughout the wait and the run, including worker retries.
    public function queue(Queue $queue, self $job): mixed
    {
        if (! $queue instanceof DatabaseQueue || $job->workspaceId === null) {
            return $queue->push($job);
        }

        return DB::transaction(function () use ($queue, $job) {
            $deadline = $job->deadline ?? app(MaskingClock::class)->now() + $job->timeout;
            $job->deadline = null;
            GroupingProcessor::limit($deadline);
            app(WorkspaceLocks::class)->workspace();
            GroupingProcessor::limit($deadline);
            $waiting = DB::table('jobs')
                ->whereRaw("payload::jsonb ->> 'displayName' = ?", [self::class])
                ->whereRaw("payload::jsonb ->> 'workspaceId' = ?", [(string) $job->workspaceId])
                ->whereRaw("payload::jsonb ->> 'groupingMode' = ?", [$job->mode])
                ->exists();

            if ($waiting) {
                return false;
            }

            return $job->pushTo($queue);
        });
    }

    private function pushTo(Queue $queue): mixed
    {
        return $this->delay === null ? $queue->push($this) : $queue->later($this->delay, $this);
    }

    public function handle(GroupingProcessor $processor): void
    {
        if ($this->workspaceId === null || ! array_key_exists($this->mode, GroupingProcessor::KINDS)) {
            return;
        }

        $started = app(MaskingClock::class)->now();
        $deadline = $started + max(1, $this->timeout - ThemesSettings::END_MARGIN_SECONDS);
        $fresh = $this->scheduled && $this->attempts() === 1;
        [$outcome, $reason] = $processor->run($this->workspaceId, $this->mode, $started + Config::integer('themes.job_seconds'), $deadline, $this->after, $this->passStart, queued: true, scheduled: $fresh);

        $retry = $outcome === GroupingProcessor::FAILED && in_array($reason, [AnalystCalls::BUSY, AnalystCalls::UNREACHABLE, AnalystCalls::SLOW, GroupingProcessor::CHANGED], true);
        DB::transaction(function () use ($outcome, $retry, $deadline) {
            GroupingProcessor::limit($deadline);
            app(WorkspaceLocks::class)->workspace();
            GroupingProcessor::limit($deadline);
            if ($this->mode === GroupingProcessor::GROUP && $outcome !== GroupingProcessor::MORE
                && ! $this->job instanceof SyncJob && NamingProcessor::waiting()->exists()) {
                dispatch(new NameWorkspaceJob($this->workspaceId));
            }
            if ($outcome === GroupingProcessor::DONE) {
                $workspace = Workspace::query()->findOrFail($this->workspaceId);
                $passes = $workspace->theme_passes ?? [];
                $placed = $passes[$this->mode]['placed'] ?? false;
                unset($passes[$this->mode]);
                $workspace->theme_passes = $passes ?: null;
                $workspace->save();
                if ($placed) {
                    TrendWorkspaceJob::dispatchAfterCommit($workspace->id);
                }

                return;
            }

            if (($outcome === GroupingProcessor::FAILED && ! $retry) || $this->job instanceof SyncJob) {
                return;
            }

            // Replace the reserved row atomically, starting the next job with fresh attempts.
            $this->job?->delete();
            $next = new self($this->workspaceId, $this->mode);
            $next->deadline = $deadline;
            dispatch($retry ? $next->delay(self::RETRY_SECONDS) : $next);
        });
    }
}
