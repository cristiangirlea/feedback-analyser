<?php

namespace Tests\Support;

use Closure;
use LogicException;
use PhpAiBridge\BridgeException;
use PhpAiBridge\Transport;
use PhpAiBridge\TransportResponse;
use PhpAiBridge\TransportTimeout;

/**
 * Carries the bridge client's requests to the stub bridge in the same process, failing as the
 * cURL transport fails: a timeout after the bridge acted, or no answer at all. A test can hang
 * one step on the first submission (`afterFirstSubmission`), run once after the bridge made it,
 * and one on every submission (`afterEachSubmission`), given the submission's number from one.
 * It keeps every request body it carried, for a test to read what reached the bridge, and each
 * request's method, path and timeout. A test can run a step before every request (`beforeSend`).
 */
final class StubTransport implements Transport
{
    private ?Closure $afterFirstSubmission = null;

    private ?Closure $afterEachSubmission = null;

    /** @var (Closure(string, string): void)|null */
    private ?Closure $beforeSend = null;

    private int $submitted = 0;

    private int $unreachableReads = 0;

    private int $busyReads = 0;

    private ?float $refuseAt = null;

    /** @var list<string> every request body sent, in order, kept in this process only */
    public array $bodies = [];

    /** @var list<int> the timeout of every request, in order */
    public array $timeouts = [];

    /** @var list<array{string, string, int}> every request's method, path and timeout, in order */
    public array $requests = [];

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

    // Runs before every request with its method and path, as the time a slow network takes before it answers.
    public function beforeSend(Closure $step): void
    {
        $this->beforeSend = $step;
    }

    // The next reads of a job are answered 503, as a bridge that is draining answers; the bridge sees none of them.
    public function busyReads(int $count): void
    {
        $this->busyReads = $count;
    }

    // Every request after this many seconds from now fails at once, so a wait that never ends cannot hang a test.
    public function refuseAfter(float $seconds): void
    {
        $this->refuseAt = microtime(true) + $seconds;
    }

    public function send(string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, int $timeoutMs): TransportResponse
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $this->timeouts[] = $timeoutMs;
        $this->requests[] = [$method, $path, $timeoutMs];

        if ($this->beforeSend !== null) {
            ($this->beforeSend)($method, $path);
        }

        if ($this->refuseAt !== null && microtime(true) > $this->refuseAt) {
            throw new LogicException('The test\'s bound on its bridge requests has passed.');
        }

        if ($method === 'GET' && str_starts_with($path, '/v1/jobs/') && $this->busyReads > 0) {
            $this->busyReads--;

            return new TransportResponse(503, 'application/json', '{"error":{"code":"draining","message":"Draining"}}', null);
        }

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
