<?php

declare(strict_types=1);

namespace Citable\Retrieval\Testing;

use Citable\Retrieval\Answer\Answer;
use Citable\Retrieval\Answer\AnswerOutcome;
use Citable\Retrieval\Answer\DropReason;
use PHPUnit\Framework\Assert;

trait AssertsAnswers
{
    /** @param  list<int|string>  $keys  in order of first citation */
    public static function assertAnsweredWithKeys(#[\SensitiveParameter] Answer $answer, array $keys): void
    {
        Assert::assertSame(AnswerOutcome::Answered, $answer->outcome);
        Assert::assertSame($keys, $answer->citedKeys());
    }

    public static function assertRefusedFor(#[\SensitiveParameter] Answer $answer, AnswerOutcome $outcome): void
    {
        Assert::assertTrue($answer->isRefusal());
        Assert::assertSame($outcome, $answer->outcome);
    }

    public static function assertDroppedFor(#[\SensitiveParameter] Answer $answer, DropReason $reason): void
    {
        Assert::assertContains($reason, array_column($answer->dropped, 'reason'));
    }

    public static function assertWriterNotCalled(#[\SensitiveParameter] ScriptedWriter $writer): void
    {
        Assert::assertSame(0, count($writer->calls()));
    }
}
