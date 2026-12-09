<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Mode;
use Citable\Retrieval\Operator;
use Citable\Retrieval\Scope;
use Citable\Retrieval\SearchResult;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

final class VectorScopeTest extends VectorTestCase
{
    /**
     * @return array<string, array{Mode}>
     */
    public static function modes(): array
    {
        return ['vector' => [Mode::Vector], 'fused' => [Mode::Fused]];
    }

    private function searchIn(Mode $mode, Scope $scope, ?int $limit = null): SearchResult
    {
        // Every row matches the word, so the fused keys are the scope's rows in both lists.
        return $mode === Mode::Vector
            ? $this->vectorSearch([1, 0, 0], limit: $limit, scope: $scope)
            : $this->fusedSearch('parcel', [1, 0, 0], limit: $limit, scope: $scope);
    }

    /**
     * @return list<int|string>
     */
    private static function sorted(SearchResult $result): array
    {
        $keys = $result->keys();
        sort($keys);

        return $keys;
    }

    #[DataProvider('modes')]
    public function test_two_scopes_never_see_each_others_rows(Mode $mode): void
    {
        $this->vnote(1, 1, [0, 0, 1], 'parcel');
        $this->vnote(2, 2, [1, 0, 0], 'parcel parcel');
        $this->vnote(3, 2, [1, 0.1, 0], 'parcel');

        self::assertSame([1], $this->searchIn($mode, Scope::where('tenant_id', 1))->keys());
        self::assertSame([2, 3], self::sorted($this->searchIn($mode, Scope::where('tenant_id', 2))));
        self::assertSame([], $this->searchIn($mode, Scope::where('tenant_id', 3))->keys());
        self::assertSame([], $this->searchIn($mode, Scope::where('tenant_id', 2)->andWhere('team', 'south'))->keys());
    }

    #[DataProvider('modes')]
    public function test_every_filter_operator_narrows_the_scope(Mode $mode): void
    {
        $this->vnote(1, 1, [1, 0, 0], 'parcel', columns: ['rating' => 1, 'team' => 'north', 'weight' => 0.5, 'noted_at' => '2026-01-10T00:00:00Z']);
        $this->vnote(2, 1, [1, 0.2, 0], 'parcel', columns: ['rating' => 3, 'team' => 'north', 'weight' => 1.5, 'noted_at' => '2026-02-20T00:00:00Z']);
        $this->vnote(3, 1, [1, 0.4, 0], 'parcel', columns: ['rating' => 5, 'team' => 'south', 'weight' => 2.5, 'noted_at' => '2026-03-30T00:00:00Z']);
        $this->vnote(4, 2, [1, 0, 0], 'parcel', columns: ['rating' => 3, 'team' => 'north', 'weight' => 1.5, 'noted_at' => '2026-02-20T00:00:00Z']);
        $tenant = Scope::where('tenant_id', 1);
        $keys = fn (Scope $scope): array => self::sorted($this->searchIn($mode, $scope));

        self::assertSame([1, 2, 3], $keys($tenant));
        self::assertSame([2], $keys($tenant->filter('rating', Operator::Equals, 3)));
        self::assertSame([1], $keys($tenant->filter('rating', Operator::LessThan, 3)));
        self::assertSame([1, 2], $keys($tenant->filter('rating', Operator::AtMost, 3)));
        self::assertSame([3], $keys($tenant->filter('rating', Operator::GreaterThan, 3)));
        self::assertSame([2, 3], $keys($tenant->filter('rating', Operator::AtLeast, 3)));
        self::assertSame([1, 3], $keys($tenant->filter('rating', Operator::In, [1, 5])));
        self::assertSame([3], $keys($tenant->filter('team', Operator::Equals, 'south')));
        self::assertSame([2, 3], $keys($tenant->filter('weight', Operator::AtLeast, 1.5)));
        self::assertSame([1, 3], $keys($tenant->filter('weight', Operator::In, [0.5, 2.5])));
        self::assertSame([2], $keys(
            $tenant->filter('noted_at', Operator::AtLeast, '2026-02-15T00:00:00Z')
                ->filter('noted_at', Operator::LessThan, '2026-03-15T00:00:00Z'),
        ));
        self::assertSame([1, 2], $keys(Scope::where('tenant_id', 1)->andWhere('team', 'north')));
    }

