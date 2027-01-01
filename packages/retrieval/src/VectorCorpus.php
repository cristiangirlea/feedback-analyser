<?php

declare(strict_types=1);

namespace Citable\Retrieval;

/**
 * A corpus with a pgvector column on its rows, or on a separate table for MultiVectorCorpus.
 */
interface VectorCorpus extends Corpus
{
    /** The vector column, which the host fills with vectors from one model; rows where it is null are never found by a vector. */
    public function vectorColumn(): string;

    /** The number of dimensions of every vector in that column. */
    public function vectorDimensions(): int;
}
