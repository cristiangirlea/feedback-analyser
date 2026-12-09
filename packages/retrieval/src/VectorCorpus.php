<?php

declare(strict_types=1);

namespace Citable\Retrieval;

/**
 * A corpus whose rows also carry a pgvector column, so it can be searched in the vector and
 * fused modes. A corpus that is not one is refused for those modes.
 */
interface VectorCorpus extends Corpus
{
    /** The vector column, which the host fills with vectors from one model; rows where it is null are never found by a vector. */
    public function vectorColumn(): string;

    /** The number of dimensions of every vector in that column. */
    public function vectorDimensions(): int;
}
