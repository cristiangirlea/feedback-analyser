<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Ranking\RankingRegistry;
use Citable\Retrieval\Ranking\RankingVersion;
use Citable\Retrieval\Ranking\ShippedRankings;
use Citable\Retrieval\Record\AnswerRecorder;
use Citable\Retrieval\Record\SearchRecorder;
use Citable\Retrieval\RetrievalServiceProvider;
use Citable\Retrieval\Retriever;
use Citable\Retrieval\Scope;
use Citable\Retrieval\SearchRequest;
use Citable\Retrieval\SearchResult;
use Citable\Retrieval\SearchVector;
use Citable\Retrieval\Settings;
use Citable\Retrieval\Tests\Fixtures\NotesCorpus;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    private int $statements = 0;

    protected function getPackageProviders($app): array
    {
        return [RetrievalServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $config = $app->make(Repository::class);
        $config->set('database.default', 'pgsql');
        $config->set('database.connections.pgsql', [
            'driver' => 'pgsql',
            'host' => getenv('DB_HOST') ?: '127.0.0.1',
            'port' => getenv('DB_PORT') ?: '5432',
            'database' => getenv('DB_DATABASE') ?: 'retrieval',
            'username' => getenv('DB_USERNAME') ?: 'postgres',
            'password' => getenv('DB_PASSWORD') ?: '',
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $vector = SearchVector::expression(new NotesCorpus, ShippedRankings::keywordEnglishV1());
        DB::unprepared('DROP TABLE IF EXISTS notes');
        DB::unprepared(<<<SQL
            CREATE TABLE notes (
                id bigint PRIMARY KEY,
                tenant_id integer NOT NULL,
                team text NOT NULL DEFAULT 'none',
                rating integer NOT NULL DEFAULT 3,
                noted_at timestamptz NOT NULL DEFAULT '2026-01-01T00:00:00Z',
                weight double precision NOT NULL DEFAULT 1.0,
                title text NOT NULL DEFAULT '',
                body text,
                search_vector tsvector GENERATED ALWAYS AS ({$vector}) STORED
            )
            SQL);
        DB::unprepared('CREATE INDEX notes_search_vector ON notes USING gin (search_vector)');

        DB::listen(function (): void {
            $this->statements++;
        });
    }

    protected function tearDown(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS notes');

        parent::tearDown();
    }

    /**
     * @param  array<string, int|float|string|null>  $columns
     */
    protected function note(int $id, int $tenant, string $body, string $title = '', array $columns = []): void
    {
        DB::table('notes')->insert(['id' => $id, 'tenant_id' => $tenant, 'title' => $title, 'body' => $body, ...$columns]);
    }

    protected function retriever(): Retriever
    {
        return $this->app()->make(Retriever::class);
    }

    protected function retrieverWith(Settings $settings): Retriever
    {
        $this->app()->instance(Settings::class, $settings);
        $this->app()->forgetInstance(SearchRecorder::class);
        $this->app()->forgetInstance(AnswerRecorder::class);
        $this->app()->forgetInstance(Retriever::class);

        return $this->retriever();
    }

    protected function define(RankingVersion $version): RankingVersion
    {
        $this->app()->make(RankingRegistry::class)->register($version);

        return $version;
    }

    /** A copy of the shipped ranking under another name, with some values changed. */
    protected function variant(string $name, ?float $scoreFloor = null, ?int $maxTerms = null): RankingVersion
    {
        $shipped = ShippedRankings::keywordEnglishV1();

        return $this->define(new RankingVersion(
            $name,
            $scoreFloor ?? $shipped->scoreFloor,
            $shipped->textSearchConfig,
            $shipped->weights,
            $shipped->normalisation,
            $shipped->querySyntax,
            $maxTerms ?? $shipped->maxTerms,
            $shipped->commonTermShare,
            $shipped->commonTermMinRows,
        ));
    }

    protected function search(string $query, int $tenant = 1, ?int $limit = null, ?string $ranking = null): SearchResult
    {
        return $this->retriever()->search(
            new NotesCorpus,
            new SearchRequest($query, Scope::where('tenant_id', $tenant), $limit, ranking: $ranking),
        );
    }

    protected function statementsRun(): int
    {
        return $this->statements;
    }

    protected function recordCount(): int
    {
        return DB::table('retrieval_searches')->count();
    }

    /**
     * @return array<string, mixed>
     */
    protected function record(string $id): array
    {
        $row = DB::table('retrieval_searches')->where('id', $id)->first();
        self::assertNotNull($row);

        $values = [];
        foreach (get_object_vars($row) as $column => $value) {
            $values[(string) $column] = $value;
        }

        return $values;
    }

    private function app(): Application
    {
        self::assertNotNull($this->app);

        return $this->app;
    }
}
