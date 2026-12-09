<?php

declare(strict_types=1);

namespace Citable\Retrieval\Ranking;

/** How a vector ranking version measures closeness. */
enum Distance: string
{
    /** pgvector's cosine distance; a row's similarity is 1 minus it. */
    case Cosine = 'cosine';
}
