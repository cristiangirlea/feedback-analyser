<?php

namespace App\Jobs;

use App\Masking\MaskingClock;
use App\Masking\MaskingLease;
use App\Masking\MaskingProcessor;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Config;

/**
 * Masks the pending rows of one parsed import. The payload is two ids: the rows are read from
 * the upload by line number. One run works for a bounded time and queues the next; when the
 * bridge is out of reach, full or failing, the next run is queued with a delay instead. At most
 * one run of an import waits in the queue and one works on it (MaskingLease); the scheduled
 * resume queues one when none does. A run that fails for good fails the import itself, under the
 * lease; the queue's failure hook holds no lease and writes nothing, and a run that died without
 * a word is taken up by the resume and, in the end, the stall rule.
 */
final class MaskImportJob extends WorkspaceJob implements ShouldBeUniqueUntilProcessing
{
    // The payload key the import's id travels under, for the resume to find a waiting run by.
    public const string IMPORT_KEY = 'importId';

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

    // A little over a run and the longest pause a queued run waits out; the lease keeps a second run out, and a lost run's lock holds the resume back only this long.
    public function uniqueFor(): int
    {
        return Config::integer('masking.job_timeout') + self::longestPause() + MaskingLease::MARGIN_SECONDS;
    }

    // A pause is the bridge's Retry-After, at most 300 seconds, or MASK_PAUSE_SECONDS.
    private static function longestPause(): int
    {
        return max(300, Config::integer('masking.pause_seconds'));
    }

    // The synchronous queue never tries a job again, so its one attempt is the last.
    private function lastAttempt(): bool
    {
        return $this->job instanceof SyncJob || $this->attempts() >= ($this->job?->maxTries() ?? $this->tries);
    }

    public function handle(MaskingProcessor $processor): void
    {
        $started = app(MaskingClock::class)->now();
        // Every wait for the bridge ends a few seconds before the worker would end the run.
        [$outcome, $delay] = $processor->run(
            $this->importId,
            $started + Config::integer('masking.job_seconds'),
            $started + max(1, $this->timeout - 3),
            $this->lastAttempt(),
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
}
