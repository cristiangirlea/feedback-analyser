<?php

declare(strict_types=1);

namespace Citable\Retrieval;

/** Why a search returned what it returned. */
enum Outcome: string
{
    /** At least one row scored at or above the floor. */
    case Hits = 'hits';

    /** Nothing was left to search for once stop words and very common terms were dropped. */
    case EmptyQuery = 'empty_query';

    /** No row in the scope matched any term. */
    case NoMatch = 'no_match';

    /** Rows matched, and the floor refused all of them. */
    case BelowFloor = 'below_floor';
}
