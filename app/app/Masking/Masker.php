<?php

namespace App\Masking;

use App\Enums\RowReason;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use PhpAiBridge\BridgeException;
use PhpAiBridge\Client;
use PhpAiBridge\Job;
use PhpAiBridge\RedactBatchResult;
use Throwable;

/**
 * Masks one row through the bridge's `redact` task: its comment, cut into pieces when it is
 * longer than the bridge takes, a window around every cut inside a sentence, and its extra
 * texts (label values, the external id), several texts to a job. Every exception of the
 * bridge's client is caught here and becomes an outcome with a code: nothing of the text leaves
 * this class but to the bridge. README.md, "Masking", has the retry rules.
 */
final class Masker
{
    // Leaves the worker this much of a run, in seconds, after the last wait.
    private const float MARGIN = 1.0;

    // White space as the bridge strips it (Unicode spaces, separators and the C0 and C1 ones), which PHP's trim() does not.
    private const string BLANK = '[\s\p{Z}\x{1C}-\x{1F}\x{85}]';

    // The text of a probe: short, and nothing in it is personal.
    public const string PROBE_TEXT = 'The parcel arrived on time and the box was intact.';

    public function __construct(private readonly Container $container, private readonly MaskingClock $clock) {}

    /**
     * @param  array<string, string>  $extras  short texts stored beside the comment, by name
     * @param  string  $key  printable ASCII naming this row, the same on every run
     * @param  int  $attempt  how many of the row's jobs ended without an answer before: a new key for each
     * @param  float  $deadline  clock time in seconds by which every wait has ended
     */
    public function mask(string $text, array $extras, string $key, int $attempt, float $deadline): MaskOutcome
    {
        $settings = self::settings();

        if ($settings === null) {
            return MaskOutcome::paused(MaskOutcome::BRIDGE_NOT_CONFIGURED, Config::integer('masking.pause_seconds'));
        }

        $client = $this->client();

        if ($client === null) {
            return MaskOutcome::paused(MaskOutcome::BRIDGE_NOT_CONFIGURED, Config::integer('masking.pause_seconds'));
        }

        $splitter = new SentenceSplitter($settings['limit']);

        try {
            $pieces = $splitter->split($text);
        } catch (UnsplittableText) {
            return MaskOutcome::quarantined(RowReason::MaskGraphemeTooLong);
        }

        $texts = self::texts($text, $pieces, $splitter, $extras);
        $spans = [];
        $windowSpans = [];
        $found = [];

        foreach (self::jobs($texts, $settings['limit']) as $index => $job) {
            $codePoints = array_sum(array_map(fn (array $item): int => mb_strlen($item['text'], 'UTF-8'), $job));
            // The bridge answers a repeated key without comparing the text: the key names the job's texts and the settings exactly.
            $jobKey = sprintf('%s-j%d.%d.%d-%s', $key, $index, count($job), $codePoints, $settings['tag']);
            $answers = $this->job($client, array_column($job, 'text'), $jobKey, $attempt, $deadline, $settings);

            if ($answers instanceof MaskOutcome) {
                return $answers;
            }

            foreach ($job as $position => $item) {
                [$masked, $itemSpans] = $answers[$position];

                if ($item['extra'] !== null) {
                    $found[$item['extra']] = ['text' => $masked, 'found' => $itemSpans !== []];

                    continue;
                }

                foreach ($itemSpans as $span) {
                    $start = $span['start'] + $item['offset'];
                    $end = $span['end'] + $item['offset'];

                    $whole = ['start' => $start, 'end' => $end, 'order' => $item['order']] + $span;

                    if ($item['cut'] === null) {
                        $spans[] = $whole;
                    } else {
                        $windowSpans[] = [$item['cut'], $whole];
                    }
                }
            }
        }

        $merged = self::merge(self::withWindowSpans($spans, $windowSpans));
        $extrasOut = [];

        foreach ($extras as $name => $value) {
            // A blank value was not sent: it holds nothing to mask.
            $extrasOut[$name] = $found[$name] ?? ['text' => $value, 'found' => false];
        }

        return MaskOutcome::masked(self::rebuild($text, $merged), $merged, $extrasOut);
    }

