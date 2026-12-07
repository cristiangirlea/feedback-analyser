<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Exceptions\SearchFailed;
use Citable\Retrieval\Operator;
use Citable\Retrieval\Retriever;
use Citable\Retrieval\Scope;
use Citable\Retrieval\SearchRequest;
use Citable\Retrieval\Settings;
use Citable\Retrieval\Tests\Fixtures\NotesCorpus;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\StatementPrepared;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PDO;
use PDOException;
use ReflectionMethod;
use RuntimeException;

final class TransactionBoundaryTest extends TestCase
{
    private bool $armed = false;

    protected function tearDown(): void
    {
        // The listeners below must not fire while the base class rolls the migration back.
        $this->armed = false;

        parent::tearDown();
    }

    /**
     * @param  class-string  $event
     */
    private function throwOn(string $event): void
    {
        Event::listen($event, function (): void {
            if ($this->armed) {
                $this->armed = false;

                throw new RuntimeException('the transaction listener failed');
            }
        });
        $this->armed = true;
    }

    private function assertNoOpenTransaction(): void
    {
        self::assertSame(0, DB::transactionLevel());
        self::assertFalse(DB::getPdo()->inTransaction());
    }

    private function searchExpectingTheListener(): void
    {
        try {
            $this->search('parcel');
            self::fail('The listener did not stop the search.');
        } catch (RuntimeException $e) {
            self::assertSame('the transaction listener failed', $e->getMessage());
        }
    }

    public function test_two_searches_in_one_caller_transaction_leave_no_savepoint_and_both_records(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        $savepoints = [];
        DB::listen(static function (QueryExecuted $event) use (&$savepoints): void {
            if (str_starts_with($event->sql, 'SAVEPOINT retrieval_')) {
                $savepoints[] = substr($event->sql, strlen('SAVEPOINT '));
            }
        });

        DB::beginTransaction();
        $this->search('parcel');
        $this->search('parcel');
        self::assertSame(1, DB::transactionLevel());

        self::assertCount(2, $savepoints);
        self::assertNotSame($savepoints[0], $savepoints[1]);
        foreach ([...$savepoints, 'trans2'] as $name) {
            DB::statement('SAVEPOINT probe');
            try {
                DB::statement("ROLLBACK TO SAVEPOINT {$name}");
                self::fail("Savepoint {$name} outlived its search.");
            } catch (QueryException $e) {
                self::assertSame('3B001', $e->getCode());
            }
            DB::statement('ROLLBACK TO SAVEPOINT probe');
        }
        self::assertSame(2, $this->recordCount());
        DB::commit();

        self::assertSame(2, $this->recordCount());
    }

    public function test_a_failed_search_in_a_caller_transaction_leaves_no_savepoint_either(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        $savepoints = [];
        DB::listen(static function (QueryExecuted $event) use (&$savepoints): void {
            if (str_starts_with($event->sql, 'SAVEPOINT retrieval_')) {
                $savepoints[] = substr($event->sql, strlen('SAVEPOINT '));
            }
        });

        DB::beginTransaction();
        try {
            $this->retriever()->search(new NotesCorpus(table: 'no_such_notes'), new SearchRequest('parcel', Scope::where('tenant_id', 1)));
            self::fail('The search did not fail.');
        } catch (SearchFailed) {
            self::assertSame(1, DB::transactionLevel());
        }

        self::assertCount(1, $savepoints);
        DB::statement('SAVEPOINT probe');
        try {
            DB::statement("ROLLBACK TO SAVEPOINT {$savepoints[0]}");
            self::fail('The savepoint outlived its failed search.');
        } catch (QueryException $e) {
            self::assertSame('3B001', $e->getCode());
        }
        DB::rollBack();
    }

