<?php

declare(strict_types=1);

namespace Citable\Retrieval\Rerank;

/**
 * Scores the candidates of a search against its query. The host implements it and binds it in
 * the container; the package calls nothing else and never falls back without it.
 */
interface Reranker
{
    /**
     * One score per candidate, higher is better. It should stop once the budget is spent: an
     * answer that comes later is a failure all the same. To fail, throw; a RerankFailed passes
     * through as it is, anything else becomes RerankFailed::FAILED without its message.
     *
     * @param  string  $query  the request's words, as the caller gave them
     * @param  list<Candidate>  $candidates  in fused order, best first
     * @param  int  $budgetMilliseconds  the time the rerank step may take
     */
    public function rerank(#[\SensitiveParameter] string $query, #[\SensitiveParameter] array $candidates, int $budgetMilliseconds): RerankAnswer;
}
