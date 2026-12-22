<?php

namespace App\Jobs;

use App\Embedding\EmbeddingLease;
use App\Embedding\EmbeddingProcessor;
use App\Embedding\EmbeddingQueue;
use App\Embedding\EmbeddingSettings;
use App\Masking\MaskingClock;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Config;

/**
 * Embeds the pending texts of one workspace, a batch at a time. The payload is the workspace id.
 * One run works for a bounded time and queues the next; a run that stored nothing, or a bridge
 * that is out of reach, full or failing, queues the next with a delay. A pause that needs a
 * maintainer (no bridge settings, no model manifest, a re-embed) queues nothing: the scheduled
 * resume tries again once it ends.
 */
final class EmbedWorkspaceJob extends WorkspaceJob implements ShouldBeUniqueUntilProcessing
{
    public int $tries = 3;

    // Seconds after which the worker ends a run that hangs; the retry takes it up again.
    public int $timeout;

    public function __construct(?int $workspaceId)
    {
        parent::__construct($workspaceId);

        $this->timeout = Config::integer('embedding.job_timeout');
    }

    public function uniqueId(): string
    {
        return (string) $this->workspaceId;
    }

    // A little over the job's delay, a run and the longest pause a queued run waits out; the lease keeps a second run out.
    public function uniqueFor(): int
    {
        return (is_int($this->delay) ? max(0, $this->delay) : 0) + Config::integer('embedding.job_timeout') + max(300, Config::integer('masking.pause_seconds')) + EmbeddingLease::MARGIN_SECONDS;
    }

    public function handle(EmbeddingProcessor $processor): void
    {
        if ($this->workspaceId === null) {
            return;
        }

        // Started: from now the queue holds no job of this workspace, and the next may be queued.
        EmbeddingQueue::started($this->workspaceId);
        $started = app(MaskingClock::class)->now();
        [$outcome, $delay] = $processor->run($this->workspaceId, $started + Config::integer('embedding.job_seconds'), $started + max(1, $this->timeout - EmbeddingSettings::END_MARGIN_SECONDS));

        // The synchronous queue would run the next one inside this one; there the scheduled resume goes on.
        if ($this->job instanceof SyncJob) {
            return;
        }

        // Only a run that stored vectors ends with more; the processor turns one that stored nothing into a pause.
        if ($outcome === EmbeddingProcessor::MORE) {
            EmbeddingQueue::dispatch($this->workspaceId);
        } elseif ($outcome === EmbeddingProcessor::PAUSED) {
            EmbeddingQueue::dispatch($this->workspaceId, max(1, $delay));
        }
    }
}
