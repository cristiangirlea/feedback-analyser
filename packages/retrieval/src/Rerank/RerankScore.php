<?php

declare(strict_types=1);

namespace Citable\Retrieval\Rerank;

/** The reranker's score for one candidate, named by its key. */
final readonly class RerankScore
{
    public function __construct(
        public int|string $key,
        public float $score,
    ) {}
}
