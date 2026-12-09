<?php

declare(strict_types=1);

namespace Citable\Retrieval\Internal;

use Citable\Retrieval\Hit;
use Citable\Retrieval\Outcome;
use Citable\Retrieval\Ranking\RankingVersion;
use Illuminate\Database\ConnectionInterface;

/**
 * The keyword mode: one statement that reads only rows inside the scope, also for its statistics.
 *
 * @internal
 */
final class KeywordSearch
{
    // Plain text excerpts: no markers, so a host can escape them like any other text.
    private const string EXCERPT_OPTIONS = 'StartSel="", StopSel="", MaxWords=35, MinWords=15, MaxFragments=2, FragmentDelimiter=" ... "';

    /**
     * @return array{list<Hit>, Outcome}
     */
    public function run(
        ConnectionInterface $connection,
        CorpusShape $corpus,
        ScopeClause $scope,
        RankingVersion $version,
        string $query,
        int $limit,
    ): array {
        $words = self::words($version, $query);
        if ($words === []) {
            return [[], Outcome::EmptyQuery];
        }

        [$sql, $bindings] = $this->statement($corpus, $scope, $version, $words, $limit);

        // On the write connection, inside the search's transaction and time limit.
        return self::read($connection->select($sql, $bindings, false));
    }

    /**
     * The words a version reads from a query, at most its term limit.
     *
     * @return list<string>
     */
    public static function words(RankingVersion $version, string $query): array
    {
        return array_slice($version->querySyntax->words($query), 0, $version->maxTerms);
    }

    /**
     * The hits in rank order and the outcome, from the rows of the statement.
     *
     * @param  array<array-key, mixed>  $rows
     * @return array{list<Hit>, Outcome}
     */
    public static function read(array $rows): array
    {
        $liveTerms = 0;
        $commonTerms = 0;
        $candidates = 0;
        $ranked = [];
        foreach ($rows as $row) {
            $values = Row::values($row);
            $liveTerms = Row::int($values['live_terms'] ?? 0);
            $commonTerms = Row::int($values['common_terms'] ?? 0);
            $candidates = Row::int($values['candidates'] ?? 0);
            $hit = Row::hit($values);
            if ($hit !== null) {
                $ranked[] = $hit;
            }
        }

        $hits = Row::inRankOrder($ranked);
        $outcome = match (true) {
            $hits !== [] => Outcome::Hits,
            $candidates > 0 => Outcome::BelowFloor,
            $liveTerms - $commonTerms <= 0 => Outcome::EmptyQuery,
            default => Outcome::NoMatch,
        };

        return [$hits, $outcome];
    }

    /**
     * Each word is a bound value of its own; only checked names and fixed text form the SQL.
     *
     * @param  non-empty-list<string>  $words
     * @return array{string, list<int|string>}
     */
    public function statement(CorpusShape $corpus, ScopeClause $scope, RankingVersion $version, array $words, int $limit): array
    {
        $builder = $version->querySyntax->builder();
        $table = $corpus->table;
        $key = $corpus->key;
        $text = $corpus->text;
        $vector = $corpus->searchVector;
        $where = $scope->sql;
        $wordRows = implode(', ', array_fill(0, count($words), '(CAST(? AS text))'));
        [$admitted, $floor] = $version->admits('score');

        // The sum runs in double precision over inputs in a fixed order, so a plan change cannot move a score.
        $sql = <<<SQL
            WITH terms AS MATERIALIZED (
                SELECT DISTINCT {$builder}(CAST(? AS regconfig), w.word) AS q
                FROM (VALUES {$wordRows}) AS w(word)
            ),
            live AS MATERIALIZED (
                SELECT q FROM terms WHERE numnode(q) > 0
            ),
            total AS MATERIALIZED (
                SELECT count(*)::float8 AS n FROM {$table} AS d WHERE {$where}
            ),
            df AS MATERIALIZED (
                SELECT live.q, (SELECT count(*) FROM {$table} AS d WHERE {$where} AND d.{$vector} @@ live.q)::float8 AS f
                FROM live
            ),
            judged AS MATERIALIZED (
                SELECT df.q, df.f, total.n,
                    (total.n >= CAST(? AS float8) AND df.f > CAST(? AS float8) * total.n) AS common
                FROM df CROSS JOIN total
                WHERE df.f > 0
            ),
            kept AS MATERIALIZED (
                SELECT q, CAST(q AS text) AS term, ln(1 + n / f) / ln(1 + n) AS rarity FROM judged WHERE NOT common
            ),
            combined AS (
                SELECT CAST(string_agg('(' || term || ')', ' | ' ORDER BY term) AS tsquery) AS q FROM kept
            ),
            scored AS MATERIALIZED (
                SELECT d.{$key} AS k,
                    sum(kept.rarity * CAST(ts_rank(
                        ARRAY[CAST(? AS float4), CAST(? AS float4), CAST(? AS float4), CAST(? AS float4)],
                        d.{$vector}, kept.q, CAST(? AS integer)
                    ) AS float8) ORDER BY kept.term) AS score
                FROM {$table} AS d
                JOIN kept ON d.{$vector} @@ kept.q
                WHERE {$where}
                GROUP BY d.{$key}
            ),
            top AS (
                SELECT k, score FROM scored WHERE {$admitted} ORDER BY score DESC, k ASC LIMIT CAST(? AS integer)
            )
            SELECT
                (SELECT count(*) FROM live) AS live_terms,
                (SELECT count(*) FROM judged WHERE common) AS common_terms,
                (SELECT count(*) FROM scored) AS candidates,
                top.k AS key,
                encode(float8send(top.score), 'hex') AS score,
                ts_headline(CAST(? AS regconfig), coalesce(d.{$text}, ''), combined.q, CAST(? AS text)) AS excerpt,
                row_number() OVER (ORDER BY top.score DESC NULLS LAST, top.k ASC) AS rank
            FROM (SELECT 1) AS one
            LEFT JOIN top ON TRUE
            LEFT JOIN combined ON TRUE
            LEFT JOIN {$table} AS d ON d.{$key} = top.k AND {$where}
            ORDER BY top.score DESC NULLS LAST, top.k ASC
            SQL;

        $bindings = [
            $version->textSearchConfig,
            ...$words,
            ...$scope->bindings,
            ...$scope->bindings,
            $version->commonTermMinRows,
            Text::double($version->commonTermShare),
            // ts_rank reads its weights in the order D, C, B, A.
            Text::double($version->weights->d),
            Text::double($version->weights->c),
            Text::double($version->weights->b),
            Text::double($version->weights->a),
            $version->normalisation,
            ...$scope->bindings,
            ...$floor,
            $limit,
            $version->textSearchConfig,
            self::EXCERPT_OPTIONS,
            ...$scope->bindings,
        ];

        return [$sql, $bindings];
    }
}
