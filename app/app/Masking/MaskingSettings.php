<?php

namespace App\Masking;

/**
 * Settings of the masking stage that would make it fail later, refused when the app boots. The
 * messages name the settings, never their values.
 */
final class MaskingSettings
{
    // The bridge worker's limit on a request's header lines, in bytes (MAX_HEADER_BLOCK in its server, v0.7.0).
    public const int WORKER_HEADER_BLOCK = 16384;

    // What a run keeps past one bridge request, in milliseconds: the waits' margin and a poll.
    public const int REQUEST_MARGIN_MS = 2000;

    // A run's timeout leaves this many seconds past the time it starts rows: the job's own margins.
    public const int TIMEOUT_MARGIN_SECONDS = 5;

    // Every header line the client sends besides its token, each with its line end, the longest Content-Length the client allows.
    private const array OTHER_HEADERS = [
        "Authorization: Bearer \r\n",
        "Content-Type: application/json\r\n",
        "Accept: application/json\r\n",
        "Content-Length: 262144\r\n",
        "Expect: 100-continue\r\n",
    ];

    /**
     * @return list<string>
     */
    public static function problems(int $jobSeconds, int $jobTimeout, mixed $requestTimeoutMs, int $retryAfter, mixed $url, mixed $token): array
    {
        $problems = [];
        $requestTimeoutMs = is_numeric($requestTimeoutMs) ? (int) $requestTimeoutMs : 2000;

        if ($jobSeconds * 1000 <= $requestTimeoutMs + self::REQUEST_MARGIN_MS) {
            $problems[] = 'MASK_JOB_SECONDS must be more than BRIDGE_REQUEST_TIMEOUT_MS plus '.self::REQUEST_MARGIN_MS.' ms, or a masking run cannot finish one request to the bridge.';
        }

        if ($jobTimeout < $jobSeconds + self::TIMEOUT_MARGIN_SECONDS) {
            $problems[] = 'MASK_JOB_TIMEOUT must be at least MASK_JOB_SECONDS plus '.self::TIMEOUT_MARGIN_SECONDS.' seconds.';
        }

        if ($retryAfter <= $jobTimeout) {
            $problems[] = 'QUEUE_RETRY_AFTER must be more than MASK_JOB_TIMEOUT, or a second worker takes up a masking run that is still going.';
        }

        if (is_string($token) && strlen($token) > self::longestToken($url)) {
            $problems[] = 'BRIDGE_TOKEN is longer than the bridge worker accepts in a request header ('.self::longestToken($url).' characters here).';
        }

        return $problems;
    }

    // The longest token whose request still fits the worker's header limit, with the Host line of the bridge's address.
    public static function longestToken(mixed $url): int
    {
        $parts = is_string($url) ? parse_url($url) : false;
        $host = is_array($parts) && isset($parts['host']) ? $parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '') : str_repeat('h', 253).':65535';
        $others = array_sum(array_map(strlen(...), self::OTHER_HEADERS)) + strlen("Host: {$host}\r\n");

        return self::WORKER_HEADER_BLOCK - $others;
    }
}
