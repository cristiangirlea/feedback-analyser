<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Answer\Citation;
use Citable\Retrieval\Answer\Claim;
use Citable\Retrieval\Answer\WrittenAnswer;
use Citable\Retrieval\Exceptions\AnswerFailed;
use Citable\Retrieval\Testing\ScriptedWriter;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use RuntimeException;

final class AnswerFailureTest extends AnswerTestCase
{
    /** @return iterable<string, array{ScriptedWriter, string, ?int}> */
    public static function failures(): iterable
    {
        yield 'exception' => [new ScriptedWriter(failure: new RuntimeException('cormorant pelican albatross')), AnswerFailed::FAILED, null];
        yield 'busy' => [new ScriptedWriter(failure: new AnswerFailed(AnswerFailed::BUSY)), AnswerFailed::BUSY, null];
        yield 'unreachable' => [new ScriptedWriter(failure: new AnswerFailed(AnswerFailed::UNREACHABLE)), AnswerFailed::UNREACHABLE, null];
        yield 'unknown reason' => [new ScriptedWriter(failure: new AnswerFailed('cormorant')), AnswerFailed::FAILED, null];
        yield 'late' => [new ScriptedWriter(delayMilliseconds: 30), AnswerFailed::TIMED_OUT, 5];
        yield 'late failure' => [new ScriptedWriter(delayMilliseconds: 30, failure: new AnswerFailed(AnswerFailed::BUSY)), AnswerFailed::TIMED_OUT, 5];
        // @phpstan-ignore argument.type (a writer can return the wrong type at runtime)
        yield 'wrong return' => [new ScriptedWriter(static fn (): string => 'albatross'), AnswerFailed::MALFORMED, null];

        $cite = new Citation(1, 'pelican');
        $claim = new Claim('albatross', [$cite]);
        $bad = [
            'missing properties' => (new ReflectionClass(WrittenAnswer::class))->newInstanceWithoutConstructor(),
            'empty name' => new WrittenAnswer('', []),
            'control in name' => new WrittenAnswer("w\n", []),
            'long name' => new WrittenAnswer(str_repeat('a', 256), []),
            'bad encoding' => new WrittenAnswer("\xFF", []),
            'many claims' => new WrittenAnswer('w', array_fill(0, WrittenAnswer::MAX_CLAIMS + 1, $claim)),
            'many citations' => new WrittenAnswer('w', [new Claim('A', array_fill(0, WrittenAnswer::MAX_CITATIONS_PER_CLAIM + 1, $cite))]),
            'long claim' => new WrittenAnswer('w', [new Claim(str_repeat('x', WrittenAnswer::MAX_CLAIM_LENGTH + 1), [$cite])]),
            'long quote' => new WrittenAnswer('w', [new Claim('A', [new Citation(1, str_repeat('x', WrittenAnswer::MAX_QUOTE_LENGTH + 1))])]),
            'invalid claim' => new WrittenAnswer('w', [new Claim("a\0", [$cite])]),
            'invalid quote' => new WrittenAnswer('w', [new Claim('A', [new Citation(9, "\xFF")])]),
            'invalid key' => new WrittenAnswer('w', [new Claim('A', [new Citation("x\0", 'x')])]),
            // @phpstan-ignore argument.type (a host can pass a keyed array)
            'keyed claims' => new WrittenAnswer('w', ['a' => $claim]),
            // @phpstan-ignore argument.type (a host can pass a keyed array)
            'keyed citations' => new WrittenAnswer('w', [new Claim('A', [1 => $cite])]),
            // @phpstan-ignore argument.type (a host can pass a list of the wrong type)
            'wrong claim' => new WrittenAnswer('w', [$claim, 'albatross']),
            // @phpstan-ignore argument.type (a host can pass a list of the wrong type)
            'wrong citation' => new WrittenAnswer('w', [new Claim('A', [$cite, 'albatross'])]),
        ];
        foreach ($bad as $name => $written) {
            yield $name => [new ScriptedWriter($written), AnswerFailed::MALFORMED, null];
        }
    }

    #[DataProvider('failures')]
    public function test_failed_writer_keeps_only_the_search_and_no_text_in_the_exception(ScriptedWriter $writer, string $reason, ?int $budget): void
    {
        $this->note(1, 1, 'parcel pelican');
        $this->bindWriter($writer);
        $before = ini_set('zend.exception_ignore_args', '0');
        $length = ini_set('zend.exception_string_param_max_len', '256');
        try {
            $this->ask(budget: $budget, question: 'cormorant');
            self::fail('A failed writer returned an answer.');
        } catch (AnswerFailed $failure) {
            self::assertSame($reason, $failure->reason);
            self::assertSame($reason === AnswerFailed::TIMED_OUT, $failure->timedOut());
            self::assertNull($failure->getPrevious());
            foreach (['cormorant', 'pelican', 'albatross'] as $marker) {
                self::assertStringNotContainsString($marker, $failure->getMessage());
                self::assertStringNotContainsString($marker, $failure->getTraceAsString());
            }
            self::assertTraceHoldsNone($failure, ['cormorant', 'pelican', 'albatross']);
            self::assertSame(1, $this->recordCount());
            self::assertSame(0, DB::table('retrieval_answers')->count());
            self::assertFalse(DB::getPdo()->inTransaction());
        } finally {
            if ($length !== false) {
                ini_set('zend.exception_string_param_max_len', $length);
            }
            if ($before !== false) {
                ini_set('zend.exception_ignore_args', $before);
            }
        }
    }

    public function test_a_writers_exception_is_rebuilt_from_the_reason_only(): void
    {
        $this->note(1, 1, 'parcel');
        $own = new AnswerFailed(AnswerFailed::BUSY);
        $this->bindWriter(new ScriptedWriter(failure: $own));
        try {
            $this->ask();
            self::fail('The exception was ignored.');
        } catch (AnswerFailed $failure) {
            self::assertNotSame($own, $failure);
            self::assertSame(AnswerFailed::BUSY, $failure->reason);
            self::assertNull($failure->getPrevious());
        }
    }

    public function test_the_limits_are_inclusive_and_count_characters(): void
    {
        $quote = str_repeat('é', WrittenAnswer::MAX_QUOTE_LENGTH);
        $this->note(1, 1, 'parcel '.$quote);
        $claim = new Claim(str_repeat('é', WrittenAnswer::MAX_CLAIM_LENGTH), array_fill(0, WrittenAnswer::MAX_CITATIONS_PER_CLAIM, new Citation(1, $quote)));
        $this->bindWriter(new ScriptedWriter(new WrittenAnswer(str_repeat('é', 255), array_fill(0, WrittenAnswer::MAX_CLAIMS, $claim))));
        $answer = $this->ask();
        self::assertCount(WrittenAnswer::MAX_CLAIMS, $answer->claims);
        self::assertAnsweredWithKeys($answer, [1]);
    }
}
