<?php

namespace App\Masking;

use App\Enums\RowReason;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use JsonException;
use PhpAiBridge\BridgeException;
use PhpAiBridge\Client;
use PhpAiBridge\Job;
use PhpAiBridge\RedactResult;
use Throwable;

/**
 * Masks one text through the bridge's `redact` task, one text per job, in pieces when it is
 * longer than the bridge takes. Every exception of the bridge's client is caught here and
 * becomes an outcome with a code: nothing of the text leaves this class but to the bridge.
 *
 * Retries. Each piece has an idempotency key per attempt (`<row>-p<offset>.<length>-<settings>-a<attempt>`):
 * - busy (429, 503), unreachable or slow: the same key again after a doubling wait, so a
 *   submission whose answer was lost is answered with the job it made, never a second one;
 *   past the retries the import pauses, since that says nothing about the text;
 * - a submission that reaches no bridge (404, a server error, an answer that is not a job, a
 *   refused token) or a wrong setting: the import pauses;
 * - the job lost (404 on its poll), timed out, or failed because the bridge's worker died: the
 *   next attempt's key, since the old one would answer with the same ending; past the retries
 *   the row is quarantined;
 * - a refused text, a job that failed in its task, or an answer that does not fit the text
 *   quarantines the row at once.
 * A run that starts again walks the same keys, so a job the bridge still keeps is not run twice.
 */
final class Masker
{
    // Leaves the worker this much of a run, in seconds, after the last wait.
    private const float MARGIN = 1.0;

    // White space as the bridge strips it (Unicode spaces, separators and the C0 and C1 ones), which PHP's trim() does not.
    private const string BLANK = '[\s\p{Z}\x{1C}-\x{1F}\x{85}]';

    public function __construct(private readonly Container $container) {}

    /**
     * @param  string  $key  printable ASCII naming this row, the same on every run
     * @param  float  $deadline  clock time in seconds by which every wait has ended
     */
    public function mask(string $text, string $key, float $deadline): MaskOutcome
    {
        $settings = self::settings();

        if ($settings === null) {
            return MaskOutcome::paused(MaskOutcome::BRIDGE_NOT_CONFIGURED, Config::integer('masking.pause_seconds'));
        }

        try {
            $client = $this->container->make(Client::class);
        } catch (Throwable $e) {
            // The provider refuses a missing or malformed BRIDGE_* setting; its message names the setting, and the code says enough.
            if (! $e instanceof InvalidArgumentException) {
                throw $e;
            }

            return MaskOutcome::paused(MaskOutcome::BRIDGE_NOT_CONFIGURED, Config::integer('masking.pause_seconds'));
        }

        $splitter = new SentenceSplitter(min(Config::integer('masking.max_text_chars'), Client::MAX_TEXT_CHARACTERS));
        $masked = '';
        $spans = [];

        foreach ($splitter->split($text) as [$offset, $piece]) {
            // White space alone holds nothing to mask, and the bridge takes no such text.
            if (preg_match('/^'.self::BLANK.'*$/u', $piece) === 1) {
                $masked .= $piece;

                continue;
            }

            // The bridge answers a repeated key without comparing the text: the key names the piece and the settings exactly.
            $pieceKey = sprintf('%s-p%d.%d-%s', $key, $offset, mb_strlen($piece, 'UTF-8'), $settings['tag']);
            $outcome = $this->piece($client, $piece, $pieceKey, $deadline, $settings);

            if ($outcome->kind !== MaskOutcome::MASKED) {
                return $outcome;
            }

            $masked .= $outcome->maskedText;

            foreach ($outcome->spans as $span) {
                $spans[] = ['start' => $span['start'] + $offset, 'end' => $span['end'] + $offset] + $span;
            }
        }

        return MaskOutcome::masked($masked, $spans);
    }

    /**
     * What the masking asks of the bridge, checked once against the client's own limits: a
     * wrong setting pauses every import rather than quarantining its rows. With a short tag of
     * them all for the keys.
     *
     * @return array{entities: list<string>, min_score: float, timeout: int, tag: string}|null
     */
    private static function settings(): ?array
    {
        $entities = Config::array('masking.entities');
        $minScore = Config::float('masking.min_score');
        $timeout = Config::integer('masking.task_timeout_ms');

        if (! array_is_list($entities) || array_diff($entities, ['PER', 'ORG', 'LOC']) !== [] || count(array_unique($entities)) !== count($entities)
            || ! is_finite($minScore) || $minScore < 0 || $minScore > 1
            // The wait allows two seconds past the bridge's deadline, within the client's 300000.
            || $timeout < 100 || $timeout > 298000) {
            return null;
        }

        /** @var list<string> $entities */
        return [
            'entities' => $entities,
            'min_score' => $minScore,
            'timeout' => $timeout,
            'tag' => substr(hash('sha256', json_encode([$entities, $minScore, $timeout], JSON_THROW_ON_ERROR)), 0, 8),
        ];
    }

