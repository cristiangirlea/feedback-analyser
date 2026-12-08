<?php

namespace Tests\Support;

use RuntimeException;

/**
 * A bridge worker for the tests that speaks protocol v1 for the `redact` task: submit, poll,
 * idempotency keys, typed errors, and the masking rules for emails and phone numbers plus a
 * fixed list of names in place of the model. It keeps its jobs in a file, so the tests, an
 * in-process transport and an HTTP server in another process all see one bridge.
 *
 * What the next submissions meet is a script, one step per submission (`ok` when it runs out):
 * - ok: a job that is queued, and has succeeded when it is next read;
 * - busy: 429 with Retry-After, no job made; draining: 503, no job made;
 * - lost_answer: the job is made, but the answer never reaches the client (a timeout);
 * - unreachable: nothing answers; error: 500; refuse: 400;
 * - timed_out, crashed, failed: the job ends so (`deadline_exceeded`, `worker_crashed`, `task_failed`);
 * - unmasked: succeeds with the spans found, and the original text as if it were masked;
 * - bad_span: succeeds with a span past the end of the text;
 * - not_found: 404, as from something at that address that is not a bridge; html: a 200 page;
 * - vanish: the job is made, and gone (404) when it is read;
 * - slow: the job is made and stays running until finishSlow().
 * A text of white space alone, as Python's strip() sees it, is refused, as the bridge does.
 */
final class StubBridge
{
    public const string TOKEN = 'stub-bridge-token-not-a-secret-0123456789';

    public const array NAMES = ['Ada Lovelace', 'Grace Hopper', 'Alan Turing'];

    public function __construct(public readonly string $path) {}

    public static function create(string $path): self
    {
        $bridge = new self($path);
        $bridge->write(['script' => [], 'jobs' => [], 'keys' => [], 'submissions' => 0, 'made' => 0, 'texts' => []]);

        return $bridge;
    }

    /**
     * @param  list<string>  $steps
     */
    public function script(array $steps): void
    {
        $this->change(function (array $state) use ($steps): array {
            $state['script'] = $steps;

            return $state;
        });
    }

    // Lets every slow job succeed when it is next read.
    public function finishSlow(): void
    {
        $this->change(function (array $state): array {
            foreach ($state['jobs'] as &$job) {
                if ($job['ending'] === 'slow') {
                    $job['ending'] = 'succeeded';
                }
            }

            return $state;
        });
    }

    // POST /v1/jobs answered, whatever the outcome.
    public function submissions(): int
    {
        return $this->read()['submissions'];
    }

    // Jobs made, so masking work done.
    public function made(): int
    {
        return $this->read()['made'];
    }

    /**
     * How many jobs were made for each text: a text masked twice shows as 2.
     *
     * @return array<string, int>
     */
    public function jobsPerText(): array
    {
        return $this->read()['texts'];
    }

