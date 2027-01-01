<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Exceptions\InvalidConfiguration;
use Citable\Retrieval\Exceptions\SearchFailed;
use Citable\Retrieval\Operator;
use Citable\Retrieval\Outcome;
use Citable\Retrieval\Ranking\ShippedRankings;
use Citable\Retrieval\Record\DatabaseSearchRecorder;
use Citable\Retrieval\Record\SearchRecord;
use Citable\Retrieval\Record\SearchRecorder;
use Citable\Retrieval\Retriever;
use Citable\Retrieval\Scope;
use Citable\Retrieval\SearchRequest;
use Citable\Retrieval\Settings;
use Citable\Retrieval\Tests\Fixtures\NotesCorpus;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Throwable;

final class SearchRecordTest extends TestCase
{
    private const string UUID_V4 = '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';

    private const string KEY = 'a-test-key-of-at-least-32-bytes-long';

    private string|false $ignoreArgs = false;

    /**
     * @return array<array-key, mixed>
     */
    private static function decoded(mixed $value): array
    {
        self::assertIsString($value);
        $decoded = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @param  class-string  $class
     * @return list<string>
     */
    private static function publicMethods(string $class): array
    {
        return array_map(
            static fn (ReflectionMethod $method): string => $method->getName(),
            (new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC),
        );
    }

    private static function assertNothingOf(Throwable $thrown, string ...$secrets): void
    {
        self::assertNull($thrown->getPrevious());
        foreach ($secrets as $secret) {
            self::assertStringNotContainsString($secret, $thrown->getMessage());
        }
        // With arguments kept in traces, no frame may hold the driver's exception or a bound word.
        self::assertSame('0', ini_get('zend.exception_ignore_args'));
        $pending = array_map(static fn (array $frame): mixed => $frame['args'] ?? [], $thrown->getTrace());
        self::assertNotSame([], $pending);
        while ($pending !== []) {
            $value = array_pop($pending);
            if (is_array($value)) {
                array_push($pending, ...array_values($value));
            }
            self::assertNotInstanceOf(Throwable::class, $value);
            if (is_string($value)) {
                foreach ($secrets as $secret) {
                    self::assertStringNotContainsString($secret, $value);
                }
            }
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->ignoreArgs = ini_set('zend.exception_ignore_args', '0');
    }

    protected function tearDown(): void
    {
        if (is_string($this->ignoreArgs)) {
            ini_set('zend.exception_ignore_args', $this->ignoreArgs);
        }

        parent::tearDown();
    }

    public function test_a_search_with_hits_is_recorded_with_its_ranking_version(): void
    {
        $this->note(1, 1, 'parcel late', columns: ['rating' => 1]);
        $this->note(2, 1, 'the parcel arrived early', columns: ['rating' => 2]);
        $scope = Scope::where('tenant_id', 1)->andWhere('team', 'none')->filter('rating', Operator::AtMost, 2);

        $result = $this->retriever()->search(new NotesCorpus, new SearchRequest('late parcel', $scope, 5));
        $record = $this->record($result->recordId);

        self::assertSame(1, $this->recordCount());
        self::assertSame($result->recordId, $record['id']);
        self::assertSame('notes', $record['corpus']);
        self::assertSame('keyword', $record['mode']);
        self::assertSame(ShippedRankings::KEYWORD_ENGLISH_V1, $record['ranking_version']);
        self::assertSame('tenant_id', $record['scope_column']);
        self::assertSame('1', $record['scope_value']);
        self::assertEquals(
            [
                'constraints' => ['tenant_id' => 1, 'team' => 'none'],
                'filters' => [['column' => 'rating', 'operator' => '<=', 'value' => 2]],
            ],
            self::decoded($record['scope']),
        );
        self::assertNull($record['query_digest']);
        self::assertSame('late parcel', $record['query_text']);
        self::assertSame(5, $record['result_limit']);
        self::assertSame(2, $record['result_count']);
        self::assertFalse($record['floor_refused']);
        self::assertGreaterThan(0, $record['duration_us']);
        self::assertNotNull($record['searched_at']);
        self::assertSame(
            array_map(static fn ($hit): array => ['key' => $hit->key, 'score' => $hit->score], $result->hits),
            self::decoded($record['results']),
        );
        self::assertSame([1, 2], $result->keys());
    }

    public function test_the_policy_column_is_the_first_required_one_whatever_the_caller_wrote_first(): void
    {
        $this->note(1, 1, 'the parcel arrived late', columns: ['team' => 'north']);
        $scope = Scope::where('team', 'north')->andWhere('tenant_id', 1);

        $record = $this->record($this->retriever()->search(new NotesCorpus, new SearchRequest('parcel', $scope))->recordId);

        self::assertSame('tenant_id', $record['scope_column']);
        self::assertSame('1', $record['scope_value']);
        self::assertEquals(['constraints' => ['tenant_id' => 1, 'team' => 'north'], 'filters' => []], self::decoded($record['scope']));
    }

    public function test_booleans_floats_and_lists_are_recorded_as_they_were_given(): void
    {
        DB::unprepared('ALTER TABLE notes ADD COLUMN archived boolean NOT NULL DEFAULT false');
        $this->note(1, 1, 'the parcel arrived late');
        $corpus = new NotesCorpus(requiredScopeColumns: ['archived', 'tenant_id']);
        $scope = Scope::where('tenant_id', 1)
            ->andWhere('archived', false)
            ->filter('noted_at', Operator::AtMost, '2026-06-01T12:30:00.250000+02:00')
            ->filter('weight', Operator::AtLeast, 0.5)
            ->filter('rating', Operator::In, [3, 4]);

        $result = $this->retriever()->search($corpus, new SearchRequest('parcel', $scope));
        $record = $this->record($result->recordId);

        self::assertSame([1], $result->keys());
        self::assertSame('archived', $record['scope_column']);
        self::assertSame('false', $record['scope_value']);
        self::assertEquals(
            [
                'constraints' => ['archived' => false, 'tenant_id' => 1],
                'filters' => [
                    ['column' => 'noted_at', 'operator' => '<=', 'value' => '2026-06-01T12:30:00.250000+02:00'],
                    ['column' => 'weight', 'operator' => '>=', 'value' => 0.5],
                    ['column' => 'rating', 'operator' => 'in', 'value' => [3, 4]],
                ],
            ],
            self::decoded($record['scope']),
        );
    }

    public function test_the_search_and_its_record_use_the_configured_connection(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        self::assertNotNull($this->app);
        $config = $this->app->make(Repository::class);
        $config->set('database.connections.second', $config->get('database.connections.pgsql'));
        $this->retrieverWith(new Settings(connection: 'second'));
        // Open the connection first, so only the search's own statements are seen below.
        DB::connection('second')->getPdo();
        $used = [];
        DB::listen(static function (QueryExecuted $event) use (&$used): void {
            $used[] = $event->connectionName;
        });

        $result = $this->search('parcel');

        // The budget, the search, the rest of the budget and the record: all on the configured connection.
        self::assertSame(['second', 'second', 'second', 'second'], $used);
        self::assertSame([1], $result->keys());
        self::assertSame(1, $this->recordCount());
    }

    public function test_an_empty_result_is_recorded_with_its_ranking_version(): void
    {
        $this->note(1, 1, 'the parcel arrived late');

        foreach (['submarine' => Outcome::NoMatch, 'the and' => Outcome::EmptyQuery, '' => Outcome::EmptyQuery] as $query => $outcome) {
            $result = $this->search((string) $query);
            $record = $this->record($result->recordId);

            self::assertSame($outcome, $result->outcome);
            self::assertSame(ShippedRankings::KEYWORD_ENGLISH_V1, $record['ranking_version']);
            self::assertSame(0, $record['result_count']);
            self::assertSame([], self::decoded($record['results']));
            self::assertFalse($record['floor_refused']);
        }

        self::assertSame(3, $this->recordCount());
    }

    public function test_a_result_the_floor_refused_is_recorded_as_such(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        $this->variant('floor-high', scoreFloor: 1000.0);

        $result = $this->search('parcel', ranking: 'floor-high');
        $record = $this->record($result->recordId);

        self::assertSame('floor-high', $record['ranking_version']);
        self::assertTrue($record['floor_refused']);
        self::assertSame(0, $record['result_count']);
    }

    public function test_the_query_text_is_left_out_when_the_setting_says_so(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        $this->retrieverWith(new Settings(storeQueryText: false));

        $record = $this->record($this->search('parcel')->recordId);

        self::assertNull($record['query_text']);
        self::assertNull($record['query_digest']);
    }

    public function test_the_digest_is_keyed_when_it_is_switched_on(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        $this->retrieverWith(new Settings(storeQueryText: false, queryDigest: true, queryDigestKey: self::KEY));

        $record = $this->record($this->search('parcel')->recordId);

        self::assertNull($record['query_text']);
        self::assertSame(hash_hmac('sha256', 'parcel', self::KEY), $record['query_digest']);
        self::assertNotSame(hash('sha256', 'parcel'), $record['query_digest']);
    }

    public function test_a_digest_without_a_usable_key_refuses_the_search(): void
    {
        $this->note(1, 1, 'the parcel arrived late');

        foreach ([null, '', 'too-short'] as $key) {
            $this->retrieverWith(new Settings(queryDigest: true, queryDigestKey: $key));
            $before = $this->statementsRun();

            try {
                $this->search('parcel');
                self::fail('The search stored an unkeyed digest.');
            } catch (InvalidConfiguration) {
                self::assertSame($before, $this->statementsRun());
            }
        }

        self::assertSame(0, $this->recordCount());
    }

    public function test_record_ids_are_random_uuids(): void
    {
        $this->note(1, 1, 'the parcel arrived late');

        $ids = [];
        for ($n = 0; $n < 5; $n++) {
            $ids[] = $this->search('parcel')->recordId;
        }

        foreach ($ids as $id) {
            self::assertMatchesRegularExpression(self::UUID_V4, $id);
        }
        self::assertCount(5, array_unique($ids));
        self::assertSame(5, $this->recordCount());
    }

    public function test_a_record_cannot_be_updated(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        $id = $this->search('parcel')->recordId;

        try {
            DB::table('retrieval_searches')->where('id', $id)->update(['ranking_version' => 'another']);
            self::fail('The update went through.');
        } catch (QueryException $e) {
            self::assertStringContainsString('immutable', $e->getMessage());
        }

        self::assertSame(ShippedRankings::KEYWORD_ENGLISH_V1, $this->record($id)['ranking_version']);
    }

    public function test_the_package_offers_no_way_to_change_or_remove_a_record(): void
    {
        self::assertSame(['record'], self::publicMethods(SearchRecorder::class));
        self::assertSame(['__construct', 'record'], self::publicMethods(DatabaseSearchRecorder::class));
        self::assertSame(['__construct', 'search', 'searchWithContext'], self::publicMethods(Retriever::class));
        self::assertTrue((new ReflectionClass(SearchRecord::class))->isReadOnly());
    }

    public function test_a_search_the_database_refuses_writes_no_record_and_leaks_no_word(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        $this->retrieverWith(new Settings(storeQueryText: false));
        $scope = Scope::where('tenant_id', 1)->andWhere('team', 'hiddenteam');

        $request = new SearchRequest(implode(' ', ['zanzibar', 'xylophone']), $scope);

        try {
            $this->retriever()->search(new NotesCorpus(table: 'no_such_notes'), $request);
            self::fail('The search did not fail.');
        } catch (SearchFailed $e) {
            self::assertSame('42P01', $e->sqlState);
            self::assertFalse($e->timedOut());
            self::assertNothingOf($e, 'zanzibar', 'xylophone', 'hiddenteam');
        }

        self::assertSame(0, $this->recordCount());
    }

    public function test_a_record_the_database_refuses_leaks_no_word_and_returns_nothing(): void
    {
        $this->note(1, 1, 'the zanzibar parcel arrived late');
        DB::unprepared('ALTER TABLE retrieval_searches RENAME TO retrieval_searches_away');
        $request = new SearchRequest(implode(' ', ['zanzibar', 'xylophone']), Scope::where('tenant_id', 1));

        try {
            $this->retriever()->search(new NotesCorpus, $request);
            self::fail('The search returned without its record.');
        } catch (SearchFailed $e) {
            self::assertSame('42P01', $e->sqlState);
            self::assertNothingOf($e, 'zanzibar', 'xylophone');
        } finally {
            DB::unprepared('ALTER TABLE retrieval_searches_away RENAME TO retrieval_searches');
        }

        self::assertSame(0, $this->recordCount());
    }

    public function test_a_record_disappears_with_the_callers_rollback(): void
    {
        $this->note(1, 1, 'the parcel arrived late');

        DB::beginTransaction();
        $result = $this->search('parcel');
        self::assertSame(1, $this->recordCount());
        DB::rollBack();

        self::assertSame([1], $result->keys());
        self::assertMatchesRegularExpression(self::UUID_V4, $result->recordId);
        self::assertSame(0, $this->recordCount());
    }

    public function test_a_listener_that_throws_after_the_insert_leaves_no_record(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        DB::listen(static function (QueryExecuted $event): void {
            if (str_contains($event->sql, 'insert into "retrieval_searches"')) {
                throw new RuntimeException('the listener failed');
            }
        });

        try {
            $this->search('parcel');
            self::fail('The search returned although a listener threw.');
        } catch (RuntimeException $e) {
            self::assertSame('the listener failed', $e->getMessage());
        }

        self::assertSame(0, $this->recordCount());
    }

    public function test_a_failed_search_leaves_the_callers_transaction_usable(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        $request = new SearchRequest('parcel', Scope::where('tenant_id', 1));

        DB::beginTransaction();
        try {
            $this->retriever()->search(new NotesCorpus(table: 'no_such_notes'), $request);
            self::fail('The search did not fail.');
        } catch (SearchFailed) {
            self::assertSame(1, DB::table('notes')->count());
            self::assertSame([1], $this->retriever()->search(new NotesCorpus, $request)->keys());
        }
        DB::commit();

        self::assertSame(1, $this->recordCount());
    }

    public function test_a_search_over_its_time_budget_fails_without_a_record_or_a_word(): void
    {
        $this->note(1, 1, 'the zanzibar parcel arrived late');
        self::assertNotNull($this->app);
        $config = $this->app->make(Repository::class);
        $config->set('database.connections.locker', $config->get('database.connections.pgsql'));
        $this->retrieverWith(new Settings(storeQueryText: false, timeoutMilliseconds: 200));
        $request = new SearchRequest(implode(' ', ['zanzibar', 'xylophone']), Scope::where('tenant_id', 1));
        $locker = DB::connection('locker');

        // Another session holds the table, so the search waits until its budget runs out.
        $locker->beginTransaction();
        try {
            $locker->statement('LOCK TABLE notes IN ACCESS EXCLUSIVE MODE');
            $started = hrtime(true);
            try {
                $this->retriever()->search(new NotesCorpus, $request);
                self::fail('The search outlived its budget.');
            } catch (SearchFailed $e) {
                self::assertTrue($e->timedOut());
                self::assertSame('57014', $e->sqlState);
                self::assertNothingOf($e, 'zanzibar', 'xylophone');
            }
            self::assertLessThan(5.0, (hrtime(true) - $started) / 1e9);
        } finally {
            $locker->rollBack();
        }

        self::assertSame(0, $this->recordCount());
        self::assertSame('0', DB::scalar("SELECT current_setting('statement_timeout')"));
        self::assertSame([1], $this->retriever()->search(new NotesCorpus, $request)->keys());
    }

    public function test_the_time_budget_does_not_stay_on_the_callers_transaction(): void
    {
        $this->note(1, 1, 'the parcel arrived late');

        DB::beginTransaction();
        DB::statement("SET LOCAL statement_timeout = '45s'");
        $this->search('parcel');
        $after = DB::scalar("SELECT current_setting('statement_timeout')");
        DB::rollBack();

        self::assertSame('45s', $after);
    }

    public function test_a_list_changed_after_the_search_is_recorded_as_it_was_searched(): void
    {
        $this->note(1, 1, 'the parcel arrived late', columns: ['rating' => 3]);
        $rating = 3;
        $list = [&$rating];
        $scope = Scope::where('tenant_id', 1)->filter('rating', Operator::In, $list);
        DB::listen(static function (QueryExecuted $event) use (&$rating): void {
            if (str_contains($event->sql, 'ts_headline')) {
                $rating = 4;
            }
        });

        $result = $this->retriever()->search(new NotesCorpus, new SearchRequest('parcel', $scope));

        self::assertSame(4, $rating);
        self::assertSame([1], $result->keys());
        self::assertEquals(
            [['column' => 'rating', 'operator' => 'in', 'value' => [3]]],
            self::decoded($this->record($result->recordId)['scope'])['filters'],
        );
    }

    public function test_a_record_stays_with_the_callers_commit(): void
    {
        $this->note(1, 1, 'the parcel arrived late');

        DB::beginTransaction();
        $result = $this->search('parcel');
        DB::commit();

        self::assertSame($result->recordId, $this->record($result->recordId)['id']);
    }

    public function test_no_result_is_returned_when_the_record_cannot_be_written(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        self::assertNotNull($this->app);
        $this->app->instance(SearchRecorder::class, new class implements SearchRecorder
        {
            public function record(SearchRecord $record): never
            {
                throw new RuntimeException('the store is down');
            }
        });

        $this->expectExceptionMessage('the store is down');
        $this->search('parcel');
    }

    public function test_a_host_can_supply_its_own_recorder(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        $recorder = new class implements SearchRecorder
        {
            /** @var list<SearchRecord> */
            public array $records = [];

            public function record(SearchRecord $record): void
            {
                $this->records[] = $record;
            }
        };
        self::assertNotNull($this->app);
        $this->app->instance(SearchRecorder::class, $recorder);

        $result = $this->search('parcel');

        self::assertCount(1, $recorder->records);
        self::assertSame($result->recordId, $recorder->records[0]->id);
        self::assertSame(ShippedRankings::KEYWORD_ENGLISH_V1, $recorder->records[0]->rankingVersion);
        self::assertSame(0, $this->recordCount());
    }
}
