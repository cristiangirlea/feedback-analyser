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
            $vectorList = VectorSearch::read($connection->select($vectorSql, $vectorBindings));
        } else {
            [$keywordSql, $keywordBindings] = (new KeywordSearch)->statement($corpus, $scope, $keyword, $words, $fusion->candidates);
            $sql = <<<SQL
                WITH keyword_list AS MATERIALIZED (
                    {$keywordSql}
                ),
                vector_list AS MATERIALIZED (
                    {$vectorSql}
                )
                SELECT 'keyword' AS list, live_terms, common_terms, candidates, key, score, excerpt, rank FROM keyword_list
                UNION ALL
                SELECT 'vector' AS list, NULL, NULL, candidates, key, score, excerpt, rank FROM vector_list
                SQL;
            $rows = $connection->select($sql, [...$keywordBindings, ...$vectorBindings]);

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
     * sum comes first, and equal sums go by key.
     *
     * @param  array<string, list<Hit>>  $lists  list name to its hits in rank order
     * @return list<Hit>
     */
    public static function fuse(FusionVersion $fusion, array $lists, int $limit): array
    {
        /** @var array<array-key, array{key: int|string, score: float, excerpt: string, lists: array<string, ListRank>}> $fused */
        $fused = [];
        foreach ($lists as $name => $hits) {
            foreach (array_slice($hits, 0, $fusion->candidates) as $position => $hit) {
                $rank = $position + 1;
                // Keyed by type and value, so a key 1 and a key '1' never merge.
                $slot = get_debug_type($hit->key).':'.$hit->key;
                $fused[$slot] ??= ['key' => $hit->key, 'score' => 0.0, 'excerpt' => $hit->excerpt, 'lists' => []];
                $fused[$slot]['score'] += 1.0 / ($fusion->k + $rank);
                $fused[$slot]['lists'][$name] = new ListRank($rank, $hit->score);
            }
        }

        $entries = array_values($fused);
        usort($entries, static function (array $a, array $b): int {
            $order = $b['score'] <=> $a['score'];

            return $order !== 0 ? $order : self::compareKeys($a['key'], $b['key']);
        });

        return array_map(
            static fn (array $entry): Hit => new Hit($entry['key'], $entry['score'], $entry['excerpt'], $entry['lists']),
            array_slice($entries, 0, $limit),
        );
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
