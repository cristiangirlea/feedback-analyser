<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Answer\Citation;
use Citable\Retrieval\Answer\Claim;
use Citable\Retrieval\Answer\WrittenAnswer;
use Citable\Retrieval\Exceptions\SearchFailed;
use Citable\Retrieval\Mode;
use Citable\Retrieval\Record\AnswerRecord;
use Citable\Retrieval\Record\AnswerRecorder;
use Citable\Retrieval\Record\RecordSchema;
use Citable\Retrieval\Rerank\Reranker;
use Citable\Retrieval\Rerank\ScriptedReranker;
use Citable\Retrieval\Scope;
use Citable\Retrieval\Settings;
use Citable\Retrieval\Testing\ScriptedWriter;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class AnswerRecordTest extends AnswerTestCase
{
    private function fixture(): void
    {
        $this->vnote(1, 1, [3, 4, 0], 'parcel received');
        $this->bindWriter(new ScriptedWriter(new WrittenAnswer('writer@v2', [
            new Claim('Kept', [new Citation(1, 'received')]),
            new Claim('Discarded', []),
            new Claim('Discarded', []),
            new Claim('Discarded', [new Citation(2, 'Never stored')]),
            new Claim('Discarded', [new Citation(1, 'Never stored')]),
        ]), delayMilliseconds: 5));
    }

    /** @return array<array-key, mixed> */
    private static function decoded(mixed $value): array
    {
        self::assertIsString($value);
        $decoded = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    public function test_record_links_search_keeps_only_checked_text_and_counts_each_drop(): void
    {
        $this->fixture();
        $threshold = 0.5000000000000001;
        $answer = $this->ask(Mode::Vector, $threshold, scope: Scope::where('team', 'none')->andWhere('tenant_id', 1));
        $row = $this->answerRecord($answer);

        self::assertMatchesRegularExpression('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $answer->recordId);
        self::assertNotSame($answer->recordId, $answer->search->recordId);
        self::assertSame($answer->search->recordId, $row['search_id']);
        self::assertSame('notes', $row['corpus']);
        self::assertSame('tenant_id', $row['scope_column']);
        self::assertSame('1', $row['scope_value']);
        self::assertSame('vector', $row['mode']);
        self::assertSame($answer->search->decidingScore, $row['deciding_score']);
        self::assertSame($threshold, $row['threshold']);
        self::assertSame('answered', $row['outcome']);
        self::assertSame('writer@v2', $row['writer']);
        self::assertNotNull($row['answered_at']);
        self::assertGreaterThanOrEqual(5000, $row['writer_duration_us']);
        self::assertEquals([['text' => 'Kept', 'citations' => [['key' => 1, 'quote' => 'received']]]], self::decoded($row['claims']));
        self::assertEquals(['no_citation' => 2, 'unknown_key' => 1, 'invalid_quote' => 1], self::decoded($row['dropped_counts']));
        foreach (['Discarded', 'Never stored', 'When was it sent?'] as $hidden) {
            self::assertStringNotContainsString($hidden, json_encode($row, JSON_THROW_ON_ERROR));
        }
    }

    public function test_storage_can_omit_both_texts_without_changing_the_answer(): void
    {
        $this->retrieverWith(new Settings(storeQueryText: false, storeAnswerText: false));
        $this->fixture();
        $answer = $this->ask();
        $row = $this->answerRecord($answer);

        self::assertNull($this->record($answer->search->recordId)['query_text']);
        self::assertNull($row['threshold']);
        self::assertSame([['citations' => [['key' => 1]]]], self::decoded($row['claims']));
        self::assertSame('Kept', $answer->claims[0]->text);
        self::assertSame('received', $answer->claims[0]->citations[0]->quote);
        foreach (['Kept', 'received', 'When was it sent?'] as $hidden) {
            self::assertStringNotContainsString($hidden, json_encode($row, JSON_THROW_ON_ERROR));
        }
    }

    public function test_host_recorder_receives_only_permitted_fields(): void
    {
        $this->retrieverWith(new Settings(storeAnswerText: false));
        $this->fixture();
        $recorder = new class implements AnswerRecorder
        {
            public ?AnswerRecord $record = null;

            public function record(AnswerRecord $record): void
            {
                $this->record = $record;
            }
        };
        self::assertNotNull($this->app);
        $this->app->instance(AnswerRecorder::class, $recorder);
        $answer = $this->ask();
        $record = $recorder->record;
        self::assertNotNull($record);
        self::assertSame($answer->recordId, $record->id);
        self::assertSame([['citations' => [['key' => 1]]]], $record->claims);
        self::assertSame(2, $record->droppedCounts['no_citation']);
        self::assertSame(0, DB::table('retrieval_answers')->count());
        self::assertSame(1, $this->recordCount());
    }

    public function test_the_answer_table_has_row_policy_columns_and_refuses_updates(): void
    {
        $this->fixture();
        $answer = $this->ask();
        $index = DB::scalar("SELECT indexdef FROM pg_indexes WHERE indexname = 'retrieval_answers_scope_index'");
        self::assertIsString($index);
        self::assertStringContainsString('(corpus, scope_column, scope_value, answered_at)', $index);
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('answer records are immutable');
        DB::table('retrieval_answers')->where('id', $answer->recordId)->update(['writer' => 'changed']);
    }

    public function test_existing_modes_need_no_answer_table_and_a_failed_insert_is_safe(): void
    {
        self::assertNotNull($this->app);
        $this->app->instance(Reranker::class, new ScriptedReranker);
        $this->fixture();
        RecordSchema::dropAnswers(DB::connection());
        try {
            self::assertSame([1], $this->search('parcel')->keys());
            self::assertSame([1], $this->vectorSearch([1, 0, 0])->keys());
            self::assertSame([1], $this->fusedSearch('parcel', [1, 0, 0])->keys());
            try {
                $this->ask(Mode::FusedRerank, 0.0);
                self::fail('An answer returned without a record.');
            } catch (SearchFailed $e) {
                self::assertSame('42P01', $e->sqlState);
                self::assertNull($e->getPrevious());
                self::assertStringNotContainsString('Kept', (string) $e);
                self::assertSame(4, $this->recordCount());
                self::assertFalse(DB::getPdo()->inTransaction());
            }
        } finally {
            RecordSchema::createAnswers(DB::connection());
        }
    }
}