    public function test_a_transaction_opened_on_the_pdo_handle_is_left_intact(): void
    {
        $savepoints = [];
        DB::listen(static function (QueryExecuted $event) use (&$savepoints): void {
            if (str_starts_with($event->sql, 'SAVEPOINT retrieval_')) {
                $savepoints[] = substr($event->sql, strlen('SAVEPOINT '));
            }
        });
        $request = new SearchRequest('parcel', Scope::where('tenant_id', 1));
        $pdo = DB::getPdo();

        // The framework does not know of this transaction: its level stays at zero.
        $pdo->beginTransaction();
        try {
            $pdo->exec("INSERT INTO notes (id, tenant_id, body) VALUES (9, 1, 'the parcel arrived late')");

            $result = $this->retriever()->search(new NotesCorpus, $request);
            try {
                $this->retriever()->search(new NotesCorpus(table: 'no_such_notes'), $request);
                self::fail('The search did not fail.');
            } catch (SearchFailed) {
                self::assertTrue($pdo->inTransaction());
            }

            self::assertSame([9], $result->keys());
            self::assertTrue($pdo->inTransaction());
            self::assertSame(0, DB::transactionLevel());
            self::assertSame(1, DB::table('notes')->count());
            self::assertCount(2, $savepoints);
            foreach ($savepoints as $name) {
                $pdo->exec('SAVEPOINT probe');
                try {
                    $pdo->exec("ROLLBACK TO SAVEPOINT {$name}");
                    self::fail("Savepoint {$name} outlived its search.");
                } catch (PDOException $e) {
                    self::assertSame('3B001', $e->getCode());
                }
                $pdo->exec('ROLLBACK TO SAVEPOINT probe');
            }
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }

        self::assertSame(1, DB::table('notes')->count());
        self::assertSame(1, $this->recordCount());
    }

    public function test_the_entry_point_says_what_the_time_budget_covers(): void
    {
        $text = (string) (new ReflectionMethod(Retriever::class, 'search'))->getDocComment();
        $text = (string) preg_replace('/\s*\n\s*\*\s*/', ' ', $text);

        self::assertStringContainsString("starts when the package's first statement is sent", $text);
        self::assertStringContainsString('establishing the connection is outside it', $text);
        self::assertStringContainsString('bounds the search and record statements, not the commit', $text);
    }

    public function test_a_begin_listener_that_throws_leaves_no_open_transaction(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        $this->throwOn(TransactionBeginning::class);

        $this->searchExpectingTheListener();

        $this->assertNoOpenTransaction();
        self::assertSame(0, $this->recordCount());
        self::assertSame([1], $this->search('parcel')->keys());
    }

    public function test_a_committing_listener_that_throws_leaves_no_open_transaction_and_no_record(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        $this->throwOn(TransactionCommitting::class);

        $this->searchExpectingTheListener();

        $this->assertNoOpenTransaction();
        self::assertSame(0, $this->recordCount());
    }

    public function test_a_committed_listener_that_throws_leaves_the_record_as_documented(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        $this->throwOn(TransactionCommitted::class);

        $this->searchExpectingTheListener();

        $this->assertNoOpenTransaction();
        self::assertSame(1, $this->recordCount());
    }

    public function test_a_search_in_a_failed_caller_transaction_says_to_roll_it_back(): void
    {
        $this->note(1, 1, 'the parcel arrived late');

        DB::beginTransaction();
        try {
            DB::statement('SELECT 1 / 0');
        } catch (QueryException) {
            // The caller's transaction is now aborted.
        }

        try {
            $this->search('parcel');
            self::fail('The search ran in an aborted transaction.');
        } catch (SearchFailed $e) {
            self::assertSame('25P02', $e->sqlState);
            self::assertStringContainsString('must be rolled back', $e->getMessage());
            self::assertSame(1, DB::transactionLevel());
        } finally {
            DB::rollBack();
        }

        self::assertSame(0, $this->recordCount());
    }

