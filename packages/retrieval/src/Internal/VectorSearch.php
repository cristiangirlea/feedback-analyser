<?php

declare(strict_types=1);

namespace Citable\Retrieval\Internal;

use Citable\Retrieval\Hit;
use Citable\Retrieval\Outcome;
use Citable\Retrieval\Ranking\VectorRankingVersion;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use UnexpectedValueException;

/**
 * The vector mode: Laravel's vector query (cosine distance, nearest first) inside the scope and
 * filters, cut by the version's similarity floor.
 *
 * @internal
 */
final class VectorSearch
{
    /** A vector hit has no matched words to cut around, so its excerpt is the start of the text. */
    public const int EXCERPT_LENGTH = 300;

    /**
     * @return array{list<Hit>, Outcome}
     */
    public function run(
        ConnectionInterface $connection,
        CorpusShape $corpus,
        ScopeClause $scope,
        VectorRankingVersion $version,
        VectorQuery $vector,
        int $limit,
    ): array {
        [$sql, $bindings] = $this->statement($connection, $corpus, $scope, $version, $vector, $limit);

        // On the write connection, inside the search's transaction and time limit.
        return self::read($connection->select($sql, $bindings, false));
    }

    /**
     * @param  array<array-key, mixed>  $rows
     * @return array{list<Hit>, Outcome}
     */
    public static function read(array $rows): array
    {
        $candidates = 0;
        $ranked = [];
        foreach ($rows as $row) {
            $values = Row::values($row);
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
            default => Outcome::NoMatch,
        };

        return [$hits, $outcome];
    }

    /**
     * Laravel's builder computes the distance of every row in the scope, with the scope as one
     * bound fragment, in a materialised step that has no order and no limit; only its output is
     * sorted by distance and key and cut to the limit, and the floor is applied after that. No
     * order reaches a scan of the table, so no planner can take an approximate index for it,
     * which would let the scope cut the index's candidates short and leave ties to chance.
     *
     * @return array{string, list<mixed>}
     */
    public function statement(
        ConnectionInterface $connection,
        CorpusShape $corpus,
        ScopeClause $scope,
        VectorRankingVersion $version,
        VectorQuery $vector,
        int $limit,
    ): array {
        $vectorColumn = $corpus->vector ?? throw new UnexpectedValueException('The vector mode reached a corpus without a vector column.');
        $from = "{$corpus->table} AS d";
        $column = Sql::checked("d.{$vectorColumn}");
        if ($corpus->vectorTable !== null) {
            $from .= " JOIN {$corpus->vectorTable} AS v ON v.{$corpus->vectorKey} = d.{$corpus->key}";
            $column = Sql::checked("v.{$vectorColumn}");
        }

        // Laravel encodes the vector as JSON; full precision whatever the host set.
        $precision = ini_set('serialize_precision', '-1');
        try {
            $scoped = (new Builder($connection))->from(Sql::checked($from))
                ->select([
                    Sql::checked("d.{$corpus->key} AS k"),
                    Sql::checked("left(coalesce(d.{$corpus->text}, ''), ".self::EXCERPT_LENGTH.') AS excerpt'),
                ])
                // Always a list of numbers: a string here would make Laravel embed it.
                ->selectVectorDistance($column, $vector->values, 'distance')
                ->whereRaw(Sql::checked("({$scope->sql})"), $scope->bindings)
                ->whereNotNull($column);
            foreach ($corpus->vectorConstraints as $name => $value) {
                $scoped->whereRaw(Sql::checked("v.{$name} = ?"), [$value]);
            }
        } finally {
            if ($precision !== false) {
                ini_set('serialize_precision', $precision);
            }
        }

        $rows = $scoped->toSql();
        if ($corpus->vectorTable !== null) {
            // PostgreSQL sorts NaN above every distance, so a zero vector cannot hide a usable one.
            $rows = "SELECT k, min(excerpt) AS excerpt, min(distance) AS distance FROM ({$rows}) AS vectors GROUP BY k";
        }

        [$admitted, $floor] = $version->admits('similarity');

        // A stored vector of zeros has no cosine (NaN); it is never a candidate.
        $sql = <<<SQL
            WITH scoped AS MATERIALIZED (
                {$rows}
            ),
            nearest AS MATERIALIZED (
                SELECT k, excerpt, distance FROM scoped ORDER BY distance ASC, k ASC LIMIT {$limit}
            ),
            scored AS MATERIALIZED (
                SELECT k, excerpt, distance, CAST(1 AS float8) - distance AS similarity
                FROM nearest
                WHERE distance <> CAST('NaN' AS float8)
            ),
            top AS (
                SELECT k, excerpt, distance, similarity FROM scored WHERE {$admitted}
            )
            SELECT
                (SELECT count(*) FROM scored) AS candidates,
                top.k AS key,
                encode(float8send(top.similarity), 'hex') AS score,
                top.excerpt AS excerpt,
                row_number() OVER (ORDER BY top.distance ASC NULLS LAST, top.k ASC) AS rank
            FROM (SELECT 1) AS one
            LEFT JOIN top ON TRUE
            ORDER BY top.distance ASC NULLS LAST, top.k ASC
            SQL;

        return [$sql, [...array_values($scoped->getBindings()), ...$floor]];
    }
}