    /**
     * One request. `fault` is what the transport must do instead of answering: `timeout`, or
     * `unreachable` (then nothing was handled).
     *
     * @return array{status: int, headers: array<string, string>, body: string, fault: string|null}
     */
    public function handle(string $method, string $path, ?string $authorization, ?string $body): array
    {
        return $this->change(function (array $state) use ($method, $path, $authorization, $body): array {
            $answer = $this->answer($state, $method, $path, $authorization, $body);

            return [$state, $answer];
        }, withAnswer: true);
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array{status: int, headers: array<string, string>, body: string, fault: string|null}
     */
    private function answer(array &$state, string $method, string $path, ?string $authorization, ?string $body): array
    {
        if (str_starts_with($path, '/v1/jobs') && $method === 'POST' && $path === '/v1/jobs') {
            $step = array_shift($state['script']) ?? 'ok';

            if ($step === 'unreachable') {
                return self::reply(0, [], 'unreachable');
            }

            $state['submissions']++;
        } else {
            $step = 'ok';
        }

        if ($authorization !== 'Bearer '.self::TOKEN) {
            return self::error(401, 'unauthorized');
        }

        if ($method === 'GET' && preg_match('#^/v1/jobs/([a-f0-9]{32})$#', $path, $m) === 1) {
            if (! isset($state['jobs'][$m[1]])) {
                return self::error(404, 'not_found');
            }

            $job = &$state['jobs'][$m[1]];

            if ($job['ending'] === 'vanish') {
                unset($state['jobs'][$m[1]]);

                return self::error(404, 'not_found');
            }

            if ($job['status'] === 'queued') {
                $job['status'] = $job['ending'] === 'slow' ? 'running' : $job['ending'];
            } elseif ($job['status'] === 'running' && $job['ending'] !== 'slow') {
                $job['status'] = $job['ending'];
            }

            return self::reply(200, self::snapshot($job));
        }

        if ($method !== 'POST' || $path !== '/v1/jobs') {
            return self::error(404, 'not_found');
        }

        return match ($step) {
            'busy' => self::reply(429, ['error' => ['code' => 'capacity_exceeded', 'message' => 'Capacity exceeded']], null, ['Retry-After' => '1']),
            'draining' => self::reply(503, ['error' => ['code' => 'draining', 'message' => 'Draining']], null, ['Retry-After' => '1']),
            'error' => self::error(500, 'internal'),
            'refuse' => self::error(400, 'invalid_request'),
            'not_found' => self::error(404, 'not_found'),
            'html' => ['status' => 200, 'headers' => ['Content-Type' => 'text/html'], 'body' => '<html><body>Welcome</body></html>', 'fault' => null],
            default => $this->submit($state, $step, $body),
        };
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array{status: int, headers: array<string, string>, body: string, fault: string|null}
     */
    private function submit(array &$state, string $step, ?string $body): array
    {
        $request = json_decode((string) $body, true, 16, JSON_THROW_ON_ERROR);
        $text = $request['input']['text'] ?? null;
        $key = $request['idempotency_key'] ?? null;

        $blank = is_string($text) && preg_match('/^[\s\p{Z}\x{1C}-\x{1F}\x{85}]*$/u', $text) === 1;

        if (! is_string($text) || $blank || mb_strlen($text, 'UTF-8') > 8192 || ($request['task'] ?? null) !== 'redact') {
            return self::error(400, 'invalid_request');
        }

        if (is_string($key) && isset($state['keys'][$key], $state['jobs'][$state['keys'][$key]])) {
            $known = $state['jobs'][$state['keys'][$key]];

            return self::reply(202, self::snapshot($known), $step === 'lost_answer' ? 'timeout' : null);
        }

        $id = bin2hex(random_bytes(16));
        $spans = self::spansOf($text);
        $job = ['id' => $id, 'status' => 'queued', 'timeout_ms' => $request['timeout_ms'], 'result' => null, 'error' => null, 'ending' => 'succeeded'];

        match ($step) {
            'timed_out' => [$job['ending'], $job['error']] = ['timed_out', ['code' => 'deadline_exceeded', 'message' => 'Deadline exceeded']],
            'crashed' => [$job['ending'], $job['error']] = ['failed', ['code' => 'worker_crashed', 'message' => 'Worker crashed']],
            'failed' => [$job['ending'], $job['error']] = ['failed', ['code' => 'task_failed', 'message' => 'Task failed']],
            'vanish', 'slow' => [$job['ending'], $job['result']] = [$step, ['model' => 'stub-names-not-a-model', 'text' => self::masked($text, $spans), 'spans' => $spans]],
            'unmasked' => $job['result'] = ['model' => 'stub-names-not-a-model', 'text' => $text, 'spans' => $spans],
            'bad_span' => $job['result'] = ['model' => 'stub-names-not-a-model', 'text' => '[EMAIL]', 'spans' => [['start' => 0, 'end' => mb_strlen($text, 'UTF-8') + 5, 'label' => 'EMAIL', 'source' => 'rule:email', 'score' => 1.0]]],
            default => $job['result'] = ['model' => 'stub-names-not-a-model', 'text' => self::masked($text, $spans), 'spans' => $spans],
        };

        if (! in_array($job['ending'], ['succeeded', 'vanish', 'slow'], true)) {
            $job['result'] = null;
        }

        $state['jobs'][$id] = $job;
        $state['made']++;
        // The tests' texts are synthetic; a hash keeps the state file free of them all the same.
        $state['texts'][hash('sha256', $text)] = ($state['texts'][hash('sha256', $text)] ?? 0) + 1;

        if (is_string($key)) {
            $state['keys'][$key] = $id;
        }

        return self::reply(202, self::snapshot($job), $step === 'lost_answer' ? 'timeout' : null);
    }

    /**
     * Emails and phone numbers by rule, the fixed names as if a model found them; in code points.
     *
     * @return list<array{start: int, end: int, label: string, source: string, score: float}>
     */
    public static function spansOf(string $text): array
    {
        $patterns = [
            ['/[\p{L}0-9._%+-]+@[\p{L}0-9-]+(\.[\p{L}0-9-]+)+/u', 'EMAIL', 'rule:email', 1.0],
            ['/\+?\d[\d ()-]{6,}\d/u', 'PHONE', 'rule:phone', 0.8],
            ['/'.implode('|', array_map(fn (string $name): string => preg_quote($name, '/'), self::NAMES)).'/u', 'PER', 'model:PER', 0.97],
        ];
        $spans = [];

        foreach ($patterns as [$pattern, $label, $source, $score]) {
            preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE);

            foreach ($matches[0] as [$found, $byte]) {
                $start = mb_strlen(substr($text, 0, $byte), 'UTF-8');
                $spans[] = ['start' => $start, 'end' => $start + mb_strlen($found, 'UTF-8'), 'label' => $label, 'source' => $source, 'score' => $score];
            }
        }

        usort($spans, fn (array $a, array $b): int => [$a['start'], -$a['end']] <=> [$b['start'], -$b['end']]);
        $disjoint = [];

        foreach ($spans as $span) {
            if ($disjoint === [] || $span['start'] >= end($disjoint)['end']) {
                $disjoint[] = $span;
            }
        }

        return $disjoint;
    }

    /**
     * @param  list<array{start: int, end: int, label: string}>  $spans
     */
    public static function masked(string $text, array $spans): string
    {
        $masked = '';
        $cursor = 0;

        foreach ($spans as $span) {
            $masked .= mb_substr($text, $cursor, $span['start'] - $cursor, 'UTF-8').'['.$span['label'].']';
            $cursor = $span['end'];
        }

        return $masked.mb_substr($text, $cursor, null, 'UTF-8');
    }

    /**
     * @param  array<string, mixed>  $job
     * @return array<string, mixed>
     */
    private static function snapshot(array $job): array
    {
        $done = in_array($job['status'], ['succeeded', 'failed', 'timed_out', 'cancelled'], true);

        return [
            'id' => $job['id'],
            'task' => 'redact',
            'status' => $job['status'],
            'timeout_ms' => $job['timeout_ms'],
            'result' => $job['status'] === 'succeeded' ? $job['result'] : null,
            'error' => $done && $job['status'] !== 'succeeded' ? $job['error'] : null,
            'progress' => null,
        ];
    }

    /**
     * @return array{status: int, headers: array<string, string>, body: string, fault: string|null}
     */
    private static function error(int $status, string $code): array
    {
        return self::reply($status, ['error' => ['code' => $code, 'message' => 'Stub error']]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $headers
     * @return array{status: int, headers: array<string, string>, body: string, fault: string|null}
     */
    private static function reply(int $status, array $payload, ?string $fault = null, array $headers = []): array
    {
        return [
            'status' => $status,
            'headers' => ['Content-Type' => 'application/json'] + $headers,
            'body' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'fault' => $fault,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function read(): array
    {
        return $this->change(fn (array $state): array => $state);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function write(array $state): void
    {
        file_put_contents($this->path, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX);
    }

    // Reads, changes and writes the state under one lock, for two processes at once.
    private function change(callable $change, bool $withAnswer = false): mixed
    {
        $handle = fopen($this->path, 'c+');

        if ($handle === false) {
            throw new RuntimeException('The stub bridge has no state file.');
        }

        try {
            flock($handle, LOCK_EX);
            $state = json_decode((string) stream_get_contents($handle), true, 64, JSON_THROW_ON_ERROR);
            $result = $change($state);
            [$state, $answer] = $withAnswer ? $result : [$result, $result];
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, json_encode($state, JSON_THROW_ON_ERROR));

            return $answer;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
