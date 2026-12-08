<?php

namespace App\Jobs;

use App\Imports\ImportLifecycle;
use App\Imports\ImportProcessor;
use App\Masking\MaskingProcessor;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Config;
use Throwable;

/**
 * Masks the pending rows of one parsed import. The payload is two ids: the rows are read from
 * the upload by line number. One run works for a bounded time and queues the next; when the
 * bridge is out of reach or full, the next run is queued with a delay instead.
 */
final class MaskImportJob extends WorkspaceJob
{
    public int $tries = 3;

    // Seconds after which the worker ends a run that hangs; the retry takes it up again.
    public int $timeout;

    public function __construct(?int $workspaceId, public readonly int $importId)
    {
        parent::__construct($workspaceId);

        $this->timeout = Config::integer('masking.job_timeout');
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

        if ($outcome === MaskingProcessor::MORE) {
            self::dispatch($this->workspaceId, $this->importId);
        } elseif ($outcome === MaskingProcessor::PAUSED && ! $this->job instanceof SyncJob) {
            // The synchronous queue ignores a delay and would run the next one at once, for ever; there the import waits.
            self::dispatch($this->workspaceId, $this->importId)->delay(max(1, $delay));
        }
    }

    protected function whenFailed(Throwable $e): void
    {
        app(ImportLifecycle::class)->fail($this->importId, ImportProcessor::JOB_FAILED);
    }
}
