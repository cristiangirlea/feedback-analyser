<?php

declare(strict_types=1);

namespace Citable\Retrieval\Rerank;

/**
 * What a reranker answers: its own name and version as one string, kept in the search record,
 * and one score per candidate. The package checks it before it keeps anything of it.
 */
final readonly class RerankAnswer
{
    /**
     * @param  string  $reranker  a name and a version or hash as one string, as a vector version names its model
     * @param  list<RerankScore>  $scores  one per candidate, in any order
     */
    public function __construct(
        public string $reranker,
        public array $scores,
    ) {}
}