    /**
     * Whether the bridge masks a text of the app's own now, as its own job under a fresh key, so no
     * earlier answer stands in for it. Null when it does; later when the run's time ran out first;
     * otherwise the pause to take, as the bridge and not the row is then at fault.
     */
    public function probe(float $deadline): ?MaskOutcome
    {
        $settings = self::settings();

        if ($settings === null) {
            return MaskOutcome::paused(MaskOutcome::BRIDGE_NOT_CONFIGURED, Config::integer('masking.pause_seconds'));
        }

        $client = $this->client();

        if ($client === null) {
            return MaskOutcome::paused(MaskOutcome::BRIDGE_NOT_CONFIGURED, Config::integer('masking.pause_seconds'));
        }

        $answer = $this->job($client, [self::PROBE_TEXT], 'fa-probe-'.Str::uuid()->toString(), 0, $deadline, $settings);

        if (is_array($answer)) {
            return null;
        }

        // The run's time ran out, which says nothing of the bridge.
        if ($answer->kind === MaskOutcome::LATER || $answer->kind === MaskOutcome::PAUSED) {
            return $answer;
        }

        return MaskOutcome::paused(MaskOutcome::BRIDGE_FAILING, Config::integer('masking.pause_seconds'));
    }

    /**
     * The longest a row's jobs and a probe after them can take, in seconds: per job a submission
     * and a wait to the bridge's deadline. Null when the row would not reach the bridge at all.
     *
     * @param  array<string, string>  $extras
     */
    public function rowSeconds(string $text, array $extras): ?float
    {
        $settings = self::settings();

        if ($settings === null) {
            return null;
        }

        $splitter = new SentenceSplitter($settings['limit']);

        try {
            $jobs = count(self::jobs(self::texts($text, $splitter->split($text), $splitter, $extras), $settings['limit']));
        } catch (UnsplittableText) {
            return null;
        }

        $requestTimeout = self::requestTimeout();

        return ($jobs + 1) * ($requestTimeout + 100 + $settings['timeout'] + 2000) / 1000 + self::MARGIN;
    }

    // Milliseconds one request to the bridge may take.
    private static function requestTimeout(): int
    {
        $timeout = Config::get('ai_bridge.request_timeout_ms');

        return is_numeric($timeout) ? (int) $timeout : 2000;
    }

    // The bridge's client, or null when the provider refuses a missing or malformed BRIDGE_* setting; its message names the setting, and the code says enough.
    private function client(): ?Client
    {
        try {
            return $this->container->make(Client::class);
        } catch (Throwable $e) {
            if (! $e instanceof InvalidArgumentException) {
                throw $e;
            }

            return null;
        }
    }

    /**
     * What the masking asks of the bridge, checked once against the client's own limits: a
     * wrong setting pauses every import rather than quarantining its rows. With a short tag of
     * them all for the keys.
     *
     * @return array{entities: list<string>, min_score: float, timeout: int, limit: int, tag: string}|null
     */
    private static function settings(): ?array
    {
        $entities = Config::array('masking.entities');
        $minScore = Config::float('masking.min_score');
        $timeout = Config::integer('masking.task_timeout_ms');
        $limit = min(Config::integer('masking.max_text_chars'), Client::MAX_TEXT_CHARACTERS);

        if (! array_is_list($entities) || array_diff($entities, ['PER', 'ORG', 'LOC']) !== [] || count(array_unique($entities)) !== count($entities)
            || ! is_finite($minScore) || $minScore < 0 || $minScore > 1
            // The wait allows two seconds past the bridge's deadline, within the client's 300000.
            || $timeout < 100 || $timeout > 298000
            || $limit < 1) {
            return null;
        }

        /** @var list<string> $entities */
        return [
            'entities' => $entities,
            'min_score' => $minScore,
            'timeout' => $timeout,
            'limit' => $limit,
            'tag' => substr(hash('sha256', json_encode([$entities, $minScore, $timeout, $limit, SentenceSplitter::WINDOW], JSON_THROW_ON_ERROR)), 0, 8),
        ];
    }

