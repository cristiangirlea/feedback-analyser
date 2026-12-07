<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Exceptions\InvalidConfiguration;
use Citable\Retrieval\Ranking\ShippedRankings;
use Citable\Retrieval\RetrievalServiceProvider;
use Citable\Retrieval\SearchVector;
use Citable\Retrieval\Settings;
use Citable\Retrieval\Tests\Fixtures\NotesCorpus;
use Illuminate\Support\ServiceProvider;

final class PackageTest extends TestCase
{
    public function test_the_config_and_the_migration_can_be_published(): void
    {
        $config = ServiceProvider::pathsToPublish(RetrievalServiceProvider::class, 'retrieval-config');
        $migrations = ServiceProvider::pathsToPublish(RetrievalServiceProvider::class, 'retrieval-migrations');

        self::assertCount(1, $config);
        self::assertFileExists((string) array_key_first($config));
        self::assertCount(1, $migrations);
        self::assertDirectoryExists((string) array_key_first($migrations));
    }

    public function test_the_settings_come_from_the_config(): void
    {
        self::assertNotNull($this->app);
        $settings = $this->app->make(Settings::class);

        self::assertEquals(new Settings('keyword-en-v1', 10, 1000, true, false, null, null, 5000), $settings);
    }

    public function test_the_published_defaults_store_the_text_and_no_digest(): void
    {
        $config = require __DIR__.'/../config/retrieval.php';

        self::assertIsArray($config);
        self::assertTrue($config['store_query_text']);
        self::assertFalse($config['query_digest']);
        self::assertNull($config['query_digest_key']);
    }

    public function test_a_config_value_of_the_wrong_type_is_refused(): void
    {
        $this->expectException(InvalidConfiguration::class);

        Settings::fromArray([
            'ranking' => 'keyword-en-v1', 'default_limit' => '10', 'max_query_length' => 1000,
            'store_query_text' => true, 'query_digest' => false, 'timeout_ms' => 5000,
        ]);
    }

    public function test_a_time_budget_outside_its_range_is_refused(): void
    {
        $this->expectException(InvalidConfiguration::class);

        new Settings(timeoutMilliseconds: 0);
    }

    public function test_the_search_vector_expression_follows_the_weighted_fields(): void
    {
        $version = ShippedRankings::keywordEnglishV1();

        self::assertSame(
            "setweight(to_tsvector('english'::regconfig, coalesce(\"title\", '')), 'A')"
            ." || setweight(to_tsvector('english'::regconfig, coalesce(\"body\", '')), 'D')",
            SearchVector::expression(new NotesCorpus, $version),
        );
        self::assertSame(
            "to_tsvector('english'::regconfig, coalesce(\"body\", ''))",
            SearchVector::expression(new NotesCorpus(weightedFields: []), $version),
        );
    }
}
