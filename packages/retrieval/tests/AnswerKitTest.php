<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Answer\AnswerOutcome;
use Citable\Retrieval\Answer\Citation;
use Citable\Retrieval\Answer\Claim;
use Citable\Retrieval\Answer\DropReason;
use Citable\Retrieval\Answer\Passage;
use Citable\Retrieval\Answer\WrittenAnswer;
use Citable\Retrieval\Exceptions\AnswerFailed;
use Citable\Retrieval\Testing\ScriptedWriter;
use PHPUnit\Framework\AssertionFailedError;

final class AnswerKitTest extends AnswerTestCase
{
    public function test_scripted_values_closures_and_call_history(): void
    {
        $passages = [new Passage('a', 'text')];
        $given = new WrittenAnswer('script@1', []);
        $writer = new ScriptedWriter($given);
        self::assertWriterNotCalled($writer);
        self::assertSame($given, $writer->write('one', $passages, 100));
        self::assertSame($given, $writer->write('two', [], 200));
        self::assertSame([
            ['question' => 'one', 'passages' => $passages, 'budget' => 100],
            ['question' => 'two', 'passages' => [], 'budget' => 200],
        ], $writer->calls());

        $script = new ScriptedWriter(static function (string $question, array $rows, int $budget) use ($passages, $given): WrittenAnswer {
            self::assertSame(['one', $passages, 100], [$question, $rows, $budget]);

            return $given;
        });
        self::assertSame($given, $script->write('one', $passages, 100));
    }

    public function test_a_scripted_failure_waits_and_keeps_the_call(): void
    {
        $failure = new AnswerFailed(AnswerFailed::UNREACHABLE);
        $writer = new ScriptedWriter(delayMilliseconds: 20, failure: $failure);
        $start = hrtime(true);
        try {
            $writer->write('one', [], 100);
            self::fail('The failure was ignored.');
        } catch (AnswerFailed $thrown) {
            self::assertSame($failure, $thrown);
            self::assertGreaterThanOrEqual(20_000_000, hrtime(true) - $start);
            self::assertCount(1, $writer->calls());
        }
    }

    public function test_every_assertion_accepts_a_match_and_rejects_a_mismatch(): void
    {
        $writer = $this->bindWriter(new ScriptedWriter(new WrittenAnswer('script@1', [
            new Claim('Kept', [new Citation(1, 'parcel')]),
            new Claim('Dropped', []),
        ])));
        $refused = $this->ask();
        self::assertRefusedFor($refused, AnswerOutcome::NothingFound);
        self::assertWriterNotCalled($writer);
        $this->note(1, 1, 'parcel');
        $answered = $this->ask();
        self::assertAnsweredWithKeys($answered, [1]);
        self::assertDroppedFor($answered, DropReason::NoCitation);

        $mismatches = [
            'refusal as answer' => static fn () => self::assertAnsweredWithKeys($refused, []),
            'wrong type' => static fn () => self::assertAnsweredWithKeys($answered, ['1']),
            'extra key' => static fn () => self::assertAnsweredWithKeys($answered, [1, 2]),
            'missing key' => static fn () => self::assertAnsweredWithKeys($answered, []),
            'answer as refusal' => static fn () => self::assertRefusedFor($answered, AnswerOutcome::Answered),
            'wrong outcome' => static fn () => self::assertRefusedFor($refused, AnswerOutcome::NoClaims),
            'wrong reason' => static fn () => self::assertDroppedFor($answered, DropReason::BlankClaim),
            'writer called' => static fn () => self::assertWriterNotCalled($writer),
        ];
        foreach ($mismatches as $name => $assertion) {
            try {
                $assertion();
            } catch (AssertionFailedError) {
                continue;
            }
            self::fail("The assertion accepted {$name}.");
        }
    }

    public function test_a_service_built_after_a_new_writer_is_bound_uses_it(): void
    {
        $this->note(1, 1, 'parcel');
        $first = $this->bindWriter();
        $this->ask();
        $second = $this->bindWriter();
        $this->ask();

        self::assertCount(1, $first->calls());
        self::assertCount(1, $second->calls());
    }
}
