<?php

namespace Tests\Support;

use Closure;
use PhpAiBridge\BridgeException;
use PhpAiBridge\Transport;
use PhpAiBridge\TransportResponse;

/**
 * An analyst for the tests, in the same process, that speaks protocol v1 for one task: a
 * submission makes a queued job, and the next read finds it ended. What a job answers comes from
 * `answer`, given the request's input: a result, or one of these steps:
 * - busy: 429 with Retry-After, no job made; refuse: 400; unreachable: nothing answers;
 * - failed: the job ends `failed` (`task_failed`); timed_out: it ends `timed_out`;
 * - slow: the job stays running.
 * Every request body it carried is kept, for a test to read what reached the analyst.
 */
final class StubAnalyst implements Transport
{
    public const string TOKEN = 'stub-analyst-token-not-a-secret-0123456789';

    /** @var list<string> */
    public array $bodies = [];

    /** @var list<array<string, mixed>> the input of every job made */
    public array $inputs = [];

    /** @var array<string, array<string, mixed>> */
    private array $jobs = [];

    // Run once a job is made and before it is read, as the analyst works on it.
    public ?Closure $whileRunning = null;

    public ?Closure $afterSubmit = null;

    public int $reads = 0;

    /**
     * @param  Closure(array<string, mixed>): (array<string, mixed>|string)  $answer
     */
    public function __construct(public Closure $answer) {}

    public function send(string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, int $timeoutMs): TransportResponse
    {
        if ($body !== null) {
            $this->bodies[] = $body;
        }

        if (($headers['Authorization'] ?? null) !== 'Bearer '.self::TOKEN) {
            return self::json(401, ['error' => ['code' => 'unauthorized', 'message' => 'Missing or invalid bearer token']]);
        }

        $path = (string) parse_url($url, PHP_URL_PATH);

        if ($method === 'POST' && $path === '/v1/jobs') {
            $request = json_decode((string) $body, true, 64, JSON_THROW_ON_ERROR);
            $answer = $this->validCounts($request['input']) ? ($this->answer)($request['input']) : 'refuse';

            if ($answer === 'busy') {
                return new TransportResponse(429, 'application/json', '{"error":{"code":"capacity_exceeded","message":"The service is at capacity"}}', 1);
            }

            if ($answer === 'refuse') {
                return self::json(400, ['error' => ['code' => 'invalid_request', 'message' => 'Request does not match the task contract']]);
            }

            if ($answer === 'unreachable') {
                throw new BridgeException('Bridge transport failed; submission outcome may be unknown', 'transport_error');
            }

            $this->inputs[] = $request['input'];
            $id = bin2hex(random_bytes(16));
            $this->jobs[$id] = ['id' => $id, 'task' => $request['task'], 'status' => 'queued', 'timeout_ms' => $request['timeout_ms'], 'result' => null, 'error' => null, 'progress' => null, 'answer' => $answer];

            if ($this->afterSubmit !== null) {
                $step = $this->afterSubmit;
                $this->afterSubmit = null;
                $step();
            }

            return self::json(202, self::snapshot($this->jobs[$id]));
        }

        $id = substr($path, strlen('/v1/jobs/'));

        if ($method !== 'GET' || ! isset($this->jobs[$id])) {
            return self::json(404, ['error' => ['code' => 'not_found', 'message' => 'Not found']]);
        }

        $this->reads++;
        if ($this->jobs[$id]['answer'] === 'unknown') {
            return self::json(404, ['error' => ['code' => 'not_found', 'message' => 'Not found']]);
        }
        if ($this->whileRunning !== null) {
            $step = $this->whileRunning;
            $this->whileRunning = null;
            $step();
        }

        $job = &$this->jobs[$id];
        $answer = $job['answer'];

        if (is_array($answer)) {
            [$job['status'], $job['result']] = ['succeeded', $answer];
        } elseif ($answer === 'failed') {
            [$job['status'], $job['error']] = ['failed', ['code' => 'task_failed', 'message' => 'The task failed']];
        } elseif ($answer === 'crashed') {
            [$job['status'], $job['error']] = ['failed', ['code' => 'worker_crashed', 'message' => 'Worker ended']];
        } elseif ($answer === 'timed_out') {
            [$job['status'], $job['error']] = ['timed_out', ['code' => 'deadline_exceeded', 'message' => 'The job did not finish within its deadline']];
        } else {
            $job['status'] = 'running';
        }

        return self::json(200, self::snapshot($job));
    }

    /** @param array<string, mixed> $input */
    private function validCounts(array $input): bool
    {
        $named = array_count_values(array_column($input['assignments'] ?? [], 1));
        foreach ($input['themes'] ?? [] as $theme) {
            if (! array_key_exists('member_count', $theme)) {
                continue;
            }
            $count = $theme['member_count'];
            if (! is_int($count) || $count < 0 || $count < ($named[$theme['id']] ?? 0)) {
                return false;
            }
            if ($theme['centre'] !== null) {
                $vector = unpack('g*', base64_decode($theme['centre']));
                $norm = sqrt(array_sum(array_map(fn ($value) => $value * $value, $vector)));
                if ($count === 0 || $norm === 0.0 || ! is_finite($norm) || $norm > 1.001 || ($count === 1 && $norm < 0.999)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $job
     * @return array<string, mixed>
     */
    private static function snapshot(array $job): array
    {
        unset($job['answer']);

        return $job;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private static function json(int $status, array $body): TransportResponse
    {
        return new TransportResponse($status, 'application/json', json_encode($body, JSON_THROW_ON_ERROR), null);
    }
}
