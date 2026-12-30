<?php

namespace App\Embedding;

use App\Masking\SentenceSplitter;
use App\Masking\UnsplittableText;
use PhpAiBridge\Client;

/**
 * The texts of one bridge job, within both byte limits the pinned client enforces: the texts'
 * total and the encoded request. Pending texts are taken in order until the next would pass
 * either; a text that alone passes one is cut further, so the client never refuses a batch.
 *
 * @phpstan-import-type Pending from PendingTexts
 */
final class Batch
{
    // The client's limit on an encoded request (Client::request() at v0.7.0), which it does not expose.
    public const int REQUEST_BYTES = 262144;

    // The flags the client encodes a request with, so a text is counted as it goes out.
    private const int FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    // The longest idempotency key the client takes, counted whatever key goes out.
    private const int KEY_CHARACTERS = 128;

    // The most one code point takes once encoded: a control character escaped as \u00XX.
    private const int ENCODED_BYTES_PER_CHARACTER = 6;

    /**
     * @param  list<Pending>  $items
     * @return list<Pending> the first items that fit, in order; at least one when any is given
     */
    public static function fill(array $items, int $timeoutMs, int $textBytes = Client::MAX_TOTAL_BYTES, int $requestBytes = self::REQUEST_BYTES, string $task = 'embed'): array
    {
        $envelope = strlen(json_encode(['task' => $task, 'input' => ['texts' => []], 'timeout_ms' => $timeoutMs, 'idempotency_key' => str_repeat('k', self::KEY_CHARACTERS)], self::FLAGS));
        $batch = [];
        $raw = 0;
        $encoded = $envelope;

        foreach ($items as $item) {
            $item['text'] = self::cut($item['text'], $textBytes, $requestBytes - $envelope);
            $size = strlen($item['text']);
            // Its quotes, and a comma before every text but the first.
            $cost = strlen(json_encode($item['text'], self::FLAGS)) + ($batch === [] ? 0 : 1);

            if ($batch !== [] && ($raw + $size > $textBytes || $encoded + $cost > $requestBytes)) {
                break;
            }

            $batch[] = $item;
            $raw += $size;
            $encoded += $cost;
        }

        return $batch;
    }

    // A text that alone passes a limit, as its first piece that fits however it is encoded; any other as it is.
    private static function cut(string $text, int $textBytes, int $requestBytes): string
    {
        if (strlen($text) <= $textBytes && strlen(json_encode($text, self::FLAGS)) <= $requestBytes) {
            return $text;
        }

        $characters = max(1, intdiv(min($textBytes, $requestBytes - 2), self::ENCODED_BYTES_PER_CHARACTER));

        try {
            return (new SentenceSplitter($characters))->split($text)[0][1];
        } catch (UnsplittableText) {
            return mb_substr($text, 0, $characters, 'UTF-8');
        }
    }
}
