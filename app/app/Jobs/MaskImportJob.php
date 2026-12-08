<?php

namespace App\Jobs;

use App\Imports\ImportLifecycle;
use App\Imports\ImportProcessor;
use App\Masking\MaskingProcessor;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Config;
use Throwable;

/**
 * Masks the pending rows of one parsed import. The payload is two ids: the rows are read from
 * the upload by line number. One run works for a bounded time and queues the next; when the
 * bridge is out of reach, full or failing, the next run is queued with a delay instead. At most
 * one run of an import waits in the queue and one works on it (MaskingLease); the scheduled
 * resume queues one when none does.
 */
final class MaskImportJob extends WorkspaceJob implements ShouldBeUniqueUntilProcessing
{
    public int $tries = 3;

    // Seconds after which the worker ends a run that hangs; the retry takes it up again.
    public int $timeout;

    public function __construct(?int $workspaceId, public readonly int $importId)
    {
        parent::__construct($workspaceId);

        $this->timeout = Config::integer('masking.job_timeout');
    }

    public function uniqueId(): string
    {
        return (string) $this->importId;
    }

    // As long as a queued run can usefully wait: an import that does not move for this long fails as stalled.
    public function uniqueFor(): int
    {
        return Config::integer('imports.failed_upload_hours') * 3600 + 2 * Config::integer('masking.job_timeout');
    }

    public function handle(MaskingProcessor $processor): void
    {
        $started = microtime(true);
        // Every wait for the bridge ends a few seconds before the worker would end the run.
        [$outcome, $delay] = $processor->run(
            $this->importId,
            $started + Config::integer('masking.job_seconds'),
            $started + max(1, $this->timeout - 3),
        );

        // The synchronous queue would run the next one inside this one, at once and without end; there the scheduled resume goes on.
        if ($this->job instanceof SyncJob) {
            return;
        }

        if ($outcome === MaskingProcessor::MORE) {
            self::dispatch($this->workspaceId, $this->importId);
        } elseif ($outcome === MaskingProcessor::PAUSED) {
            self::dispatch($this->workspaceId, $this->importId)->delay(max(1, $delay));
        }
    }

    protected function whenFailed(Throwable $e): void
    {
        app(ImportLifecycle::class)->fail($this->importId, ImportProcessor::JOB_FAILED);
    }
}
