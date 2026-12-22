<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Exceptions\InvalidBudget;
use Citable\Retrieval\Exceptions\InvalidConfiguration;
use Citable\Retrieval\Exceptions\InvalidQuery;
use Citable\Retrieval\Exceptions\RerankFailed;
use Citable\Retrieval\Exceptions\ScopeRequired;
use Citable\Retrieval\Exceptions\SearchFailed;
use Citable\Retrieval\Hit;
use Citable\Retrieval\ListRank;
use Citable\Retrieval\Mode;
use Citable\Retrieval\Operator;
use Citable\Retrieval\Outcome;
use Citable\Retrieval\QueryVector;
use Citable\Retrieval\Ranking\FusionVersion;
use Citable\Retrieval\Rerank\Candidate;
use Citable\Retrieval\Rerank\RerankAnswer;
use Citable\Retrieval\Rerank\Reranker;
use Citable\Retrieval\Rerank\RerankScore;
use Citable\Retrieval\Rerank\ScriptedReranker;
use Citable\Retrieval\Retriever;
use Citable\Retrieval\Scope;
use Citable\Retrieval\SearchRequest;
use Citable\Retrieval\SearchResult;
use Citable\Retrieval\Settings;
use Citable\Retrieval\Tests\Fixtures\VectorNotesCorpus;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class RerankSearchTest extends VectorTestCase
{
    // Words that appear in the candidates' text and nowhere in a query, so a copy of a text would show.
    private const array TEXT_MARKERS = ['wombat', 'quokka', 'pangolin', 'axolotl'];

    /**
     * The fused order for "parcel" and [1, 0, 0] is 2, 1, 3, 4 (see FusedSearchTest); row 9 is
     * another tenant's and is never a candidate.
     */
    private function fixture(): void
    {
        $this->vnote(1, 1, [0, 1, 0], 'about a delivery wombat', title: 'parcel', columns: ['rating' => 5]);
        $this->vnote(2, 1, [1, 0, 0], 'parcel arrived quokka', columns: ['rating' => 1]);
        $this->vnote(3, 1, [0.9, 0.1, 0], 'the box was late pangolin', columns: ['rating' => 4]);
        $this->vnote(4, 1, null, 'the parcel arrived four days late and nobody told us about the delay axolotl', columns: ['rating' => 3]);
        $this->vnote(9, 2, [1, 0, 0], 'parcel of another tenant');
    }

    private function bind(Reranker $reranker, ?Settings $settings = null): void
    {
        self::assertNotNull($this->app);
        $this->app->instance(Reranker::class, $reranker);
        $this->retrieverWith($settings ?? new Settings);
    }

    private function rerankSearch(string $query = 'parcel', ?int $limit = null, string $ranking = self::FUSED, ?Scope $scope = null, ?int $budget = null): SearchResult
    {
        return $this->retriever()->search(new VectorNotesCorpus($this->dimensions()), new SearchRequest(
            $query,
            $scope ?? Scope::where('tenant_id', 1),
            $limit,
            Mode::FusedRerank,
            $ranking,
            new QueryVector([1, 0, 0], self::MODEL),
            $budget,
        ));
    }

    /**
     * @return list<float>
     */
    private static function scores(SearchResult $result): array
    {
        return array_map(static fn (Hit $hit): float => $hit->score, $result->hits);
    }

    /**
     * @return list<mixed>
     */
    private function decodedResults(string $id): array
    {
        $results = $this->record($id)['results'];
        self::assertIsString($results);
        $decoded = json_decode($results, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertTrue(array_is_list($decoded));

        return $decoded;
    }

    public function test_the_kept_hits_follow_the_rerankers_score(): void
    {
        $this->fixture();
        $fused = $this->fusedSearch('parcel', [1, 0, 0]);
        self::assertSame([2, 1, 3, 4], $fused->keys());
        $this->bind(new ScriptedReranker([1 => 0.9, 4 => 0.8, 2 => 0.1, 3 => 0.5], name: 'cross-encoder@v3'));

        $result = $this->rerankSearch(limit: 3);

        self::assertSame(Mode::FusedRerank, $result->mode);
        self::assertSame(self::FUSED, $result->rankingVersion);
        self::assertSame('cross-encoder@v3', $result->reranker);
        self::assertSame(Outcome::Hits, $result->outcome);
        self::assertSame([1, 4, 3], $result->keys());
        self::assertSame([0.9, 0.8, 0.5], self::scores($result));
        // Each kept hit keeps its fused rank and score beside the ranks of the two lists.
        self::assertEquals(new ListRank(2, $fused->hits[1]->score), $result->hits[0]->lists['fused']);
        self::assertEquals(new ListRank(4, $fused->hits[3]->score), $result->hits[1]->lists['fused']);
        self::assertEquals(new ListRank(3, $fused->hits[2]->score), $result->hits[2]->lists['fused']);
        self::assertEquals($fused->hits[1]->lists['keyword'], $result->hits[0]->lists['keyword']);
        self::assertSame($fused->hits[1]->excerpt, $result->hits[0]->excerpt);
    }

    public function test_equal_reranker_scores_keep_the_fused_order(): void
    {
        $this->fixture();
        $this->bind(new ScriptedReranker([2 => 0.5, 1 => 0.5, 3 => 0.9, 4 => 0.1]));

        // 3 first by its score; 2 and 1 tie, and go by fused rank (2 before 1), not by key.
        self::assertSame([3, 2, 1, 4], $this->rerankSearch()->keys());
    }

    public function test_only_the_text_reads_scope_keeps_a_row_of_another_tenant_with_the_same_key_out(): void
    {
        $this->fixture();
        // Keys unique only inside a tenant: tenant 2 gets a row 2 of its own, which no list of tenant 1 finds.
        DB::unprepared('ALTER TABLE notes DROP CONSTRAINT notes_pkey');
        $this->vnote(2, 2, [0, 0, 1], 'unrelated words of tenant two wombat');
        $reranker = new ScriptedReranker;
        $this->bind($reranker);

        $result = $this->rerankSearch();

        $texts = [];
        foreach ($reranker->calls()[0]['candidates'] as $candidate) {
            $texts[$candidate->key] = $candidate->text;
        }
        self::assertSame('parcel arrived quokka', $texts[2]);
        self::assertSame([2, 1, 3, 4], $result->keys());
    }

    public function test_the_text_reranked_is_the_text_of_the_snapshot_the_lists_saw(): void
    {
        $this->fixture();
        self::assertNotNull($this->app);
        $config = $this->app->make(Repository::class);
        $connection = $config->get('database.connections.pgsql');
        self::assertIsArray($connection);
        $config->set('database.connections.other', $connection);
        // A row lock held by the read makes the update fail fast instead of hanging the run.
        DB::connection('other')->statement("SET lock_timeout = '2s'");
        DB::connection('other')->statement("SET statement_timeout = '5s'");
        $changed = false;
        // Right after the statement that lists the candidates, another session changes a candidate's text.
        DB::listen(function (QueryExecuted $query) use (&$changed): void {
            if (! $changed && $query->connectionName === 'pgsql' && str_contains($query->sql, 'AS listed')) {
                $changed = true;
                DB::connection('other')->update('UPDATE notes SET body = ? WHERE id = ?', ['changed since the lists read it', 2]);
            }
        });
        $reranker = new ScriptedReranker;
        $this->bind($reranker);

        $this->rerankSearch();

        self::assertTrue($changed);
        $texts = [];
        foreach ($reranker->calls()[0]['candidates'] as $candidate) {
            $texts[$candidate->key] = $candidate->text;
        }
        self::assertSame('parcel arrived quokka', $texts[2]);
        DB::disconnect('other');
    }

    public function test_the_reranker_runs_with_no_transaction_open_and_the_record_is_written_after(): void
    {
        $this->fixture();
        $seen = [];
        $this->bind(new ScriptedReranker(answer: function (string $query, array $candidates) use (&$seen): RerankAnswer {
            $seen = [DB::transactionLevel(), DB::connection()->getPdo()->inTransaction(), $this->recordCount()];

            return new RerankAnswer('r@1', array_map(static fn (Candidate $candidate): RerankScore => new RerankScore($candidate->key, 0.5), $candidates));
        }));

        $result = $this->rerankSearch();

        self::assertSame([0, false, 0], $seen);
        self::assertSame(4, $this->record($result->recordId)['result_count']);
        $this->assertNoOpenTransaction();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function recordFailures(): array
    {
        return [
            'the insert' => ['BEFORE INSERT ON retrieval_searches FOR EACH ROW'],
            'the commit' => ['AFTER INSERT ON retrieval_searches DEFERRABLE INITIALLY DEFERRED FOR EACH ROW'],
        ];
    }

    #[DataProvider('recordFailures')]
    public function test_a_record_whose_insert_or_commit_fails_after_the_rerank_fails_the_search_and_keeps_nothing(string $when): void
    {
        $this->fixture();
        $reranker = new ScriptedReranker;
        $this->bind($reranker);
        // Refused only under the package's local timeout, which a record written outside its own transaction does not get.
        $session = DB::scalar("SELECT current_setting('statement_timeout')");
        self::assertIsString($session);
        DB::unprepared("CREATE FUNCTION refuse_record() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN IF current_setting('statement_timeout') <> ".DB::getPdo()->quote($session)." THEN RAISE EXCEPTION 'refused'; END IF; RETURN NEW; END \$\$");
        $constraint = str_contains($when, 'DEFERRED') ? 'CONSTRAINT ' : '';
        DB::unprepared("CREATE {$constraint}TRIGGER refuse_record {$when} EXECUTE FUNCTION refuse_record()");

        try {
            try {
                $this->rerankSearch();
                self::fail('A search whose record failed returned.');
            } catch (SearchFailed) {
            }

            self::assertCount(1, $reranker->calls());
            $this->assertNoOpenTransaction();
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS refuse_record ON retrieval_searches');
            DB::unprepared('DROP FUNCTION IF EXISTS refuse_record()');
        }
        self::assertSame(0, $this->recordCount());
    }

    public function test_inside_a_callers_transaction_the_reranker_runs_inside_it(): void
    {
        $this->fixture();
        $levels = [];
        $this->bind(new ScriptedReranker(answer: static function (string $query, array $candidates) use (&$levels): RerankAnswer {
            $levels[] = DB::connection()->getPdo()->inTransaction();

            return new RerankAnswer('r@1', array_map(static fn (Candidate $candidate): RerankScore => new RerankScore($candidate->key, 0.5), $candidates));
        }));

        DB::beginTransaction();
        try {
            DB::statement("SET LOCAL statement_timeout = '4321ms'");
            $result = $this->rerankSearch();
            self::assertSame([true], $levels);
            self::assertSame(1, DB::transactionLevel());
            // All of it ran under the package's savepoint, which gives the caller its own timeout back.
            self::assertSame('4321ms', DB::scalar('SHOW statement_timeout'));
            self::assertSame(4, $this->record($result->recordId)['result_count']);
        } finally {
            DB::rollBack();
        }
        self::assertSame(0, $this->recordCount());
    }

    public function test_a_search_whose_statements_used_the_budget_fails_before_the_reranker(): void
    {
        $this->fixture();
        // The statement that lists the candidates seems to take longer than the whole statements' budget.
        DB::listen(static function (QueryExecuted $query): void {
            if (str_contains($query->sql, 'AS listed')) {
                usleep(150_000);
            }
        });
        $reranker = new ScriptedReranker;
        $this->bind($reranker, new Settings(timeoutMilliseconds: 100));

        try {
            $this->rerankSearch();
            self::fail('A search with no budget left called the reranker.');
        } catch (SearchFailed $e) {
            self::assertTrue($e->timedOut());
        }

        self::assertSame([], $reranker->calls());
        self::assertSame(0, $this->recordCount());
        $this->assertNoOpenTransaction();
    }

    public function test_the_limit_cuts_the_reranked_list_and_the_default_applies(): void
    {
        $this->fixture();
        $this->bind(new ScriptedReranker([4 => 1.0, 3 => 0.9, 1 => 0.8, 2 => 0.7]));

        self::assertSame([4], $this->rerankSearch(limit: 1)->keys());
        self::assertSame([4, 3], $this->rerankSearch(limit: 2)->keys());
        self::assertSame([4, 3, 1, 2], $this->rerankSearch()->keys());
    }

    public function test_the_reranker_gets_the_fused_candidates_with_their_text_and_the_budget(): void
    {
        $this->fixture();
        $this->registry()->register(new FusionVersion('fused-two', self::KEYWORD, self::VECTOR, candidates: 2));
        $reranker = new ScriptedReranker;
        $this->bind($reranker, new Settings(rerankTimeoutMilliseconds: 1234));

        $result = $this->rerankSearch(ranking: 'fused-two');

        $calls = $reranker->calls();
        self::assertCount(1, $calls);
        self::assertSame('parcel', $calls[0]['query']);
        self::assertSame(1234, $calls[0]['budget']);
        // The fused list's best two, in fused order: never more rows, nor another tenant's.
        self::assertEquals([new Candidate(2, 'parcel arrived quokka'), new Candidate(1, 'about a delivery wombat')], $calls[0]['candidates']);
        self::assertSame([2, 1], $result->keys());

        $this->rerankSearch(ranking: 'fused-two', budget: 77);
        self::assertSame(77, $reranker->calls()[1]['budget']);
    }

    public function test_a_reranker_that_scores_a_row_it_was_not_given_fails(): void
    {
        $this->fixture();
        $this->registry()->register(new FusionVersion('fused-two', self::KEYWORD, self::VECTOR, candidates: 2));
        // Row 3 is in the scope but past the candidates; row 9 is another tenant's.
        foreach ([3, 9] as $extra) {
            $this->bind(new ScriptedReranker(answer: static fn (string $query, array $candidates): RerankAnswer => new RerankAnswer('r@1', [
                ...array_map(static fn (Candidate $candidate): RerankScore => new RerankScore($candidate->key, 0.5), $candidates),
                new RerankScore($extra, 0.9),
            ])));

            try {
                $this->rerankSearch(ranking: 'fused-two');
                self::fail('An answer for a row that was not a candidate was kept.');
            } catch (RerankFailed $e) {
                self::assertSame(RerankFailed::UNKNOWN_KEY, $e->reason);
            }
        }
        self::assertSame(0, $this->recordCount());
    }

    public function test_the_scope_and_filters_are_the_fused_modes(): void
    {
        $this->fixture();
        $scope = Scope::where('tenant_id', 1)->filter('rating', Operator::AtLeast, 3);
        $reranker = new ScriptedReranker;
        $this->bind($reranker);

        $fused = $this->fusedSearch('parcel', [1, 0, 0], scope: $scope);
        $result = $this->rerankSearch(scope: $scope);

        // Equal scores keep the fused order, so the two lists are the same rows in the same order.
        self::assertSame([1, 3, 4], $fused->keys());
        self::assertSame($fused->keys(), $result->keys());
        self::assertSame([1, 3, 4], array_map(static fn (Candidate $candidate): int|string => $candidate->key, $reranker->calls()[0]['candidates']));
        self::assertSame($this->record($fused->recordId)['scope'], $this->record($result->recordId)['scope']);
    }

    /**
     * @return array<string, array{Scope, array<string, int|string>}>
     */
    public static function narrowingScopes(): array
    {
        return [
            'an optional scope column' => [Scope::where('tenant_id', 1)->andWhere('team', 'blue'), ['team' => 'red']],
            'a filter' => [Scope::where('tenant_id', 1)->filter('rating', Operator::AtLeast, 3), ['rating' => 1]],
        ];
    }

    /**
     * @param  array<string, int|string>  $outside
     */
    #[DataProvider('narrowingScopes')]
    public function test_the_text_read_keeps_the_whole_scope_not_only_its_required_columns(Scope $scope, array $outside): void
    {
        $this->fixture();
        DB::table('notes')->whereIn('id', [1, 2, 3, 4])->update(['team' => 'blue']);
        // A second row 1 of the same tenant that only the optional part of the scope leaves out.
        DB::unprepared('ALTER TABLE notes DROP CONSTRAINT notes_pkey');
        $this->vnote(1, 1, null, 'a row outside the scope wombat', columns: $outside);
        $reranker = new ScriptedReranker;
        $this->bind($reranker);

        $result = $this->rerankSearch(scope: $scope);

        $texts = [];
        foreach ($reranker->calls()[0]['candidates'] as $candidate) {
            $texts[$candidate->key] = $candidate->text;
        }
        self::assertSame('about a delivery wombat', $texts[1]);
        self::assertContains(1, $result->keys());
    }

    public function test_a_search_without_a_scope_is_refused_before_the_reranker_or_any_query(): void
    {
        $this->fixture();
        $reranker = new ScriptedReranker;
        $this->bind($reranker);
        $before = $this->statementsRun();

        try {
            $this->retriever()->search(new VectorNotesCorpus($this->dimensions()), new SearchRequest('parcel', null, null, Mode::FusedRerank, self::FUSED, new QueryVector([1, 0, 0], self::MODEL)));
            self::fail('A search without a scope ran.');
        } catch (ScopeRequired) {
        }

        self::assertSame($before, $this->statementsRun());
        self::assertSame([], $reranker->calls());
    }

    /**
     * @return array<string, array{string, string}> the reason expected and the kind of answer
     */
    public static function malformedAnswers(): array
    {
        return [
            'a candidate left out' => [RerankFailed::WRONG_COUNT, 'left_out'],
            'no score at all' => [RerankFailed::WRONG_COUNT, 'empty'],
            'an unknown key' => [RerankFailed::UNKNOWN_KEY, 'unknown'],
            'a key of another type' => [RerankFailed::UNKNOWN_KEY, 'other_type'],
            'a repeated key' => [RerankFailed::REPEATED_KEY, 'repeated'],
            'a repeated key in place of another' => [RerankFailed::REPEATED_KEY, 'repeated_instead'],
            'NaN' => [RerankFailed::NOT_FINITE, 'nan'],
            'infinity' => [RerankFailed::NOT_FINITE, 'infinite'],
            'something other than a score' => [RerankFailed::MALFORMED, 'not_a_score'],
            'a keyed array' => [RerankFailed::MALFORMED, 'keyed'],
            'an empty name' => [RerankFailed::INVALID_NAME, 'empty_name'],
            'a name with a line break' => [RerankFailed::INVALID_NAME, 'line_break'],
            'a name too long' => [RerankFailed::INVALID_NAME, 'long_name'],
            'a name that is not UTF-8' => [RerankFailed::INVALID_NAME, 'not_utf8'],
        ];
    }

    /**
     * @param  list<Candidate>  $candidates
     */
    private static function malformed(string $kind, array $candidates): RerankAnswer
    {
        $even = array_map(static fn (Candidate $candidate): RerankScore => new RerankScore($candidate->key, 0.5), $candidates);
        $with = static fn (int|string $key, float $score): array => array_map(
            static fn (Candidate $candidate): RerankScore => new RerankScore($candidate->key, $candidate->key === $key ? $score : 0.5),
            $candidates,
        );

        return match ($kind) {
            'left_out' => new RerankAnswer('r@1', array_slice($even, 1)),
            'empty' => new RerankAnswer('r@1', []),
            'unknown' => new RerankAnswer('r@1', [...$even, new RerankScore(404, 0.1)]),
            'other_type' => new RerankAnswer('r@1', array_map(static fn (Candidate $candidate): RerankScore => new RerankScore((string) $candidate->key, 0.5), $candidates)),
            'repeated' => new RerankAnswer('r@1', [...$even, new RerankScore($candidates[0]->key, 0.9)]),
            'repeated_instead' => new RerankAnswer('r@1', [new RerankScore($candidates[0]->key, 0.9), ...array_slice($even, 0, -1)]),
            'nan' => new RerankAnswer('r@1', $with(3, NAN)),
            'infinite' => new RerankAnswer('r@1', $with(1, INF)),
            // @phpstan-ignore argument.type (a host without static analysis can pass this)
            'not_a_score' => new RerankAnswer('r@1', [...array_slice($even, 1), ['key' => $candidates[0]->key, 'score' => 0.5]]),
            // @phpstan-ignore argument.type (the same)
            'keyed' => new RerankAnswer('r@1', array_combine(array_map(static fn (Candidate $candidate): string => 'k'.$candidate->key, $candidates), $even)),
            'empty_name' => new RerankAnswer('', $even),
            'line_break' => new RerankAnswer("r@1\n", $even),
            'long_name' => new RerankAnswer(str_repeat('r', 256), $even),
            'not_utf8' => new RerankAnswer("r\xFF", $even),
            default => throw new RuntimeException("No malformed answer of kind {$kind}."),
        };
    }

    #[DataProvider('malformedAnswers')]
    public function test_a_malformed_answer_fails_the_search_and_nothing_is_kept(string $reason, string $kind): void
    {
        $this->fixture();
        $this->bind(new ScriptedReranker(answer: static fn (string $query, array $candidates): RerankAnswer => self::malformed($kind, $candidates)));

        try {
            $this->rerankSearch();
            self::fail('A malformed answer was accepted.');
        } catch (RerankFailed $e) {
            self::assertSame($reason, $e->reason);
            self::assertNoTextIn($e->getMessage());
        }

        self::assertSame(0, $this->recordCount());
        $this->assertNoOpenTransaction();
    }

    public function test_a_name_of_255_characters_is_kept(): void
    {
        $this->fixture();
        $name = str_repeat('é', 255);
        $this->bind(new ScriptedReranker(name: $name));

        $result = $this->rerankSearch();

        self::assertSame($name, $result->reranker);
        self::assertSame($name, $this->record($result->recordId)['reranker']);
    }

    public function test_a_reranker_that_throws_fails_the_search_without_its_message(): void
    {
        $this->fixture();
        $this->bind(new ScriptedReranker(failure: new RuntimeException('could not score: about a delivery wombat')));

        try {
            $this->rerankSearch();
            self::fail('A failing reranker was ignored.');
        } catch (RerankFailed $e) {
            self::assertSame(RerankFailed::FAILED, $e->reason);
            self::assertNull($e->getPrevious());
            self::assertNoTextIn($e->getMessage());
            self::assertNoTextIn($e->getTraceAsString());
        }

        self::assertSame(0, $this->recordCount());
        $this->assertNoOpenTransaction();
    }

    public function test_a_failure_the_reranker_names_keeps_its_reason_in_a_new_exception(): void
    {
        $this->fixture();
        $own = null;
        // Thrown where the texts are arguments, so its trace could hold them.
        $throw = static function (string $text) use (&$own): never {
            $own = new RerankFailed(RerankFailed::BUSY);

            throw $own;
        };
        $this->bind(new ScriptedReranker(answer: static fn (string $query, array $candidates): RerankAnswer => $throw(implode(' ', array_map(static fn (Candidate $candidate): string => $candidate->text, $candidates)))));

        try {
            $this->rerankSearch();
            self::fail('A busy reranker was ignored.');
        } catch (RerankFailed $e) {
            self::assertSame(RerankFailed::BUSY, $e->reason);
            self::assertInstanceOf(RerankFailed::class, $own);
            self::assertNotSame($own, $e);
            self::assertNull($e->getPrevious());
            self::assertNoTextIn($e->getTraceAsString());
        }

        self::assertSame(0, $this->recordCount());
    }

    public function test_a_failure_after_the_budget_is_timed_out_whatever_its_reason(): void
    {
        $this->fixture();
        $this->bind(new ScriptedReranker(delayMilliseconds: 60, failure: new RerankFailed(RerankFailed::BUSY)));

        try {
            $this->rerankSearch(budget: 20);
            self::fail('A late failure was ignored.');
        } catch (RerankFailed $e) {
            self::assertSame(RerankFailed::TIMED_OUT, $e->reason);
        }

        self::assertSame(0, $this->recordCount());
    }

    public function test_an_unknown_reason_becomes_failed(): void
    {
        self::assertSame(RerankFailed::FAILED, (new RerankFailed('wombat'))->reason);
        self::assertSame('The reranker failed.', (new RerankFailed('wombat'))->getMessage());
    }

    public function test_a_late_answer_fails_as_timed_out_and_is_not_kept(): void
    {
        $this->fixture();
        $reranker = new ScriptedReranker(delayMilliseconds: 60);
        $this->bind($reranker);

        try {
            $this->rerankSearch(budget: 20);
            self::fail('A late answer was kept.');
        } catch (RerankFailed $e) {
            self::assertTrue($e->timedOut());
        }

        self::assertSame(20, $reranker->calls()[0]['budget']);
        self::assertSame(0, $this->recordCount());
        $this->assertNoOpenTransaction();
    }

    public function test_the_rerank_time_is_not_taken_from_the_statements_budget(): void
    {
        $this->fixture();
        // The reranker takes longer than the statements' budget, and well inside its own.
        $this->bind(new ScriptedReranker(delayMilliseconds: 300), new Settings(timeoutMilliseconds: 200, rerankTimeoutMilliseconds: 5000));

        $result = $this->rerankSearch();

        self::assertSame(4, $this->record($result->recordId)['result_count']);
    }

    public function test_a_failure_inside_a_callers_transaction_leaves_it_usable(): void
    {
        $this->fixture();
        $this->bind(new ScriptedReranker(failure: new RuntimeException('no')));

        DB::beginTransaction();
        try {
            DB::statement("SET LOCAL statement_timeout = '4321ms'");
            try {
                $this->rerankSearch();
                self::fail('A failing reranker was ignored.');
            } catch (RerankFailed) {
            }
            self::assertSame(1, DB::transactionLevel());
            // Rolled back to the package's savepoint: the caller's own timeout is in force again.
            self::assertSame('4321ms', DB::scalar('SHOW statement_timeout'));
            self::assertSame(0, $this->recordCount());
            self::assertSame(5, DB::table('notes')->count());
        } finally {
            DB::rollBack();
        }
    }

    public function test_the_record_holds_the_mode_the_reranker_and_each_hits_scores(): void
    {
        $this->fixture();
        $fused = $this->fusedSearch('parcel', [1, 0, 0]);
        $this->bind(new ScriptedReranker([1 => 0.9, 4 => 0.8, 2 => 0.1, 3 => 0.5], name: 'cross-encoder@sha256:abcd'));

        $result = $this->rerankSearch(limit: 2);
        $record = $this->record($result->recordId);

        self::assertSame('fused_rerank', $record['mode']);
        self::assertSame(self::FUSED, $record['ranking_version']);
        self::assertSame('cross-encoder@sha256:abcd', $record['reranker']);
        self::assertSame(2, $record['result_count']);
        $results = $this->decodedResults($result->recordId);
        self::assertSame([1, 4], array_column($results, 'key'));
        self::assertSame([0.9, 0.8], array_column($results, 'score'));
        self::assertIsArray($results[0]);
        self::assertIsArray($results[0]['lists']);
        self::assertSame(['rank' => 2, 'score' => $fused->hits[1]->score], $results[0]['lists']['fused']);
        $lists = array_keys($results[0]['lists']);
        sort($lists);
        self::assertSame(['fused', 'keyword', 'vector'], $lists);
        self::assertNoTextIn((string) json_encode($record, JSON_THROW_ON_ERROR));

        // The other modes record no reranker.
        self::assertNull($this->record($fused->recordId)['reranker']);
        self::assertNull($this->record($this->search('parcel')->recordId)['reranker']);
        self::assertNull($fused->reranker);
    }

    public function test_with_nothing_to_rerank_the_reranker_is_not_called(): void
    {
        $this->vnote(1, 1, null, 'nothing that matches');
        $reranker = new ScriptedReranker;
        $this->bind($reranker);

        $result = $this->rerankSearch();

        self::assertSame([], $result->hits);
        self::assertSame(Outcome::NoMatch, $result->outcome);
        self::assertNull($result->reranker);
        self::assertSame([], $reranker->calls());
        self::assertSame('fused_rerank', $this->record($result->recordId)['mode']);
        self::assertNull($this->record($result->recordId)['reranker']);
    }

    public function test_a_search_with_rerank_and_no_reranker_bound_is_refused_before_any_query(): void
    {
        $this->fixture();
        $this->retrieverWith(new Settings);
        $before = $this->statementsRun();

        $this->expectException(InvalidConfiguration::class);
        try {
            $this->rerankSearch();
        } finally {
            self::assertSame($before, $this->statementsRun());
        }
    }

    public function test_a_query_without_words_is_refused_before_any_query(): void
    {
        $this->fixture();
        $reranker = new ScriptedReranker;
        $this->bind($reranker);
        $before = $this->statementsRun();

        foreach (['', " \t\u{00A0}\n"] as $blank) {
            try {
                $this->rerankSearch($blank);
                self::fail('A blank query was reranked.');
            } catch (InvalidQuery) {
            }
        }

        self::assertSame($before, $this->statementsRun());
        self::assertSame([], $reranker->calls());
    }

    public function test_a_budget_out_of_range_or_in_another_mode_is_refused(): void
    {
        $this->fixture();
        $this->bind(new ScriptedReranker);
        $before = $this->statementsRun();

        self::assertSame(300_000, Settings::MAX_RERANK_TIMEOUT_MILLISECONDS);
        foreach ([0, -1, Settings::MAX_RERANK_TIMEOUT_MILLISECONDS + 1] as $budget) {
            try {
                $this->rerankSearch(budget: $budget);
                self::fail("A rerank budget of {$budget} was taken.");
            } catch (InvalidBudget) {
            }
        }
        try {
            $this->retriever()->search(new VectorNotesCorpus($this->dimensions()), new SearchRequest('parcel', Scope::where('tenant_id', 1), null, Mode::Fused, self::FUSED, new QueryVector([1, 0, 0], self::MODEL), 100));
            self::fail('A fused search took a rerank budget.');
        } catch (InvalidBudget) {
        }

        self::assertSame($before, $this->statementsRun());
    }

    public function test_the_rerank_budget_setting_is_checked(): void
    {
        self::assertSame(300_000, (new Settings(rerankTimeoutMilliseconds: 300_000))->rerankTimeoutMilliseconds);
        foreach ([0, 300_001] as $budget) {
            try {
                new Settings(rerankTimeoutMilliseconds: $budget);
                self::fail("A rerank budget setting of {$budget} was taken.");
            } catch (InvalidConfiguration) {
            }
        }
    }

    public function test_the_rerank_budget_comes_from_the_config(): void
    {
        self::assertNotNull($this->app);
        $this->app->make(Repository::class)->set('retrieval.rerank_timeout_ms', 2500);
        $this->app->forgetInstance(Settings::class);

        self::assertSame(2500, $this->app->make(Settings::class)->rerankTimeoutMilliseconds);
        self::assertSame(5000, Settings::fromArray([
            'ranking' => 'keyword-en-v1', 'default_limit' => 10, 'max_query_length' => 1000,
            'store_query_text' => true, 'query_digest' => false, 'timeout_ms' => 5000,
        ])->rerankTimeoutMilliseconds);
    }

    public function test_the_provider_gives_the_retriever_the_bound_reranker(): void
    {
        $this->fixture();
        self::assertNotNull($this->app);
        $reranker = new ScriptedReranker(name: 'bound@1');
        $this->app->instance(Reranker::class, $reranker);
        $this->app->forgetInstance(Retriever::class);

        self::assertSame('bound@1', $this->rerankSearch()->reranker);
        self::assertCount(1, $reranker->calls());
    }

    private static function assertNoTextIn(string $text): void
    {
        foreach (self::TEXT_MARKERS as $marker) {
            self::assertStringNotContainsString($marker, $text);
        }
    }

    private function assertNoOpenTransaction(): void
    {
        self::assertSame(0, DB::transactionLevel());
        self::assertFalse(DB::connection()->getPdo()->inTransaction());
    }
}
