<?php

namespace App\Segmentation;

use App\Masking\SentenceSplitter;
use Generator;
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

    // A byte per offset of the text, this one where a cut may be: memory stays one byte per byte of text.
    private const string ALLOWED = '1';

    // A byte per word, these bits set when it is one of the rules' contrast or list words.
    private const int CONTRAST = 1;

    private const int LIST = 2;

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

        // One sentence at a time: a list of them all would outgrow the result on a text of many short sentences.
        foreach (SentenceSplitter::eachSentence($text) as $part) {
            $sentence .= $part;

            // ICU can end a sentence inside a grapheme or a placeholder: then it runs on into the next.
            if ($allowed[$offset + strlen($sentence)] !== self::ALLOWED) {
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

        unset($allowed);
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
     * @return list<int>
     */
    private static function clauseCuts(#[SensitiveParameter] string $sentence, int $base, array $rules, string $allowed): array
    {
        [$starts, $kinds] = self::words($sentence, $rules);
        $count = count($starts);
        // The cuts by gap: gap n is the one before word n, so it has words on both sides from 1 to the last word.
        $cuts = [];

        foreach ([[$rules['semicolon'], self::SEMICOLON], [$rules['dash'], self::DASH]] as [$applies, $pattern]) {
            if (! $applies) {
                continue;
            }

            foreach (self::marks($pattern, $sentence, $starts) as $gap => $cut) {
                if (! isset($cuts[$gap]) && $allowed[$base + $cut] === self::ALLOWED) {
                    $cuts[$gap] = $cut;
                }
            }
        }

        $afterContrast = false;

        foreach ($starts as $gap => $start) {
            $contrast = (ord($kinds[$gap]) & self::CONTRAST) !== 0;

            // Not where the word starts or ends a clause of the rules above; of several in a row only the first cuts.
            if ($contrast && ! $afterContrast && $gap < $count - 1 && ! isset($cuts[$gap]) && ! isset($cuts[$gap + 1]) && $allowed[$base + $start] === self::ALLOWED) {
                $cuts[$gap] = $start;
            }

            $afterContrast = $contrast;
        }

        $cuts = self::inOrder($cuts, $count);

        if ($rules['comma']) {
            $gaps = [];
            $commaCuts = [];

            foreach (self::marks(self::COMMA, $sentence, $starts) as $gap => $cut) {
                $gaps[] = $gap;
                $commaCuts[] = $cut;
            }

            unset($starts);
            $cuts = self::withCommaCuts($cuts, $gaps, $commaCuts, $sentence, $kinds, $base, $allowed);
        }

        return array_values($cuts);
    }

    /**
     * The cuts of the other rules, in order, with the comma rule's added in each clause they leave.
     *
     * @param  array<int, int>  $cuts
     * @param  list<int>  $gaps  each comma's gap
     * @param  list<int>  $commaCuts  the cut after each comma
     * @param  string  $kinds  a byte per word
     * @return array<int, int>
     */
    private static function withCommaCuts(array $cuts, array $gaps, array $commaCuts, #[SensitiveParameter] string $sentence, string $kinds, int $base, string $allowed): array
    {
        $all = $cuts;
        $words = strlen($kinds);
        $commas = count($gaps);
        $next = 0;
        $from = 0;

        // The last clause ends after the last word.
        foreach ([...array_keys($cuts), $words] as $to) {
            // The commas inside the clause are those from $first up to $after.
            $first = $next;

            while ($next < $commas && $gaps[$next] < $to) {
                $next++;
            }

            $after = $next;

            // A comma with no word after it in its clause ends the clause and does not count; one in the gap of the
            // clause's cut but after it starts the next clause.
            while ($next < $commas && $gaps[$next] === $to && $commaCuts[$next] <= ($cuts[$to] ?? PHP_INT_MAX)) {
                $next++;
            }

            if (! self::isList($gaps, $first, $after, $to, $kinds)) {
                // Two words after each cut means two before the next one too, so the clause's start is enough to count from.
                for ($index = $first; $index < $after; $index++) {
                    $gap = $gaps[$index];
                    $cut = $commaCuts[$index];
                    $spaced = $sentence[$cut - 1] !== ',';

                    if ($spaced && $gap - $from >= 2 && ($index + 1 < $after ? $gaps[$index + 1] : $to) - $gap >= 2 && $allowed[$base + $cut] === self::ALLOWED) {
                        $all[$gap] = $cut;
                    }
                }
            }

            $from = $to;
        }

        return self::inOrder($all, $words);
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
     * @param  list<int>  $gaps  each comma's gap; the clause's are those from $first up to $after
     */
    private static function isList(array $gaps, int $first, int $after, int $to, string $kinds): bool
    {
        if ($after - $first < 2) {
            return false;
        }

        for ($index = $gaps[$after - 1]; $index < $to; $index++) {
            if ((ord($kinds[$index]) & self::LIST) !== 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * The words of a sentence: runs of letters or digits, with the marks on them, joined by single inner
     * apostrophes and hyphens. Each word is kept as its offset and a byte of CONTRAST and LIST bits, from
     * its lower case, so no word's text stays in memory.
     *
     * @param  array{contrast: list<string>, list: list<string>, semicolon: bool, dash: bool, comma: bool}  $rules
     * @return array{list<int>, string} each word's offset, and a byte per word
     */
    private static function words(#[SensitiveParameter] string $sentence, array $rules): array
    {
        $starts = [];
        $kinds = '';
        $start = 0;
        $end = null;

        foreach (self::matches(self::WORD, $sentence) as $at => $runEnd) {
            // Joined here and not by the pattern, which would need a repeated group.
            if ($end === null || $at - $end > 3 || ! in_array(substr($sentence, $end, $at - $end), self::JOINERS, true)) {
                if ($end !== null) {
                    $starts[] = $start;
                    $kinds .= self::kind(substr($sentence, $start, $end - $start), $rules);
                }

                $start = $at;
            }

            $end = $runEnd;
        }

        if ($end !== null) {
            $starts[] = $start;
            $kinds .= self::kind(substr($sentence, $start, $end - $start), $rules);
        }

        return [$starts, $kinds];
    }

    /**
     * @param  array{contrast: list<string>, list: list<string>, semicolon: bool, dash: bool, comma: bool}  $rules
     */
    private static function kind(#[SensitiveParameter] string $word, array $rules): string
    {
        $word = mb_strtolower($word, 'UTF-8');

        return chr((in_array($word, $rules['contrast'], true) ? self::CONTRAST : 0) | (in_array($word, $rules['list'], true) ? self::LIST : 0));
    }

    /**
     * Each match of a punctuation rule: the gap it is in as the key, and the cut after it.
     *
     * @param  list<int>  $starts  each word's offset
     * @return Generator<int, int>
     */
    private static function marks(string $pattern, #[SensitiveParameter] string $sentence, array $starts): Generator
    {
        $gap = 0;
        $count = count($starts);

        foreach (self::matches($pattern, $sentence) as $cut) {
            while ($gap < $count && $starts[$gap] < $cut) {
                $gap++;
            }

            yield $gap => $cut;
        }
    }

    /**
     * Every offset of the text a cut may be at: its grapheme boundaries, except inside a placeholder. A byte
     * per offset from 0 to the text's length, ALLOWED where a cut may be.
     */
    private static function allowedCuts(#[SensitiveParameter] string $text): string
    {
        $iterator = IntlBreakIterator::createCharacterInstance('');

        if ($iterator === null) {
            throw new RuntimeException('The grapheme rules are not available.');
        }

        $iterator->setText($text);
        $allowed = str_repeat('0', strlen($text) + 1);
        // The text's end is always one.
        $allowed[strlen($text)] = self::ALLOWED;

        foreach ($iterator as $boundary) {
            $allowed[$boundary] = self::ALLOWED;
        }

        foreach (self::matches(self::PLACEHOLDER, $text) as $start => $end) {
            for ($inside = $start + 1; $inside < $end; $inside++) {
                $allowed[$inside] = '0';
            }
        }

        return $allowed;
    }

    /**
     * Each match in turn, found from the end of the one before, so no list of them is ever built.
     *
     * @return Generator<int, int> each match's offset as the key, and the offset after it
     *
     * @throws RuntimeException when the regular expression fails
     */
    private static function matches(string $pattern, #[SensitiveParameter] string $text): Generator
    {
        $offset = 0;

        while (true) {
            $found = preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE, $offset);

            if ($found === false) {
                throw new RuntimeException('A segment rule failed: '.preg_last_error_msg().'.');
            }

            if ($found === 0) {
                return;
            }

            $offset = $match[0][1] + strlen($match[0][0]);

            yield $match[0][1] => $offset;
        }
    }
}
