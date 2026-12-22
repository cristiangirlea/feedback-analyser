<?php

namespace Tests\Support;

use App\Masking\MaskingClock;
use Closure;

/**
 * A masking clock that reads no real time: it stands where it was made until the test moves it
 * on, and a pause between retries moves it on instead of waiting. So only what a test simulates
 * uses a run's time, however slow the machine. A test may watch every read (`onRead`), and may
 * move the clock on there before the read returns.
 */
final class StillClock extends MaskingClock
{
    /** @var (Closure(self): void)|null */
    public ?Closure $onRead = null;

    private float $at;

    public function __construct()
    {
        $this->at = microtime(true);
    }

    public function now(): float
    {
        if ($this->onRead !== null) {
            ($this->onRead)($this);
        }

        return $this->at;
    }

    public function sleep(int $milliseconds): void
    {
        $this->advance($milliseconds / 1000);
    }

    public function advance(float $seconds): void
    {
        $this->at += $seconds;
    }
}
