<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Answer\AnswerOutcome;
use Citable\Retrieval\Answer\Citation;
use Citable\Retrieval\Answer\Claim;
use Citable\Retrieval\Answer\WrittenAnswer;
use Citable\Retrieval\Exceptions\AnswerFailed;
use Citable\Retrieval\Exceptions\SearchFailed;
use Citable\Retrieval\Mode;
use Citable\Retrieval\Rerank\Reranker;
use Citable\Retrieval\Rerank\ScriptedReranker;
use Citable\Retrieval\Scope;
use Citable\Retrieval\Settings;
use Citable\Retrieval\Testing\ScriptedWriter;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

final class AnswerTransactionTest extends AnswerTestCase
{
    public function test_writer_runs_between_transactions_after_the_search_record(): void
    {
        $this->note(1, 1, 'parcel');
        $seen = [];
        $this->bindWriter(new ScriptedWriter(function () use (&$seen): WrittenAnswer {
            $seen = [DB::transactionLevel(), DB::getPdo()->inTransaction(), $this->recordCount(), DB::table('retrieval_answers')->count()];

            return new WrittenAnswer('writer@1', []);
        }));
        $answer = $this->ask();

        self::assertSame([0, false, 1, 0], $seen);
        self::assertRefusedFor($answer, AnswerOutcome::NoClaims);
        self::assertSame(1, DB::table('retrieval_answers')->count());
        self::assertFalse(DB::getPdo()->inTransaction());
    }

    public function test_caller_rollback_removes_both_records_and_restores_timeout(): void
    {
        $this->note(1, 1, 'parcel');
        $seen = [];
        $this->bindWriter(new ScriptedWriter(static function () use (&$seen): WrittenAnswer {
            $seen[] = [DB::transactionLevel(), DB::getPdo()->inTransaction()];

            return new WrittenAnswer('writer@1', []);
        }));
        DB::beginTransaction();
        try {
            DB::statement("SET LOCAL statement_timeout = '4321ms'");
            $this->ask();
            $this->ask(Mode::Vector, 0.0);
            self::assertSame([[1, true]], $seen);
            self::assertSame(1, DB::transactionLevel());
            self::assertSame('4321ms', DB::scalar('SHOW statement_timeout'));
            self::assertSame(2, $this->recordCount());
            self::assertSame(2, DB::table('retrieval_answers')->count());
        } finally {
            DB::rollBack();
        }
        self::assertSame(0, $this->recordCount());
        self::assertSame(0, DB::table('retrieval_answers')->count());
    }

    public function test_failure_under_a_savepoint_preserves_the_search_and_the_caller(): void
    {
        $this->note(1, 1, 'parcel');
        $this->bindWriter(new ScriptedWriter(static function (): never {
            DB::statement('SELECT 1 / 0');
            throw new AnswerFailed(AnswerFailed::FAILED);
        }));
        $pdo = DB::getPdo();
        $before = ini_set('zend.exception_ignore_args', '0');
        $pdo->beginTransaction();
        try {
            $pdo->exec("SET LOCAL statement_timeout = '4321ms'");
            $this->ask(question: 'cormorant');
            self::fail('A failed writer returned.');
        } catch (AnswerFailed $failure) {
            self::assertSame(AnswerFailed::FAILED, $failure->reason);
            self::assertTraceHoldsNone($failure, ['cormorant', 'parcel']);
            self::assertTrue($pdo->inTransaction());
            self::assertSame(0, DB::transactionLevel());
            self::assertSame('4321ms', DB::scalar('SHOW statement_timeout'));
            self::assertSame(1, $this->recordCount());
            self::assertSame(0, DB::table('retrieval_answers')->count());
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($before !== false) {
                ini_set('zend.exception_ignore_args', $before);
            }
        }
    }

    /** @return array<string, array{string}> */
    public static function slowStatements(): array
    {
        return ['search' => ['insert into "retrieval_searches"'], 'read' => ['AS passage']];
    }

    #[DataProvider('slowStatements')]
    public function test_no_statement_time_left_fails_before_the_writer(string $slow): void
    {
        $this->retrieverWith(new Settings(timeoutMilliseconds: 150));
        $this->note(1, 1, 'parcel');
        $writer = $this->bindWriter();
        DB::listen(static function (QueryExecuted $event) use ($slow): void {
            if (str_contains($event->sql, $slow)) {
                usleep(200_000);
            }
        });
        try {
            $this->ask();
            self::fail('The answer exceeded its statement budget.');
        } catch (SearchFailed $failure) {
            self::assertTrue($failure->timedOut());
            self::assertWriterNotCalled($writer);
            self::assertSame(1, $this->recordCount());
            self::assertSame(0, DB::table('retrieval_answers')->count());
            self::assertFalse(DB::getPdo()->inTransaction());
        }
    }

