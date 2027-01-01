<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Answer\AnswerOutcome;
use Citable\Retrieval\Exceptions\InvalidBudget;
use Citable\Retrieval\Exceptions\InvalidConfiguration;
use Citable\Retrieval\Exceptions\InvalidQuery;
use Citable\Retrieval\Exceptions\InvalidThreshold;
use Citable\Retrieval\Mode;
use Citable\Retrieval\Rerank\Reranker;
use Citable\Retrieval\Rerank\ScriptedReranker;
use Citable\Retrieval\Settings;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

final class AnswerDecisionTest extends AnswerTestCase
{
    public function test_keyword_hits_alone_decide(): void
    {
        $this->note(1, 1, 'parcel', title: 'parcel');
        $this->note(2, 1, 'parcel at the depot');
        $this->bindWriter();
        $answer = $this->ask();

        self::assertSame($answer->search->hits[0]->score, $answer->search->decidingScore);
        self::assertAnsweredWithKeys($answer, [1]);
        self::assertFalse($answer->isRefusal());
    }

    public function test_vector_score_at_above_and_just_below_threshold(): void
    {
        $this->vnote(1, 1, [3, 4, 0], 'parcel');
        $this->vnote(2, 1, [0, 1, 0], 'other');
        $score = $this->vectorSearch([1, 0, 0])->hits[0]->score;
        $writer = $this->bindWriter();
        $below = $this->ask(Mode::Vector, self::nextUp($score));
        self::assertSame($score, $below->search->decidingScore);
        self::assertRefusedFor($below, AnswerOutcome::BelowThreshold);
        self::assertWriterNotCalled($writer);
        self::assertAnsweredWithKeys($this->ask(Mode::Vector, $score), [1]);
        self::assertAnsweredWithKeys($this->ask(Mode::Vector, $score - PHP_FLOAT_EPSILON), [1]);
        self::assertCount(2, $writer->calls());
    }

    public function test_fusion_uses_the_best_similarity_even_when_its_row_is_cut(): void
    {
        $this->vnote(1, 1, [3, 4, 0], 'parcel', title: 'parcel');
        $this->vnote(2, 1, [0, 1, 0], 'parcel at the depot');
        $this->vnote(3, 1, [1, 0, 0], 'the parcel arrived several days later at the railway station');
        $writer = $this->bindWriter();
        $reads = 0;
        DB::listen(static function (QueryExecuted $event) use (&$reads): void {
            if (str_contains($event->sql, '<=>')) {
                $reads++;
            }
        });
        $answer = $this->ask(Mode::Fused, 1.0, limit: 1);

        self::assertSame(1, $reads);
        self::assertSame([1], $answer->search->keys());
        self::assertSame(2, $answer->search->hits[0]->lists['vector']->rank);
        self::assertSame(1.0, $answer->search->decidingScore);
        self::assertAnsweredWithKeys($answer, [1]);
        self::assertSame([1], array_column($writer->calls()[0]['passages'], 'key'));
    }

    public function test_rerank_uses_the_best_reranker_score(): void
    {
        self::assertNotNull($this->app);
        $this->app->instance(Reranker::class, new ScriptedReranker([1 => -0.5, 2 => -1.0]));
        $this->vnote(1, 1, [0, 1, 0], 'parcel');
        $this->vnote(2, 1, [1, 0, 0], 'parcel');
        $this->bindWriter();
        $answer = $this->ask(Mode::FusedRerank, -0.5);

        self::assertSame(-0.5, $answer->search->decidingScore);
        self::assertAnsweredWithKeys($answer, [1]);
        self::assertRefusedFor($this->ask(Mode::FusedRerank, 0.0), AnswerOutcome::BelowThreshold);
    }

