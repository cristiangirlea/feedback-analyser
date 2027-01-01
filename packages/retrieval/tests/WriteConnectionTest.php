<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Answer\Citation;
use Citable\Retrieval\Answer\Claim;
use Citable\Retrieval\Answer\WrittenAnswer;
use Citable\Retrieval\Mode;
use Citable\Retrieval\QueryVector;
use Citable\Retrieval\Rerank\Reranker;
use Citable\Retrieval\Rerank\ScriptedReranker;
use Citable\Retrieval\Scope;
use Citable\Retrieval\SearchRequest;
use Citable\Retrieval\SearchResult;
use Citable\Retrieval\Settings;
use Citable\Retrieval\Testing\ScriptedWriter;
use Citable\Retrieval\Tests\Fixtures\VectorNotesCorpus;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\DB;
use PDOException;

/** A host with a separate read connection: every statement of a search stays on the write one. */
final class WriteConnectionTest extends AnswerTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        self::assertNotNull($this->app);
        $config = $this->app->make(Repository::class);
        $pgsql = $config->get('database.connections.pgsql');
        self::assertIsArray($pgsql);
        // Reads routed to the read side fail at once: that database does not exist.
        $config->set('database.connections.split', [
            ...$pgsql,
            'read' => ['database' => 'retrieval_no_such_reader'],
            'write' => [],
            'sticky' => false,
        ]);
        // The fused mode with rerank reads its candidates' text through the same connection.
        $this->app->instance(Reranker::class, new ScriptedReranker);
        $this->retrieverWith(new Settings(connection: 'split'));
    }

    protected function tearDown(): void
    {
        DB::purge('split');

        parent::tearDown();
    }

    private function searchIn(Mode $mode, ?string $query = null): SearchResult
    {
        return $this->retriever()->search(new VectorNotesCorpus, new SearchRequest(
            $query ?? ($mode === Mode::Vector ? '' : 'parcel'),
            Scope::where('tenant_id', 1),
            mode: $mode,
            ranking: match ($mode) {
                Mode::Keyword => self::KEYWORD,
                Mode::Vector => self::VECTOR,
                Mode::Fused, Mode::FusedRerank => self::FUSED,
            },
            vector: $mode === Mode::Keyword ? null : new QueryVector([1, 0, 0], self::MODEL),
        ));
    }

    public function test_the_read_side_is_really_broken(): void
    {
        $this->expectException(PDOException::class);

        DB::connection('split')->getReadPdo();
    }

    public function test_a_search_outside_a_transaction_runs_on_the_write_connection(): void
    {
        $this->vnote(1, 1, [1, 0, 0], 'the parcel arrived late');

        foreach (Mode::cases() as $mode) {
            self::assertSame([1], $this->searchIn($mode)->keys(), $mode->value);
        }
        self::assertSame(4, $this->recordCount());
    }

    public function test_a_search_in_a_transaction_opened_on_the_write_handle_stays_in_it(): void
    {
        $pdo = DB::connection('split')->getPdo();

        // The framework does not know of this transaction, so it would send reads to the read side.
        $pdo->beginTransaction();
        try {
            $pdo->exec("SET LOCAL statement_timeout = '4321ms'");
            // Only this transaction sees the row.
            $pdo->exec("INSERT INTO notes (id, tenant_id, body, embedding) VALUES (9, 1, 'the parcel arrived late', '[1,0,0]')");

            // A fused search with no words runs only the vector list, through its own statement.
            $searches = [...array_map(fn (Mode $mode) => [$mode, null], Mode::cases()), [Mode::Fused, '']];
            foreach ($searches as [$mode, $query]) {
                $label = $mode->value.($query === '' ? ' without words' : '');
                self::assertSame([9], $this->searchIn($mode, $query)->keys(), $label);
                $timeout = $pdo->query('SHOW statement_timeout');
                self::assertNotFalse($timeout);
                self::assertSame('4321ms', $timeout->fetchColumn(), $label);
            }
            $records = $pdo->query('SELECT count(*) FROM retrieval_searches');
            self::assertNotFalse($records);
            self::assertSame(5, (int) $records->fetchColumn());
            self::assertSame(0, DB::connection('split')->transactionLevel());
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }

        self::assertSame(0, $this->recordCount());
    }

    public function test_an_answer_runs_on_the_write_connection_in_and_outside_a_transaction(): void
    {
        $this->note(1, 1, 'parcel');
        $this->bindWriter();
        self::assertAnsweredWithKeys($this->ask(), [1]);
        self::assertSame(1, DB::table('retrieval_answers')->count());

        $pdo = DB::connection('split')->getPdo();
        $pdo->beginTransaction();
        try {
            // Only this transaction sees the row.
            $pdo->exec("INSERT INTO notes (id, tenant_id, body) VALUES (9, 2, 'parcel')");
            $this->bindWriter(new ScriptedWriter(new WrittenAnswer('writer@1', [new Claim('A delivery', [new Citation(9, 'parcel')])])));
            self::assertAnsweredWithKeys($this->ask(scope: Scope::where('tenant_id', 2)), [9]);
            $records = $pdo->query('SELECT count(*) FROM retrieval_answers');
            self::assertNotFalse($records);
            self::assertSame(2, (int) $records->fetchColumn());
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
        self::assertSame(1, DB::table('retrieval_answers')->count());
    }
}