    /**
     * Every text the bridge is given for a row: the pieces, a window around each cut that is
     * not a sentence boundary, then the extras. A text that is white space alone is left out.
     *
     * @param  list<array{int, string, bool}>  $pieces
     * @param  array<string, string>  $extras
     * @return list<array{text: string, offset: int, order: int, cut: int|null, extra: string|null}>
     */
    private static function texts(string $text, array $pieces, SentenceSplitter $splitter, array $extras): array
    {
        $parts = [];

        foreach ($pieces as [$offset, $piece, $boundary]) {
            $parts[] = [$offset, 0, $piece, null];

            if (! $boundary) {
                $cut = $offset + mb_strlen($piece, 'UTF-8');
                [$start, $window] = $splitter->window($text, $cut);
                $parts[] = [$start, 1, $window, $cut];
            }
        }

        // In the order of the text, a piece before a window that starts where it does: a tie of widths goes to the earlier.
        usort($parts, fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        $texts = [];

        foreach ($parts as $order => [$offset, , $part, $cut]) {
            if (! self::blank($part)) {
                $texts[] = ['text' => $part, 'offset' => $offset, 'order' => $order, 'cut' => $cut, 'extra' => null];
            }
        }

        foreach ($extras as $name => $value) {
            if (! self::blank($value)) {
                $texts[] = ['text' => $value, 'offset' => 0, 'order' => PHP_INT_MAX, 'cut' => null, 'extra' => $name];
            }
        }

        return $texts;
    }

    // White space alone holds nothing to mask, and neither the client nor the bridge takes it.
    private static function blank(string $text): bool
    {
        return trim($text) === '' || preg_match('/^'.self::BLANK.'*$/u', $text) === 1;
    }

    /**
     * The texts in jobs of at most the limit in code points (a longer text alone) and the bridge's count of texts.
     *
     * @param  list<array{text: string, offset: int, order: int, cut: int|null, extra: string|null}>  $texts
     * @return list<list<array{text: string, offset: int, order: int, cut: int|null, extra: string|null}>>
     */
    private static function jobs(array $texts, int $limit): array
    {
        $jobs = [];
        $current = [];
        $size = 0;

        foreach ($texts as $item) {
            $length = mb_strlen($item['text'], 'UTF-8');

            if ($current !== [] && ($size + $length > $limit || count($current) >= Client::MAX_TEXTS)) {
                $jobs[] = $current;
                $current = [];
                $size = 0;
            }

            $current[] = $item;
            $size += $length;
        }

        if ($current !== []) {
            $jobs[] = $current;
        }

        return $jobs;
    }

    /**
     * One job of the bridge for the given texts, retried as README.md says.
     *
     * @param  list<string>  $texts
     * @param  array{entities: list<string>, min_score: float, timeout: int, limit: int, tag: string}  $settings
     * @return list<array{string, list<array{start: int, end: int, label: string, source: string, score: float, model: string}>}>|MaskOutcome
     */
    private function job(Client $client, array $texts, string $key, int $attempt, float $deadline, array $settings): array|MaskOutcome
    {
        $retries = max(0, Config::integer('masking.retries'));
        $requestTimeout = self::requestTimeout();
        $transient = 0;
        $lost = 0;

        while (true) {
            $budget = (int) floor(($deadline - self::MARGIN - $this->clock->now()) * 1000);

            // A submission may take the whole request timeout, and must end inside the run too.
            if ($budget < $requestTimeout + 100) {
                return MaskOutcome::later();
            }

            try {
                $job = $client->submitRedactBatch($texts, $settings['entities'], $settings['min_score'], $settings['timeout'], "{$key}-a".($attempt + $lost));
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
                // The settings were checked above: what is left is the client's check of the texts themselves.
                return MaskOutcome::quarantined(RowReason::MaskRefused);
            }

            if (! $job->isTerminal()) {
                $budget = (int) floor(($deadline - self::MARGIN - $this->clock->now()) * 1000);
                $cappedByRun = $budget < $settings['timeout'] + 2000;

                try {
                    $job = $client->wait($job->id, max(1, min($budget, $settings['timeout'] + 2000)));
                } catch (BridgeException $e) {
                    $kind = self::kindOf($e, submitting: false);

                    // The job is gone, as after a restart that kept nothing: the next key, and a pause once that keeps happening.
                    if ($kind === 'lost') {
                        if (++$lost > $retries) {
                            return MaskOutcome::paused(MaskOutcome::BRIDGE_UNAVAILABLE, Config::integer('masking.pause_seconds'));
                        }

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

                    return MaskOutcome::paused(MaskOutcome::BRIDGE_UNAVAILABLE, Config::integer('masking.pause_seconds'));
                }
            }

            if ($job->status === 'succeeded') {
                return self::read($job, $texts);
            }

            $fault = self::fault($job);

            return $fault === null ? MaskOutcome::quarantined(RowReason::MaskFailed) : MaskOutcome::faulted($fault);
        }
    }

    // For a job that did not succeed: the reason for an ending that may say nothing about the text, or null for a failure of the task on it.
    private static function fault(Job $job): ?RowReason
    {
        $code = is_string($job->error['code'] ?? null) ? $job->error['code'] : '';

        return match (true) {
            $job->status === 'timed_out', $code === 'deadline_exceeded' => RowReason::MaskTimedOut,
            $job->status === 'cancelled', in_array($code, ['service_restarted', 'worker_crashed', 'worker_start_failed'], true) => RowReason::MaskFailed,
            default => null,
        };
    }

    /**
     * A successful answer, held to the texts it is for: each one's spans fit, and its masked text
     * is the original with each span replaced by its label.
     *
     * @param  list<string>  $texts
     * @return list<array{string, list<array{start: int, end: int, label: string, source: string, score: float, model: string}>}>|MaskOutcome
     */
    private static function read(Job $job, array $texts): array|MaskOutcome
    {
        try {
            $batch = RedactBatchResult::fromJob($job, $texts);
        } catch (BridgeException) {
            return MaskOutcome::quarantined(RowReason::MaskInvalidAnswer);
        }

        // \z, not $: a value ending in a line break is no code.
        if (preg_match('/\A[A-Za-z0-9._:\/+@-]{1,255}\z/', $batch->model) !== 1) {
            return MaskOutcome::quarantined(RowReason::MaskInvalidAnswer);
        }

        $answers = [];

        foreach ($batch->results as $index => $result) {
            $piece = $texts[$index];
            $rebuilt = '';
            $cursor = 0;
            $spans = [];

            foreach ($result->spans as $span) {
                if (preg_match('/\A[A-Z][A-Z0-9_]{0,31}\z/', $span['label']) !== 1
                    || preg_match('/\A(rule:[a-z][a-z0-9_]{0,63}|model:[A-Z][A-Z0-9_]{0,31})\z/', $span['source']) !== 1) {
                    return MaskOutcome::quarantined(RowReason::MaskInvalidAnswer);
                }

                $rebuilt .= mb_substr($piece, $cursor, $span['start'] - $cursor, 'UTF-8').'['.$span['label'].']';
                $cursor = $span['end'];
                $spans[] = ['start' => $span['start'], 'end' => $span['end'], 'label' => $span['label'], 'source' => $span['source'], 'score' => (float) $span['score'], 'model' => $batch->model];
            }

            $rebuilt .= mb_substr($piece, $cursor, null, 'UTF-8');

            if ($rebuilt !== $result->text) {
                return MaskOutcome::quarantined(RowReason::MaskInvalidAnswer);
            }

            $answers[] = [$rebuilt, $spans];
        }

        return $answers;
    }

    /**
     * The pieces' spans and the windows' spans worth keeping: one that meets its window's cut, or
     * overlaps or touches a span kept already, directly or through others. A window span apart from
     * both lost its context at the window's edge, and its side's piece saw that text whole.
     *
     * @template T of array{start: int, end: int}
     *
     * @param  list<T>  $spans
     * @param  list<array{int, T}>  $windowSpans  each with its window's cut
     * @return list<T>
     */
    private static function withWindowSpans(array $spans, array $windowSpans): array
    {
        do {
            $added = false;

            foreach ($windowSpans as $index => [$cut, $candidate]) {
                $meetsCut = $candidate['start'] <= $cut && $candidate['end'] >= $cut;
                $joins = array_any($spans, fn (array $kept): bool => $candidate['start'] <= $kept['end'] && $candidate['end'] >= $kept['start']);

                if ($meetsCut || $joins) {
                    $spans[] = $candidate;
                    unset($windowSpans[$index]);
                    $added = true;
                }
            }
        } while ($added);

        return $spans;
    }

    /**
     * Spans from pieces and windows, in whole-text offsets, as disjoint spans: overlapping or
     * touching ones become one over both, with the label and source of the one that wins: a
     * rule's over a model's (a rule names the value exactly), then the wider, then the earlier text's.
     *
     * @param  list<array{start: int, end: int, label: string, source: string, score: float, model: string, order: int}>  $spans
     * @return list<array{start: int, end: int, label: string, source: string, score: float, model: string}>
     */
    private static function merge(array $spans): array
    {
        usort($spans, fn (array $a, array $b): int => [$a['start'], -$a['end'], $a['order']] <=> [$b['start'], -$b['end'], $b['order']]);
        // Each group: its range, and the span whose label it takes.
        $groups = [];

        foreach ($spans as $span) {
            $last = count($groups) - 1;

            if ($last < 0 || $span['start'] > $groups[$last][1]) {
                $groups[] = [$span['start'], $span['end'], $span];

                continue;
            }

            [$start, $end, $chosen] = $groups[$last];

            if (self::rank($span) > self::rank($chosen)) {
                $chosen = $span;
            }

            $groups[$last] = [$start, max($end, $span['end']), $chosen];
        }

        return array_map(fn (array $group): array => [
            'start' => $group[0], 'end' => $group[1], 'label' => $group[2]['label'],
            'source' => $group[2]['source'], 'score' => $group[2]['score'], 'model' => $group[2]['model'],
        ], $groups);
    }

    /**
     * @param  array{start: int, end: int, source: string, order: int}  $span
     * @return array{int, int, int}
     */
    private static function rank(array $span): array
    {
        return [str_starts_with($span['source'], 'rule:') ? 1 : 0, $span['end'] - $span['start'], -$span['order']];
    }

    /**
     * @param  list<array{start: int, end: int, label: string}>  $spans
     */
    private static function rebuild(string $text, array $spans): string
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
     * What a failure of the client means: `busy` (no job was made), `transient` (the bridge
     * could not be reached or answered in time), `slow` (the local wait ran out), `lost` (the
     * job is gone), `refused` (the bridge refused the texts), or `down`: anything else, which
     * says nothing about the texts (its own fault, a refused token or header, a setting, or
     * something else answering at its address).
     */
    private static function kindOf(BridgeException $e, bool $submitting): string
    {
        return match (true) {
            $e->errorCode === 'transport_error' => 'transient',
            $e->errorCode === 'wait_timeout' => 'slow',
            $e->errorCode !== 'http_error' => 'down',
            in_array($e->httpStatus, [429, 503], true) => 'busy',
            $e->httpStatus === 408 => 'transient',
            $e->httpStatus === 404 => $submitting ? 'down' : 'lost',
            in_array($e->httpStatus, [400, 413], true) && $submitting => 'refused',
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

        if ($this->clock->now() + $ms / 1000 + self::MARGIN >= $deadline) {
            return false;
        }

        $this->clock->sleep($ms);

        return true;
    }
}
