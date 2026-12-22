<?php

declare(strict_types=1);

namespace Citable\Retrieval\Internal;

use Citable\Retrieval\Exceptions\RerankFailed;
use Citable\Retrieval\Hit;
use Citable\Retrieval\ListRank;
use Citable\Retrieval\Outcome;
use Citable\Retrieval\Ranking\FusionVersion;
use Citable\Retrieval\Ranking\RankingVersion;
use Citable\Retrieval\Ranking\VectorRankingVersion;
use Citable\Retrieval\Rerank\Candidate;
use Citable\Retrieval\Rerank\RerankAnswer;
use Citable\Retrieval\Rerank\Reranker;
use Citable\Retrieval\Rerank\RerankScore;
use Illuminate\Database\ConnectionInterface;
use Throwable;
use UnexpectedValueException;

/**
 * The fused mode with rerank: the fused list cut to the fusion version's candidates, their text
 * read inside the scope, scored by the host's reranker within its budget, and the request's
 * limit kept by that score, then by fused rank, then by key.
 *
 * @internal
 */
final class RerankedSearch
{
    /** The longest reranker name the record keeps. */
    public const int MAX_NAME_LENGTH = 255;

    /** The list name under which a hit keeps its fused rank and score. */
    public const string FUSED_LIST = 'fused';

    /**
     * The fused candidates and their text, read by one statement so the text the reranker scores
     * is the text the result returns. Runs inside the search's transaction; the reranker does not.
     *
     * @return array{Outcome, array<string, array{int, Hit}>, list<Candidate>} the outcome, slot to fused rank and hit, and the candidates in fused order
     */
    public function candidates(
        ConnectionInterface $connection,
        CorpusShape $corpus,
        ScopeClause $scope,
        FusionVersion $fusion,
        RankingVersion $keyword,
        VectorRankingVersion $vector,
        #[\SensitiveParameter] string $query,
        #[\SensitiveParameter] VectorQuery $queryVector,
    ): array {
        [$fused, $outcome, $texts] = (new FusedSearch)->run($connection, $corpus, $scope, $fusion, $keyword, $vector, $query, $queryVector, $fusion->candidates, withText: true);

        $ranked = [];
        $candidates = [];
        foreach ($fused as $position => $hit) {
            $slot = FusedSearch::slot($hit->key);
            // Read by the statement that listed the row, so a listed row always has its text.
            $text = $texts[$slot] ?? throw new UnexpectedValueException('A fused row came back without its text.');
            $ranked[$slot] = [$position + 1, $hit];
            $candidates[] = new Candidate($hit->key, $text);
        }

        return [$outcome, $ranked, $candidates];
    }

    /**
     * Scores the candidates and keeps the limit by that score, then by fused rank, then by key.
     *
     * @param  array<string, array{int, Hit}>  $ranked
     * @param  list<Candidate>  $candidates
     * @return array{list<Hit>, string|null} the hits and the reranker's name when it ran
     */
    public function rank(
        #[\SensitiveParameter] string $query,
        #[\SensitiveParameter] array $ranked,
        #[\SensitiveParameter] array $candidates,
        int $limit,
        Reranker $reranker,
        int $budgetMilliseconds,
    ): array {
        if ($candidates === []) {
            return [[], null];
        }

        $answer = self::ask($reranker, $query, $candidates, $budgetMilliseconds);
        $scores = self::checked($answer, $ranked);

        $entries = [];
        foreach ($ranked as $slot => [$rank, $hit]) {
            $entries[] = [$scores[$slot], $rank, $hit];
        }
        usort($entries, static function (array $a, array $b): int {
            return ($b[0] <=> $a[0]) ?: ($a[1] <=> $b[1]) ?: FusedSearch::compareKeys($a[2]->key, $b[2]->key);
        });

        $hits = array_map(
            static fn (array $entry): Hit => new Hit($entry[2]->key, $entry[0], $entry[2]->excerpt, [...$entry[2]->lists, self::FUSED_LIST => new ListRank($entry[1], $entry[2]->score)]),
            array_slice($entries, 0, $limit),
        );

        return [$hits, $answer->reranker];
    }

    /**
     * The reranker's answer within the budget. A failure is a new RerankFailed built from a
     * reason alone: the reranker's own exception, also a RerankFailed, has a trace that can hold
     * the texts. Any failure after the budget has passed is TIMED_OUT.
     *
     * @param  list<Candidate>  $candidates
     */
    private static function ask(Reranker $reranker, #[\SensitiveParameter] string $query, #[\SensitiveParameter] array $candidates, int $budgetMilliseconds): RerankAnswer
    {
        $answer = null;
        $reason = null;
        $started = hrtime(true);
        try {
            $answer = $reranker->rerank($query, $candidates, $budgetMilliseconds);
        } catch (RerankFailed $e) {
            $reason = $e->reason;
        } catch (Throwable) {
            $reason = RerankFailed::FAILED;
        }

        if (hrtime(true) - $started > $budgetMilliseconds * 1_000_000) {
            throw new RerankFailed(RerankFailed::TIMED_OUT);
        }
        if ($answer === null) {
            throw new RerankFailed($reason ?? RerankFailed::FAILED);
        }

        return $answer;
    }

    /**
     * Exactly one finite score per candidate, under a name the record can keep; anything else
     * fails the search and nothing of the answer is kept.
     *
     * @param  array<string, array{int, Hit}>  $ranked
     * @return array<string, float> slot to score
     */
    private static function checked(RerankAnswer $answer, #[\SensitiveParameter] array $ranked): array
    {
        $name = $answer->reranker;
        if ($name === '' || ! Text::storable($name) || preg_match('/\p{Cc}/u', $name) === 1 || mb_strlen($name, 'UTF-8') > self::MAX_NAME_LENGTH) {
            throw new RerankFailed(RerankFailed::INVALID_NAME);
        }
        // A host without static analysis can put anything in the list.
        $list = $answer->scores;
        if (! array_is_list($list)) {
            throw new RerankFailed(RerankFailed::MALFORMED);
        }

        $scores = [];
        foreach ($list as $score) {
            if (! $score instanceof RerankScore) {
                throw new RerankFailed(RerankFailed::MALFORMED);
            }
            $slot = FusedSearch::slot($score->key);
            if (! isset($ranked[$slot])) {
                throw new RerankFailed(RerankFailed::UNKNOWN_KEY);
            }
            if (isset($scores[$slot])) {
                throw new RerankFailed(RerankFailed::REPEATED_KEY);
            }
            if (! is_finite($score->score)) {
                throw new RerankFailed(RerankFailed::NOT_FINITE);
            }
            $scores[$slot] = $score->score;
        }
        if (count($scores) !== count($ranked)) {
            throw new RerankFailed(RerankFailed::WRONG_COUNT);
        }

        return $scores;
    }
}
