<?php

namespace App\Masking;

use IntlBreakIterator;
use InvalidArgumentException;

/**
 * Splits a text longer than the bridge takes in one piece. Offsets everywhere in masking are
 * characters as PHP's multibyte functions count them in UTF-8: Unicode code points, the unit
 * the bridge counts its spans in. An emoji of several code points or a letter with a combining
 * mark counts as each of its code points.
 *
 * A text within the limit is one piece. A longer one is cut at sentence boundaries (ICU's
 * sentence rules) and the sentences are packed into pieces of at most the limit; a sentence
 * longer than the limit is cut after the last white space within it, or, with none, at the
 * last whole grapheme. The pieces, joined in order, are the text again.
 */
final readonly class SentenceSplitter
{
    public function __construct(private int $limit)
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('The limit of a piece must be at least one character.');
        }
    }

    /**
     * @return list<array{int, string}> each piece with its offset in the text, in characters
     */
    public function split(string $text): array
    {
        if (mb_strlen($text, 'UTF-8') <= $this->limit) {
            return [[0, $text]];
        }

        $pieces = [];
        $current = '';
        $currentLength = 0;

        foreach ($this->sentences($text) as $sentence) {
            foreach ($this->within($sentence) as $unit) {
                $length = mb_strlen($unit, 'UTF-8');

                if ($currentLength > 0 && $currentLength + $length > $this->limit) {
                    $pieces[] = $current;
                    $current = '';
                    $currentLength = 0;
                }

                $current .= $unit;
                $currentLength += $length;
            }
        }

        if ($current !== '') {
            $pieces[] = $current;
        }

        $offset = 0;
        $placed = [];

        foreach ($pieces as $piece) {
            $placed[] = [$offset, $piece];
            $offset += mb_strlen($piece, 'UTF-8');
        }

        return $placed;
    }

    /**
     * The sentences of a text, each with the white space after it. ICU reports UTF-8 byte offsets.
     *
     * @return list<string>
     */
    private function sentences(string $text): array
    {
        $iterator = IntlBreakIterator::createSentenceInstance('');

        if ($iterator === null) {
            return [$text];
        }

        $iterator->setText($text);
        $sentences = [];
        $start = 0;

        foreach ($iterator as $boundary) {
            if ($boundary > $start) {
                $sentences[] = substr($text, $start, $boundary - $start);
                $start = $boundary;
            }
        }

        if ($start < strlen($text)) {
            $sentences[] = substr($text, $start);
        }

        return $sentences;
    }

    /**
     * A sentence in parts of at most the limit.
     *
     * @return list<string>
     */
    private function within(string $sentence): array
    {
        $parts = [];

        while (mb_strlen($sentence, 'UTF-8') > $this->limit) {
            $window = mb_substr($sentence, 0, $this->limit, 'UTF-8');
            $cut = self::afterLastSpace($window);

            if ($cut === 0) {
                // No white space: the longest run of whole graphemes, so a mark stays with its letter.
                $whole = grapheme_extract($sentence, $this->limit, GRAPHEME_EXTR_MAXCHARS);
                $cut = is_string($whole) && $whole !== '' ? strlen($whole) : strlen($window);
            }

            $parts[] = substr($sentence, 0, $cut);
            $sentence = substr($sentence, $cut);
        }

        if ($sentence !== '') {
            $parts[] = $sentence;
        }

        return $parts;
    }

    // The byte just after the last white space of the window, or 0 when it has none past its start.
    private static function afterLastSpace(string $window): int
    {
        if (preg_match_all('/[\s\p{Z}]+/u', $window, $matches, PREG_OFFSET_CAPTURE) === 0) {
            return 0;
        }

        [$space, $at] = $matches[0][count($matches[0]) - 1];

        return $at + strlen($space);
    }
}