    public function test_neither_writer_nor_reranker_uses_the_statement_budget(): void
    {
        self::assertNotNull($this->app);
        $this->app->instance(Reranker::class, new ScriptedReranker(delayMilliseconds: 225));
        $this->retrieverWith(new Settings(timeoutMilliseconds: 150));
        $this->note(1, 1, 'parcel');
        $this->bindWriter(new ScriptedWriter(delayMilliseconds: 225));
        $answer = $this->ask(Mode::FusedRerank, 0.0);
        self::assertRefusedFor($answer, AnswerOutcome::NoClaims);
        self::assertSame(1, $this->recordCount());
        self::assertSame(1, DB::table('retrieval_answers')->count());
    }

    public function test_the_writer_works_under_the_callers_own_time_limit(): void
    {
        $this->note(1, 1, 'parcel');
        $seen = null;
        $this->bindWriter(new ScriptedWriter(static function () use (&$seen): WrittenAnswer {
            $seen = DB::scalar('SHOW statement_timeout');

            return new WrittenAnswer('writer@1', []);
        }));
        DB::beginTransaction();
        try {
            DB::statement("SET LOCAL statement_timeout = '4321ms'");
            $this->ask();
            self::assertSame('4321ms', $seen);
        } finally {
            DB::rollBack();
        }
    }

    public function test_the_record_insert_has_the_packages_time_limit_with_and_without_a_passage_read(): void
    {
        $this->retrieverWith(new Settings(timeoutMilliseconds: 3000));
        $this->note(1, 1, 'parcel');
        $this->bindWriter();
        $limits = [];
        DB::listen(static function (QueryExecuted $event) use (&$limits): void {
            if (str_contains($event->sql, 'insert into "retrieval_answers"')) {
                $limits[] = DB::scalar("SELECT setting::int FROM pg_settings WHERE name = 'statement_timeout'");
            }
        });
        DB::beginTransaction();
        try {
            DB::statement("SET LOCAL statement_timeout = '4321ms'");
            foreach ([1 => AnswerOutcome::Answered, 2 => AnswerOutcome::NothingFound] as $tenant => $outcome) {
                self::assertSame($outcome, $this->ask(scope: Scope::where('tenant_id', $tenant))->outcome);
                self::assertSame('4321ms', DB::scalar('SHOW statement_timeout'));
            }
        } finally {
            DB::rollBack();
        }
        self::assertCount(2, $limits);
        foreach ($limits as $limit) {
            self::assertIsInt($limit);
            self::assertGreaterThan(0, $limit);
            self::assertLessThanOrEqual(3000, $limit);
        }
    }

    /** @return array<string, array{string, string, int}> */
    public static function brokenStatements(): array
    {
        return [
            'passage read' => ['ALTER TABLE notes RENAME COLUMN body TO moved', '42703', 0],
            'answer record' => ['ALTER TABLE retrieval_answers RENAME TO moved_answers', '42P01', 1],
        ];
    }

    #[DataProvider('brokenStatements')]
    public function test_a_database_failure_leaves_the_search_and_the_caller_as_they_were(string $break, string $state, int $calls): void
    {
        $this->note(1, 1, 'parcel pelican');
        $writer = $this->bindWriter(new ScriptedWriter(new WrittenAnswer('writer@1', [new Claim('albatross', [new Citation(1, 'pelican')])])));
        $savepoints = [];
        DB::listen(static function (QueryExecuted $event) use ($break, &$savepoints): void {
            if (str_starts_with($event->sql, 'SAVEPOINT retrieval_')) {
                $savepoints[] = substr($event->sql, strlen('SAVEPOINT '));
            }
            if (str_contains($event->sql, 'insert into "retrieval_searches"')) {
                DB::unprepared($break);
            }
        });
        $before = ini_set('zend.exception_ignore_args', '0');
        DB::beginTransaction();
        try {
            DB::statement("SET LOCAL statement_timeout = '4321ms'");
            try {
                $this->ask(question: 'cormorant');
                self::fail('The answer did not fail.');
            } catch (SearchFailed $failure) {
                self::assertSame($state, $failure->sqlState);
                self::assertNull($failure->getPrevious());
                foreach (['cormorant', 'pelican', 'albatross', 'parcel'] as $marker) {
                    self::assertStringNotContainsString($marker, $failure->getMessage());
                }
                self::assertTraceHoldsNone($failure, ['cormorant', 'pelican', 'albatross', 'parcel']);
            }
            self::assertCount($calls, $writer->calls());
            self::assertSame(1, DB::transactionLevel());
            self::assertSame('4321ms', DB::scalar('SHOW statement_timeout'));
            self::assertSame(1, $this->recordCount());
            self::assertCount(2, $savepoints);
            foreach ($savepoints as $name) {
                DB::statement('SAVEPOINT probe');
                try {
                    DB::statement("ROLLBACK TO SAVEPOINT {$name}");
                    self::fail("Savepoint {$name} outlived its answer.");
                } catch (QueryException $e) {
                    self::assertSame('3B001', $e->getCode());
                }
                DB::statement('ROLLBACK TO SAVEPOINT probe');
            }
        } finally {
            DB::rollBack();
            if ($before !== false) {
                ini_set('zend.exception_ignore_args', $before);
            }
        }
    }
}
