<?php

namespace App\Ask;

use App\Masking\SentenceSplitter;
use Citable\Retrieval\Answer\Passage;
use IntlBreakIterator;

final readonly class CommentMessage
{
    public const int BYTES = 8000;

    public const int RETRY_BYTES = 2200;

    /** @param list<string> $ids */
    private function __construct(public string $text, public array $ids) {}

    /** @param list<Passage> $passages */
    public static function make(#[\SensitiveParameter] string $question, #[\SensitiveParameter] array $passages, int $budget): self
    {
        $comments = array_column($passages, 'text', 'key');
        $empty = array_fill_keys(array_keys($comments), '');
        $left = $budget - strlen(self::marked($question, $empty));
        if ($left < 0) {
            throw new ModelFailure(ModelFailure::REFUSED);
        }

        // Allocate shortest first, keeping the search order in the message.
        $sizes = array_map(self::size(...), $comments);
        asort($sizes);
        $count = count($sizes);
        foreach ($sizes as $id => $size) {
            $share = intdiv($left, $count--);
            if ($size > $share) {
                $comments[$id] = self::cut($comments[$id], $share);
            }
            $left -= self::size($comments[$id]);
        }

        $comments = array_filter($comments, fn (string $text): bool => $text !== '');
        if ($comments === []) {
            throw new ModelFailure(ModelFailure::REFUSED);
        }

        return new self(self::marked($question, $comments), array_map(strval(...), array_keys($comments)));
    }

    /** @param array<int|string, string> $comments */
    private static function marked(#[\SensitiveParameter] string $question, #[\SensitiveParameter] array $comments): string
    {
        return "<data>\n".self::json(['question' => $question, 'comments' => (object) $comments])."\n</data>";
    }

    private static function json(#[\SensitiveParameter] mixed $value): string
    {
        return str_replace(['<', '>'], ['\u003c', '\u003e'], json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS));
    }

    private static function size(#[\SensitiveParameter] string $text): int
    {
        return strlen(self::json($text)) - 2;
    }

    private static function cut(#[\SensitiveParameter] string $text, int $bytes): string
    {
        $end = '';
        foreach (SentenceSplitter::eachSentence($text) as $start => $sentence) {
            $candidate = rtrim(substr($text, 0, $start + strlen($sentence)));
            if (self::size($candidate) > $bytes) {
                break;
            }
            $end = $candidate;
        }
        if ($end !== '' && self::size($end) * 2 >= $bytes) {
            return $end;
        }

        // JSON escapes can make the encoded prefix longer than the original.
        $low = 0;
        $high = min($bytes, strlen($text));
        while ($low < $high) {
            $mid = intdiv($low + $high + 1, 2);
            if (self::size(mb_strcut($text, 0, $mid, 'UTF-8')) <= $bytes) {
                $low = $mid;
            } else {
                $high = $mid - 1;
            }
        }

        $words = IntlBreakIterator::createWordInstance('');
        if ($words === null) {
            throw new ModelFailure(ModelFailure::INVALID);
        }
        $words->setText($text);
        $cut = $words->preceding($low + 1);
        $prefix = substr($text, 0, max(0, $cut));

        return rtrim((string) preg_replace('/\[[A-Z0-9_]*\z/', '', $prefix));
    }
}
