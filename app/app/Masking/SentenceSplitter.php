<?php

namespace App\Masking;

use IntlBreakIterator;
use InvalidArgumentException;

/**
 * Splits a text longer than the bridge takes in one piece. Offsets are Unicode code points, the
 * unit PHP's multibyte functions and the bridge count in. A longer text is cut at sentence
 * boundaries (ICU's rules) and the sentences are packed into pieces of at most the limit; a
 * sentence longer than the limit is cut after its last white space within the limit, or after
 * its last whole grapheme. Every cut is on a grapheme boundary, and the pieces joined in order
 * are the text again.
 */
final readonly class SentenceSplitter
{
    // Code points on each side of a cut inside a sentence that are masked again as one text.
    public const int WINDOW = 256;

    public function __construct(private int $limit)
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('The limit of a piece must be at least one character.');
        }
    }

    /**
     * @return list<array{int, string, bool}> each piece, its offset in the text, and whether the cut after it is a sentence boundary (true for the last)
     *
     * @throws UnsplittableText when one grapheme is longer than the limit
     */
    public function split(string $text): array
    {
        if (mb_strlen($text, 'UTF-8') <= $this->limit) {
            return [[0, $text, true]];
        }

        $pieces = [];
        $current = '';
        $currentLength = 0;
        $endsSentence = true;

        foreach (self::sentences($text) as $sentence) {
            $units = $this->within($sentence);
            $last = count($units) - 1;

            foreach ($units as $index => $unit) {
                $length = mb_strlen($unit, 'UTF-8');

                if ($currentLength > 0 && $currentLength + $length > $this->limit) {
                    $pieces[] = [$current, $endsSentence];
                    $current = '';
                    $currentLength = 0;
                }

                $current .= $unit;
                $currentLength += $length;
                $endsSentence = $index === $last;
            }
        }

        if ($current !== '') {
            $pieces[] = [$current, true];
        }

        $offset = 0;
        $placed = [];

        foreach ($pieces as [$piece, $boundary]) {
            $placed[] = [$offset, $piece, $boundary];
            $offset += mb_strlen($piece, 'UTF-8');
        }

        return $placed;
    }

    /**
     * Every sentence of the text in order, a sentence longer than the limit cut into parts as
     * split() cuts one. The parts joined in order are the text again.
     *
     * @return list<array{int, string, bool}> each sentence or part, its offset in the text, and whether it is part of a cut sentence
     *
     * @throws UnsplittableText when one grapheme is longer than the limit
     */
    public function sentencesWithin(string $text): array
    {
        $units = [];
        $offset = 0;

        foreach (self::sentences($text) as $sentence) {
            $parts = $this->within($sentence);

            foreach ($parts as $part) {
                $units[] = [$offset, $part, count($parts) > 1];
                $offset += mb_strlen($part, 'UTF-8');
            }
        }

        return $units;
    }

    /**
     * The text around a cut: at most WINDOW code points on each side, shrunk to grapheme boundaries.
     *
     * @return array{int, string} its offset in the text, and the text
     */
    public function window(string $text, int $cut): array
    {
        $boundaries = self::graphemeBoundaries($text);
        $start = $cut;
        $end = $cut;

        foreach ($boundaries as $boundary) {
            if ($boundary >= $cut - self::WINDOW && $boundary < $start) {
                $start = $boundary;
            }

            if ($boundary <= $cut + self::WINDOW && $boundary > $end) {
                $end = $boundary;
            }
        }

        return [$start, mb_substr($text, $start, $end - $start, 'UTF-8')];
    }

    /**
     * The sentences of a text, each with the white space after it. ICU reports UTF-8 byte offsets.
     *
     * @return list<string>
     */
    private static function sentences(string $text): array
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
     * A sentence in parts of at most the limit, cut between graphemes: after the last one that
     * begins with white space, or else after the last one that fits.
     *
     * @return list<string>
     */
    private function within(string $sentence): array
    {
        if (mb_strlen($sentence, 'UTF-8') <= $this->limit) {
            return [$sentence];
        }

        $parts = [];
        $current = '';
        $length = 0;
        // Where the part could end after white space: its byte length and code points there.
        $space = null;

        foreach (self::graphemes($sentence) as $grapheme) {
            $size = mb_strlen($grapheme, 'UTF-8');

            if ($size > $this->limit) {
                throw new UnsplittableText;
            }

            while ($length + $size > $this->limit) {
                if ($space !== null) {
                    $parts[] = substr($current, 0, $space[0]);
                    $current = substr($current, $space[0]);
                    $length -= $space[1];
                    $space = null;

                    continue;
                }

                $parts[] = $current;
                $current = '';
                $length = 0;
            }

            $current .= $grapheme;
            $length += $size;

            if (preg_match('/^[\s\p{Z}]/u', $grapheme) === 1) {
                $space = [strlen($current), $length];
            }
        }

        if ($current !== '') {
            $parts[] = $current;
        }

        return $parts;
    }

    /**
     * The text's graphemes in order, as ICU's rules find them.
     *
     * @return list<string>
     */
    public static function graphemes(string $text): array
    {
        $graphemes = [];
        $start = 0;

        foreach (self::byteBoundaries($text) as $boundary) {
            if ($boundary > $start) {
                $graphemes[] = substr($text, $start, $boundary - $start);
                $start = $boundary;
            }
        }

        return $graphemes;
    }

    /**
     * Every grapheme boundary of the text, in code points, both ends included.
     *
     * @return list<int>
     */
    private static function graphemeBoundaries(string $text): array
    {
        $points = [];

        foreach (self::byteBoundaries($text) as $boundary) {
            $points[] = mb_strlen(substr($text, 0, $boundary), 'UTF-8');
        }

        return $points;
    }

    /**
     * ICU's grapheme boundaries in UTF-8 bytes, both ends included.
     *
     * @return list<int>
     */
    private static function byteBoundaries(string $text): array
    {
        $iterator = IntlBreakIterator::createCharacterInstance('');

        if ($iterator === null) {
            throw new UnsplittableText;
        }

        $iterator->setText($text);
        $boundaries = [];

        foreach ($iterator as $boundary) {
            $boundaries[] = $boundary;
        }

        if ($boundaries === [] || end($boundaries) !== strlen($text)) {
            $boundaries[] = strlen($text);
        }

        return $boundaries;
    }
}