    #[DataProvider('modes')]
    public function test_the_limit_is_filled_from_inside_the_filter_not_cut_before_it(Mode $mode): void
    {
        // The nearest rows fail the filter; the limit is still filled with rows that pass it.
        for ($id = 1; $id <= 10; $id++) {
            $this->vnote($id, 1, [1, $id * 0.01, 0], 'parcel', columns: ['rating' => 1]);
        }
        $this->vnote(20, 1, [0, 1, 0], 'parcel', columns: ['rating' => 5]);
        $this->vnote(21, 1, [0, 1, 1], 'parcel', columns: ['rating' => 5]);

        $result = $this->searchIn($mode, Scope::where('tenant_id', 1)->filter('rating', Operator::Equals, 5), limit: 2);

        self::assertSame([20, 21], self::sorted($result));
    }

    #[DataProvider('modes')]
    public function test_an_hnsw_index_never_cuts_the_limit_short_inside_the_scope(Mode $mode): void
    {
        // Two hundred rows of another tenant lie nearer to the query than any row of this one.
        $rows = [];
        for ($id = 1; $id <= 200; $id++) {
            $rows[] = ['id' => $id, 'tenant_id' => 2, 'body' => 'parcel', 'embedding' => json_encode([1, $id * 0.0001, 0])];
        }
        for ($id = 301; $id <= 305; $id++) {
            // No word in common with the query, so in the fused mode only the vector list can find them.
            $rows[] = ['id' => $id, 'tenant_id' => 1, 'body' => 'cardboard box', 'embedding' => json_encode([0.1, 1, ($id - 300) * 0.01])];
        }
        DB::table('notes')->insert($rows);
        DB::unprepared('CREATE INDEX notes_embedding ON notes USING hnsw (embedding vector_cosine_ops)');
        DB::unprepared('ANALYZE notes');
        DB::unprepared('SET enable_seqscan = off');
        DB::unprepared('SET hnsw.ef_search = 10');

        try {
            // A plain nearest-first query takes the index, whose first candidates all belong to tenant 2.
            DB::unprepared("SET hnsw.iterative_scan = 'off'");
            $plain = 'SELECT id FROM notes WHERE tenant_id = 1 ORDER BY embedding <=> CAST(? AS vector) LIMIT 5';
            self::assertStringContainsString('notes_embedding', self::plan($plain, ['[1,0,0]']));
            self::assertLessThan(5, count(DB::select($plain, ['[1,0,0]'])));

            $statements = [];
            DB::listen(static function (QueryExecuted $query) use (&$statements): void {
                if (str_contains($query->sql, '<=>')) {
                    $statements[] = [$query->sql, $query->bindings];
                }
            });

            $result = $this->searchIn($mode, Scope::where('tenant_id', 1), limit: 5);

            self::assertSame([301, 302, 303, 304, 305], self::sorted($result));
            if ($mode === Mode::Vector) {
                self::assertSame([301, 302, 303, 304, 305], $result->keys());
            }
            // The package orders by distance and key, an exact scan of the scope that no index can cut short.
            self::assertCount(1, $statements);
            self::assertStringNotContainsString('notes_embedding', self::plan($statements[0][0], $statements[0][1]));
        } finally {
            DB::unprepared('RESET enable_seqscan; RESET hnsw.ef_search; RESET hnsw.iterative_scan');
        }
    }

    /**
     * @param  array<array-key, mixed>  $bindings
     */
    private static function plan(string $sql, array $bindings): string
    {
        $lines = [];
        foreach (DB::select('EXPLAIN '.$sql, $bindings) as $row) {
            $lines[] = implode(' ', array_map(strval(...), array_filter(get_object_vars((object) $row), is_scalar(...))));
        }

        return implode("\n", $lines);
    }
}
