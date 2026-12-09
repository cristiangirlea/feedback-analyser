<?php

declare(strict_types=1);

namespace Citable\Retrieval\Internal;

use Citable\Retrieval\Hit;
use Citable\Retrieval\ListRank;
use Citable\Retrieval\Mode;
use Citable\Retrieval\Outcome;
use Citable\Retrieval\Ranking\FusionVersion;
use Citable\Retrieval\Ranking\RankingVersion;
use Citable\Retrieval\Ranking\VectorRankingVersion;
use Illuminate\Database\ConnectionInterface;
use UnexpectedValueException;

/**
 * The fused mode: the keyword and the vector list, each cut by its own floor, read in one
 * statement so both see one snapshot, then merged by reciprocal rank fusion.
 *
 * @internal
 */
final class FusedSearch
{
    /**
     * @return array{list<Hit>, Outcome}
     */
    public function run(
        ConnectionInterface $connection,
        CorpusShape $corpus,
        ScopeClause $scope,
        FusionVersion $fusion,
        RankingVersion $keyword,
        VectorRankingVersion $vector,
        string $query,
        VectorQuery $queryVector,
        int $limit,
    ): array {
        [$vectorSql, $vectorBindings] = (new VectorSearch)->statement($connection, $corpus, $scope, $vector, $queryVector, $fusion->candidates);

        $words = KeywordSearch::words($keyword, $query);
        if ($words === []) {
            $keywordList = [[], Outcome::EmptyQuery];
            $vectorList = VectorSearch::read($connection->select($vectorSql, $vectorBindings, false));
        } else {
            [$keywordSql, $keywordBindings] = (new KeywordSearch)->statement($corpus, $scope, $keyword, $words, $fusion->candidates);
            // Derived tables, not sibling common tables, so no name of ours can shadow the corpus table.
            $sql = <<<SQL
                SELECT 'keyword' AS list, keyword_rows.live_terms, keyword_rows.common_terms, keyword_rows.candidates,
                    keyword_rows.key, keyword_rows.score, keyword_rows.excerpt, keyword_rows.rank
                FROM (
                    {$keywordSql}
                ) AS keyword_rows
                UNION ALL
                SELECT 'vector' AS list, NULL, NULL, vector_rows.candidates,
                    vector_rows.key, vector_rows.score, vector_rows.excerpt, vector_rows.rank
                FROM (
                    {$vectorSql}
                ) AS vector_rows
                SQL;
            // On the write connection, inside the search's transaction and time limit.
            $rows = $connection->select($sql, [...$keywordBindings, ...$vectorBindings], false);

            $byList = ['keyword' => [], 'vector' => []];
            foreach ($rows as $row) {
                $values = Row::values($row);
                $list = $values['list'] ?? null;
                if ($list === 'keyword' || $list === 'vector') {
                    $byList[$list][] = $values;
                }
            }
            $keywordList = KeywordSearch::read($byList['keyword']);
            $vectorList = VectorSearch::read($byList['vector']);
        }

        $hits = self::fuse($fusion, [Mode::Keyword->value => $keywordList[0], Mode::Vector->value => $vectorList[0]], $limit);

        return [$hits, self::outcome($hits, $keywordList[1], $vectorList[1])];
    }

    /**
     * Sums 1 / (k + rank) over the lists in the order given, ranks counted from 1; the highest
     * sum comes first, and equal sums go by key. The order compares the sums as exact fractions,
     * so two equal sums are equal even where their doubles differ in the last bit.
     *
     * @param  array<string, list<Hit>>  $lists  list name to its hits in rank order
     * @return list<Hit>
     */
    public static function fuse(FusionVersion $fusion, array $lists, int $limit): array
    {
        /** @var array<array-key, array{key: int|string, score: float, numerator: int, denominator: int, excerpt: string, lists: array<string, ListRank>}> $fused */
        $fused = [];
        foreach ($lists as $name => $hits) {
            foreach (array_slice($hits, 0, $fusion->candidates) as $position => $hit) {
                $rank = $position + 1;
                // Keyed by type and value, so a key 1 and a key '1' never merge.
                $slot = get_debug_type($hit->key).':'.$hit->key;
                $fused[$slot] ??= ['key' => $hit->key, 'score' => 0.0, 'numerator' => 0, 'denominator' => 1, 'excerpt' => $hit->excerpt, 'lists' => []];
                $fused[$slot]['score'] += 1.0 / ($fusion->k + $rank);
                // a/b + 1/d = (a*d + b) / (b*d), reduced so the next step stays small.
                $numerator = self::product($fused[$slot]['numerator'], $fusion->k + $rank) + $fused[$slot]['denominator'];
                $denominator = self::product($fused[$slot]['denominator'], $fusion->k + $rank);
                $divisor = self::gcd($numerator, $denominator);
                $fused[$slot]['numerator'] = intdiv($numerator, $divisor);
                $fused[$slot]['denominator'] = intdiv($denominator, $divisor);
                $fused[$slot]['lists'][$name] = new ListRank($rank, $hit->score);
            }
        }

        $entries = array_values($fused);
        usort($entries, static function (array $a, array $b): int {
            // a/b against c/d by a*d against c*b, all positive.
            $order = self::product($b['numerator'], $a['denominator']) <=> self::product($a['numerator'], $b['denominator']);

            return $order !== 0 ? $order : self::compareKeys($a['key'], $b['key']);
        });

        return array_map(
            static fn (array $entry): Hit => new Hit($entry['key'], $entry['score'], $entry['excerpt'], $entry['lists']),
            array_slice($entries, 0, $limit),
        );
    }

    // Both factors are never negative; a product past the integers would be a rounded float, no longer exact.
    private static function product(int $a, int $b): int
    {
        if ($a > 0 && $b > intdiv(PHP_INT_MAX, $a)) {
            throw new UnexpectedValueException('A fused score is too large to compare exactly.');
        }

        return $a * $b;
    }

    private static function gcd(int $a, int $b): int
    {
        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }

        return $a;
    }

    // Integers by value, text byte by byte, so the order never depends on a locale.
    private static function compareKeys(int|string $a, int|string $b): int
    {
        if (is_int($a) && is_int($b)) {
            return $a <=> $b;
        }

        return strcmp((string) $a, (string) $b);
    }

    /**
     * @param  list<Hit>  $hits
     */
    private static function outcome(array $hits, Outcome $keyword, Outcome $vector): Outcome
    {
        return match (true) {
            $hits !== [] && $keyword === Outcome::EmptyQuery => Outcome::EmptyQueryVectorHits,
            $hits !== [] => Outcome::Hits,
            $keyword === Outcome::BelowFloor || $vector === Outcome::BelowFloor => Outcome::BelowFloor,
            $keyword === Outcome::EmptyQuery => Outcome::EmptyQuery,
            default => Outcome::NoMatch,
        };
    }
}
