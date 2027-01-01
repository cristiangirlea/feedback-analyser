<?php

declare(strict_types=1);

namespace Citable\Retrieval\Internal;

use Citable\Retrieval\Answer\Citation;
use Citable\Retrieval\Answer\Claim;
use Citable\Retrieval\Answer\DroppedClaim;
use Citable\Retrieval\Answer\DropReason;
use Citable\Retrieval\Answer\Passage;
use Citable\Retrieval\Answer\Writer;
use Citable\Retrieval\Answer\WrittenAnswer;
use Citable\Retrieval\Exceptions\AnswerFailed;
use Error;
use Throwable;
use TypeError;

/** @internal */
final readonly class CheckedAnswer
{
    /**
     * @param  list<Claim>  $claims
     * @param  list<DroppedClaim>  $dropped
     */
    private function __construct(
        public string $writer,
        public int $durationMicroseconds,
        #[\SensitiveParameter]
        public array $claims,
        #[\SensitiveParameter]
        public array $dropped,
    ) {}

    /** @param  list<Passage>  $passages */
    public static function write(
        #[\SensitiveParameter] Writer $writer,
        #[\SensitiveParameter] string $question,
        #[\SensitiveParameter] array $passages,
        int $budget,
    ): self {
        $written = null;
        $reason = AnswerFailed::FAILED;
        $started = hrtime(true);
        try {
            $written = $writer->write($question, $passages, $budget);
        } catch (AnswerFailed $failure) {
            $reason = $failure->reason;
        } catch (TypeError) {
            $reason = AnswerFailed::MALFORMED;
        } catch (Throwable) {
            // The writer's exception and trace may hold any of the texts.
        }
        $elapsed = hrtime(true) - $started;
        if ($elapsed > $budget * 1_000_000) {
            throw new AnswerFailed(AnswerFailed::TIMED_OUT);
        }
        if ($written === null) {
            throw new AnswerFailed($reason);
        }

        try {
            return self::validate($written, $passages, intdiv($elapsed, 1000));
        } catch (Error) {
            // A writer may have hydrated a value with an uninitialised typed property.
            throw new AnswerFailed(AnswerFailed::MALFORMED);
        }
    }

    /** @param  list<Passage>  $passages */
    private static function validate(#[\SensitiveParameter] WrittenAnswer $written, #[\SensitiveParameter] array $passages, int $duration): self
    {
        $texts = [];
        foreach ($passages as $passage) {
            $texts[FusedSearch::slot($passage->key)] = $passage->text;
        }
        if (! Text::validName($written->writer)
            || count($written->claims) > WrittenAnswer::MAX_CLAIMS || ! array_is_list($written->claims)) {
            throw new AnswerFailed(AnswerFailed::MALFORMED);
        }

        $kept = [];
        $dropped = [];
        foreach ($written->claims as $value) {
            $claim = self::claim($value);
            $reason = self::check($claim, $texts);
            if ($reason === null) {
                $kept[] = $claim;
            } else {
                $dropped[] = new DroppedClaim($claim, $reason);
            }
        }

        return new self($written->writer, $duration, $kept, $dropped);
    }

    private static function claim(#[\SensitiveParameter] mixed $value): Claim
    {
        if (! $value instanceof Claim
            || ! Text::storable($value->text) || mb_strlen($value->text, 'UTF-8') > WrittenAnswer::MAX_CLAIM_LENGTH
            || count($value->citations) > WrittenAnswer::MAX_CITATIONS_PER_CLAIM || ! array_is_list($value->citations)) {
            throw new AnswerFailed(AnswerFailed::MALFORMED);
        }

        // Copy the list so a reference held by the writer cannot replace a checked citation.
        $citations = [];
        foreach ($value->citations as $citation) {
            if (! $citation instanceof Citation
                || (is_string($citation->key) && ! Text::storable($citation->key))
                || ! Text::storable($citation->quote) || mb_strlen($citation->quote, 'UTF-8') > WrittenAnswer::MAX_QUOTE_LENGTH) {
                throw new AnswerFailed(AnswerFailed::MALFORMED);
            }
            $citations[] = $citation;
        }

        return new Claim($value->text, $citations);
    }

    /** @param  array<string, string>  $texts */
    private static function check(#[\SensitiveParameter] Claim $claim, #[\SensitiveParameter] array $texts): ?DropReason
    {
        if ($claim->citations === []) {
            return DropReason::NoCitation;
        }
        foreach ($claim->citations as $citation) {
            if (! isset($texts[FusedSearch::slot($citation->key)])) {
                return DropReason::UnknownKey;
            }
        }
        foreach ($claim->citations as $citation) {
            if (Text::blank($citation->quote) || ! str_contains($texts[FusedSearch::slot($citation->key)], $citation->quote)) {
                return DropReason::InvalidQuote;
            }
        }

        return Text::blank($claim->text) ? DropReason::BlankClaim : null;
    }
}