    public function test_no_hits_and_no_vector_score_skip_passages_and_writer(): void
    {
        self::assertNotNull($this->app);
        $this->app->instance(Reranker::class, new ScriptedReranker);
        $writer = $this->bindWriter();
        $reads = 0;
        DB::listen(static function (QueryExecuted $event) use (&$reads): void {
            if (str_contains($event->sql, 'AS passage')) {
                $reads++;
            }
        });
        foreach (Mode::cases() as $mode) {
            $answer = $this->ask($mode, $mode === Mode::Keyword ? null : -1.0);
            self::assertRefusedFor($answer, AnswerOutcome::NothingFound);
            self::assertNull($answer->search->decidingScore);
            self::assertNull($answer->writer);
            $row = $this->answerRecord($answer);
            self::assertSame('nothing_found', $row['outcome']);
            self::assertNull($row['writer']);
            self::assertNull($row['writer_duration_us']);
        }
        $this->note(1, 1, 'parcel');
        $without = $this->ask(Mode::Fused, -1.0);
        self::assertSame([1], $without->search->keys());
        self::assertNull($without->search->decidingScore);
        self::assertRefusedFor($without, AnswerOutcome::BelowThreshold);
        $this->vnote(2, 1, [0, 1, 0], 'another');
        self::assertRefusedFor($this->ask(Mode::Vector, 0.1), AnswerOutcome::BelowThreshold);
        self::assertWriterNotCalled($writer);
        self::assertSame(0, $reads);
    }

    /** @return iterable<string, array{Mode, ?float}> */
    public static function invalidThresholds(): iterable
    {
        yield 'keyword' => [Mode::Keyword, 0.0];
        foreach ([Mode::Vector, Mode::Fused, Mode::FusedRerank] as $mode) {
            foreach (['missing' => null, 'nan' => NAN, 'infinite' => INF, 'negative infinite' => -INF] as $name => $threshold) {
                yield $mode->value.' '.$name => [$mode, $threshold];
            }
        }
    }

    #[DataProvider('invalidThresholds')]
    public function test_bad_threshold_before_sql(Mode $mode, ?float $threshold): void
    {
        $writer = $this->bindWriter();
        $before = $this->statementsRun();
        try {
            $this->ask($mode, $threshold);
            self::fail('A bad threshold was accepted.');
        } catch (InvalidThreshold) {
            self::assertSame($before, $this->statementsRun());
            self::assertWriterNotCalled($writer);
        }
    }

    public function test_missing_writer_before_sql(): void
    {
        $before = $this->statementsRun();
        $this->expectException(InvalidConfiguration::class);
        try {
            $this->ask();
        } finally {
            self::assertSame($before, $this->statementsRun());
        }
    }

    public function test_invalid_questions_and_budgets_before_sql(): void
    {
        $writer = $this->bindWriter();
        $before = $this->statementsRun();
        foreach (['', "\u{2003}\t", "word\0", "\xFF", str_repeat('é', 1001)] as $question) {
            try {
                $this->ask(question: $question);
                self::fail('An invalid question was accepted.');
            } catch (InvalidQuery) {
                continue;
            }
        }
        foreach ([0, -1, 600_001] as $budget) {
            try {
                $this->ask(budget: $budget);
                self::fail('An invalid writer budget was accepted.');
            } catch (InvalidBudget) {
                continue;
            }
        }
        self::assertSame($before, $this->statementsRun());
        self::assertWriterNotCalled($writer);
    }

    public function test_answer_settings_defaults_bounds_and_override(): void
    {
        $config = require __DIR__.'/../config/retrieval.php';
        self::assertIsArray($config);
        self::assertSame(60_000, $config['answer_timeout_ms']);
        self::assertTrue($config['store_answer_text']);
        unset($config['answer_timeout_ms'], $config['store_answer_text']);
        self::assertEquals(new Settings, Settings::fromArray($config));
        foreach ([0, 600_001, '123', false, null] as $invalid) {
            try {
                Settings::fromArray(['answer_timeout_ms' => $invalid] + $config);
                self::fail('A bad writer timeout was accepted.');
            } catch (InvalidConfiguration) {
                // Each invalid setting must be refused.
            }
        }
        $settings = Settings::fromArray(['answer_timeout_ms' => 600_000, 'store_answer_text' => false] + $config);
        self::assertFalse($settings->storeAnswerText);
        $this->retrieverWith($settings);
        $this->note(1, 1, 'parcel');
        $writer = $this->bindWriter();
        $this->ask();
        $this->ask(budget: 123);
        self::assertSame([600_000, 123], array_column($writer->calls(), 'budget'));

        $this->expectException(InvalidConfiguration::class);
        Settings::fromArray(['store_answer_text' => null] + $config);
    }
}
