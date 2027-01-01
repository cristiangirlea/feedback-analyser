<?php

declare(strict_types=1);

namespace Citable\Retrieval;

/** The vector column belongs to a separate table with zero or more vectors per corpus key. */
interface MultiVectorCorpus extends VectorCorpus
{
    /** The table or view containing vectorColumn(), optionally schema-qualified. */
    public function vectorTable(): string;

    /** The column in that table referencing the corpus's unique key. */
    public function vectorKeyColumn(): string;

    /**
     * Only vectors whose columns equal these values count, for instance one model's. The values
     * are bound in the search's own statement; an empty list takes every vector.
     *
     * @return array<string, int|string>
     */
    public function vectorConstraints(): array;
}
