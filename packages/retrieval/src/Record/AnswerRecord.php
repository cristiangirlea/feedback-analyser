<?php

declare(strict_types=1);

namespace Citable\Retrieval\Record;

use Citable\Retrieval\Answer\Answer;
use Citable\Retrieval\Answer\AnswerOutcome;
use Citable\Retrieval\Internal\SearchContext;
use Citable\Retrieval\Mode;
use DateTimeImmutable;
use DateTimeZone;

final readonly class AnswerRecord
{
    /**
     * @param  list<array{text?: string, citations: list<array{key: int|string, quote?: string}>}>  $claims
     * @param  array<string, int>  $droppedCounts
     */
    public function __construct(
        public string $id,
        public DateTimeImmutable $answeredAt,
        public string $searchId,
        public string $corpus,
        public string $scopeColumn,
        public string $scopeValue,
        public Mode $mode,
        public ?float $decidingScore,
        public ?float $threshold,
        public AnswerOutcome $outcome,
        public ?string $writer,
        #[\SensitiveParameter]
        public array $claims,
        public array $droppedCounts,
        public ?int $writerDurationMicroseconds,
    ) {}

    /** @internal */
    public static function fromAnswer(
        #[\SensitiveParameter] Answer $answer,
        #[\SensitiveParameter] SearchContext $context,
        ?float $threshold,
        ?int $duration,
        bool $storeText,
    ): self {
        // Apply the host's storage policy before even a custom recorder sees the record.
        $claims = [];
        foreach ($answer->claims as $claim) {
            $citations = [];
            foreach ($claim->citations as $citation) {
                $citations[] = $storeText ? ['key' => $citation->key, 'quote' => $citation->quote] : ['key' => $citation->key];
            }
            $claims[] = $storeText ? ['text' => $claim->text, 'citations' => $citations] : ['citations' => $citations];
        }
        $counts = [];
        foreach ($answer->dropped as $drop) {
            $reason = $drop->reason->value;
            $counts[$reason] = ($counts[$reason] ?? 0) + 1;
        }

        return new self(
            $answer->recordId,
            new DateTimeImmutable('now', new DateTimeZone('UTC')),
            $answer->search->recordId,
            $context->corpus->name,
            $context->scope->firstColumn,
            $context->scope->firstValue,
            $answer->search->mode,
            $answer->search->decidingScore,
            $threshold,
            $answer->outcome,
            $answer->writer,
            $claims,
            $counts,
            $duration,
        );
    }
}
