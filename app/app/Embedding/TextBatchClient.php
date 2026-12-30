<?php

namespace App\Embedding;

use App\Bridge\BridgeCalls;
use App\Masking\MaskingClock;
use Closure;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use JsonException;
use PhpAiBridge\BridgeException;
use PhpAiBridge\ClassifyResult;
use PhpAiBridge\Client;
use PhpAiBridge\EmbedResult;
use PhpAiBridge\Job;

/**
 * One batch of masked texts through the bridge, retried as the masking stage
 * retries a busy, unreachable or slow bridge. Every exception of the client is caught here and
 * becomes an outcome with a code; nothing of the texts leaves this class but to the bridge.
 */
final readonly class TextBatchClient
{
    // The width of the embeddings column; an answer of another width is not stored.
    public const int DIMENSIONS = 384;

    // How long a wait goes on past the bridge's deadline for the job, in milliseconds.
    public const int POLL_MARGIN_MS = 2000;

    public function __construct(private BridgeCalls $calls, private MaskingClock $clock) {}

    // Milliseconds a batch may take from its submission to its answer: the request, the task and the wait past it.
    public static function batchMs(string $stage = 'embedding'): int
    {
        return BridgeCalls::requestTimeout() + Config::integer($stage.'.task_timeout_ms') + self::POLL_MARGIN_MS;
    }

    /**
     * @param  list<string>  $texts  masked texts, none blank
     * @param  Closure(): string  $nextKey  an idempotency key never sent before
     * @param  float  $deadline  clock time in seconds by which every wait has ended
     * @param  bool  $queued  a run of the queue, which pauses rather than requeue at once; a rebuild goes on in a fresh run
     */
    public function submit(Client $client, array $texts, Closure $nextKey, float $deadline, bool $queued, string $stage): BatchOutcome
    {
        $retries = max(0, Config::integer('masking.retries'));
        $timeout = Config::integer($stage.'.task_timeout_ms');
        $transient = 0;
        $lost = 0;
        /** @var string|null $id */
        $id = null;
        /** @var Job|null $job */
        $job = null;

        while (true) {
            if ($id === null) {
                // A job the run could not wait out would only be sent again by the next run.
                if (! $this->calls->fits($deadline, self::batchMs($stage))) {
                    return BatchOutcome::later();
                }

                try {
                    $job = $stage === 'sentiment'
                        ? $client->submitClassify($texts, $timeout, $nextKey())
                        : $client->submitEmbed($texts, $timeout, $nextKey());
                } catch (BridgeException $e) {
                    $kind = BridgeCalls::kindOf($e, submitting: true);

                    if ($kind === 'transient' || $kind === 'busy') {
                        $stop = $this->retryOrStop($kind, $e->retryAfterSeconds, $transient, $retries, $deadline, self::batchMs($stage), $queued);

                        if ($stop === null) {
                            continue;
                        }

                        return $stop;
                    }

                    return BatchOutcome::paused($kind === 'refused' ? EmbeddingProcessor::BRIDGE_REFUSED : EmbeddingProcessor::BRIDGE_UNAVAILABLE, Config::integer('masking.pause_seconds'));
                } catch (InvalidArgumentException|JsonException) {
                    // The client refused the request itself: the texts or a setting, never the bridge's state.
                    return BatchOutcome::paused(EmbeddingProcessor::BRIDGE_REFUSED, Config::integer('masking.pause_seconds'));
                }

                $id = $job->id;
            }

            while ($job === null || ! $job->isTerminal()) {
                $budget = (int) floor(($deadline - BridgeCalls::MARGIN - $this->clock->now()) * 1000);
                $cappedByRun = $budget < $timeout + self::POLL_MARGIN_MS;

                if ($budget < 1) {
                    return BatchOutcome::later();
                }

                try {
                    $job = $client->wait($id, min($budget, $timeout + self::POLL_MARGIN_MS));
                } catch (BridgeException $e) {
                    $kind = BridgeCalls::kindOf($e, submitting: false);

                    // The job is gone, as after a restart that kept nothing: sent again under a new key, and a pause once that keeps happening.
                    if ($kind === 'lost') {
                        [$id, $job] = [null, null];

                        if (++$lost > $retries) {
                            return BatchOutcome::paused(EmbeddingProcessor::BRIDGE_UNAVAILABLE, Config::integer('masking.pause_seconds'));
                        }

                        continue 2;
                    }

                    if ($kind === 'slow' && $cappedByRun) {
                        return BatchOutcome::later();
                    }

                    if ($kind === 'transient' || $kind === 'busy' || $kind === 'slow') {
                        $stop = $this->retryOrStop($kind, $e->retryAfterSeconds, $transient, $retries, $deadline);

                        if ($stop === null) {
                            continue;
                        }

                        return $stop;
                    }

                    return BatchOutcome::paused(EmbeddingProcessor::BRIDGE_UNAVAILABLE, Config::integer('masking.pause_seconds'));
                }
            }

            if ($job->status === 'succeeded') {
                return $stage === 'sentiment' ? self::classify($job, count($texts)) : self::read($job, count($texts));
            }

            $code = is_string($job->error['code'] ?? null) ? $job->error['code'] : '';

            // A restart, a worker that never started or a cancel says nothing of the texts or the model.
            return $job->status === 'cancelled' || in_array($code, ['service_restarted', 'worker_start_failed'], true)
                ? BatchOutcome::interrupted()
                : BatchOutcome::faulted();
        }
    }

    /**
     * A successful answer, held to the texts it is for: one vector per text, each of the column's
     * width, every value a finite number, not all zero, and of unit length as the protocol says.
     */
    private static function read(Job $job, int $count): BatchOutcome
    {
        $result = $job->result;
        $model = $result['model'] ?? null;
        $vectors = $result['vectors'] ?? null;

        // \z, not $: a value ending in a line break is no name. No @: an address is not a model's name.
        if (! is_string($model) || preg_match('/\A[A-Za-z0-9._:\/+-]{1,255}\z/', $model) !== 1
            || ($result['dimensions'] ?? null) !== self::DIMENSIONS
            || ! is_array($vectors) || ! array_is_list($vectors) || count($vectors) !== $count) {
            return BatchOutcome::wrong();
        }

        $checked = [];

        foreach ($vectors as $vector) {
            if (! is_array($vector) || ! array_is_list($vector) || count($vector) !== self::DIMENSIONS) {
                return BatchOutcome::wrong();
            }

            $values = [];

            foreach ($vector as $value) {
                if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value)) {
                    return BatchOutcome::wrong();
                }

                $values[] = (float) $value;
            }

            if (array_filter($values, fn (float $value): bool => $value !== 0.0) === []) {
                return BatchOutcome::wrong();
            }

            $checked[] = $values;
        }

        try {
            EmbedResult::fromJob($job, $count);
        } catch (BridgeException) {
            return BatchOutcome::wrong();
        }

        return BatchOutcome::embedded($model, $checked);
    }

    private static function classify(Job $job, int $count): BatchOutcome
    {
        try {
            $answer = ClassifyResult::fromJob($job, $count);
        } catch (BridgeException) {
            return BatchOutcome::wrong();
        }

        if (preg_match('/\A[A-Za-z0-9._:\/+-]{1,255}\z/', $answer->model) !== 1) {
            return BatchOutcome::wrong();
        }

        return BatchOutcome::classified($answer);
    }

    private function retryOrStop(string $kind, ?int $retryAfter, int &$transient, int $retries, float $deadline, int $thenMs = 0, bool $unreachableToo = false): ?BatchOutcome
    {
        $stop = $this->calls->retryOrStop($kind, $retryAfter, $transient, $retries, $deadline, $thenMs, $unreachableToo);

        if ($stop === null) {
            return null;
        }

        return $stop[0] === null ? BatchOutcome::later() : BatchOutcome::paused($stop[0], $stop[1]);
    }
}
