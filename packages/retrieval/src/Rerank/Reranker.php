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
     * One score per candidate, higher is better. It must stop once the budget is spent: the
     * package cannot interrupt the call, and an answer or failure that comes later is TIMED_OUT.
     * To fail, throw; a RerankFailed keeps its reason in a new exception of the package's,
     * anything else becomes RerankFailed::FAILED without its message.
     *
     * @param  string  $query  the request's words, as the caller gave them
     * @param  list<Candidate>  $candidates  in fused order, best first
     * @param  int  $budgetMilliseconds  the time the rerank step may take
     */
    public function rerank(#[\SensitiveParameter] string $query, #[\SensitiveParameter] array $candidates, int $budgetMilliseconds): RerankAnswer;
}
