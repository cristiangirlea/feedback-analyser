<?php

declare(strict_types=1);

namespace Citable\Retrieval;

/** One returned row: its key, its score and an excerpt of its stored text. */
final readonly class Hit
{
    /**
     * @param  float  $score  the keyword score, the vector similarity, or the fused score, by mode
     * @param  array<string, ListRank>  $lists  in the fused mode, the list ("keyword", "vector") to the hit's rank and score there; empty otherwise
     */
    public function __construct(
        public int|string $key,
        public float $score,
        public string $excerpt,
        public array $lists = [],
    ) {}
}
