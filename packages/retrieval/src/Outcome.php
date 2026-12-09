<?php

declare(strict_types=1);

namespace Citable\Retrieval;

/** Why a search returned what it returned. */
enum Outcome: string
{
    /** At least one row scored at or above the floor; in the fused mode, at least one list had such a row. */
    case Hits = 'hits';

    /** Nothing was left to search for once stop words and very common terms were dropped. */
    case EmptyQuery = 'empty_query';

    /** No row in the scope matched any term, or, for a vector, no row in the scope has a vector. */
    case NoMatch = 'no_match';

    /** Rows matched, and the floor refused all of them. */
    case BelowFloor = 'below_floor';

    /**
     * A fused search had nothing to search for in words once stop words and very common terms
     * were dropped; its hits come from the vector list alone.
     */
    case EmptyQueryVectorHits = 'empty_query_vector_hits';
}
