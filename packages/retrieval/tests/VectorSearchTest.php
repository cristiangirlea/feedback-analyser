<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Mode;
use Citable\Retrieval\Outcome;
use Citable\Retrieval\Ranking\VectorRankingVersion;
use Citable\Retrieval\Scope;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

final class VectorSearchTest extends VectorTestCase
{
    public function test_the_vector_mode_runs_and_the_result_says_so(): void
    {
        $this->vnote(1, 1, [1, 0, 0], 'the parcel arrived late');
        $this->vnote(2, 1, [0, 1, 0], 'charged twice');

        $result = $this->vectorSearch([1, 0, 0]);

        self::assertSame(Mode::Vector, $result->mode);
        self::assertSame(self::VECTOR, $result->rankingVersion);
        self::assertSame(Outcome::Hits, $result->outcome);
        self::assertSame([1, 2], $result->keys());
        self::assertSame('the parcel arrived late', $result->hits[0]->excerpt);
        self::assertSame([], $result->hits[0]->lists);
    }

    public function test_hits_come_nearest_first_with_their_cosine_similarity(): void
    {
        $this->vnote(1, 1, [-1, 0, 0]);
        $this->vnote(2, 1, [0, 1, 0]);
        $this->vnote(3, 1, [3, 4, 0]);
        $this->vnote(4, 1, [2, 0, 0]);

        $result = $this->vectorSearch([1, 0, 0]);

        self::assertSame([4, 3, 2, 1], $result->keys());
        self::assertSame(1.0, $result->hits[0]->score);
        self::assertEqualsWithDelta(0.6, $result->hits[1]->score, 1e-6);
        self::assertSame(0.0, $result->hits[2]->score);
        self::assertSame(-1.0, $result->hits[3]->score);
    }

    public function test_equal_distances_are_ordered_by_key(): void
    {
        // The same direction at any length is the same cosine distance.
        $this->vnote(7, 1, [0, 2, 0]);
        $this->vnote(3, 1, [0, 1, 0]);
        $this->vnote(5, 1, [0, 5, 0]);
        $this->vnote(9, 1, [1, 0, 0]);

        self::assertSame([3, 5, 7, 9], $this->vectorSearch([0, 1, 0])->keys());
        self::assertSame([3, 5], $this->vectorSearch([0, 1, 0], limit: 2)->keys());
    }

    public function test_the_floor_keeps_a_row_at_it_and_drops_one_just_below(): void
    {
        $this->vnote(1, 1, [3, 4, 0]);
        $similarity = $this->vectorSearch([1, 0, 0])->hits[0]->score;

        $this->registry()->register(new VectorRankingVersion('at-floor', self::MODEL, 3, $similarity));
        $this->registry()->register(new VectorRankingVersion('over-floor', self::MODEL, 3, self::nextUp($similarity)));

        $at = $this->vectorSearch([1, 0, 0], ranking: 'at-floor');
        self::assertSame([1], $at->keys());
        self::assertSame($similarity, $at->hits[0]->score);

        $over = $this->vectorSearch([1, 0, 0], ranking: 'over-floor');
        self::assertSame([], $over->keys());
        self::assertSame(Outcome::BelowFloor, $over->outcome);
        self::assertTrue($over->floorRefused());
    }

    public function test_rows_without_a_vector_or_with_a_zero_vector_are_never_found(): void
    {
        $this->vnote(1, 1, null, 'no vector yet');
        $this->vnote(2, 1, [0, 0, 0], 'a vector of zeros');

        $result = $this->vectorSearch([1, 0, 0]);

        self::assertSame([], $result->keys());
        self::assertSame(Outcome::NoMatch, $result->outcome);
        self::assertFalse($result->floorRefused());

        $this->vnote(3, 1, [0, 0, 1]);
        self::assertSame([3], $this->vectorSearch([1, 0, 0])->keys());
    }

    public function test_two_scopes_never_see_each_others_rows(): void
    {
        $this->vnote(1, 1, [0, 0, 1]);
        $this->vnote(2, 2, [1, 0, 0]);
        $this->vnote(3, 2, [1, 0.1, 0]);

        self::assertSame([1], $this->vectorSearch([1, 0, 0], tenant: 1, limit: 2)->keys());
        self::assertSame([2, 3], $this->vectorSearch([1, 0, 0], tenant: 2)->keys());
        self::assertSame([], $this->vectorSearch([1, 0, 0], tenant: 3)->keys());
    }

    public function test_an_optional_scope_column_cannot_reach_another_tenant(): void
    {
        $this->vnote(1, 1, [1, 0, 0], columns: ['team' => 'north']);
        $this->vnote(2, 2, [1, 0, 0], columns: ['team' => 'north']);

        self::assertSame([2], $this->vectorSearch([1, 0, 0], scope: Scope::where('team', 'north')->andWhere('tenant_id', 2))->keys());
    }

    public function test_the_query_vector_is_bound_never_written_into_the_sql(): void
    {
        $this->vnote(1, 1, [1, 0, 0]);
        $statements = [];
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            $statements[] = [$query->sql, $query->bindings];
        });

        $this->vectorSearch([0.8125, 0.4375, 0.0625]);

        $vectorStatements = array_filter($statements, static fn (array $s): bool => str_contains($s[0], '<=>'));
        self::assertNotSame([], $vectorStatements);
        foreach ($vectorStatements as [$sql, $bindings]) {
            self::assertStringNotContainsString('0.8125', $sql);
            self::assertContains('[0.8125,0.4375,0.0625]', $bindings);
        }
    }

    public function test_the_query_vector_is_sent_with_full_precision_whatever_the_host_set(): void
    {
        $this->vnote(1, 1, [1, 0, 0]);
        $bindings = [];
        DB::listen(static function (QueryExecuted $query) use (&$bindings): void {
            array_push($bindings, ...$query->bindings);
        });
        $precision = ini_set('serialize_precision', '3');

        try {
            $this->vectorSearch([0.123456789, 1, 0]);
            // The search gave the host its own setting back.
            self::assertSame('3', ini_get('serialize_precision'));
        } finally {
            ini_set('serialize_precision', (string) $precision);
        }

        // The single-precision value of 0.123456789, written so it reads back as itself.
        $vectors = array_values(array_unique(array_filter($bindings, static fn (mixed $b): bool => is_string($b) && preg_match('/\A\[[-0-9]/', $b) === 1)));
        self::assertSame(['[0.12345679104328156,1,0]'], $vectors);
    }
}
