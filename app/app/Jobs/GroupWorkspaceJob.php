<?php

namespace App\Jobs;

use App\Analyst\AnalystCalls;
use App\Masking\MaskingClock;
use App\Themes\GroupingProcessor;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Config;

/**
 * Places the segments of one workspace in themes through the analyst: `assign` offers new
 * segments to the existing themes, `group` (the scheduled run) groups the unassigned ones. The
 * payload holds the workspace id, the mode and, for a pass of `group` that goes on in another
 * run, the last segment it offered and its first analysis run: ids only. A run works for a
 * bounded time and queues the next; a busy, unreachable or slow analyst, or data that changed
 * under a run, queues it with a delay. Any other failure queues nothing: the schedule tries again.
 */
final class GroupWorkspaceJob extends WorkspaceJob implements ShouldBeUniqueUntilProcessing
{
    // Seconds a job waits after the analyst was busy, out of reach or slow.
    public const int RETRY_SECONDS = 60;

    public int $tries = 3;

    public int $timeout;

    public function __construct(?int $workspaceId, public readonly string $mode = GroupingProcessor::ASSIGN, public readonly int $after = 0, public readonly ?int $passStart = null)
    {
        parent::__construct($workspaceId);

        $this->timeout = Config::integer('themes.job_timeout');
    }

    public function uniqueId(): string
    {
        return $this->workspaceId.'-'.$this->mode;
    }

    public function uniqueFor(): int
    {
        return (is_int($this->delay) ? max(0, $this->delay) : 0) + Config::integer('themes.job_timeout') + self::RETRY_SECONDS;
    }

    public function handle(GroupingProcessor $processor): void
    {
        if ($this->workspaceId === null || ! array_key_exists($this->mode, GroupingProcessor::KINDS)) {
            return;
        }

        $started = app(MaskingClock::class)->now();
        [$outcome, $reason, $after, $passStart] = $processor->run($this->workspaceId, $this->mode, $started + Config::integer('themes.job_seconds'), $started + max(1, $this->timeout - 3), $this->after, $this->passStart);

        // The synchronous queue would run the next one inside this one; there the schedule goes on.
        if ($this->job instanceof SyncJob) {
            return;
        }

        if ($outcome === GroupingProcessor::MORE) {
            dispatch(new self($this->workspaceId, $this->mode, $after, $passStart));
        } elseif ($outcome === GroupingProcessor::FAILED && in_array($reason, [AnalystCalls::BUSY, AnalystCalls::UNREACHABLE, AnalystCalls::SLOW, GroupingProcessor::CHANGED], true)) {
            dispatch((new self($this->workspaceId, $this->mode, $after, $passStart))->delay(self::RETRY_SECONDS));
        }
    }
}