    /**
     * @param  array{entities: list<string>, min_score: float, timeout: int, tag: string}  $settings
     */
    private function piece(Client $client, string $piece, string $key, float $deadline, array $settings): MaskOutcome
    {
        $retries = max(0, Config::integer('masking.retries'));
        $requestTimeout = Config::get('ai_bridge.request_timeout_ms');
        $requestTimeout = is_numeric($requestTimeout) ? (int) $requestTimeout : 2000;
        $attempt = 0;
        $transient = 0;
        $lastReason = RowReason::MaskTimedOut;

        while ($attempt <= $retries) {
            $budget = (int) floor(($deadline - self::MARGIN - microtime(true)) * 1000);

            // A submission may take the whole request timeout, and must end inside the run too.
            if ($budget < $requestTimeout + 100) {
                return MaskOutcome::later();
            }

            try {
                $job = $client->submitRedact($piece, $settings['entities'], $settings['min_score'], $settings['timeout'], "{$key}-a{$attempt}");
            } catch (BridgeException $e) {
                $kind = self::kindOf($e, submitting: true);

                if ($kind === 'transient' || $kind === 'busy') {
                    $stop = $this->retryOrStop($kind, $e->retryAfterSeconds, $transient, $retries, $deadline);

                    if ($stop === null) {
                        continue;
                    }

                    return $stop;
                }

                return $kind === 'refused'
                    ? MaskOutcome::quarantined(RowReason::MaskRefused)
                    : MaskOutcome::paused(MaskOutcome::BRIDGE_UNAVAILABLE, Config::integer('masking.pause_seconds'));
            } catch (InvalidArgumentException|JsonException) {
                // The settings were checked above: what is left is the client's check of the text itself.
                return MaskOutcome::quarantined(RowReason::MaskRefused);
            }

            if (! $job->isTerminal()) {
                $budget = (int) floor(($deadline - self::MARGIN - microtime(true)) * 1000);
                $cappedByRun = $budget < $settings['timeout'] + 2000;

                try {
                    $job = $client->wait($job->id, max(1, min($budget, $settings['timeout'] + 2000)));
                } catch (BridgeException $e) {
                    $kind = self::kindOf($e, submitting: false);

                    if ($kind === 'lost') {
                        $lastReason = RowReason::MaskFailed;
                        $attempt++;

                        continue;
                    }

                    // The run's time ran out, not the bridge's: the next run asks again under the same key.
                    if ($kind === 'slow' && $cappedByRun) {
                        return MaskOutcome::later();
                    }

                    if ($kind === 'transient' || $kind === 'busy' || $kind === 'slow') {
                        $stop = $this->retryOrStop($kind, $e->retryAfterSeconds, $transient, $retries, $deadline);

                        if ($stop === null) {
                            continue;
                        }

                        return $stop;
                    }

                    return $kind === 'down'
                        ? MaskOutcome::paused(MaskOutcome::BRIDGE_UNAVAILABLE, Config::integer('masking.pause_seconds'))
                        : MaskOutcome::quarantined(RowReason::MaskInvalidAnswer);
                }
            }

            $done = $job;

            if ($done->status === 'succeeded') {
                return self::read($done, $piece);
            }

            $curable = self::curable($done);

            if ($curable === null) {
                return MaskOutcome::quarantined(RowReason::MaskFailed);
            }

            $lastReason = $curable;
            $attempt++;

            if ($attempt <= $retries && ! $this->backOff($attempt, null, $deadline)) {
                return MaskOutcome::later();
            }
        }

        return MaskOutcome::quarantined($lastReason);
    }

    // For a job that did not succeed: the reason it would be quarantined for if another attempt does no better, or null when another attempt cannot help.
    private static function curable(Job $job): ?RowReason
    {
        $code = is_string($job->error['code'] ?? null) ? $job->error['code'] : '';

        return match (true) {
            $job->status === 'timed_out', $code === 'deadline_exceeded' => RowReason::MaskTimedOut,
            $job->status === 'cancelled', in_array($code, ['service_restarted', 'worker_crashed', 'worker_start_failed'], true) => RowReason::MaskFailed,
            default => null,
        };
    }

