<?php

declare(strict_types=1);

namespace Citable\Retrieval\Answer;

use Citable\Retrieval\SearchRequest;

final readonly class AnswerRequest
{
    public function __construct(
        #[\SensitiveParameter]
        public string $question,
        #[\SensitiveParameter]
        public SearchRequest $search,
        public ?float $threshold = null,
        public ?int $writerBudgetMilliseconds = null,
    ) {}
}
