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
     * @return array{list<Hit>, Outcome, string|null, int} the hits, the outcome, the reranker's name when it ran, and the nanoseconds it took
     */
    public function run(
        ConnectionInterface $connection,
        CorpusShape $corpus,
        ScopeClause $scope,
        FusionVersion $fusion,
        RankingVersion $keyword,
        VectorRankingVersion $vector,
        #[\SensitiveParameter] string $query,
        #[\SensitiveParameter] VectorQuery $queryVector,
        int $limit,
        Reranker $reranker,
        int $budgetMilliseconds,
    ): array {
        [$fused, $outcome] = (new FusedSearch)->run($connection, $corpus, $scope, $fusion, $keyword, $vector, $query, $queryVector, $fusion->candidates);
        if ($fused === []) {
            return [[], $outcome, null, 0];
        }

        $texts = self::texts($connection, $corpus, $scope, $fused);
        /** @var array<string, array{int, Hit}> $ranked slot to fused rank and hit */
        $ranked = [];
        $candidates = [];
        foreach ($fused as $position => $hit) {
            $slot = self::slot($hit->key);
            // A row removed since the fused statement read it is no longer a candidate.
            if (isset($texts[$slot])) {
                $ranked[$slot] = [$position + 1, $hit];
                $candidates[] = new Candidate($hit->key, $texts[$slot]);
            }
        }
        if ($candidates === []) {
            return [[], Outcome::NoMatch, null, 0];
        }

        $started = hrtime(true);
        $answer = self::ask($reranker, $query, $candidates, $budgetMilliseconds);
        $elapsed = hrtime(true) - $started;
        if ($elapsed > $budgetMilliseconds * 1_000_000) {
            throw new RerankFailed(RerankFailed::TIMED_OUT);
        }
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

        return [$hits, $outcome, $answer->reranker, $elapsed];
    }

    /**
     * @param  list<Candidate>  $candidates
     */
    private static function ask(Reranker $reranker, #[\SensitiveParameter] string $query, #[\SensitiveParameter] array $candidates, int $budgetMilliseconds): RerankAnswer
    {
        try {
            return $reranker->rerank($query, $candidates, $budgetMilliseconds);
        } catch (RerankFailed $e) {
            throw $e;
        } catch (Throwable) {
            // Not attached: the reranker's own message and trace can hold the texts.
        }

        throw new RerankFailed(RerankFailed::FAILED);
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
            $slot = self::slot($score->key);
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

    /**
     * The text column of each candidate, read inside the same scope as the search.
     *
     * @param  non-empty-list<Hit>  $fused
     * @return array<string, string> slot to text
     */
    private static function texts(ConnectionInterface $connection, CorpusShape $corpus, ScopeClause $scope, #[\SensitiveParameter] array $fused): array
    {
        $keys = array_map(static fn (Hit $hit): int|string => $hit->key, $fused);
        $placeholders = implode(', ', array_fill(0, count($keys), '?'));
        $sql = "SELECT d.{$corpus->key} AS key, coalesce(d.{$corpus->text}, '') AS text FROM {$corpus->table} AS d"
            ." WHERE ({$scope->sql}) AND d.{$corpus->key} IN ({$placeholders})";

        // On the write connection, inside the search's transaction and time limit.
        $texts = [];
        foreach ($connection->select($sql, [...$scope->bindings, ...$keys], false) as $row) {
            $values = Row::values($row);
            $key = $values['key'] ?? null;
            $text = $values['text'] ?? null;
            if ((is_int($key) || is_string($key)) && is_string($text)) {
                $texts[self::slot($key)] = $text;
            }
        }

        return $texts;
    }

    // Keyed by type and value, so a key 1 and a key '1' are never the same candidate.
    private static function slot(int|string $key): string
    {
        return get_debug_type($key).':'.$key;
    }
}
