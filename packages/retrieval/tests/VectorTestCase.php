<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Mode;
use Citable\Retrieval\QueryVector;
use Citable\Retrieval\Ranking\FusionVersion;
use Citable\Retrieval\Ranking\RankingRegistry;
use Citable\Retrieval\Ranking\VectorRankingVersion;
use Citable\Retrieval\Scope;
use Citable\Retrieval\SearchRequest;
use Citable\Retrieval\SearchResult;
use Citable\Retrieval\Tests\Fixtures\VectorNotesCorpus;
use Illuminate\Support\Facades\DB;

/** The notes table with a vector column, and test-only vector and fusion versions. */
abstract class VectorTestCase extends TestCase
{
    protected const string MODEL = 'test-model@sha256:0123abcd';

    protected const string VECTOR = 'vector-test';

    protected const string FUSED = 'fused-test';

    // A keyword version with no floor, so the keyword ranks in fused tests are the matching rows.
    protected const string KEYWORD = 'keyword-no-floor';

    protected function dimensions(): int
    {
        return 3;
    }

    protected function setUp(): void
    {
        parent::setUp();

        DB::unprepared('CREATE EXTENSION IF NOT EXISTS vector');
        DB::unprepared('ALTER TABLE notes ADD COLUMN embedding vector('.$this->dimensions().')');

        $this->variant(self::KEYWORD, scoreFloor: 0.0);
        $this->registry()->register(new VectorRankingVersion(self::VECTOR, self::MODEL, $this->dimensions(), -1.0));
        $this->registry()->register(new FusionVersion(self::FUSED, self::KEYWORD, self::VECTOR));
    }

    protected function registry(): RankingRegistry
    {
        self::assertNotNull($this->app);

        return $this->app->make(RankingRegistry::class);
    }

    /**
     * @param  list<int|float>|null  $vector
     * @param  array<string, int|float|string|null>  $columns
     */
    protected function vnote(int $id, int $tenant, ?array $vector, string $body = '', string $title = '', array $columns = []): void
    {
        $this->note($id, $tenant, $body, $title, [...$columns, 'embedding' => $vector === null ? null : json_encode($vector, JSON_THROW_ON_ERROR)]);
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    protected function vectorSearch(array $values, int $tenant = 1, ?int $limit = null, string $ranking = self::VECTOR, ?Scope $scope = null): SearchResult
    {
        return $this->retriever()->search(new VectorNotesCorpus($this->dimensions()), new SearchRequest(
            '',
            $scope ?? Scope::where('tenant_id', $tenant),
            $limit,
            Mode::Vector,
            $ranking,
            new QueryVector($values, self::MODEL),
        ));
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    protected function fusedSearch(string $query, array $values, int $tenant = 1, ?int $limit = null, string $ranking = self::FUSED, ?Scope $scope = null): SearchResult
    {
        return $this->retriever()->search(new VectorNotesCorpus($this->dimensions()), new SearchRequest(
            $query,
            $scope ?? Scope::where('tenant_id', $tenant),
            $limit,
            Mode::Fused,
            $ranking,
            new QueryVector($values, self::MODEL),
        ));
    }

    /** The next double above a value, for a floor just over a score. */
    protected static function nextUp(float $value): float
    {
        $parts = unpack('q', pack('d', $value));
        self::assertIsArray($parts);
        self::assertIsInt($parts[1]);
        self::assertGreaterThan(0.0, $value);
        $next = unpack('d', pack('q', $parts[1] + 1));
        self::assertIsArray($next);
        self::assertIsFloat($next[1]);

        return $next[1];
    }
}
