<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Exceptions\RerankFailed;
use Citable\Retrieval\Rerank\Candidate;
use Citable\Retrieval\Rerank\RerankAnswer;
use Citable\Retrieval\Rerank\RerankScore;
use Citable\Retrieval\Rerank\ScriptedReranker;
use PHPUnit\Framework\TestCase;

final class ScriptedRerankerTest extends TestCase
{
    /**
     * @return list<Candidate>
     */
    private static function candidates(): array
    {
        return [new Candidate(1, 'one'), new Candidate('b', 'two'), new Candidate(3, 'three')];
    }

    public function test_it_answers_with_the_scores_given_and_the_default_for_the_rest(): void
    {
        $answer = (new ScriptedReranker([1 => 0.25, 'b' => 0.75], otherwise: 0.5, name: 'scripted@2'))->rerank('q', self::candidates(), 100);

        self::assertEquals(new RerankAnswer('scripted@2', [new RerankScore(1, 0.25), new RerankScore('b', 0.75), new RerankScore(3, 0.5)]), $answer);
    }

    public function test_without_a_default_a_candidate_missing_from_the_scores_is_left_out(): void
    {
        $answer = (new ScriptedReranker([3 => 1.0], otherwise: null))->rerank('q', self::candidates(), 100);

        self::assertEquals([new RerankScore(3, 1.0)], $answer->scores);
    }

    public function test_it_keeps_every_call(): void
    {
        $reranker = new ScriptedReranker;
        $reranker->rerank('first', self::candidates(), 10);
        $reranker->rerank('second', [], 20);

        self::assertSame(['first', 'second'], array_column($reranker->calls(), 'query'));
        self::assertSame([10, 20], array_column($reranker->calls(), 'budget'));
        self::assertEquals(self::candidates(), $reranker->calls()[0]['candidates']);
    }

    public function test_it_waits_the_delay_and_throws_the_failure(): void
    {
        $reranker = new ScriptedReranker(delayMilliseconds: 30, failure: new RerankFailed(RerankFailed::UNREACHABLE));
        $started = hrtime(true);

        try {
            $reranker->rerank('q', self::candidates(), 100);
            self::fail('The scripted failure was not thrown.');
        } catch (RerankFailed $e) {
            self::assertSame(RerankFailed::UNREACHABLE, $e->reason);
        }

        self::assertGreaterThanOrEqual(30_000_000, hrtime(true) - $started);
        self::assertCount(1, $reranker->calls());
    }

    public function test_a_scripted_answer_replaces_the_scores(): void
    {
        $answer = new RerankAnswer('whole@1', [new RerankScore(9, 0.1)]);

        self::assertSame($answer, (new ScriptedReranker([1 => 0.9], answer: static fn (): RerankAnswer => $answer))->rerank('q', self::candidates(), 100));
    }
}
