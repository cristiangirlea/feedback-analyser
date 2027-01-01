<?php

declare(strict_types=1);

namespace Citable\Retrieval\Answer;

interface Writer
{
    /**
     * The writer must stop when its budget runs out.
     *
     * @param  list<Passage>  $passages  in hit order
     */
    public function write(#[\SensitiveParameter] string $question, #[\SensitiveParameter] array $passages, int $budgetMilliseconds): WrittenAnswer;
}
