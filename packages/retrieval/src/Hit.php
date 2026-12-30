<?php

declare(strict_types=1);

namespace Citable\Retrieval;

use JsonSerializable;

/** One returned row: its key, its score and an excerpt of its stored text. */
final readonly class Hit implements JsonSerializable
{
    /**
     * @param  float  $score  the keyword score, the vector similarity, the fused score, or the reranker's score, by mode
     * @param  array<string, ListRank>  $lists  in the fused modes, the list ("keyword", "vector", and "fused" with rerank) to the hit's rank and score there; empty otherwise
     */
    public function __construct(
        public int|string $key,
        public float $score,
        public string $excerpt,
        public array $lists = [],
    ) {}

    /**
     * Key, score and excerpt; the list ranks only on a hit of a fused mode, which always has them.
     *
     * @return array{key: int|string, score: float, excerpt: string, lists?: array<string, ListRank>}
     */
    public function jsonSerialize(): array
    {
        $shape = ['key' => $this->key, 'score' => $this->score, 'excerpt' => $this->excerpt];

        return $this->lists === [] ? $shape : [...$shape, 'lists' => $this->lists];
    }
}
