<?php

namespace Tests\Support;

use RuntimeException;

/**
 * A bridge worker for the tests that speaks protocol v1 for the `redact` task, one text or up to
 * 32 (`texts`): submit, poll, idempotency keys, typed errors, and the masking rules for emails,
 * phone numbers and IPv4 addresses plus a fixed list of names in place of the model. It keeps its
 * jobs in a file, so the tests, an in-process transport and an HTTP server in another process all
 * see one bridge.
 *
 * What the next submissions meet is a script, one step per submission (`ok` when it runs out):
 * - ok: a job that is queued, and has succeeded when it is next read;
 * - busy: 429 with Retry-After, no job made; draining: 503, no job made;
 * - lost_answer: the job is made, but the answer never reaches the client (a timeout);
 * - unreachable: nothing answers; error: 500; refuse: 400; header: 431, as for a header too long;
 * - timed_out, crashed, failed, start_failed: the job ends so (`deadline_exceeded`, `worker_crashed`,
 *   `task_failed`, `worker_start_failed`);
 * - cancelled: the job ends `cancelled`, with no error code;
 * - unmasked: succeeds with the spans found, and the original texts as if they were masked;
 * - leak: succeeds with the original texts and no span at all, as a bridge that finds nothing;
 * - bad_span: succeeds with a span past the end of each text;
 * - newline_label: succeeds with each label followed by a line break, in the spans and the text alike;
 * - fewer_results, more_results: succeeds with the last text's result left out, or given twice;
 * - not_found: 404, as from something at that address that is not a bridge; html: a 200 page;
 * - vanish: the job is made, and gone (404) when it is read;
 * - slow: the job is made and stays running until finishSlow() or restart().
 * A submission whose texts hold a marker given to byText() meets that marker's step instead, and
 * one the script has no step for meets the step given to otherwise() (`ok` unless set). A marker's
 * step ending in `_once` is met by its first submission only, and `ok` by every later one. A
 * step ending in `_text` (as `bad_span_text`) answers so only the texts that hold the marker, and
 * the job's others as `ok`. A marker of parts joined by `&` is met only by a submission holding them all.
 * A text of white space alone, as Python's strip() sees it, is refused, as the bridge does.
 *
 * The `embed` task has a script of its own (embedScript()), so it never takes a step meant for
 * `redact`, and counters of its own. Its answer is one deterministic unit vector of 384 values per
 * text. Besides the steps above that fit it, an embed submission can meet: fewer_vectors,
 * more_vectors, wrong_dimensions, non_finite, zero_vector, not_unit and bad_model, each a
 * succeeded job whose answer is wrong in that way.
 *
 * The `rerank` task has a script of its own too (rerankScript()). Its answer ranks the documents
 * in reverse of the order they were sent, the last one first, with the score (index + 1) / count.
 * Besides the steps above that fit it, a rerank submission can meet: fewer_rankings, bad_model
 * and address_model (a model named like an email address), each a succeeded job whose answer is
 * wrong in that way. A document over 8,192 characters, or a query and documents over 200,000
 * bytes together, is refused (400), as the bridge does.
 *
 * A cancel request (POST /v1/jobs/{id}/cancel) is recorded (cancels()) and ends a job that is
 * still queued or running as `cancelled`.
 */
final class StubBridge
{
    public const string TOKEN = 'stub-bridge-token-not-a-secret-0123456789';

    public const array NAMES = ['Ada Lovelace', 'Grace Hopper', 'Alan Turing'];

    public const string MODEL = 'stub-names-not-a-model';

    public const string CLASSIFY_MODEL = 'stub-classify-not-a-model';

    public const string EMBED_MODEL = 'stub-embed-not-a-model';

    public const string RERANK_MODEL = 'stub-rerank-not-a-model';

    // The pinned bridge's limits on one text and on a request's texts together.
    public const int MAX_TEXT_CHARACTERS = 8192;

    public const int MAX_TOTAL_BYTES = 200_000;

    // Stands in a vector until the answer is written out, where it becomes a number JSON reads as infinite.
    private const string NON_FINITE = 'stub-non-finite';

