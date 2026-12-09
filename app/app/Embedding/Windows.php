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
 * window of its own. The same text and limit give the same windows on every run.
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
            // A grapheme longer than the limit: pieces of what the bridge takes, each a window, which the model reads as far as it can.
            $units = array_map(fn (array $piece): array => [$piece[0], $piece[1], true], (new SentenceSplitter(Client::MAX_TEXT_CHARACTERS))->split($text));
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
}
