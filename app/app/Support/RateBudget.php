<?php

namespace App\Support;

/**
 * One limit a request asks a slot of: its key, how many a window holds and how long a window lasts.
 */
final readonly class RateBudget
{
    public function __construct(
        public string $key,
        public int $maxAttempts,
        public int $decaySeconds,
    ) {}
}
