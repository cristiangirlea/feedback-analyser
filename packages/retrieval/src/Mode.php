<?php

declare(strict_types=1);

namespace Citable\Retrieval;

/** How a search finds its candidates. */
enum Mode: string
{
    /** PostgreSQL full-text search under a keyword ranking version. */
    case Keyword = 'keyword';

    /** The nearest rows to the caller's query vector, under a vector ranking version. */
    case Vector = 'vector';

    /** The keyword and vector lists merged by reciprocal rank fusion, under a fusion version. */
    case Fused = 'fused';

    /** The fused list's candidates scored by the host's reranker, and the best kept by that score. */
    case FusedRerank = 'fused_rerank';
}
