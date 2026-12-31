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
}
