<?php

declare(strict_types=1);

namespace Citable\Retrieval\Rerank;

use Closure;
use Throwable;

/**
 * A reranker for a host's own tests: scores given in advance, and a delay, a failure or a whole
 * answer that can be scripted. It calls no model. It keeps every call it was given, so a test can
 * read what reached the reranker; keep it out of production, since that includes the texts.
 */
final class ScriptedReranker implements Reranker
{
    /** @var list<array{query: string, candidates: list<Candidate>, budget: int}> */
    private array $calls = [];

    /**
     * @param  array<int|string, float>  $scores  the score of each candidate by key
     * @param  float|null  $otherwise  the score of a candidate missing from $scores; null leaves it unscored
     * @param  int  $delayMilliseconds  how long each call waits before it answers, whatever the budget
     * @param  Throwable|null  $failure  thrown by each call after the delay, instead of an answer
     * @param  (Closure(string, list<Candidate>, int): RerankAnswer)|null  $answer  the whole answer, instead of the scores
     */
    public function __construct(
        private readonly array $scores = [],
        private readonly ?float $otherwise = 0.0,
        private readonly string $name = 'scripted-reranker@1',
        private readonly int $delayMilliseconds = 0,
        private readonly ?Throwable $failure = null,
        private readonly ?Closure $answer = null,
    ) {}

    public function rerank(#[\SensitiveParameter] string $query, #[\SensitiveParameter] array $candidates, int $budgetMilliseconds): RerankAnswer
    {
        $this->calls[] = ['query' => $query, 'candidates' => $candidates, 'budget' => $budgetMilliseconds];

        if ($this->delayMilliseconds > 0) {
            usleep($this->delayMilliseconds * 1000);
        }
        if ($this->failure !== null) {
            throw $this->failure;
        }
        if ($this->answer !== null) {
            return ($this->answer)($query, $candidates, $budgetMilliseconds);
        }

        $scores = [];
        foreach ($candidates as $candidate) {
            $score = $this->scores[$candidate->key] ?? $this->otherwise;
            if ($score !== null) {
                $scores[] = new RerankScore($candidate->key, $score);
            }
        }

        return new RerankAnswer($this->name, $scores);
    }

    /**
     * Every call so far, in order: the query, the candidates and the budget it was given.
     *
     * @return list<array{query: string, candidates: list<Candidate>, budget: int}>
     */
    public function calls(): array
    {
        return $this->calls;
    }
}