    public function test_the_callers_timeout_comes_back_under_an_array_fetch_mode(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        Event::listen(StatementPrepared::class, function (StatementPrepared $event): void {
            if ($this->armed) {
                $event->statement->setFetchMode(PDO::FETCH_ASSOC);
            }
        });

        DB::beginTransaction();
        DB::statement("SET LOCAL statement_timeout = '45s'");
        $this->armed = true;
        $result = $this->search('parcel');
        $empty = $this->search('');
        $this->armed = false;
        $after = DB::scalar("SELECT current_setting('statement_timeout')");
        DB::rollBack();

        self::assertSame([1], $result->keys());
        self::assertSame([], $empty->keys());
        self::assertSame('45s', $after);
    }

    public function test_the_insert_only_gets_what_the_search_left_of_the_budget(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        self::assertNotNull($this->app);
        $config = $this->app->make(Repository::class);
        foreach (['slow', 'block'] as $name) {
            $config->set("database.connections.{$name}", $config->get('database.connections.pgsql'));
        }
        $this->retrieverWith(new Settings(timeoutMilliseconds: 1000));
        $slow = DB::connection('slow')->getPdo();
        $block = DB::connection('block')->getPdo();

        try {
            // The record table stays locked; the notes table is freed when its holder is cut off for idling.
            $block->exec('BEGIN');
            $block->exec('LOCK TABLE retrieval_searches IN ACCESS EXCLUSIVE MODE');
            $slow->exec('BEGIN');
            $slow->exec("SET LOCAL idle_in_transaction_session_timeout = '500ms'");
            $slow->exec('LOCK TABLE notes IN ACCESS EXCLUSIVE MODE');

            $started = hrtime(true);
            try {
                $this->search('parcel');
                self::fail('The search outlived its budget.');
            } catch (SearchFailed $e) {
                self::assertTrue($e->timedOut());
            }
            $seconds = (hrtime(true) - $started) / 1e9;
        } finally {
            $block->exec('ROLLBACK');
            DB::purge('slow');
            DB::purge('block');
        }

        // About half a second waiting for the search, then only the other half for the insert.
        self::assertGreaterThan(0.9, $seconds);
        self::assertLessThan(1.3, $seconds);
        self::assertSame(0, $this->recordCount());
        $this->assertNoOpenTransaction();
    }

    public function test_a_budget_too_small_for_anything_fails_as_timed_out_without_a_record(): void
    {
        for ($id = 1; $id <= 300; $id++) {
            $this->note($id, 1, 'the parcel arrived late with a refund and an invoice');
        }
        $this->retrieverWith(new Settings(timeoutMilliseconds: 1));

        try {
            $this->search('late refund invoice submarine balloon');
            self::fail('The search fitted into one millisecond.');
        } catch (SearchFailed $e) {
            self::assertTrue($e->timedOut());
        }

        self::assertSame(0, $this->recordCount());
        $this->assertNoOpenTransaction();
    }

    public function test_the_recorded_scores_keep_full_precision_under_any_serialise_setting(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        $this->note(2, 1, 'the weather was fine', columns: ['weight' => 0.1]);
        $scope = Scope::where('tenant_id', 1)->filter('weight', Operator::AtLeast, 0.30000000000000004);

        $before = ini_set('serialize_precision', '1');
        self::assertIsString($before);
        try {
            $result = $this->retriever()->search(new NotesCorpus, new SearchRequest('parcel', $scope));
            // The host's own setting is back in force once the record is written.
            self::assertSame('1', ini_get('serialize_precision'));
        } finally {
            ini_set('serialize_precision', $before);
        }
        $record = $this->record($result->recordId);

        self::assertIsString($record['results']);
        self::assertIsString($record['scope']);
        self::assertSame([['key' => 1, 'score' => $result->hits[0]->score]], json_decode($record['results'], true));
        $scopeData = json_decode($record['scope'], true);
        self::assertIsArray($scopeData);
        self::assertEquals([['column' => 'weight', 'operator' => '>=', 'value' => 0.30000000000000004]], $scopeData['filters'] ?? null);
    }
}
