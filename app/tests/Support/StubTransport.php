<?php

namespace Tests\Support;

use Closure;
use PhpAiBridge\BridgeException;
use PhpAiBridge\Transport;
use PhpAiBridge\TransportResponse;
use PhpAiBridge\TransportTimeout;

/**
 * Carries the bridge client's requests to the stub bridge in the same process, failing as the
 * cURL transport fails: a timeout after the bridge acted, or no answer at all. A test can hang
 * one step on the first submission (`afterFirstSubmission`), run once after the bridge made it,
 * and one on every submission (`afterEachSubmission`), given the submission's number from one.
 * It keeps every request body it carried, for a test to read what reached the bridge.
 */
final class StubTransport implements Transport
{
    private ?Closure $afterFirstSubmission = null;

    private ?Closure $afterEachSubmission = null;

    private int $submitted = 0;

    private int $unreachableReads = 0;

    /** @var list<string> every request body sent, in order, kept in this process only */
    public array $bodies = [];

    public function __construct(private readonly StubBridge $bridge) {}

    // The next reads of a job find nothing answering, as a short break in the network would; the bridge sees none of them.
    public function unreachableReads(int $count): void
    {
        $this->unreachableReads = $count;
    }

    public function afterFirstSubmission(Closure $step): void
    {
        $this->afterFirstSubmission = $step;
    }

    public function afterEachSubmission(Closure $step): void
    {
        $this->afterEachSubmission = $step;
    }

    public function send(string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, int $timeoutMs): TransportResponse
    {
        $path = (string) parse_url($url, PHP_URL_PATH);

        if ($method === 'GET' && str_starts_with($path, '/v1/jobs/') && $this->unreachableReads > 0) {
            $this->unreachableReads--;

            throw new BridgeException('Bridge transport failed; submission outcome may be unknown', 'transport_error');
        }

        if ($body !== null) {
            $this->bodies[] = $body;
        }

        $answer = $this->bridge->handle($method, $path, $headers['Authorization'] ?? null, $body);

        if ($method === 'POST' && $path === '/v1/jobs' && $this->afterFirstSubmission !== null) {
            $step = $this->afterFirstSubmission;
            $this->afterFirstSubmission = null;
            $step();
        }

        if ($method === 'POST' && $path === '/v1/jobs' && $this->afterEachSubmission !== null) {
            ($this->afterEachSubmission)(++$this->submitted);
        }

        if ($answer['fault'] === 'timeout') {
            throw new TransportTimeout;
        }

        if ($answer['fault'] === 'unreachable') {
            throw new BridgeException('Bridge transport failed; submission outcome may be unknown', 'transport_error');
        }

        $retryAfter = $answer['headers']['Retry-After'] ?? null;

        return new TransportResponse($answer['status'], $answer['headers']['Content-Type'], $answer['body'], $retryAfter === null ? null : (int) $retryAfter);
    }
}
