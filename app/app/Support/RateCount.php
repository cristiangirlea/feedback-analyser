<?php

namespace App\Support;

/**
 * One key's count right after a hit, as the statement that made it returned it.
 */
final readonly class RateCount
{
    public function __construct(
        public int $hits,
        public int $resetsAt,
        public int $countedAt,
    ) {}

    public function remaining(int $maxAttempts): int
    {
        return max(0, $maxAttempts - $this->hits);
    }

    public function isOver(int $maxAttempts): bool
    {
        return $this->hits > $maxAttempts;
    }

    public function retryAfter(): int
    {
        return max(0, $this->resetsAt - $this->countedAt);
    }
}
