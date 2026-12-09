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

        return self::read($connection->select($sql, $bindings));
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
     * The nearest rows come from Laravel's builder, with the scope as one bound fragment before
     * the limit; the floor is applied to them in the outer statement. Ordered by distance and
     * then key, the query is an exact scan of the scope's rows: PostgreSQL takes an HNSW index
     * only for an order by the distance alone, which would let a filter cut the index's
     * candidates short and leave ties at the limit to chance.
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
        $column = Sql::checked("d.{$vectorColumn}");
        $key = Sql::checked("d.{$corpus->key}");

        // Laravel encodes the vector as JSON; full precision whatever the host set.
        $precision = ini_set('serialize_precision', '-1');
        try {
            $nearest = (new Builder($connection))->from(Sql::checked("{$corpus->table} AS d"))
                ->select([
                    Sql::checked("d.{$corpus->key} AS k"),
                    Sql::checked("left(coalesce(d.{$corpus->text}, ''), ".self::EXCERPT_LENGTH.') AS excerpt'),
                ])
                // Always a list of numbers: a string here would make Laravel embed it.
                ->selectVectorDistance($column, $vector->values, 'distance')
                ->whereRaw(Sql::checked("({$scope->sql})"), $scope->bindings)
                ->whereNotNull($column)
                ->orderByVectorDistance($column, $vector->values)
                ->orderBy($key)
                ->limit($limit);
        } finally {
            if ($precision !== false) {
                ini_set('serialize_precision', $precision);
            }
        }

        [$admitted, $floor] = $version->admits('similarity');

        // A stored vector of zeros has no cosine (NaN); it is never a candidate.
        $sql = <<<SQL
            WITH nearest AS MATERIALIZED (
                {$nearest->toSql()}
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

        return [$sql, [...array_values($nearest->getBindings()), ...$floor]];
    }
}
