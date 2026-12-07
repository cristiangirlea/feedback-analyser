<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Exceptions\InvalidCorpus;
use Citable\Retrieval\Exceptions\InvalidIdentifier;
use Citable\Retrieval\Exceptions\InvalidScope;
use Citable\Retrieval\Exceptions\RetrievalException;
use Citable\Retrieval\Exceptions\ScopeRequired;
use Citable\Retrieval\Exceptions\UndeclaredColumn;
use Citable\Retrieval\Filter;
use Citable\Retrieval\Operator;
use Citable\Retrieval\Record\SearchRecord;
use Citable\Retrieval\Record\SearchRecorder;
use Citable\Retrieval\Scope;
use Citable\Retrieval\SearchRequest;
use Citable\Retrieval\Tests\Fixtures\NotesCorpus;
use Closure;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

final class ScopeTest extends TestCase
{
    /**
     * @param  class-string<RetrievalException>  $exception
     */
    private function assertRefused(string $exception, NotesCorpus $corpus, ?Scope $scope): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        $before = $this->statementsRun();

        try {
            $this->retriever()->search($corpus, new SearchRequest('parcel', $scope));
            self::fail('The search was not refused.');
        } catch (RetrievalException $e) {
            self::assertInstanceOf($exception, $e);
        }

        self::assertSame($before, $this->statementsRun(), 'A refused search ran a query.');
        self::assertSame(0, $this->recordCount());
    }

    public function test_a_search_without_a_scope_is_refused(): void
    {
        $this->assertRefused(ScopeRequired::class, new NotesCorpus, null);
    }

    public function test_an_empty_scope_is_refused(): void
    {
        $this->assertRefused(ScopeRequired::class, new NotesCorpus, new Scope);
    }

    public function test_a_scope_of_filters_only_is_refused(): void
    {
        $this->assertRefused(ScopeRequired::class, new NotesCorpus, new Scope([], [new Filter('rating', Operator::AtLeast, 1)]));
    }

    public function test_a_scope_without_a_required_column_is_refused(): void
    {
        $this->assertRefused(ScopeRequired::class, new NotesCorpus, Scope::where('team', 'north'));
    }

    public function test_a_scope_must_constrain_every_required_column(): void
    {
        $corpus = new NotesCorpus(requiredScopeColumns: ['tenant_id', 'team'], optionalScopeColumns: []);

        $this->assertRefused(ScopeRequired::class, $corpus, Scope::where('tenant_id', 1));
    }

    public function test_an_optional_scope_column_cannot_reach_another_tenant(): void
    {
        $this->note(1, 1, 'the parcel arrived late', columns: ['team' => 'north']);
        $this->note(2, 2, 'the parcel arrived late', columns: ['team' => 'north']);

        $result = $this->retriever()->search(
            new NotesCorpus,
            new SearchRequest('parcel', Scope::where('team', 'north')->andWhere('tenant_id', 2)),
        );

        self::assertSame([2], $result->keys());
    }

    public function test_an_undeclared_scope_column_is_refused(): void
    {
        $this->assertRefused(UndeclaredColumn::class, new NotesCorpus, Scope::where('id', 1));
    }

    public function test_a_filter_column_cannot_stand_in_for_a_scope_column(): void
    {
        $this->assertRefused(UndeclaredColumn::class, new NotesCorpus, Scope::where('rating', 3));
    }

    public function test_an_undeclared_filter_column_is_refused(): void
    {
        $this->assertRefused(
            UndeclaredColumn::class,
            new NotesCorpus,
            Scope::where('tenant_id', 1)->filter('title', Operator::Equals, 'x'),
        );
    }

    public function test_a_column_name_that_is_sql_is_refused_as_undeclared(): void
    {
        $this->assertRefused(UndeclaredColumn::class, new NotesCorpus, Scope::where('tenant_id = 1 OR 1', 1));
    }

    public function test_an_empty_in_filter_is_refused(): void
    {
        $this->assertRefused(InvalidScope::class, new NotesCorpus, Scope::where('tenant_id', 1)->filter('rating', Operator::In, []));
    }

    public function test_a_list_for_a_comparison_filter_is_refused(): void
    {
        $this->assertRefused(InvalidScope::class, new NotesCorpus, Scope::where('tenant_id', 1)->filter('rating', Operator::AtMost, [1, 2]));
    }

    public function test_a_second_constraint_on_the_same_column_is_refused(): void
    {
        $before = $this->statementsRun();

        try {
            Scope::where('tenant_id', 1)->andWhere('tenant_id', 2);
            self::fail('The second constraint replaced the first.');
        } catch (InvalidScope) {
            self::assertSame($before, $this->statementsRun());
        }
    }

    public function test_an_in_filter_over_its_maximum_is_refused(): void
    {
        $tenant = Scope::where('tenant_id', 1);

        $this->assertRefused(InvalidScope::class, new NotesCorpus, $tenant->filter('rating', Operator::In, range(1, 101)));
    }

    public function test_more_filters_than_the_maximum_are_refused(): void
    {
        $scope = Scope::where('tenant_id', 1);
        for ($n = 0; $n < Scope::MAX_FILTERS; $n++) {
            $scope = $scope->filter('rating', Operator::AtLeast, 0);
        }
        $this->note(5, 1, 'the parcel arrived late');
        self::assertSame([5], $this->retriever()->search(new NotesCorpus, new SearchRequest('parcel', $scope))->keys());
        DB::table('retrieval_searches')->delete();

        $this->assertRefused(InvalidScope::class, new NotesCorpus, $scope->filter('rating', Operator::AtLeast, 0));
    }

    public function test_more_bound_values_than_the_maximum_are_refused(): void
    {
        $hundred = range(1, 100);
        $scope = Scope::where('tenant_id', 1)->filter('rating', Operator::In, $hundred)->filter('rating', Operator::In, $hundred);
        self::assertSame(Scope::MAX_VALUES, 200);

        $this->assertRefused(InvalidScope::class, new NotesCorpus, $scope);
    }

    /**
     * @return array<string, array{Scope}>
     */
    public static function unbindableScopes(): array
    {
        $tenant = Scope::where('tenant_id', 1);

        return [
            'float constraint' => [new Scope(['tenant_id' => 1.5])],
            'list constraint' => [new Scope(['tenant_id' => [1, 2]])],
            'null constraint' => [new Scope(['tenant_id' => null])],
            'float where the corpus allows none' => [$tenant->filter('rating', Operator::AtLeast, 1.5)],
            'float in a list where the corpus allows none' => [$tenant->filter('rating', Operator::In, [1, 2.5])],
            'not a number' => [$tenant->filter('weight', Operator::AtLeast, NAN)],
            'infinite' => [$tenant->filter('weight', Operator::AtMost, INF)],
            'nested list' => [$tenant->filter('rating', Operator::In, [[1]])],
            'a filter that is not one' => [new Scope(['tenant_id' => 1], ['rating >= 0'])],
            'associative list' => [$tenant->filter('rating', Operator::In, ['first' => 3])],
            'nul in a constraint' => [$tenant->andWhere('team', "north\0south")],
            'nul in a filter' => [$tenant->filter('team', Operator::Equals, "north\0")],
            'nul in a list' => [$tenant->filter('team', Operator::In, ['south', "north\0x"])],
            'invalid utf-8 in a constraint' => [$tenant->andWhere('team', "north\xC3\x28")],
            'invalid utf-8 in a filter' => [$tenant->filter('team', Operator::Equals, "\xFF")],
            'overlong constraint' => [$tenant->andWhere('team', str_repeat('n', Scope::MAX_VALUE_LENGTH + 1))],
            'overlong filter value' => [$tenant->filter('team', Operator::Equals, str_repeat('n', Scope::MAX_VALUE_LENGTH + 1))],
        ];
    }

    #[DataProvider('unbindableScopes')]
    public function test_a_scope_value_that_cannot_be_bound_is_refused(Scope $scope): void
    {
        $this->assertRefused(InvalidScope::class, new NotesCorpus, $scope);
    }

    /**
     * @return array<string, Closure(): Scope>
     */
    private static function looseCallers(): array
    {
        /** @var array<string, Closure(): Scope> $cases */
        $cases = require __DIR__.'/Fixtures/loose_caller.php';

        return $cases;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function looselyTypedFloats(): array
    {
        return [
            'float tenant' => ['float tenant'],
            'float second constraint' => ['float second constraint'],
            'float filter' => ['float filter'],
            'float in a filter object' => ['float in a filter object'],
        ];
    }

    #[DataProvider('looselyTypedFloats')]
    public function test_a_float_from_a_caller_without_strict_types_is_refused_not_turned_into_an_integer(string $case): void
    {
        $this->assertRefused(InvalidScope::class, new NotesCorpus, self::looseCallers()[$case]());
    }

    public function test_a_numeric_string_from_a_caller_without_strict_types_stays_a_string(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        $scope = self::looseCallers()['numeric string tenant']();

        $result = $this->retriever()->search(new NotesCorpus, new SearchRequest('parcel', $scope));
        $recorded = $this->record($result->recordId)['scope'];

        self::assertSame([1], $result->keys());
        self::assertIsString($recorded);
        $decoded = json_decode($recorded, true);
        self::assertIsArray($decoded);
        self::assertSame(['tenant_id' => '1'], $decoded['constraints'] ?? null);
    }

    public function test_a_string_cut_at_a_nul_never_matches_the_shorter_value(): void
    {
        $this->note(1, 1, 'the parcel arrived late', columns: ['team' => 'north']);
        $recorder = new class implements SearchRecorder
        {
            public int $records = 0;

            public function record(SearchRecord $record): void
            {
                $this->records++;
            }
        };
        self::assertNotNull($this->app);
        $this->app->instance(SearchRecorder::class, $recorder);

        try {
            $this->retriever()->search(
                new NotesCorpus,
                new SearchRequest('parcel', Scope::where('tenant_id', 1)->andWhere('team', "north\0south")),
            );
            self::fail('The search was not refused.');
        } catch (InvalidScope) {
            self::assertSame(0, $recorder->records);
        }
    }

    public function test_a_scope_string_of_the_maximum_length_is_searched_and_recorded(): void
    {
        $team = str_repeat("\u{00E9}", Scope::MAX_VALUE_LENGTH);
        $this->note(1, 1, 'the parcel arrived late', columns: ['team' => $team]);
        $corpus = new NotesCorpus(requiredScopeColumns: ['team', 'tenant_id'], optionalScopeColumns: []);

        $result = $this->retriever()->search($corpus, new SearchRequest('parcel', Scope::where('tenant_id', 1)->andWhere('team', $team)));

        self::assertSame([1], $result->keys());
        self::assertSame($team, $this->record($result->recordId)['scope_value']);
    }

    /**
     * @return array<string, array{NotesCorpus, class-string<RetrievalException>}>
     */
    public static function badCorpora(): array
    {
        return [
            'table with a statement' => [new NotesCorpus(table: 'notes; DROP TABLE notes'), InvalidIdentifier::class],
            'table with a quote' => [new NotesCorpus(table: 'no"tes'), InvalidIdentifier::class],
            'table with three parts' => [new NotesCorpus(table: 'a.b.c'), InvalidIdentifier::class],
            'key column expression' => [new NotesCorpus(keyColumn: 'id) OR (1=1'), InvalidIdentifier::class],
            'text column with a space' => [new NotesCorpus(textColumn: 'body text'), InvalidIdentifier::class],
            'empty vector column' => [new NotesCorpus(searchVectorColumn: ''), InvalidIdentifier::class],
            'overlong column' => [new NotesCorpus(keyColumn: str_repeat('a', 64)), InvalidIdentifier::class],
            'scope column with a comment' => [new NotesCorpus(requiredScopeColumns: ['tenant_id --']), InvalidIdentifier::class],
            'optional scope column with a quote' => [new NotesCorpus(optionalScopeColumns: ['te"am']), InvalidIdentifier::class],
            'filter column with a quote' => [new NotesCorpus(filterColumns: ["rat'ing"]), InvalidIdentifier::class],
            'weighted field label' => [new NotesCorpus(weightedFields: ['title' => 'E']), InvalidCorpus::class],
            'no required scope columns' => [new NotesCorpus(requiredScopeColumns: []), InvalidCorpus::class],
            'a column both required and optional' => [new NotesCorpus(optionalScopeColumns: ['tenant_id']), InvalidCorpus::class],
            'a float column that is no filter column' => [new NotesCorpus(floatFilterColumns: ['body']), InvalidCorpus::class],
            'empty name' => [new NotesCorpus(name: ''), InvalidCorpus::class],
        ];
    }

    /**
     * @param  class-string<RetrievalException>  $exception
     */
    #[DataProvider('badCorpora')]
    public function test_a_corpus_with_a_bad_name_is_refused(NotesCorpus $corpus, string $exception): void
    {
        $this->assertRefused($exception, $corpus, Scope::where('tenant_id', 1));
    }

    public function test_two_scopes_never_see_each_others_rows(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        $this->note(2, 2, 'the parcel arrived late');
        $this->note(3, 2, 'a parcel went missing');

        self::assertSame([1], $this->search('parcel', tenant: 1)->keys());
        self::assertSame([2, 3], $this->search('parcel', tenant: 2)->keys());
        self::assertSame([], $this->search('parcel', tenant: 3)->keys());
    }

    public function test_rows_outside_the_scope_do_not_change_a_score(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        $this->note(2, 1, 'the invoice was wrong');
        $alone = $this->search('parcel')->hits[0]->score;

        for ($id = 10; $id < 60; $id++) {
            $this->note($id, 2, 'the parcel arrived late');
        }

        self::assertSame($alone, $this->search('parcel')->hits[0]->score);
    }

    public function test_a_schema_qualified_table_is_searched(): void
    {
        $this->note(1, 1, 'the parcel arrived late');

        $result = $this->retriever()->search(
            new NotesCorpus(table: 'public.notes'),
            new SearchRequest('parcel', Scope::where('tenant_id', 1)),
        );

        self::assertSame([1], $result->keys());
    }

    public function test_more_constraints_and_filters_narrow_the_scope(): void
    {
        $this->note(1, 1, 'parcel late', columns: ['team' => 'north', 'rating' => 1, 'weight' => 0.5, 'noted_at' => '2026-02-01T00:00:00Z']);
        $this->note(2, 1, 'parcel late', columns: ['team' => 'north', 'rating' => 4, 'weight' => 1.5, 'noted_at' => '2026-03-01T00:00:00Z']);
        $this->note(3, 1, 'parcel late', columns: ['team' => 'south', 'rating' => 5, 'weight' => 2.5, 'noted_at' => '2026-04-01T00:00:00Z']);
        $corpus = new NotesCorpus;
        $tenant = Scope::where('tenant_id', 1);
        $keys = fn (Scope $scope): array => $this->retriever()->search($corpus, new SearchRequest('parcel', $scope))->keys();

        self::assertSame([1, 2], $keys($tenant->andWhere('team', 'north')));
        self::assertSame([1], $keys($tenant->filter('rating', Operator::AtMost, 2)));
        self::assertSame([2, 3], $keys($tenant->filter('rating', Operator::GreaterThan, 1)));
        self::assertSame([1, 3], $keys($tenant->filter('rating', Operator::In, [1, 5])));
        self::assertSame([3], $keys($tenant->filter('team', Operator::Equals, 'south')));
        self::assertSame([2, 3], $keys($tenant->filter('weight', Operator::AtLeast, 1.5)));
        self::assertSame([1, 3], $keys($tenant->filter('weight', Operator::In, [0.5, 2.5])));
        self::assertSame([2], $keys(
            $tenant
                ->filter('noted_at', Operator::AtLeast, '2026-02-15T00:00:00Z')
                ->filter('noted_at', Operator::LessThan, '2026-03-15T00:00:00Z'),
        ));
    }

    public function test_a_scope_value_is_bound_not_spliced(): void
    {
        $this->note(1, 1, 'parcel late', columns: ['team' => 'north']);
        $this->note(2, 1, 'parcel late', columns: ['team' => "x' OR '1'='1"]);

        $result = $this->retriever()->search(
            new NotesCorpus,
            new SearchRequest('parcel', Scope::where('tenant_id', 1)->andWhere('team', "x' OR '1'='1")),
        );

        self::assertSame([2], $result->keys());
    }
}
