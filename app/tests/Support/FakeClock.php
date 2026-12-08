<?php

namespace Tests\Support;

use App\Masking\MaskingClock;

/**
 * A masking clock that a test moves on by hand: the real time plus what the test added. A
 * pause between retries moves it on instead of waiting.
 */
final class FakeClock extends MaskingClock
{
    private float $added = 0.0;

    public function now(): float
    {
        return microtime(true) + $this->added;
    }

    public function sleep(int $milliseconds): void
    {
        $this->advance($milliseconds / 1000);
    }

    public function advance(float $seconds): void
    {
        $this->added += $seconds;
    }
}
