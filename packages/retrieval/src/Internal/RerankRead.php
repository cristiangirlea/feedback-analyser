<?php

declare(strict_types=1);

namespace Citable\Retrieval\Internal;

use Citable\Retrieval\Hit;
use Citable\Retrieval\Outcome;
use Citable\Retrieval\Rerank\Candidate;

/**
 * What the read of a search with rerank hands to the reranker and the record: the candidates, the
 * caller's own statement timeout to give back, and the statements' time so far.
 *
 * @internal
 */
final readonly class RerankRead
{
    /**
     * @param  array<string, array{int, Hit}>  $ranked  slot to fused rank and hit
     * @param  list<Candidate>  $candidates  in fused order
     * @param  int  $spentNanoseconds  of the statements' budget
     */
    public function __construct(
        public Outcome $outcome,
        public array $ranked,
        #[\SensitiveParameter]
        public array $candidates,
        public ?string $outerTimeout,
        public int $spentNanoseconds,
    ) {}
}
