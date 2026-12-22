<?php

namespace App\Embedding;

use App\Bridge\BridgeCalls;
use App\Masking\SentenceSplitter;
use App\Masking\UnsplittableText;
use PhpAiBridge\Client;

/**
 * The texts a comment is embedded as. A comment within the limit is one window. A longer one is
 * cut with the masking stage's sentence splitter into overlapping windows of whole sentences,
 * each within the limit, each starting with the last sentence of the one before when the two fit
 * together. A sentence longer than the limit is cut as masking cuts one, and each part is a
 * window of its own, and so is a single grapheme longer than the limit. The same text and limit
 * give the same windows on every run.
 */
final readonly class Windows
{
    public function __construct(private int $limit) {}

    /**
     * @return list<string> the windows in order; none for a text of white space alone
     */
    public function of(string $text): array
    {
        if (BridgeCalls::blank($text)) {
            return [];
        }

        if (mb_strlen($text, 'UTF-8') <= $this->limit) {
            return [$text];
        }

        try {
            $units = (new SentenceSplitter($this->limit))->sentencesWithin($text);
        } catch (UnsplittableText) {
            $units = $this->aroundLongGraphemes($text);
        }

        $windows = [];
        $count = count($units);
        $first = 0;

        while ($first < $count) {
            [, $window, $alone] = $units[$first];

            if ($alone) {
                $windows[] = $window;
                $first++;

                continue;
            }

            $length = mb_strlen($window, 'UTF-8');
            $last = $first;

            while ($last + 1 < $count && ! $units[$last + 1][2] && $length + mb_strlen($units[$last + 1][1], 'UTF-8') <= $this->limit) {
                $last++;
                $window .= $units[$last][1];
                $length += mb_strlen($units[$last][1], 'UTF-8');
            }

            $windows[] = $window;

            if ($last + 1 >= $count) {
                break;
            }

            // The next window repeats this one's last sentence when it fits beside the one after; never when this window held one sentence.
            $next = $units[$last + 1];
            $overlaps = $last > $first && ! $next[2] && mb_strlen($units[$last][1], 'UTF-8') + mb_strlen($next[1], 'UTF-8') <= $this->limit;
            $first = $overlaps ? $last : $last + 1;
        }

        return array_values(array_filter($windows, fn (string $window): bool => ! BridgeCalls::blank($window)));
    }

    /**
     * The sentence units of a text that holds graphemes longer than the limit: each such grapheme
     * a unit alone (in pieces of what the bridge takes, if it is longer still), and the text
     * between them cut as any other.
     *
     * @return list<array{int, string, bool}>
     */
    private function aroundLongGraphemes(string $text): array
    {
        $units = [];
        $run = '';

        foreach (SentenceSplitter::graphemes($text) as $grapheme) {
            if (mb_strlen($grapheme, 'UTF-8') <= $this->limit) {
                $run .= $grapheme;

                continue;
            }

            $units = [...$units, ...$this->unitsOf($run)];
            $run = '';

            foreach (mb_str_split($grapheme, Client::MAX_TEXT_CHARACTERS, 'UTF-8') as $piece) {
                $units[] = [0, $piece, true];
            }
        }

        return [...$units, ...$this->unitsOf($run)];
    }

    /**
     * @return list<array{int, string, bool}>
     */
    private function unitsOf(string $run): array
    {
        if ($run === '') {
            return [];
        }

        try {
            return (new SentenceSplitter($this->limit))->sentencesWithin($run);
        } catch (UnsplittableText) {
            // Graphemes found anew in the shorter text: cut by code points, each piece alone.
            return array_map(fn (string $piece): array => [0, $piece, true], mb_str_split($run, $this->limit, 'UTF-8'));
        }
    }
}
