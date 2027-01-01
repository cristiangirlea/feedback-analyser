<?php

declare(strict_types=1);

namespace Citable\Retrieval\Testing;

use Citable\Retrieval\Answer\Passage;
use Citable\Retrieval\Answer\Writer;
use Citable\Retrieval\Answer\WrittenAnswer;
use Closure;
use Throwable;

/** For tests only. Every question and passage stays in memory. */
final class ScriptedWriter implements Writer
{
    /** @var list<array{question: string, passages: list<Passage>, budget: int}> */
    private array $calls = [];

    /** @param  WrittenAnswer|Closure(string, list<Passage>, int): WrittenAnswer  $answer */
    public function __construct(
        #[\SensitiveParameter]
        private readonly WrittenAnswer|Closure $answer = new WrittenAnswer('scripted-writer@1', []),
        private readonly int $delayMilliseconds = 0,
        private readonly ?Throwable $failure = null,
    ) {}

    public function write(#[\SensitiveParameter] string $question, #[\SensitiveParameter] array $passages, int $budgetMilliseconds): WrittenAnswer
    {
        $this->calls[] = ['question' => $question, 'passages' => $passages, 'budget' => $budgetMilliseconds];
        if ($this->delayMilliseconds > 0) {
            usleep($this->delayMilliseconds * 1000);
        }
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->answer instanceof Closure ? ($this->answer)($question, $passages, $budgetMilliseconds) : $this->answer;
    }

    /** @return list<array{question: string, passages: list<Passage>, budget: int}> */
    public function calls(): array
    {
        return $this->calls;
    }
}