    public function __construct(public readonly string $path) {}

    public static function create(string $path): self
    {
        $bridge = new self($path);
        $bridge->write(['script' => [], 'jobs' => [], 'keys' => [], 'submissions' => 0, 'made' => 0, 'texts' => [], 'sent' => []]);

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

    // What a submission meets once the script has run out.
    public function otherwise(string $step): void
    {
        $this->change(function (array $state) use ($step): array {
            $state['default'] = $step;

            return $state;
        });
    }

    /**
     * Steps for submissions whose texts hold a marker, whatever the script says.
     *
     * @param  array<string, string>  $steps  step by marker
     */
    public function byText(array $steps): void
    {
        $this->change(function (array $state) use ($steps): array {
            $state['by_text'] = $steps;

            return $state;
        });
    }

    // The model's name in every answer from now on, as after an upgrade of the bridge.
    public function reportModel(string $name): void
    {
        $this->change(function (array $state) use ($name): array {
            $state['model'] = $name;

            return $state;
        });
    }

    /**
     * What the next embed submissions meet, one step each (`ok` when it runs out).
     *
     * @param  list<string>  $steps
     */
    public function embedScript(array $steps): void
    {
        $this->change(function (array $state) use ($steps): array {
            $state['embed_script'] = $steps;

            return $state;
        });
    }

    /** @param list<string> $steps */
    public function classifyScript(array $steps): void
    {
        $this->change(function (array $state) use ($steps): array {
            $state['classify_script'] = $steps;

            return $state;
        });
    }

    public function reportClassifyModel(string $name): void
    {
        $this->change(function (array $state) use ($name): array {
            $state['classify_model'] = $name;

            return $state;
        });
    }

    /** @return array{label: string, score: float} */
    public static function classificationOf(string $text): array
    {
        $label = match (true) {
            str_starts_with($text, 'Bad') => 'negative',
            str_starts_with($text, 'Good') => 'positive',
            default => 'neutral',
        };

        return ['label' => $label, 'score' => match ($text) {
            'Bad', 'Good', 'Even' => 0.75,
            'Bad low' => 0.3333,
            'Good high' => 1.0,
            default => 0.4 + (crc32($text) % 5000) / 10000,
        }];
    }

    // The embedding model's name in every embed answer from now on, as after an upgrade of the bridge.
    public function reportEmbedModel(string $name): void
    {
        $this->change(function (array $state) use ($name): array {
            $state['embed_model'] = $name;

            return $state;
        });
    }

    /**
     * What the next rerank submissions meet, one step each (`ok` when it runs out).
     *
     * @param  list<string>  $steps
     */
    public function rerankScript(array $steps): void
    {
        $this->change(function (array $state) use ($steps): array {
            $state['rerank_script'] = $steps;

            return $state;
        });
    }

    /**
     * The id of every job a cancel request named, in order, whatever the answer.
     *
     * @return list<string>
     */
    public function cancels(): array
    {
        return $this->read()['cancels'] ?? [];
    }

    // The status of a job as the bridge holds it, or null when it has none of that id.
    public function statusOf(string $id): ?string
    {
        return $this->read()['jobs'][$id]['status'] ?? null;
    }

    // Rerank submissions answered, whatever the outcome.
    public function rerankSubmissions(): int
    {
        return $this->read()['rerank_submissions'] ?? 0;
    }

    // Embed submissions answered, whatever the outcome.
    public function embedSubmissions(): int
    {
        return $this->read()['embed_submissions'] ?? 0;
    }

    /**
     * The number of texts of every embed job made, in order.
     *
     * @return list<int>
     */
    public function embedBatches(): array
    {
        return $this->read()['embed_batches'] ?? [];
    }

    /**
     * The vector the stub gives a text: the same for the same text, of unit length.
     *
     * @return list<float>
     */
    public static function vectorOf(string $text, int $dimensions = 384): array
    {
        $values = [];

        for ($block = 0; count($values) < $dimensions; $block++) {
            foreach (unpack('C*', hash('sha256', $block.'|'.$text, true)) ?: [] as $byte) {
                $values[] = ($byte - 127.5) / 127.5;
            }
        }

        $values = array_slice($values, 0, $dimensions);
        $length = sqrt(array_sum(array_map(fn (float $value): float => $value * $value, $values)));

        return array_map(fn (float $value): float => round($value / $length, 6), $values);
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

    // As a bridge that keeps its job table starts again: a job still queued or running has failed with `service_restarted`.
    public function restart(): void
    {
        $this->change(function (array $state): array {
            foreach ($state['jobs'] as &$job) {
                if (in_array($job['status'], ['queued', 'running'], true)) {
                    $job['status'] = 'failed';
                    $job['ending'] = 'failed';
                    $job['result'] = null;
                    $job['error'] = ['code' => 'service_restarted', 'message' => 'Service restarted'];
                }
            }

            return $state;
        });
    }

    // As a bridge whose retention has passed: every job and every key is gone.
    public function forget(): void
    {
        $this->change(function (array $state): array {
            $state['jobs'] = [];
            $state['keys'] = [];

            return $state;
        });
    }

    // As a bridge whose retention has passed for the latest job alone: it and its key are gone.
    public function forgetLast(): void
    {
        $this->change(function (array $state): array {
            $id = array_key_last($state['jobs']);
            unset($state['jobs'][$id]);
            $state['keys'] = array_filter($state['keys'], fn (string $job): bool => $job !== $id);

            return $state;
        });
    }

    // POST /v1/jobs answered, whatever the outcome.
    public function submissions(): int
    {
        return $this->read()['submissions'];
    }

    /**
     * Every idempotency key a submission carried, in order, whatever the answer.
     *
     * @return list<string|null>
     */
    public function sentKeys(): array
    {
        return $this->read()['sent'];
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
        $task = $method === 'POST' && $path === '/v1/jobs' ? (json_decode((string) $body, true)['task'] ?? null) : null;

        if (in_array($task, ['embed', 'classify', 'rerank'], true)) {
            $state[$task.'_script'] ??= [];
            $step = array_shift($state[$task.'_script']) ?? 'ok';

            if ($step === 'unreachable') {
                return self::reply(0, [], 'unreachable');
            }

            $state[$task.'_submissions'] = ($state[$task.'_submissions'] ?? 0) + 1;
        } elseif ($method === 'POST' && $path === '/v1/jobs') {
            $step = self::stepByText($state, (string) $body) ?? array_shift($state['script']) ?? ($state['default'] ?? 'ok');

            if ($step === 'unreachable') {
                return self::reply(0, [], 'unreachable');
            }

            $state['submissions']++;
            $sent = json_decode((string) $body, true);
            $state['sent'][] = is_array($sent) && is_string($sent['idempotency_key'] ?? null) ? $sent['idempotency_key'] : null;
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

        if ($method === 'POST' && preg_match('#^/v1/jobs/([a-f0-9]{32})/cancel$#', $path, $m) === 1) {
            $state['cancels'][] = $m[1];

            if (! isset($state['jobs'][$m[1]])) {
                return self::error(404, 'not_found');
            }

            $job = &$state['jobs'][$m[1]];

            if (in_array($job['status'], ['queued', 'running'], true)) {
                [$job['status'], $job['ending'], $job['result']] = ['cancelled', 'cancelled', null];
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
            'header' => self::error(431, 'headers_too_large'),
            'not_found' => self::error(404, 'not_found'),
            'html' => ['status' => 200, 'headers' => ['Content-Type' => 'text/html'], 'body' => '<html><body>Welcome</body></html>', 'fault' => null],
            default => match ($task) {
                'embed', 'classify' => $this->submitTexts($state, $step, $body, $task),
                'rerank' => $this->submitRerank($state, $step, $body),
                default => $this->submit($state, $step, $body),
            },
        };
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array{status: int, headers: array<string, string>, body: string, fault: string|null}
     */
    private function submit(array &$state, string $step, ?string $body): array
    {
        $request = json_decode((string) $body, true, 16, JSON_THROW_ON_ERROR);
        $input = is_array($request['input'] ?? null) ? $request['input'] : [];
        $batch = array_key_exists('texts', $input);
        $texts = $batch ? $input['texts'] : [$input['text'] ?? null];
        $key = $request['idempotency_key'] ?? null;

        if (! is_array($texts) || $texts === [] || count($texts) > 32 || ($request['task'] ?? null) !== 'redact') {
            return self::error(400, 'invalid_request');
        }

        foreach ($texts as $text) {
            if (! is_string($text) || self::blank($text) || mb_strlen($text, 'UTF-8') > 8192) {
                return self::error(400, 'invalid_request');
            }
        }

        if (is_string($key) && isset($state['keys'][$key], $state['jobs'][$state['keys'][$key]])) {
            $known = $state['jobs'][$state['keys'][$key]];

            return self::reply(202, self::snapshot($known), $step === 'lost_answer' ? 'timeout' : null);
        }

        // A marker's step ending in `_text` reaches only the texts that hold the marker.
        $markers = array_keys(array_filter($state['by_text'] ?? [], fn (string $byText): bool => $byText === $step));
        $entries = array_map(fn (string $text): array => ! str_ends_with($step, '_text') ? self::entry($text, $step)
            : self::entry($text, array_any($markers, fn (int|string $marker): bool => str_contains($text, (string) $marker)) ? substr($step, 0, -strlen('_text')) : 'ok'), $texts);

        if ($step === 'fewer_results') {
            array_pop($entries);
        } elseif ($step === 'more_results') {
            $entries[] = end($entries);
        }
        // One text answers as a single job does, several as a batch.
        $model = $state['model'] ?? self::MODEL;
        $result = $batch ? ['model' => $model, 'results' => $entries] : ['model' => $model] + $entries[0];
        $job = ['id' => bin2hex(random_bytes(16)), 'status' => 'queued', 'timeout_ms' => $request['timeout_ms'], 'result' => $result, 'error' => null, 'ending' => 'succeeded'];

        match ($step) {
            'timed_out' => [$job['ending'], $job['error']] = ['timed_out', ['code' => 'deadline_exceeded', 'message' => 'Deadline exceeded']],
            'crashed' => [$job['ending'], $job['error']] = ['failed', ['code' => 'worker_crashed', 'message' => 'Worker crashed']],
            'failed' => [$job['ending'], $job['error']] = ['failed', ['code' => 'task_failed', 'message' => 'Task failed']],
            'start_failed' => [$job['ending'], $job['error']] = ['failed', ['code' => 'worker_start_failed', 'message' => 'Worker start failed']],
            'cancelled' => $job['ending'] = 'cancelled',
            'vanish', 'slow' => $job['ending'] = $step,
            default => null,
        };

        if (! in_array($job['ending'], ['succeeded', 'vanish', 'slow'], true)) {
            $job['result'] = null;
        }

        $state['jobs'][$job['id']] = $job;
        $state['made']++;

        // The tests' texts are synthetic; a hash keeps the state file free of them all the same.
        foreach ($texts as $text) {
            $state['texts'][hash('sha256', $text)] = ($state['texts'][hash('sha256', $text)] ?? 0) + 1;
        }

        if (is_string($key)) {
            $state['keys'][$key] = $job['id'];
        }

        return self::reply(202, self::snapshot($job), $step === 'lost_answer' ? 'timeout' : null);
    }

    /**
     * An embed job: one vector per text, or an answer wrong in the step's way.
     *
     * @param  array<string, mixed>  $state
     * @return array{status: int, headers: array<string, string>, body: string, fault: string|null}
     */
    private function submitTexts(array &$state, string $step, ?string $body, string $task): array
    {
        $request = json_decode((string) $body, true, 16, JSON_THROW_ON_ERROR);
        $texts = $request['input']['texts'] ?? null;
        $key = $request['idempotency_key'] ?? null;

        if (! is_array($texts) || $texts === [] || count($texts) > 32 || array_sum(array_map('strlen', $texts)) > 200000) {
            return self::error(400, 'invalid_request');
        }

        foreach ($texts as $text) {
            if (! is_string($text) || self::blank($text) || mb_strlen($text, 'UTF-8') > 8192) {
                return self::error(400, 'invalid_request');
            }
        }

        if (is_string($key) && isset($state['keys'][$key], $state['jobs'][$state['keys'][$key]])) {
            return self::reply(202, self::snapshot($state['jobs'][$state['keys'][$key]]), $step === 'lost_answer' ? 'timeout' : null);
        }

        if ($task === 'classify') {
            $results = array_map(self::classificationOf(...), $texts);
            $model = $state['classify_model'] ?? self::CLASSIFY_MODEL;
            $last = count($results) - 1;

            match ($step) {
                'fewer_results' => array_pop($results),
                'more_results' => $results[] = $results[0],
                'bad_label' => $results[$last]['label'] = $texts[$last],
                'non_finite' => $results[$last]['score'] = self::NON_FINITE,
                'low_score' => $results[$last]['score'] = 0.3332,
                'high_score' => $results[$last]['score'] = 1.01,
                'string_score' => $results[$last]['score'] = '0.5',
                'bad_model' => $model = "stub\nmodel",
                default => null,
            };

            $result = ['model' => $model, 'results' => $results];
        } else {
            $vectors = array_map(self::vectorOf(...), $texts);
            $dimensions = 384;
            $model = $state['embed_model'] ?? self::EMBED_MODEL;

            match ($step) {
                'fewer_vectors' => array_pop($vectors),
                'more_vectors' => $vectors[] = $vectors[0],
                // Of unit length and as wide as the answer says, so only the width is wrong.
                'wrong_dimensions' => [$vectors, $dimensions] = [array_map(fn (string $text): array => self::vectorOf($text, 383), $texts), 383],
                'non_finite' => $vectors[0][0] = self::NON_FINITE,
                'zero_vector' => $vectors[0] = array_fill(0, 384, 0.0),
                'not_unit' => $vectors[0] = array_map(fn (float $value): float => $value * 2, $vectors[0]),
                'bad_model' => $model = "stub\nmodel",
                default => null,
            };

            $result = ['model' => $model, 'dimensions' => $dimensions, 'vectors' => $vectors];
        }

        $job = ['id' => bin2hex(random_bytes(16)), 'task' => $task, 'status' => 'queued', 'timeout_ms' => $request['timeout_ms'], 'result' => $result, 'error' => null, 'ending' => 'succeeded'];

        match ($step) {
            'timed_out' => [$job['ending'], $job['error']] = ['timed_out', ['code' => 'deadline_exceeded', 'message' => 'Deadline exceeded']],
            'crashed' => [$job['ending'], $job['error']] = ['failed', ['code' => 'worker_crashed', 'message' => 'Worker crashed']],
            'failed' => [$job['ending'], $job['error']] = ['failed', ['code' => 'task_failed', 'message' => 'Task failed']],
            'start_failed' => [$job['ending'], $job['error']] = ['failed', ['code' => 'worker_start_failed', 'message' => 'Worker start failed']],
            'cancelled' => $job['ending'] = 'cancelled',
            'vanish', 'slow' => $job['ending'] = $step,
            default => null,
        };

        if (! in_array($job['ending'], ['succeeded', 'vanish', 'slow'], true)) {
            $job['result'] = null;
        }

        $state['jobs'][$job['id']] = $job;
        $state[$task.'_batches'][] = count($texts);

        if (is_string($key)) {
            $state['keys'][$key] = $job['id'];
        }

        return self::reply(202, self::snapshot($job), $step === 'lost_answer' ? 'timeout' : null);
    }

    /**
     * A rerank job: the documents ranked last first, or an answer wrong in the step's way.
     *
     * @param  array<string, mixed>  $state
     * @return array{status: int, headers: array<string, string>, body: string, fault: string|null}
     */
    private function submitRerank(array &$state, string $step, ?string $body): array
    {
        $request = json_decode((string) $body, true, 16, JSON_THROW_ON_ERROR);
        $query = $request['input']['query'] ?? null;
        $documents = $request['input']['documents'] ?? null;

        if (! is_string($query) || self::blank($query) || ! is_array($documents) || $documents === [] || count($documents) > 512) {
            return self::error(400, 'invalid_request');
        }

        $bytes = strlen($query);

        foreach ($documents as $document) {
            if (! is_string($document) || self::blank($document) || mb_strlen($document, 'UTF-8') > self::MAX_TEXT_CHARACTERS) {
                return self::error(400, 'invalid_request');
            }

            $bytes += strlen($document);
        }

        if ($bytes > self::MAX_TOTAL_BYTES) {
            return self::error(400, 'invalid_request');
        }

        $count = count($documents);
        $rankings = [];

        for ($index = $count - 1; $index >= 0; $index--) {
            $rankings[] = ['index' => $index, 'score' => ($index + 1) / $count];
        }

        $model = self::RERANK_MODEL;

        match ($step) {
            'fewer_rankings' => array_pop($rankings),
            'bad_model' => $model = "stub\nmodel",
            'address_model' => $model = 'reranker@example.invalid',
            default => null,
        };

        $job = ['id' => bin2hex(random_bytes(16)), 'task' => 'rerank', 'status' => 'queued', 'timeout_ms' => $request['timeout_ms'], 'result' => ['model' => $model, 'rankings' => $rankings], 'error' => null, 'ending' => 'succeeded'];

        match ($step) {
            'timed_out' => [$job['ending'], $job['error']] = ['timed_out', ['code' => 'deadline_exceeded', 'message' => 'Deadline exceeded']],
            'failed' => [$job['ending'], $job['error']] = ['failed', ['code' => 'task_failed', 'message' => 'Task failed']],
            'slow' => $job['ending'] = 'slow',
            default => null,
        };

        if (! in_array($job['ending'], ['succeeded', 'slow'], true)) {
            $job['result'] = null;
        }

        $state['jobs'][$job['id']] = $job;

        return self::reply(202, self::snapshot($job));
    }

    /**
     * What the stub answers for one text at a step.
     *
     * @return array{text: string, spans: list<array<string, mixed>>}
     */
    private static function entry(string $text, string $step): array
    {
        $spans = self::spansOf($text);

        if ($step === 'newline_label') {
            $spans = array_map(fn (array $span): array => ['label' => $span['label']."\n"] + $span, $spans);
        }

        return match ($step) {
            'unmasked' => ['text' => $text, 'spans' => $spans],
            'leak' => ['text' => $text, 'spans' => []],
            'bad_span' => ['text' => '[EMAIL]', 'spans' => [['start' => 0, 'end' => mb_strlen($text, 'UTF-8') + 5, 'label' => 'EMAIL', 'source' => 'rule:email', 'score' => 1.0]]],
            default => ['text' => self::masked($text, $spans), 'spans' => $spans],
        };
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private static function stepByText(array &$state, string $body): ?string
    {
        foreach ($state['by_text'] ?? [] as $marker => $step) {
            if (! array_all(explode('&', (string) $marker), fn (string $part): bool => str_contains($body, $part))) {
                continue;
            }

            if (! str_ends_with($step, '_once')) {
                return $step;
            }

            $met = isset($state['once'][$marker]);
            $state['once'][$marker] = true;

            return $met ? 'ok' : substr($step, 0, -strlen('_once'));
        }

        return null;
    }

    // White space alone, as Python's strip() sees it.
    private static function blank(string $text): bool
    {
        return preg_match('/^[\s\p{Z}\x{1C}-\x{1F}\x{85}]*$/u', $text) === 1;
    }

    /**
     * Emails, phone numbers and IPv4 addresses by rule, the fixed names as if a model found them; in code points.
     *
     * @return list<array{start: int, end: int, label: string, source: string, score: float}>
     */
    public static function spansOf(string $text): array
    {
        $patterns = [
            ['/[\p{L}0-9._%+-]+@[\p{L}0-9-]+(\.[\p{L}0-9-]+)+/u', 'EMAIL', 'rule:email', 1.0],
            ['/(?<![\d.])(?:\d{1,3}\.){3}\d{1,3}(?![\d.])/u', 'IPV4', 'rule:ipv4', 1.0],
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
            'task' => $job['task'] ?? 'redact',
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
            'body' => str_replace('"'.self::NON_FINITE.'"', '1e999', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)),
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
