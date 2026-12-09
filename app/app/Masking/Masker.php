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

    public function __construct(private readonly Container $container, private readonly MaskingClock $clock) {}

    /**
     * @param  array<string, string>  $extras  short texts stored beside the comment, by name
     * @param  string  $key  printable ASCII naming this row, the same on every run
     * @param  string  $model  the identity of the model files the bridge loads, as the app reads it before it submits
     * @param  Submissions  $submissions  the row's submission numbers and the jobs the bridge accepted for it
     * @param  float  $deadline  clock time in seconds by which every wait has ended
     */
    public function mask(string $text, array $extras, string $key, string $model, Submissions $submissions, float $deadline): MaskOutcome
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

        $batches = self::jobs($texts, $settings['limit']);
        $names = array_map(fn (int $index, array $job): string => $index.':'.self::fingerprint(array_column($job, 'text'), $key, $model, $settings), array_keys($batches), $batches);
        // Work done under other settings or model files, or for other texts, is never read again.
        $submissions->keep($names);
        $answers = [];
        // The model each answer names, and the one the bridge answered with last.
        $models = [];
        $reported = null;

        foreach ($batches as $index => $job) {
            $jobTexts = array_column($job, 'text');
            $saved = $submissions->answer($names[$index]);
            $restored = $saved === null ? null : self::restored($saved['spans'], $jobTexts);

            if ($restored !== null) {
                $answers[$index] = $restored;
                $models[$index] = $saved['model'];

                continue;
            }

            $answer = $this->job($client, $jobTexts, $key, $submissions, $names[$index], $deadline, $settings);

            if ($answer instanceof MaskOutcome) {
                return $answer;
            }

            $answers[$index] = $answer['texts'];
            $models[$index] = $reported = $answer['model'];
        }

        // Saving an answer of a new name removed the checkpoints read before it: those batches are sent again.
        while ($reported !== null && ($index = array_search(true, array_map(fn (string $by): bool => $by !== $reported, $models), true)) !== false) {
            $answer = $this->job($client, array_column($batches[$index], 'text'), $key, $submissions, $names[$index], $deadline, $settings);

            if ($answer instanceof MaskOutcome) {
                return $answer;
            }

            $answers[$index] = $answer['texts'];
            $models[$index] = $reported = $answer['model'];
        }

        foreach ($batches as $index => $job) {
            foreach ($job as $position => $item) {
                [$masked, $itemSpans] = $answers[$index][$position];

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

        [$maskedText, $placed] = self::place($text, $merged);

        return MaskOutcome::masked($maskedText, $placed, $extrasOut);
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
     * wrong setting pauses every import rather than quarantining its rows.
     *
     * @return array{entities: list<string>, min_score: float, timeout: int, limit: int}|null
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
     * What names a batch beside its place in the row: the row's key, the model files, every
     * setting (the split limit moves the cuts) and the length of each text, never the text, so a
     * saved job or answer is only read for the texts and the model it was made for.
     *
     * @param  list<string>  $texts
     * @param  array{entities: list<string>, min_score: float, timeout: int, limit: int}  $settings
     */
    private static function fingerprint(array $texts, string $key, string $model, array $settings): string
    {
        $lengths = array_map(fn (string $text): int => mb_strlen($text, 'UTF-8'), $texts);

        return substr(hash('sha256', json_encode([$key, $model, $settings['entities'], $settings['min_score'], $settings['limit'], $settings['timeout'], $lengths], JSON_THROW_ON_ERROR)), 0, 16);
    }

    /**
     * A batch's saved answer applied to its texts again, as read() would give it; null when there
     * is none, or it does not fit the texts, and the batch goes to the bridge.
     *
     * @param  list<list<array{start: int, end: int, label: string, source: string, score: float, model: string}>>  $saved
     * @param  list<string>  $texts
     * @return list<array{string, list<array{start: int, end: int, label: string, source: string, score: float, model: string}>}>|null
     */
    private static function restored(array $saved, array $texts): ?array
    {
        if (count($saved) !== count($texts)) {
            return null;
        }

        $answers = [];

        foreach ($texts as $index => $text) {
            $length = mb_strlen($text, 'UTF-8');
            $cursor = 0;

            foreach ($saved[$index] as $span) {
                if ($span['start'] < $cursor || $span['start'] >= $span['end'] || $span['end'] > $length
                    || (str_starts_with($span['source'], 'model:') && $span['model'] === '')) {
                    return null;
                }

                $cursor = $span['end'];
            }

            $answers[] = [self::rebuild($text, $saved[$index]), $saved[$index]];
        }

        return $answers;
    }

    /**
     * Whether one submission, which may take the whole request timeout, still ends inside the run.
     *
     * @phpstan-impure
     */
    private function fits(float $deadline, int $requestTimeout): bool
    {
        return (int) floor(($deadline - self::MARGIN - $this->clock->now()) * 1000) >= $requestTimeout + 100;
    }

    /**
     * One job of the bridge for the given texts, retried as README.md says. A job the bridge
     * accepted for the batch before, in this run or an earlier one, is read again; only a batch
     * with no live job is submitted, under a number of the row's never used before, so the bridge
     * never meets a key twice, even one whose job it lost. A checked answer is saved for the batch
     * with the model the bridge named.
     *
     * @param  list<string>  $texts
     * @param  array{entities: list<string>, min_score: float, timeout: int, limit: int}  $settings
     * @return array{model: string, texts: list<array{string, list<array{start: int, end: int, label: string, source: string, score: float, model: string}>}>}|MaskOutcome
     */
    private function job(Client $client, array $texts, string $key, Submissions $submissions, string $batch, float $deadline, array $settings): array|MaskOutcome
    {
        $retries = max(0, Config::integer('masking.retries'));
        $requestTimeout = self::requestTimeout();
        $transient = 0;
        $lost = 0;
        $id = $submissions->job($batch);
        // A job of an earlier run that the bridge no longer has says nothing about this run's bridge.
        $earlier = $id !== null;
        $job = null;

        while (true) {
            if ($id === null) {
                if (! $this->fits($deadline, $requestTimeout)) {
                    return MaskOutcome::later();
                }

                $number = $submissions->next();

                // Saving the number may have waited on a lock: the request must still fit.
                if ($number === null || ! $this->fits($deadline, $requestTimeout)) {
                    return MaskOutcome::later();
                }

                try {
                    $job = $client->submitRedactBatch($texts, $settings['entities'], $settings['min_score'], $settings['timeout'], "{$key}-a{$number}");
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

                $id = $job->id;
                $submissions->accepted($batch, $id);
            }

            while ($job === null || ! $job->isTerminal()) {
                $budget = (int) floor(($deadline - self::MARGIN - $this->clock->now()) * 1000);
                $cappedByRun = $budget < $settings['timeout'] + 2000;

                if ($budget < 1) {
                    return MaskOutcome::later();
                }

                try {
                    $job = $client->wait($id, min($budget, $settings['timeout'] + 2000));
                } catch (BridgeException $e) {
                    $kind = self::kindOf($e, submitting: false);

                    // The job is gone, as after a restart that kept nothing: a new submission, and a pause once that keeps happening.
                    if ($kind === 'lost') {
                        $submissions->drop($batch);
                        [$id, $job] = [null, null];

                        if (! $earlier && ++$lost > $retries) {
                            return MaskOutcome::paused(MaskOutcome::BRIDGE_UNAVAILABLE, Config::integer('masking.pause_seconds'));
                        }

                        $earlier = false;

                        continue 2;
                    }

                    // The run's time ran out, not the bridge's: the next run reads the same job.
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
                $answers = self::read($job, $texts);

                // Checked: later steps and runs rebuild the batch from its spans and never ask the bridge again.
                if (is_array($answers)) {
                    $submissions->done($batch, $answers['model'], array_column($answers['texts'], 1));
                }

                return $answers;
            }

            $outcome = self::ending($job);

            // One charged to the row, or quarantining it, is forgotten in the transaction that records that.
            if ($outcome->kind === MaskOutcome::INTERRUPTED) {
                $submissions->drop($batch);
            }

            return $outcome;
        }
    }

    /**
     * For a job that did not succeed. Its deadline or a crash of its worker may come from the
     * text, so they count against the row; a restart, a worker that never started or a cancelled
     * job says nothing about it and pauses the import; any other failure of the task is the text's.
     */
    private static function ending(Job $job): MaskOutcome
    {
        $code = is_string($job->error['code'] ?? null) ? $job->error['code'] : '';

        return match (true) {
            $job->status === 'timed_out', $code === 'deadline_exceeded' => MaskOutcome::faulted(RowReason::MaskTimedOut),
            $code === 'worker_crashed' => MaskOutcome::faulted(RowReason::MaskFailed),
            $job->status === 'cancelled', in_array($code, ['service_restarted', 'worker_start_failed'], true) => MaskOutcome::interrupted(Config::integer('masking.pause_seconds')),
            default => MaskOutcome::quarantined(RowReason::MaskFailed),
        };
    }

    /**
     * A successful answer, held to the texts it is for: each one's spans fit, and its masked text
     * is the original with each span replaced by its label.
     *
     * @param  list<string>  $texts
     * @return array{model: string, texts: list<array{string, list<array{start: int, end: int, label: string, source: string, score: float, model: string}>}>}|MaskOutcome
     */
    private static function read(Job $job, array $texts): array|MaskOutcome
    {
        try {
            $batch = RedactBatchResult::fromJob($job, $texts);
        } catch (BridgeException) {
            return MaskOutcome::quarantined(RowReason::MaskInvalidAnswer);
        }

        // \z, not $: a value ending in a line break is no code. No @: an address is not a model's name, and the row keeps the name.
        if (preg_match('/\A[A-Za-z0-9._:\/+-]{1,255}\z/', $batch->model) !== 1) {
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

        return ['model' => $batch->model, 'texts' => $answers];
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
     * The masked text and each span with where its label lands in it, in code points, end excluded.
     *
     * @param  list<array{start: int, end: int, label: string, source: string, score: float, model: string}>  $spans
     * @return array{string, list<array{start: int, end: int, label: string, source: string, score: float, model: string, masked_start: int, masked_end: int}>}
     */
    private static function place(string $text, array $spans): array
    {
        $masked = '';
        $length = 0;
        $cursor = 0;
        $placed = [];

        foreach ($spans as $span) {
            $before = mb_substr($text, $cursor, $span['start'] - $cursor, 'UTF-8');
            $label = '['.$span['label'].']';
            $start = $length + mb_strlen($before, 'UTF-8');
            $length = $start + mb_strlen($label, 'UTF-8');
            $masked .= $before.$label;
            $placed[] = $span + ['masked_start' => $start, 'masked_end' => $length];
            $cursor = $span['end'];
        }

        return [$masked.mb_substr($text, $cursor, null, 'UTF-8'), $placed];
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
     * After a busy, unreachable or slow bridge: null to try again after the wait,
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
