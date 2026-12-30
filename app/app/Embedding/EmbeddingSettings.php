<?php

namespace App\Embedding;

use App\Bridge\BridgeCalls;
use App\Masking\MaskingSettings;
use PhpAiBridge\Client;

/**
 * Settings of the text stages that would make it fail later, refused when the app boots. The
 * messages name the settings, never their values.
 */
final class EmbeddingSettings
{
    // A run's waits end this many seconds before the worker's timeout ends the run.
    public const int END_MARGIN_SECONDS = 3;

    // Taking the lease and selecting the pending texts come before the first batch, so a run's waits must hold them too.
    public const int SETUP_RESERVE_MS = 500;

    /**
     * @return list<string>
     */
    public static function problems(int $windowChars, int $batchTexts, int $taskTimeoutMs, int $jobSeconds, int $jobTimeout, mixed $requestTimeoutMs, int $retryAfter, string $prefix = 'EMBED'): array
    {
        $problems = [];
        $length = $prefix === 'EMBED' ? 'EMBED_WINDOW_CHARS' : 'SENTIMENT_TEXT_CHARS';
        $stage = $prefix === 'EMBED' ? 'embedding' : 'sentiment';
        $requestTimeoutMs = is_numeric($requestTimeoutMs) ? (int) $requestTimeoutMs : 2000;

        if ($windowChars < 1 || $windowChars > Client::MAX_TEXT_CHARACTERS) {
            $problems[] = $length.' must be between 1 and '.Client::MAX_TEXT_CHARACTERS.', the most the bridge takes in one text.';
        }

        if ($batchTexts < 1 || $batchTexts > Client::MAX_TEXTS) {
            $problems[] = $prefix.'_BATCH_TEXTS must be between 1 and '.Client::MAX_TEXTS.', the most the bridge takes in one job.';
        }

        // The wait allows two seconds past the bridge's deadline, within the client's 300000.
        if ($taskTimeoutMs < 100 || $taskTimeoutMs > 298000) {
            $problems[] = $prefix.'_TASK_TIMEOUT_MS must be between 100 and 298000.';
        }

        if ($jobSeconds * 1000 <= $requestTimeoutMs + MaskingSettings::REQUEST_MARGIN_MS) {
            $problems[] = $prefix.'_JOB_SECONDS must be more than BRIDGE_REQUEST_TIMEOUT_MS plus '.MaskingSettings::REQUEST_MARGIN_MS.' ms, or a '.$stage.' run cannot finish one request to the bridge.';
        }

        if ($jobTimeout < $jobSeconds + MaskingSettings::TIMEOUT_MARGIN_SECONDS) {
            $problems[] = $prefix.'_JOB_TIMEOUT must be at least '.$prefix.'_JOB_SECONDS plus '.MaskingSettings::TIMEOUT_MARGIN_SECONDS.' seconds.';
        }

        // A fresh run must collect one batch after its setup: as BridgeCalls::fits() reckons it with TextBatchClient::batchMs().
        $wait = ($jobTimeout - self::END_MARGIN_SECONDS - BridgeCalls::MARGIN) * 1000 - self::SETUP_RESERVE_MS;

        if ($wait < $requestTimeoutMs + $taskTimeoutMs + TextBatchClient::POLL_MARGIN_MS + 100) {
            $problems[] = $prefix.'_JOB_TIMEOUT must be at least '.$prefix.'_TASK_TIMEOUT_MS plus BRIDGE_REQUEST_TIMEOUT_MS plus '
                .(TextBatchClient::POLL_MARGIN_MS + 100 + self::SETUP_RESERVE_MS + (int) ((self::END_MARGIN_SECONDS + BridgeCalls::MARGIN) * 1000)).' ms, or a run cannot wait out one '.$stage.' task.';
        }

        if ($retryAfter <= $jobTimeout) {
            $problems[] = 'QUEUE_RETRY_AFTER must be more than '.$prefix.'_JOB_TIMEOUT, or a second worker takes up a '.$stage.' run that is still going.';
        }

        return $problems;
    }
}
