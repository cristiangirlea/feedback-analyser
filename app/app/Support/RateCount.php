<?php

namespace App\Support;

/**
 * One counter as a reservation left it, with the end of its window by the database's clock.
 */
final readonly class RateCount
{
    public function __construct(
        public int $hits,
        public int $maxAttempts,
        public int $resetsAtMicroseconds,
    ) {}

    public function remaining(): int
    {
        return max(0, $this->maxAttempts - $this->hits);
    }

    public function isFull(): bool
    {
        return $this->hits >= $this->maxAttempts;
    }

    // Rounded up, so a client that waits until then finds the window ended.
    public function resetsAt(): int
    {
        return intdiv($this->resetsAtMicroseconds + 999_999, 1_000_000);
    }

    // Seconds from the given moment on the database's clock, read when the answer is built; never this host's clock.
    public function retryAfter(int $nowMicroseconds): int
    {
        return max(0, intdiv($this->resetsAtMicroseconds - $nowMicroseconds + 999_999, 1_000_000));
    }
}
