<?php

namespace App\Masking;

/**
 * The clock a masking run measures its time by: the run's limits, the waits for the bridge and
 * the pauses between retries. Resolved from the container, so a test can put its own in.
 */
class MaskingClock
{
    // Seconds since the epoch, to the microsecond.
    public function now(): float
    {
        return microtime(true);
    }

    public function sleep(int $milliseconds): void
    {
        usleep($milliseconds * 1000);
    }
}
