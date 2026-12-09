<?php

namespace App\Embedding;

use App\Masking\MaskingSettings;
use PhpAiBridge\Client;

/**
 * Settings of the embedding stage that would make it fail later, refused when the app boots. The
 * messages name the settings, never their values.
 */
final class EmbeddingSettings
{
    /**
     * @return list<string>
     */
    public static function problems(int $windowChars, int $batchTexts, int $taskTimeoutMs, int $jobSeconds, int $jobTimeout, mixed $requestTimeoutMs, int $retryAfter): array
    {
        $problems = [];
        $requestTimeoutMs = is_numeric($requestTimeoutMs) ? (int) $requestTimeoutMs : 2000;

        if ($windowChars < 1 || $windowChars > Client::MAX_TEXT_CHARACTERS) {
            $problems[] = 'EMBED_WINDOW_CHARS must be between 1 and '.Client::MAX_TEXT_CHARACTERS.', the most the bridge takes in one text.';
        }

        if ($batchTexts < 1 || $batchTexts > Client::MAX_TEXTS) {
            $problems[] = 'EMBED_BATCH_TEXTS must be between 1 and '.Client::MAX_TEXTS.', the most the bridge takes in one job.';
        }

        // The wait allows two seconds past the bridge's deadline, within the client's 300000.
        if ($taskTimeoutMs < 100 || $taskTimeoutMs > 298000) {
            $problems[] = 'EMBED_TASK_TIMEOUT_MS must be between 100 and 298000.';
        }

        if ($jobSeconds * 1000 <= $requestTimeoutMs + MaskingSettings::REQUEST_MARGIN_MS) {
            $problems[] = 'EMBED_JOB_SECONDS must be more than BRIDGE_REQUEST_TIMEOUT_MS plus '.MaskingSettings::REQUEST_MARGIN_MS.' ms, or an embedding run cannot finish one request to the bridge.';
        }

        if ($jobTimeout < $jobSeconds + MaskingSettings::TIMEOUT_MARGIN_SECONDS) {
            $problems[] = 'EMBED_JOB_TIMEOUT must be at least EMBED_JOB_SECONDS plus '.MaskingSettings::TIMEOUT_MARGIN_SECONDS.' seconds.';
        }

        if ($retryAfter <= $jobTimeout) {
            $problems[] = 'QUEUE_RETRY_AFTER must be more than EMBED_JOB_TIMEOUT, or a second worker takes up an embedding run that is still going.';
        }

        return $problems;
    }
}
