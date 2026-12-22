<?php

namespace App\Masking;

use Generator;
use IntlBreakIterator;
use InvalidArgumentException;

/**
 * Splits a text longer than the bridge takes in one piece. Offsets are Unicode code points, the
 * unit PHP's multibyte functions and the bridge count in. A longer text is cut at sentence
 * boundaries (ICU's rules) and the sentences are packed into pieces of at most the limit; a
 * sentence longer than the limit is cut after its last white space within the limit, or after
 * its last whole grapheme. Every cut is on a grapheme boundary, and the pieces joined in order
 * are the text again. The grapheme boundaries of the text last read are kept, so splitting a text
 * and taking its windows reads them once.
 */
final class SentenceSplitter
{
    // Code points on each side of a cut inside a sentence that are masked again as one text.
    public const int WINDOW = 256;

    private ?string $scanned = null;

    /** @var array{list<int>, list<int>} the grapheme boundaries of the text last read, in code points and in bytes */
    private array $boundaries = [[], []];

    private int $scans = 0;

    public function __construct(private readonly int $limit)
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

        $bytes = $this->scan($text)[1];
        $pieces = [];
        $current = '';
        $currentLength = 0;
        $endsSentence = true;
        // The first grapheme boundary past the sentences read so far: the boundaries are read in one pass.
        $next = 0;

        foreach (self::sentences($text) as [$offset, $sentence]) {
            $units = $this->within($sentence, $offset, $bytes, $next);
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
        $bytes = $this->scan($text)[1];
        $next = 0;

        foreach (self::sentences($text) as [$start, $sentence]) {
            $parts = $this->within($sentence, $start, $bytes, $next);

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
        return $this->windows($text, [$cut])[0];
    }

    /**
     * The text around each cut, as `window()` gives it, from one reading of the text's graphemes.
     *
     * @param  list<int>  $cuts
     * @return list<array{int, string}>
     */
    public function windows(string $text, array $cuts): array
    {
        if ($cuts === []) {
            return [];
        }

        [$points, $bytes] = $this->scan($text);
        $windows = [];

        foreach ($cuts as $cut) {
            // The first boundary at most WINDOW before the cut, and the last at most WINDOW after it.
            $first = self::firstAtLeast($points, $cut - self::WINDOW);
            $last = self::firstAtLeast($points, $cut + self::WINDOW + 1) - 1;
            // A cut past the end has no boundary after it: its window is empty, at the cut.
            $start = $first < count($points) && $points[$first] < $cut ? $points[$first] : $cut;
            $end = $last >= 0 && $points[$last] > $cut ? $points[$last] : $cut;
            $from = self::byteOf($text, $points, $bytes, $start);
            $windows[] = [$start, substr($text, $from, self::byteOf($text, $points, $bytes, $end) - $from)];
        }

        return $windows;
    }

    // How many times the grapheme boundaries of a whole text were read.
    public function scans(): int
    {
        return $this->scans;
    }

    /**
     * The index of the first value not below the given one, or the count when there is none.
     *
     * @param  list<int>  $sorted
     */
    private static function firstAtLeast(array $sorted, int $value): int
    {
        [$low, $high] = [0, count($sorted)];

        while ($low < $high) {
            $middle = intdiv($low + $high, 2);

            if ($sorted[$middle] < $value) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }

    /**
     * The byte offset of a code point offset: from the boundaries when it is one.
     *
     * @param  list<int>  $points
     * @param  list<int>  $bytes
     */
    private static function byteOf(string $text, array $points, array $bytes, int $point): int
    {
        $index = self::firstAtLeast($points, $point);

        return ($points[$index] ?? null) === $point ? $bytes[$index] : strlen(mb_substr($text, 0, $point, 'UTF-8'));
    }

    /**
     * The sentences of a text, each with the white space after it. ICU reports UTF-8 byte offsets.
     *
     * @return list<array{int, string}> each sentence's byte offset, and the sentence
     */
    public static function sentences(string $text): array
    {
        $sentences = [];

        foreach (self::eachSentence($text) as $start => $sentence) {
            $sentences[] = [$start, $sentence];
        }

        return $sentences;
    }

    /**
     * The sentences of sentences() one at a time, so a caller that reads them in turn never holds them all.
     *
     * @return Generator<int, string> each sentence's byte offset as the key, and the sentence
     */
    public static function eachSentence(string $text): Generator
    {
        $iterator = IntlBreakIterator::createSentenceInstance('');

        if ($iterator === null) {
            yield 0 => $text;

            return;
        }

        $iterator->setText($text);
        $start = 0;

        foreach ($iterator as $boundary) {
            if ($boundary > $start) {
                yield $start => substr($text, $start, $boundary - $start);
                $start = $boundary;
            }
        }

        if ($start < strlen($text)) {
            yield $start => substr($text, $start);
        }
    }

    /**
     * A sentence in parts of at most the limit, cut between graphemes: after the last one that
     * begins with white space, or else after the last one that fits.
     *
     * @param  int  $offset  the sentence's byte offset in the text
     * @param  list<int>  $bytes  the text's grapheme boundaries in bytes
     * @param  int  $next  the index of the first of them past the sentences before, moved past this one
     * @return list<string>
     */
    private function within(string $sentence, int $offset, array $bytes, int &$next): array
    {
        $end = $offset + strlen($sentence);
        $whole = mb_strlen($sentence, 'UTF-8') <= $this->limit;
        $graphemes = [];
        $start = $offset;

        while ($next < count($bytes) && $bytes[$next] <= $offset) {
            $next++;
        }

        // The sentence's graphemes, from the text's boundaries inside it; its end is a cut either way.
        while ($next < count($bytes) && $bytes[$next] < $end) {
            if (! $whole) {
                $graphemes[] = substr($sentence, $start - $offset, $bytes[$next] - $start);
                $start = $bytes[$next];
            }

            $next++;
        }

        if ($whole) {
            return [$sentence];
        }

        $graphemes[] = substr($sentence, $start - $offset, $end - $start);
        $parts = [];
        $current = '';
        $length = 0;
        // Where the part could end after white space: its byte length and code points there.
        $space = null;

        foreach ($graphemes as $grapheme) {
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
     * Every grapheme boundary of the text, both ends included, in code points and in bytes: read
     * once for the text last given.
     *
     * @return array{list<int>, list<int>}
     */
    private function scan(string $text): array
    {
        if ($this->scanned !== $text) {
            $bytes = self::byteBoundaries($text);
            $points = [];
            [$point, $previous] = [0, 0];

            foreach ($bytes as $boundary) {
                $point += mb_strlen(substr($text, $previous, $boundary - $previous), 'UTF-8');
                $points[] = $point;
                $previous = $boundary;
            }

            [$this->scanned, $this->boundaries] = [$text, [$points, $bytes]];
            $this->scans++;
        }

        return $this->boundaries;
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
