<?php

declare(strict_types=1);

namespace Citable\Retrieval\Answer;

use Citable\Retrieval\Internal\FusedSearch;
use Citable\Retrieval\SearchResult;

final readonly class Answer
{
    /**
     * @param  list<Claim>  $claims
     * @param  list<DroppedClaim>  $dropped
     */
    public function __construct(
        public AnswerOutcome $outcome,
        #[\SensitiveParameter]
        public array $claims,
        #[\SensitiveParameter]
        public array $dropped,
        #[\SensitiveParameter]
        public SearchResult $search,
        public ?string $writer,
        public string $recordId,
    ) {}

    public function isRefusal(): bool
    {
        return $this->outcome !== AnswerOutcome::Answered;
    }

    /** @return list<int|string> distinct keys in order of first citation */
    public function citedKeys(): array
    {
        $keys = [];
        foreach ($this->claims as $claim) {
            foreach ($claim->citations as $citation) {
                $keys[FusedSearch::slot($citation->key)] = $citation->key;
            }
        }

        return array_values($keys);
    }
}