    // A successful answer, held to the text it is for: the spans fit, and the masked text is the original with each span replaced by its label.
    private static function read(Job $job, string $piece): MaskOutcome
    {
        try {
            $result = RedactResult::fromJob($job, $piece);
        } catch (BridgeException) {
            return MaskOutcome::quarantined(RowReason::MaskInvalidAnswer);
        }

        if (preg_match('/^[A-Za-z0-9._:\/+@-]{1,255}$/', $result->model) !== 1) {
            return MaskOutcome::quarantined(RowReason::MaskInvalidAnswer);
        }

        $rebuilt = '';
        $cursor = 0;
        $spans = [];

        foreach ($result->spans as $span) {
            if (preg_match('/^[A-Z][A-Z0-9_]{0,31}$/', $span['label']) !== 1
                || preg_match('/^(rule:[a-z][a-z0-9_]{0,63}|model:[A-Z][A-Z0-9_]{0,31})$/', $span['source']) !== 1) {
                return MaskOutcome::quarantined(RowReason::MaskInvalidAnswer);
            }

            $rebuilt .= mb_substr($piece, $cursor, $span['start'] - $cursor, 'UTF-8').'['.$span['label'].']';
            $cursor = $span['end'];
            $spans[] = ['start' => $span['start'], 'end' => $span['end'], 'label' => $span['label'], 'source' => $span['source'], 'score' => (float) $span['score'], 'model' => $result->model];
        }

        $rebuilt .= mb_substr($piece, $cursor, null, 'UTF-8');

        if ($rebuilt !== $result->text) {
            return MaskOutcome::quarantined(RowReason::MaskInvalidAnswer);
        }

        return MaskOutcome::masked($rebuilt, $spans);
    }

    /**
     * What a failure of the client means for the retry: `busy` (no job was made), `transient`
     * (the bridge could not be reached or answered in time), `slow` (the local wait ran out),
     * `lost` (the job is gone), `refused` (the request), `down` (the bridge's own fault, its
     * setting, or something else answering at its address), or `invalid` (an answer about a
     * job that breaks the protocol). A submission that is answered 404, or not as a job, did
     * not reach a bridge: that says nothing about the text.
     */
    private static function kindOf(BridgeException $e, bool $submitting): string
    {
        return match (true) {
            $e->errorCode === 'transport_error' => 'transient',
            $e->errorCode === 'wait_timeout' => 'slow',
            $e->errorCode !== 'http_error' => $submitting ? 'down' : 'invalid',
            in_array($e->httpStatus, [429, 503], true) => 'busy',
            $e->httpStatus === 408 => 'transient',
            $e->httpStatus === 404 => $submitting ? 'down' : 'lost',
            in_array($e->httpStatus, [400, 413, 431], true) => $submitting ? 'refused' : 'invalid',
            default => 'down',
        };
    }

    /**
     * After a busy, unreachable or slow bridge: null to try the same key again after the wait,
     * a pause once the retries are spent or the bridge asks for longer than a retry may wait,
     * or later when the wait would pass the run's deadline.
     */
    private function retryOrStop(string $kind, ?int $retryAfter, int &$transient, int $retries, float $deadline): ?MaskOutcome
    {
        $retryAfter = $kind === 'busy' ? $retryAfter : null;

        if (++$transient > $retries || ($retryAfter !== null && $retryAfter * 1000 > Config::integer('masking.retry_max_ms'))) {
            return MaskOutcome::paused(
                $kind === 'busy' ? MaskOutcome::BRIDGE_BUSY : MaskOutcome::BRIDGE_UNREACHABLE,
                max(1, min(300, $retryAfter ?? Config::integer('masking.pause_seconds'))),
            );
        }

        return $this->backOff($transient, $retryAfter, $deadline) ? null : MaskOutcome::later();
    }

    // Waits before a retry: doubling from the base, or what the bridge asked for. False when that would pass the deadline.
    private function backOff(int $try, ?int $retryAfter, float $deadline): bool
    {
        $base = max(1, Config::integer('masking.retry_base_ms'));
        $ms = min(Config::integer('masking.retry_max_ms'), $base * (2 ** max(0, $try - 1)));

        if ($retryAfter !== null) {
            $ms = max($ms, $retryAfter * 1000);
        }

        if (microtime(true) + $ms / 1000 + self::MARGIN >= $deadline) {
            return false;
        }

        usleep($ms * 1000);

        return true;
    }
}
