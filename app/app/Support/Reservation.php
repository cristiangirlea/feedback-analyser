<?php

namespace App\Support;

/**
 * What a reservation decided, and each counter as it left it, by the budgets' indexes.
 */
final readonly class Reservation
{
    /**
     * @param  array<array-key, RateCount>  $counts
     */
    public function __construct(
        public bool $admitted,
        public array $counts,
    ) {}
}
