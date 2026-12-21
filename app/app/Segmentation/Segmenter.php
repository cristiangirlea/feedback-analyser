<?php

namespace App\Segmentation;

use App\Masking\SentenceSplitter;
use IntlBreakIterator;
use RuntimeException;
use SensitiveParameter;

/**
 * Cuts a text into segments, one sentence or clause each. The sentences are the masking stage's;
 * the clause rules of the text's language cut them further and never join them. The segments
 * joined in order are the text again, white space stays with the segment before it, and every
 * cut is on a grapheme boundary. Inside this class offsets are UTF-8 bytes; a segment's are
 * code points.
 *
 * A cut belongs to the gap between two words of a sentence, and a gap takes one cut, from the
 * first rule that asks for it: so no rule makes a segment without a word.
 */
final readonly class Segmenter
{
    // Single character classes, possessive throughout: a match never goes back over what it read.
    private const string SPACE = '[\s\p{Z}]';

    private const string WORD = '/[\p{L}\p{N}][\p{L}\p{N}\p{M}]*+/u';

    // What may stand between two runs of letters or digits and still leave them one word.
    private const array JOINERS = ["'", "\u{2019}", '-', "\u{2010}", "\u{2011}"];

    // A masked part as the masking stage writes it.
    private const string PLACEHOLDER = '/\[[A-Z][A-Z0-9_]{0,31}+\]/';

    // An HTML entity is stepped over, its semicolon with it.
    private const string SEMICOLON = '/&(?:#[0-9]++|#[xX][0-9a-fA-F]++|[a-zA-Z][a-zA-Z0-9]{1,31}+);(*SKIP)(*FAIL)'
        .'|;(?=[\s\p{Z}\p{L}\p{N}])'.self::SPACE.'*+/u';

    // A dash between two digits is stepped over: a range or a score.
    private const string DASH = '/(?<=\p{Nd})'.self::SPACE.'*+[-\x{2010}-\x{2014}]++'.self::SPACE.'*+(?=\p{Nd})(*SKIP)(*FAIL)'
        .'|(?:[\x{2013}\x{2014}]++|(?<='.self::SPACE.')[-\x{2010}\x{2011}]++(?='.self::SPACE.'))'.self::SPACE.'*+/u';

    // A comma between two digits is stepped over: a number. Any other counts, and is cut after only with white space.
    private const string COMMA = '/(?<=\p{Nd}),(?=\p{Nd})(*SKIP)(*FAIL)|,'.self::SPACE.'*+/u';

    /** @var array<string, array{contrast: list<string>, list: list<string>, semicolon: bool, dash: bool, comma: bool}> the rule files there are, by language */
    private array $languages;

    public function __construct(private bool $clauses, private string $defaultLanguage)
    {
        $languages = [];

        foreach (glob(__DIR__.'/clauses/*.php') ?: [] as $file) {
            $languages[basename($file, '.php')] = require $file;
        }

        $this->languages = $languages;
    }

    /**
     * @param  string|null  $language  a language tag; none means the default language
     * @return list<Segment>
     *
     * @throws RuntimeException when the text cannot be read; its message holds nothing of the text
     */
    public function segment(#[SensitiveParameter] string $text, ?string $language = null): array
    {
        if ($text === '') {
            return [];
        }

        if (! mb_check_encoding($text, 'UTF-8')) {
            throw new RuntimeException('The text to segment is not valid UTF-8.');
        }

        // Only a key of the files found above, never part of a path.
        $primary = strtolower(explode('-', strtr($language ?? $this->defaultLanguage, '_', '-'), 2)[0]);
        $rules = $this->clauses ? ($this->languages[$primary] ?? null) : null;
        $allowed = self::allowedCuts($text);
        $cuts = [];
        $offset = 0;

        $sentence = '';

        foreach (SentenceSplitter::sentences($text) as $part) {
            $sentence .= $part;

            // ICU can end a sentence inside a grapheme or a placeholder: then it runs on into the next.
            if (! isset($allowed[$offset + strlen($sentence)])) {
                continue;
            }

            if ($rules !== null) {
                foreach (self::clauseCuts($sentence, $offset, $rules, $allowed) as $cut) {
                    $cuts[] = $offset + $cut;
                }
            }

            $offset += strlen($sentence);
            $cuts[] = $offset;
            $sentence = '';
        }

        $segments = [];
        $from = 0;
        $start = 0;

        foreach ($cuts as $ordinal => $cut) {
            $piece = substr($text, $from, $cut - $from);
            $end = $start + mb_strlen($piece, 'UTF-8');
            $segments[] = new Segment($ordinal, $start, $end, $piece);
            $from = $cut;
            $start = $end;
        }

        return $segments;
    }

    /**
     * Where the clause rules cut a sentence, in order.
     *
     * @param  int  $base  the sentence's offset in the text, which the allowed cuts count from
     * @param  array{contrast: list<string>, list: list<string>, semicolon: bool, dash: bool, comma: bool}  $rules
     * @param  array<int, true>  $allowed
     * @return list<int>
     */
    private static function clauseCuts(#[SensitiveParameter] string $sentence, int $base, array $rules, array $allowed): array
    {
        $words = self::words($sentence);
        $count = count($words);
        // The cuts by gap: gap n is the one before word n, so it has words on both sides from 1 to the last word.
        $cuts = [];

        foreach ([[$rules['semicolon'], self::SEMICOLON], [$rules['dash'], self::DASH]] as [$applies, $pattern]) {
            foreach ($applies ? self::marks($pattern, $sentence, $words) : [] as [$gap, $cut]) {
                if (! isset($cuts[$gap]) && isset($allowed[$base + $cut])) {
                    $cuts[$gap] = $cut;
                }
            }
        }

        $afterContrast = false;

        foreach ($words as $gap => [$word, $start]) {
            $contrast = in_array($word, $rules['contrast'], true);

            // Not where the word starts or ends a clause of the rules above; of several in a row only the first cuts.
            if ($contrast && ! $afterContrast && $gap < $count - 1 && ! isset($cuts[$gap]) && ! isset($cuts[$gap + 1]) && isset($allowed[$base + $start])) {
                $cuts[$gap] = $start;
            }

            $afterContrast = $contrast;
        }

        $cuts = self::inOrder($cuts, $count);

        if ($rules['comma']) {
            $commas = array_map(fn (array $mark): array => [$mark[0], $mark[1], $sentence[$mark[1] - 1] !== ','], self::marks(self::COMMA, $sentence, $words));
            $cuts = self::withCommaCuts($cuts, $commas, $words, $rules['list'], $base, $allowed);
        }

        return array_values($cuts);
    }

    /**
     * The cuts of the other rules, in order, with the comma rule's added in each clause they leave.
     *
     * @param  array<int, int>  $cuts
     * @param  list<array{int, int, bool}>  $commas  each comma's gap, the cut after it, and whether white space follows it
     * @param  list<array{string, int}>  $words
     * @param  list<string>  $listWords
     * @param  array<int, true>  $allowed
     * @return array<int, int>
     */
    private static function withCommaCuts(array $cuts, array $commas, #[SensitiveParameter] array $words, array $listWords, int $base, array $allowed): array
    {
        $all = $cuts;
        $next = 0;
        $from = 0;

        // The last clause ends after the last word.
        foreach ([...array_keys($cuts), count($words)] as $to) {
            $inside = [];

            // A comma with no word after it in its clause ends the clause and does not count; one in the gap of the
            // clause's cut but after it starts the next clause.
            for (; $next < count($commas) && ($commas[$next][0] < $to || ($commas[$next][0] === $to && $commas[$next][1] <= ($cuts[$to] ?? PHP_INT_MAX))); $next++) {
                if ($commas[$next][0] < $to) {
                    $inside[] = $commas[$next];
                }
            }

            if (! self::isList($inside, $to, $words, $listWords)) {
                // Two words after each cut means two before the next one too, so the clause's start is enough to count from.
                foreach ($inside as $index => [$gap, $cut, $spaced]) {
                    if ($spaced && $gap - $from >= 2 && ($inside[$index + 1][0] ?? $to) - $gap >= 2 && isset($allowed[$base + $cut])) {
                        $all[$gap] = $cut;
                    }
                }
            }

            $from = $to;
        }

        return self::inOrder($all, count($words));
    }

    /**
     * The cuts in the order of their gaps, in one pass: a sentence can hold as many as it has words. Only a gap
     * with a word on each side is kept, so no rule makes a segment without one.
     *
     * @param  array<int, int>  $cuts
     * @return array<int, int>
     */
    private static function inOrder(array $cuts, int $words): array
    {
        $ordered = [];

        for ($gap = 1; $gap < $words; $gap++) {
            if (isset($cuts[$gap])) {
                $ordered[$gap] = $cuts[$gap];
            }
        }

        return $ordered;
    }

    /**
     * Whether a clause is a list: two or more commas, and a list word after the last of them.
     *
     * @param  list<array{int, int, bool}>  $commas
     * @param  list<array{string, int}>  $words
     * @param  list<string>  $listWords
     */
    private static function isList(array $commas, int $to, #[SensitiveParameter] array $words, array $listWords): bool
    {
        if (count($commas) < 2) {
            return false;
        }

        for ($index = $commas[count($commas) - 1][0]; $index < $to; $index++) {
            if (in_array($words[$index][0], $listWords, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The words of a sentence in lower case, each with its offset: runs of letters or digits, with
     * the marks on them, joined by single inner apostrophes and hyphens.
     *
     * @return list<array{string, int}>
     */
    private static function words(#[SensitiveParameter] string $sentence): array
    {
        $words = [];
        $word = '';
        $start = 0;
        $end = null;

        foreach (self::matches(self::WORD, $sentence) as [$run, $at]) {
            // Joined here and not by the pattern, which would need a repeated group.
            if ($end !== null && $at - $end <= 3 && in_array(substr($sentence, $end, $at - $end), self::JOINERS, true)) {
                $word .= substr($sentence, $end, $at - $end).$run;
            } else {
                if ($end !== null) {
                    $words[] = [mb_strtolower($word, 'UTF-8'), $start];
                }

                $word = $run;
                $start = $at;
            }

            $end = $at + strlen($run);
        }

        if ($end !== null) {
            $words[] = [mb_strtolower($word, 'UTF-8'), $start];
        }

        return $words;
    }

    /**
     * Each match of a punctuation rule: the gap it is in, and the cut after it.
     *
     * @param  list<array{string, int}>  $words
     * @return list<array{int, int}>
     */
    private static function marks(string $pattern, #[SensitiveParameter] string $sentence, #[SensitiveParameter] array $words): array
    {
        $marks = [];
        $gap = 0;

        foreach (self::matches($pattern, $sentence) as [$match, $start]) {
            $cut = $start + strlen($match);

            while ($gap < count($words) && $words[$gap][1] < $cut) {
                $gap++;
            }

            $marks[] = [$gap, $cut];
        }

        return $marks;
    }

    /**
     * Every offset of the text a cut may be at: its grapheme boundaries, except inside a placeholder.
     *
     * @return array<int, true>
     */
    private static function allowedCuts(#[SensitiveParameter] string $text): array
    {
        $iterator = IntlBreakIterator::createCharacterInstance('');

        if ($iterator === null) {
            throw new RuntimeException('The grapheme rules are not available.');
        }

        $iterator->setText($text);
        // The text's end is always one.
        $allowed = [strlen($text) => true];

        foreach ($iterator as $boundary) {
            $allowed[$boundary] = true;
        }

        foreach (self::matches(self::PLACEHOLDER, $text) as [$placeholder, $start]) {
            for ($inside = $start + 1; $inside < $start + strlen($placeholder); $inside++) {
                unset($allowed[$inside]);
            }
        }

        return $allowed;
    }

    /**
     * @return list<array{string, int}> each match and its offset
     *
     * @throws RuntimeException when the regular expression fails
     */
    private static function matches(string $pattern, #[SensitiveParameter] string $text): array
    {
        if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE) === false) {
            throw new RuntimeException('A segment rule failed: '.preg_last_error_msg().'.');
        }

        return $matches[0];
    }
}
