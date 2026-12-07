<?php

namespace App\Jobs;

use App\Imports\ImportProcessor;
use Illuminate\Support\Facades\Config;
use Throwable;

/**
 * Reads the upload of one import and writes a row per line. The payload is two ids. One run
 * works for a bounded time and then queues the next; a run that crashed is retried and goes on
 * after the last row written.
 */
final class ImportFileJob extends WorkspaceJob
{
    public int $tries = 3;

    // Seconds after which the worker ends a run that hangs; the retry takes it up again.
    public int $timeout;

    public function __construct(?int $workspaceId, public readonly int $importId)
    {
        parent::__construct($workspaceId);

        $this->timeout = Config::integer('imports.job_timeout');
    }

    public function handle(ImportProcessor $processor): void
    {
        $deadline = microtime(true) + Config::integer('imports.job_seconds');

        if ($processor->run($this->importId, $deadline) === ImportProcessor::MORE) {
            self::dispatch($this->workspaceId, $this->importId);
        }
    }

    protected function whenFailed(Throwable $e): void
    {
        app(ImportProcessor::class)->fail($this->importId, ImportProcessor::JOB_FAILED);
    }
}
