<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Exceptions\InvalidConfiguration;
use Citable\Retrieval\Exceptions\InvalidCorpus;
use Citable\Retrieval\Exceptions\InvalidIdentifier;
use Citable\Retrieval\Exceptions\InvalidQuery;
use Citable\Retrieval\Exceptions\InvalidVector;
use Citable\Retrieval\Exceptions\LimitOutOfBounds;
use Citable\Retrieval\Exceptions\RetrievalException;
use Citable\Retrieval\Exceptions\ScopeRequired;
use Citable\Retrieval\Exceptions\SearchFailed;
use Citable\Retrieval\Exceptions\UnknownRanking;
use Citable\Retrieval\Mode;
use Citable\Retrieval\QueryVector;
use Citable\Retrieval\Ranking\FusionVersion;
use Citable\Retrieval\Ranking\VectorRankingVersion;
use Citable\Retrieval\Scope;
use Citable\Retrieval\SearchRequest;
use Citable\Retrieval\Settings;
use Citable\Retrieval\Tests\Fixtures\NotesCorpus;
use Citable\Retrieval\Tests\Fixtures\VectorNotesCorpus;
use Closure;
use Illuminate\Contracts\Config\Repository;
use PHPUnit\Framework\Attributes\DataProvider;

final class VectorRefusalTest extends VectorTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->vnote(1, 1, [1, 0, 0], 'the parcel arrived late');
    }

    /**
     * @param  class-string<RetrievalException>  $exception
     * @param  Closure(): mixed  $search
     */
    private function assertRefused(string $exception, Closure $search): void
    {
        $before = $this->statementsRun();

        try {
            $search();
            self::fail('The search was not refused.');
        } catch (RetrievalException $e) {
            self::assertInstanceOf($exception, $e);
        }

        self::assertSame($before, $this->statementsRun(), 'A refused search ran a query.');
        self::assertSame(0, $this->recordCount());
    }

    /**
     * @return array<string, array{array<array-key, mixed>}>
     */
    public static function badVectors(): array
    {
        return [
            'empty' => [[]],
            'too few values' => [[1.0, 0.0]],
            'too many values' => [[1.0, 0.0, 0.0, 0.0]],
            'not a number' => [[NAN, 1.0, 0.0]],
            'infinite' => [[INF, 1.0, 0.0]],
            'negative infinite' => [[1.0, -INF, 0.0]],
            'beyond single precision' => [[1.0e39, 1.0, 0.0]],
            'numeric string' => [['1', 0.0, 0.0]],
            'boolean' => [[true, 0.0, 0.0]],
            'null' => [[null, 1.0, 0.0]],
            'nested list' => [[[1.0], 0.0, 0.0]],
            'keyed values' => [['x' => 1.0, 'y' => 0.0, 'z' => 0.0]],
            'list out of order' => [[1 => 1.0, 0 => 0.0, 2 => 0.0]],
            'zeros' => [[0, 0.0, 0]],
            'negative zeros' => [[-0.0, 0.0, -0.0]],
            'zero in single precision' => [[1.0e-50, 0.0, 0.0]],
            'too small to measure' => [[1.0e-30, 0.0, 1.0e-30]],
            'length beyond single precision' => [[1.0e25, 1.0, 0.0]],
        ];
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    #[DataProvider('badVectors')]
    public function test_a_bad_vector_is_refused_in_the_vector_mode(array $values): void
    {
        $this->assertRefused(InvalidVector::class, fn () => $this->vectorSearch($values));
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    #[DataProvider('badVectors')]
    public function test_a_bad_vector_is_refused_in_the_fused_mode(array $values): void
    {
        $this->assertRefused(InvalidVector::class, fn () => $this->fusedSearch('parcel', $values));
    }

    public function test_a_missing_vector_is_refused_in_both_modes(): void
    {
        foreach ([Mode::Vector, Mode::Fused] as $mode) {
            $this->assertRefused(InvalidVector::class, fn () => $this->retriever()->search(
                new VectorNotesCorpus,
                new SearchRequest('', Scope::where('tenant_id', 1), mode: $mode, ranking: $mode === Mode::Vector ? self::VECTOR : self::FUSED),
            ));
        }
    }

    public function test_a_vector_from_another_model_is_refused_in_both_modes(): void
    {
        foreach ([[Mode::Vector, self::VECTOR], [Mode::Fused, self::FUSED]] as [$mode, $ranking]) {
            foreach (['test-model@sha256:0123abce', 'other-model', strtoupper(self::MODEL), ''] as $model) {
                $this->assertRefused(InvalidVector::class, fn () => $this->retriever()->search(
                    new VectorNotesCorpus,
                    new SearchRequest('', Scope::where('tenant_id', 1), mode: $mode, ranking: $ranking, vector: new QueryVector([1.0, 0.0, 0.0], $model)),
                ));
            }
        }
    }

    public function test_a_corpus_that_is_not_a_vector_corpus_is_refused(): void
    {
        foreach ([[Mode::Vector, self::VECTOR], [Mode::Fused, self::FUSED]] as [$mode, $ranking]) {
            $this->assertRefused(InvalidCorpus::class, fn () => $this->retriever()->search(
                new NotesCorpus,
                new SearchRequest('', Scope::where('tenant_id', 1), mode: $mode, ranking: $ranking, vector: new QueryVector([1.0, 0.0, 0.0], self::MODEL)),
            ));
        }
    }

    public function test_a_corpus_of_another_dimension_count_is_refused(): void
    {
        foreach ([[Mode::Vector, self::VECTOR], [Mode::Fused, self::FUSED]] as [$mode, $ranking]) {
            $this->assertRefused(InvalidCorpus::class, fn () => $this->retriever()->search(
                new VectorNotesCorpus(dimensions: 4),
                new SearchRequest('', Scope::where('tenant_id', 1), mode: $mode, ranking: $ranking, vector: new QueryVector([1.0, 0.0, 0.0, 0.0], self::MODEL)),
            ));
        }
    }

    public function test_a_connection_that_is_not_postgresql_is_refused(): void
    {
        self::assertNotNull($this->app);
        $this->app->make(Repository::class)->set('database.connections.lite', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->retrieverWith(new Settings(connection: 'lite'));

        foreach ([[Mode::Vector, self::VECTOR], [Mode::Fused, self::FUSED]] as [$mode, $ranking]) {
            $this->assertRefused(InvalidConfiguration::class, fn () => $this->retriever()->search(
                new VectorNotesCorpus,
                new SearchRequest('', Scope::where('tenant_id', 1), mode: $mode, ranking: $ranking, vector: new QueryVector([1.0, 0.0, 0.0], self::MODEL)),
            ));
        }
    }

    public function test_a_database_error_in_a_vector_search_leaks_no_value_and_writes_no_record(): void
    {
        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        try {
            foreach ([[Mode::Vector, self::VECTOR, ''], [Mode::Fused, self::FUSED, 'parcel']] as [$mode, $ranking, $query]) {
                try {
                    // A text column where the vector column should be: PostgreSQL refuses the distance.
                    $this->retriever()->search(
                        new VectorNotesCorpus(vectorColumn: 'title'),
                        new SearchRequest($query, Scope::where('tenant_id', 1), mode: $mode, ranking: $ranking, vector: new QueryVector([0.8125, 0.4375, 0.0625], self::MODEL)),
                    );
                    self::fail('The search did not fail.');
                } catch (SearchFailed $e) {
                    self::assertNull($e->getPrevious());
                    self::assertNotNull($e->sqlState);
                    // No frame may hold the driver's exception or the vector as bound text.
                    $pending = array_map(static fn (array $frame): mixed => $frame['args'] ?? [], $e->getTrace());
                    while ($pending !== []) {
                        $value = array_pop($pending);
                        if (is_array($value)) {
                            array_push($pending, ...array_values($value));
                        }
                        self::assertNotInstanceOf(\Throwable::class, $value);
                        if (is_string($value)) {
                            self::assertStringNotContainsString('0.8125', $value);
                        }
                    }
                    self::assertStringNotContainsString('0.8125', $e->getMessage());
                }
            }
        } finally {
            if (is_string($ignoreArgs)) {
                ini_set('zend.exception_ignore_args', $ignoreArgs);
            }
        }

        self::assertSame(0, $this->recordCount());
    }

    public function test_a_corpus_dimension_count_outside_its_range_is_refused(): void
    {
        foreach ([0, VectorRankingVersion::MAX_DIMENSIONS + 1] as $dimensions) {
            $this->assertRefused(InvalidCorpus::class, fn () => $this->retriever()->search(
                new VectorNotesCorpus(dimensions: $dimensions),
                new SearchRequest('', Scope::where('tenant_id', 1), mode: Mode::Vector, ranking: self::VECTOR, vector: new QueryVector([1.0, 0.0, 0.0], self::MODEL)),
            ));
        }
    }

    public function test_a_vector_column_name_that_is_sql_is_refused(): void
    {
        $this->assertRefused(InvalidIdentifier::class, fn () => $this->retriever()->search(
            new VectorNotesCorpus(vectorColumn: 'embedding <=> embedding'),
            new SearchRequest('', Scope::where('tenant_id', 1), mode: Mode::Vector, ranking: self::VECTOR, vector: new QueryVector([1.0, 0.0, 0.0], self::MODEL)),
        ));
    }

    public function test_a_vector_search_takes_no_words(): void
    {
        $this->assertRefused(InvalidQuery::class, fn () => $this->retriever()->search(
            new VectorNotesCorpus,
            new SearchRequest('parcel', Scope::where('tenant_id', 1), mode: Mode::Vector, ranking: self::VECTOR, vector: new QueryVector([1.0, 0.0, 0.0], self::MODEL)),
        ));
    }

    public function test_a_keyword_search_takes_no_vector(): void
    {
        $this->assertRefused(InvalidVector::class, fn () => $this->retriever()->search(
            new VectorNotesCorpus,
            new SearchRequest('parcel', Scope::where('tenant_id', 1), vector: new QueryVector([1.0, 0.0, 0.0], self::MODEL)),
        ));
    }

    public function test_the_vector_and_fused_modes_name_their_own_kind_of_version(): void
    {
        $cases = [
            [Mode::Vector, null],
            [Mode::Fused, null],
            [Mode::Vector, self::KEYWORD],
            [Mode::Vector, self::FUSED],
            [Mode::Fused, self::VECTOR],
            [Mode::Fused, 'keyword-en-v1'],
            [Mode::Vector, 'nobody-defined-this'],
            [Mode::Fused, "fused\nforged"],
        ];
        foreach ($cases as [$mode, $ranking]) {
            $this->assertRefused(UnknownRanking::class, fn () => $this->retriever()->search(
                new VectorNotesCorpus,
                new SearchRequest('', Scope::where('tenant_id', 1), mode: $mode, ranking: $ranking, vector: new QueryVector([1.0, 0.0, 0.0], self::MODEL)),
            ));
        }
    }

    public function test_a_keyword_search_cannot_name_a_vector_or_fusion_version(): void
    {
        foreach ([self::VECTOR, self::FUSED] as $ranking) {
            $this->assertRefused(UnknownRanking::class, fn () => $this->search('parcel', ranking: $ranking));
        }
    }

    public function test_a_fused_limit_over_the_versions_maximum_is_refused(): void
    {
        $this->registry()->register(new FusionVersion('fused-small', self::KEYWORD, self::VECTOR, maxLimit: 5));

        $this->assertRefused(LimitOutOfBounds::class, fn () => $this->fusedSearch('parcel', [1, 0, 0], limit: 6, ranking: 'fused-small'));
        self::assertSame([1], $this->fusedSearch('parcel', [1, 0, 0], limit: 5, ranking: 'fused-small')->keys());
    }

    public function test_a_vector_search_without_a_scope_is_refused(): void
    {
        $this->assertRefused(ScopeRequired::class, fn () => $this->retriever()->search(
            new VectorNotesCorpus,
            new SearchRequest('', null, mode: Mode::Vector, ranking: self::VECTOR, vector: new QueryVector([1.0, 0.0, 0.0], self::MODEL)),
        ));
    }
}
