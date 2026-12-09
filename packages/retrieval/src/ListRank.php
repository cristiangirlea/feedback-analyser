<?php

declare(strict_types=1);

namespace Citable\Retrieval;

/** Where a fused hit stood in one of the lists that were fused: its rank, counted from 1, and its score there. */
final readonly class ListRank
{
    public function __construct(
        public int $rank,
        public float $score,
    ) {}
}
