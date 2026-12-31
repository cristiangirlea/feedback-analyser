<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Exceptions\InvalidCorpus;
use Citable\Retrieval\Internal\CorpusShape;
use Citable\Retrieval\Internal\ScopeClause;
use Citable\Retrieval\Internal\VectorQuery;
use Citable\Retrieval\Internal\VectorSearch;
use Citable\Retrieval\Mode;
use Citable\Retrieval\MultiVectorCorpus;
use Citable\Retrieval\Operator;
use Citable\Retrieval\Outcome;
use Citable\Retrieval\QueryVector;
use Citable\Retrieval\Ranking\VectorRankingVersion;
use Citable\Retrieval\Scope;
use Citable\Retrieval\SearchRequest;
use Citable\Retrieval\SearchResult;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

final class MultiVectorSearchTest extends VectorTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // An unconstrained dimension lets a vector outside the scope fail any attempt to measure it.
        DB::statement('CREATE TEMPORARY TABLE parts (note_id bigint, direction vector)');
    }

    /** @param  array<string, mixed>  $constraints */
    private function corpus(string $table = 'pg_temp.parts', string $key = 'note_id', string $column = 'direction', array $constraints = []): MultiVectorCorpus
    {
        $corpus = $this->createStub(MultiVectorCorpus::class);
        $corpus->method('name')->willReturn('notes');
        $corpus->method('table')->willReturn('notes');
        $corpus->method('keyColumn')->willReturn('id');
        $corpus->method('textColumn')->willReturn('body');
        $corpus->method('searchVectorColumn')->willReturn('search_vector');
        $corpus->method('requiredScopeColumns')->willReturn(['tenant_id']);
        $corpus->method('filterColumns')->willReturn(['rating']);
        $corpus->method('vectorTable')->willReturn($table);
        $corpus->method('vectorKeyColumn')->willReturn($key);
        $corpus->method('vectorColumn')->willReturn($column);
        $corpus->method('vectorDimensions')->willReturn(3);
        $corpus->method('vectorConstraints')->willReturn($constraints);

        return $corpus;
    }

    private function nearest(int $limit = 10, ?Scope $scope = null, string $ranking = self::VECTOR, ?MultiVectorCorpus $corpus = null): SearchResult
    {
        return $this->retriever()->search($corpus ?? $this->corpus(), new SearchRequest(
            '', $scope ?? Scope::where('tenant_id', 1), $limit, Mode::Vector, $ranking, new QueryVector([1, 0, 0], self::MODEL),
        ));
    }

    public function test_the_second_vector_alone_reaches_the_floor(): void
    {
        $this->note(1, 1, 'whole note');
        DB::statement("INSERT INTO parts VALUES (1, '[-1,0,0]'), (1, '[1,0,0]')");
        $this->registry()->register(new VectorRankingVersion('exact', self::MODEL, 3, 1.0));

        $result = $this->nearest(ranking: 'exact');
        self::assertSame([1], $result->keys());
        self::assertSame(1.0, $result->hits[0]->score);
        self::assertSame('whole note', $result->hits[0]->excerpt);

        DB::statement("DELETE FROM parts WHERE direction = '[1,0,0]'");
        self::assertSame(Outcome::BelowFloor, $this->nearest(ranking: 'exact')->outcome);
    }

    public function test_the_limit_and_the_candidate_count_are_in_rows(): void
    {
        foreach ([1, 2, 3] as $id) {
            $this->note($id, 1, 'same text');
        }
        DB::statement("INSERT INTO parts VALUES (1, '[1,0,0]'), (1, '[1,0.1,0]'), (2, '[1,1,0]'), (3, '[-1,0,0]')");
        self::assertSame([1, 2], $this->nearest(2)->keys());

        $shape = CorpusShape::of($this->corpus());
        $version = $this->registry()->vector(self::VECTOR);
        $query = VectorQuery::of(new QueryVector([1, 0, 0], self::MODEL), $version, $shape);
        [$sql, $bindings] = (new VectorSearch)->statement(DB::connection(), $shape, ScopeClause::of($shape, Scope::where('tenant_id', 1)), $version, $query, 10);
        self::assertSame([3, 3, 3], array_column(DB::select($sql, $bindings), 'candidates'));
    }

    public function test_fusion_takes_a_hundred_rows_even_when_one_has_a_hundred_vectors(): void
    {
        DB::statement('INSERT INTO notes (id, tenant_id) SELECT n, 1 FROM generate_series(1, 101) n');
        DB::statement("INSERT INTO parts SELECT 1, '[1,0,0]' FROM generate_series(1, 100)");
        DB::statement("INSERT INTO parts SELECT n, '[0,1,0]' FROM generate_series(2, 101) n");

        $result = $this->retriever()->search($this->corpus(), new SearchRequest(
            'absent', Scope::where('tenant_id', 1), 100, Mode::Fused, self::FUSED, new QueryVector([1, 0, 0], self::MODEL),
        ));

        self::assertSame(range(1, 100), $result->keys());
        self::assertSame(100, $result->hits[99]->lists['vector']->rank);
    }

    public function test_a_row_without_vectors_can_still_match_by_words(): void
    {
        $this->note(1, 1, 'parcel');
        self::assertSame(Outcome::NoMatch, $this->nearest()->outcome);

        $result = $this->retriever()->search($this->corpus(), new SearchRequest(
            'parcel', Scope::where('tenant_id', 1), 10, Mode::Fused, self::FUSED, new QueryVector([1, 0, 0], self::MODEL),
        ));
        self::assertSame([1], $result->keys());
        self::assertSame(['keyword'], array_keys($result->hits[0]->lists));
    }

    public function test_zero_vectors_neither_count_nor_hide_a_good_vector(): void
    {
        $this->note(1, 1, 'one');
        DB::statement("INSERT INTO parts VALUES (1, '[0,0,0]'), (1, null)");
        self::assertSame(Outcome::NoMatch, $this->nearest()->outcome);

        DB::statement("INSERT INTO parts VALUES (1, '[0,1,0]')");
        self::assertSame([1], $this->nearest()->keys());
    }

    public function test_the_scope_precedes_distance_and_excludes_closer_rows_from_the_record(): void
    {
        $this->note(1, 1, 'inside');
        $this->note(2, 2, 'outside');
        $this->note(3, 1, 'filtered', columns: ['rating' => 1]);
        DB::statement("INSERT INTO parts VALUES (1, '[0,1,0]'), (2, '[1,0,0]'), (3, '[1,0]')");
        $scope = Scope::where('tenant_id', 1)->filter('rating', Operator::AtLeast, 2);
        $result = $this->nearest(1, $scope);
        self::assertSame([1], $result->keys());
        $record = $this->record($result->recordId);
        self::assertSame(1, $record['result_count']);
        self::assertIsString($record['results']);
        $hits = json_decode($record['results'], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($hits);
        self::assertSame([1], array_column($hits, 'key'));
        self::assertSame(Outcome::NoMatch, $this->nearest(1, Scope::where('tenant_id', 9))->outcome);
    }

    public function test_equal_minima_go_by_key_even_at_the_limit(): void
    {
        foreach ([7, 3, 5] as $id) {
            $this->note($id, 1, 'tie');
        }
        DB::statement("INSERT INTO parts VALUES (7, '[1,0,0]'), (3, '[1,0,0]'), (5, '[1,0,0]')");
        self::assertSame([3, 5], $this->nearest(2)->keys());
    }

    public function test_only_vectors_that_meet_the_constraints_count(): void
    {
        $this->note(1, 1, 'one');
        $this->note(2, 1, 'two');
        DB::statement('ALTER TABLE parts ADD model text, ADD part int');
        // The other model's vectors have another length, so measuring one would fail.
        DB::statement("INSERT INTO parts VALUES (1, '[0,1,0]', 'new', 1), (1, '[1,0]', 'old', 1), (2, '[1,0,0]', 'new', 2), (2, '[1,0]', 'old', 1)");

        self::assertSame([2, 1], $this->nearest(corpus: $this->corpus(constraints: ['model' => 'new']))->keys());
        self::assertSame([1], $this->nearest(corpus: $this->corpus(constraints: ['model' => 'new', 'part' => 1]))->keys());
        self::assertSame(Outcome::NoMatch, $this->nearest(corpus: $this->corpus(constraints: ['model' => "x' or true --"]))->outcome);
    }

    public function test_a_row_with_several_vectors_that_also_matches_by_words_is_one_hit(): void
    {
        $this->note(1, 1, 'parcel');
        $this->note(2, 1, 'other');
        DB::statement("INSERT INTO parts VALUES (1, '[0,1,0]'), (1, '[1,0,0]'), (1, '[1,1,0]'), (2, '[1,1,0]')");

        $result = $this->retriever()->search($this->corpus(), new SearchRequest(
            'parcel', Scope::where('tenant_id', 1), 10, Mode::Fused, self::FUSED, new QueryVector([1, 0, 0], self::MODEL),
        ));

        self::assertSame([1, 2], $result->keys());
        self::assertSame(1, $result->hits[0]->lists['keyword']->rank);
        self::assertSame(1, $result->hits[0]->lists['vector']->rank);
        self::assertEqualsWithDelta(2 / ($this->registry()->fusion(self::FUSED)->k + 1), $result->hits[0]->score, 1e-12);
    }

    public function test_an_approximate_index_on_the_vector_table_never_cuts_the_limit_short(): void
    {
        DB::statement("INSERT INTO notes (id, tenant_id, body) SELECT n, CASE WHEN n > 200 THEN 1 ELSE 2 END, 'text' FROM generate_series(1, 205) n");
        DB::statement('ALTER TABLE parts ALTER direction TYPE vector(3)');
        DB::statement("INSERT INTO parts SELECT n, CAST('[1,' || CASE WHEN n > 200 THEN 9 ELSE n * 0.0001 END || ',0]' AS vector) FROM generate_series(1, 205) n");
        DB::statement('CREATE INDEX parts_direction ON parts USING hnsw (direction vector_cosine_ops)');
        DB::statement('ANALYZE parts');
        DB::statement('SET enable_seqscan = off');
        DB::statement('SET hnsw.ef_search = 10');
        try {
            $plain = 'EXPLAIN SELECT note_id FROM parts ORDER BY direction <=> CAST(? AS vector) LIMIT 5';
            self::assertStringContainsString('parts_direction', (string) json_encode(DB::select($plain, ['[1,0,0]'])));

            self::assertSame([201, 202, 203, 204, 205], $this->nearest(5)->keys());
        } finally {
            DB::statement('RESET enable_seqscan');
            DB::statement('RESET hnsw.ef_search');
        }
    }

    /** @return array<string, array{string, string, string, 3?: array<string, mixed>}> */
    public static function wrongNames(): array
    {
        return [
            'constrained column' => ['parts', 'note_id', 'direction', ['model = 1 or true --' => 1]],
            'constraint value' => ['parts', 'note_id', 'direction', ['model' => ['a']]],
            'constraint text' => ['parts', 'note_id', 'direction', ['model' => "a\0b"]],
            'table' => ['a.b.c', 'note_id', 'direction'],
            'key' => ['parts', 'note_id or true', 'direction'],
            'vector' => ['parts', 'note_id', 'direction.x'],
            'same column' => ['parts', 'direction', 'direction'],
        ];
    }

    /** @param  array<string, mixed>  $constraints */
    #[DataProvider('wrongNames')]
    public function test_wrong_vector_contracts_are_refused_before_sql(string $table, string $key, string $column, array $constraints = []): void
    {
        $before = $this->statementsRun();
        try {
            $this->nearest(corpus: $this->corpus($table, $key, $column, $constraints));
            self::fail('An invalid vector contract was accepted.');
        } catch (InvalidCorpus) {
            self::assertSame($before, $this->statementsRun());
        }
    }
}
