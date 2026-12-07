<?php

declare(strict_types=1);

namespace Citable\Retrieval;

/** One returned row: its key, its score and an excerpt of its stored text. */
final readonly class Hit
{
    public function __construct(
        public int|string $key,
        public float $score,
        public string $excerpt,
    ) {}
}
