<?php

namespace App\Masking;

use App\Enums\RowReason;
use Closure;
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
 * Masks rows through the bridge's `redact` task: each row's comment, cut into pieces when it is
 * longer than the bridge takes, a window around every cut inside a sentence, and its extra texts
 * (label values, the external id). The texts of several rows go in row order into jobs of up to
 * `MASK_TEXTS_PER_JOB` texts. A job that carried several texts and failed gives no row an outcome:
 * each of its rows sends its texts still to answer again one to a job, as `MASK_TEXTS_PER_JOB=1`
 * would, and gets its outcome from them; the row's submissions keep that until it is answered.
 * Every exception of the bridge's client is caught here and becomes an outcome with a code:
 * nothing of the text leaves this class but to the bridge. README.md, "Masking", has the retry rules.
 *
 * @phpstan-import-type Span from Submissions
 *
 * @phpstan-type Item array{text: string, offset: int, order: int, cut: int|null, extra: string|null}
 * @phpstan-type Answer array{string, list<Span>}
 * @phpstan-type Segment array{start: int, count: int, answer: list<Answer>|null, model: string|null}
 * @phpstan-type Part array{row: int, start: int, count: int, name: string}
 * @phpstan-type Settings array{entities: list<string>, min_score: float, timeout: int, limit: int, per_job: int}
 */
final class Masker
{
    // Leaves the worker this much of a run, in seconds, after the last wait.
    private const float MARGIN = 1.0;

    // White space as the bridge strips it (Unicode spaces, separators and the C0 and C1 ones), which PHP's trim() does not.
    private const string BLANK = '[\s\p{Z}\x{1C}-\x{1F}\x{85}]';

    /** @var list<MaskRow> */
    private array $rows = [];

    /** @var array<int, list<Item>> */
    private array $items = [];

    /** @var array<int, array<string, Segment>> each row's segments, by name */
    private array $segments = [];

    /** @var array<int, MaskOutcome> the outcome a row has before all its texts are answered */
    private array $outcomes = [];

    /** @var array<int, string> the model the bridge named in a row's newest answer of this run */
    private array $reported = [];

    /** @var array<int, true> the rows a failed job of several texts carried: their texts go one to a job */
    private array $alone = [];

    /** @var Settings */
    private array $settings;

    private Client $client;

    private float $deadline;

    /** @var Closure(Closure(): void): void */
    private Closure $together;

    public function __construct(private readonly Container $container, private readonly MaskingClock $clock) {}

    /**
     * One row alone: its outcome, or what stopped the work before it had one.
     *
     * @param  array<string, string>  $extras  short texts stored beside the comment, by name
     * @param  string  $key  printable ASCII naming this row, the same on every run
     * @param  string  $model  the identity of the model files the bridge loads, as the app reads it before it submits
     * @param  Submissions  $submissions  the row's submission numbers and the jobs the bridge accepted for it
     * @param  float  $deadline  clock time in seconds by which every wait has ended
     */
    public function mask(string $text, array $extras, string $key, string $model, Submissions $submissions, float $deadline): MaskOutcome
    {
        $outcome = MaskOutcome::later();
        $stop = $this->maskRows([new MaskRow($text, $extras, $key, $model, $submissions)], PHP_FLOAT_MAX, $deadline, function (int $index, MaskOutcome $settled) use (&$outcome): bool {
            $outcome = $settled;

            return true;
        });

        return $stop ?? $outcome;
    }

    /**
     * Masks the rows, in their order, and gives each row's outcome (masked, quarantined or faulted)
     * to `$settle` in that order, once every earlier row has had its own. Returns what stopped the
     * work before every row had an outcome (paused, later, interrupted), or null.
     *
     * @param  list<MaskRow>  $rows
     * @param  float  $until  clock time after which no row is prepared and no new job is sent; a run that reaches it while it prepares still sends the jobs of the rows it prepared
     * @param  float  $deadline  clock time in seconds by which every wait has ended
     * @param  Closure(int, MaskOutcome): bool  $settle  false ends the work at once
     * @param  (Closure(Closure(): void): void)|null  $together  runs writes to several rows' submissions as one
     */
    public function maskRows(array $rows, float $until, float $deadline, Closure $settle, ?Closure $together = null): ?MaskOutcome
    {
        $settings = self::settings();
        $client = $settings === null ? null : $this->client();

        if ($settings === null || $client === null) {
            return MaskOutcome::paused(MaskOutcome::BRIDGE_NOT_CONFIGURED, Config::integer('masking.pause_seconds'));
        }

        [$this->settings, $this->client, $this->deadline, $this->rows] = [$settings, $client, $deadline, $rows];
        $this->together = $together ?? fn (Closure $write) => $write();
        [$this->items, $this->segments, $this->outcomes, $this->reported, $this->alone] = [[], [], [], [], []];

        try {
            return $this->work($until, $settle);
        } finally {
            [$this->rows, $this->items, $this->segments, $this->outcomes, $this->reported, $this->alone] = [[], [], [], [], [], []];
        }
    }

    /**
     * @param  Closure(int, MaskOutcome): bool  $settle
     */
    private function work(float $until, Closure $settle): ?MaskOutcome
    {
        // The jobs saved by an earlier run, each with the segments it carries.
        $flights = [];

        // Whether the rows were cut short at the time to send: the rest wait for the next run.
        $cut = false;

        foreach ($this->rows as $index => $row) {
            if ($index > 0 && $this->clock->now() >= $until) {
                $this->rows = array_slice($this->rows, 0, $index);
                $cut = true;

                break;
            }

            // One to a row: a splitter keeps the boundaries of the text it last read.
            $splitter = $this->container->make(SentenceSplitter::class, ['limit' => $this->settings['limit']]);

            try {
                $pieces = $splitter->split($row->text);
            } catch (UnsplittableText) {
                $this->items[$index] = [];
                $this->segments[$index] = [];
                $this->outcomes[$index] = MaskOutcome::quarantined(RowReason::MaskGraphemeTooLong);

                continue;
            }

            $this->items[$index] = self::texts($row->text, $pieces, $splitter, $row->extras);

            foreach ($this->restore($index) as $flight) {
                $flights[$flight['job']][] = $flight;
            }
        }

        foreach ($flights as $job => $parts) {
            if (! self::agree($parts)) {
                // Entries that disagree about their job are not what this class wrote: those texts are sent again.
                ($this->together)(function () use ($parts): void {
                    foreach ($parts as $part) {
                        unset($this->segments[$part['row']][$part['name']]);
                        $this->rows[$part['row']]->submissions->drop($part['name']);
                    }
                });

                continue;
            }

            $total = $parts[0]['total'];
            $answer = $this->job(null, $this->rows[$parts[0]['row']], $job, $parts, $total);

            if ($answer === null) {
                // Gone at the bridge: its texts are sent again with the others.
                foreach ($parts as $part) {
                    unset($this->segments[$part['row']][$part['name']]);
                }

                continue;
            }

            $stop = $this->answered($parts, $total, $answer);

            if ($stop !== null) {
                return $stop;
            }
        }

        $head = 0;
        // A run whose time to send passed while it prepared still sends what it prepared, within its waits, so every run moves a row on.
        $late = $cut || $this->clock->now() >= $until;

        // Each job comes from what is still unsent: a row with an outcome sends no more, and is written before the next job, which starts at a later row.
        while (true) {
            $job = self::jobs($this->unsent(), $this->items, $this->settings['limit'], $this->settings['per_job'])[0] ?? null;

            // Every row before this job's first has all its texts answered.
            for (; $head < ($job === null ? count($this->rows) : $job[0]['row']); $head++) {
                $stop = $this->settle($head, $settle);

                if ($stop !== false) {
                    return $stop === true ? null : $stop;
                }
            }

            if ($job === null) {
                return $cut ? MaskOutcome::later() : null;
            }

            if (! $late && $this->clock->now() >= $until) {
                return MaskOutcome::later();
            }

            $stop = $this->send($job);

            if ($stop !== null) {
                return $stop;
            }
        }
    }

    /**
     * Whether the saved entries that name one job agree: one total, within the client's limit, and
     * slices that lie within it and do not overlap.
     *
     * @param  non-empty-list<array{offset: int, count: int, total: int}>  $parts
     */
    private static function agree(array $parts): bool
    {
        $total = $parts[0]['total'];
        usort($parts, fn (array $a, array $b): int => $a['offset'] <=> $b['offset']);
        $end = 0;

        foreach ($parts as $part) {
            if ($part['total'] !== $total || $part['count'] < 1 || $part['offset'] < $end || $total < $part['offset'] + $part['count']) {
                return false;
            }

            $end = $part['offset'] + $part['count'];
        }

        return $total <= Client::MAX_TEXTS;
    }

    /**
     * The row's saved segments that still fit its texts, the settings and the model files: the
     * answers are restored, and the jobs in flight returned by job id. Every other is forgotten.
     *
     * @return list<array{job: string, row: int, start: int, count: int, name: string, offset: int, total: int}>
     */
    private function restore(int $index): array
    {
        $row = $this->rows[$index];
        $items = $this->items[$index];
        $this->segments[$index] = [];
        $covered = [];

        if ($row->submissions->alone()) {
            $this->alone[$index] = true;
        }
        $flights = [];

        foreach ($row->submissions->saved() as $name => $saved) {
            $start = (int) strstr($name, ':', true);
            $count = isset($saved['job']) ? $saved['count'] : count($saved['spans']);
            $texts = array_column(array_slice($items, $start, $count), 'text');
            $range = range($start, $start + max(1, $count) - 1);

            if ($count < 1 || count($texts) !== $count || $this->name($index, $start, $count) !== $name || array_intersect($range, $covered) !== []) {
                continue;
            }

            if (isset($saved['job'])) {
                if ($saved['total'] < $saved['offset'] + $count || $saved['total'] > Client::MAX_TEXTS) {
                    continue;
                }

                $flights[] = ['job' => $saved['job'], 'row' => $index, 'start' => $start, 'count' => $count, 'name' => $name, 'offset' => $saved['offset'], 'total' => $saved['total']];
                $this->segments[$index][$name] = ['start' => $start, 'count' => $count, 'answer' => null, 'model' => null];
            } else {
                $answer = self::restored($saved['spans'], $texts);

                if ($answer === null) {
                    continue;
                }

                $this->segments[$index][$name] = ['start' => $start, 'count' => $count, 'answer' => $answer, 'model' => $saved['model']];
            }

            $covered = [...$covered, ...$range];
        }

        // Work done under other settings or model files, or for other texts, is never read again.
        $row->submissions->keep(array_keys($this->segments[$index]));

        return $flights;
    }

    /**
     * Every text that no segment holds of the rows still open whose texts may share a job, in row
     * order: what goes to new jobs of several rows.
     *
     * @return list<array{int, int}> row and text
     */
    private function unsent(): array
    {
        $unsent = [];

        foreach ($this->items as $row => $items) {
            if (! isset($this->outcomes[$row]) && ! isset($this->alone[$row])) {
                foreach ($this->missing($row) as $text) {
                    $unsent[] = [$row, $text];
                }
            }
        }

        return $unsent;
    }

    /**
     * The row's texts that no segment holds.
     *
     * @return list<int>
     */
    private function missing(int $row): array
    {
        $held = [];

        foreach ($this->segments[$row] as $segment) {
            $held = [...$held, ...range($segment['start'], $segment['start'] + $segment['count'] - 1)];
        }

        return array_values(array_diff(array_keys($this->items[$row]), $held));
    }

    /**
     * Gives the row its outcome, once each of its texts is answered by the model the bridge named
     * last: the texts of a row that a failed job of several texts carried go to the bridge one to a
     * job, and texts answered by another name in jobs of this row alone, first. False when the work goes on, true when
     * `$settle` ended it, or what stopped it.
     *
     * @param  Closure(int, MaskOutcome): bool  $settle
     */
    private function settle(int $row, Closure $settle): MaskOutcome|bool
    {
        while (! isset($this->outcomes[$row])) {
            $missing = $this->missing($row);

            if ($missing !== []) {
                // One job at a time, built from what is still out: a failed job of several texts sends the rest alone.
                $perJob = isset($this->alone[$row]) ? 1 : $this->settings['per_job'];
                $stop = $this->send(self::jobs(array_map(fn (int $text): array => [$row, $text], $missing), $this->items, $this->settings['limit'], $perJob)[0]);

                if ($stop !== null) {
                    return $stop;
                }

                continue;
            }

            // Saving an answer of a new name removed the row's checkpoints of other names: those texts are sent again.
            $reported = $this->reported[$row] ?? null;
            $stale = array_filter($this->segments[$row], fn (array $segment): bool => $reported !== null && $segment['model'] !== $reported);

            if ($stale !== []) {
                $this->segments[$row] = array_diff_key($this->segments[$row], $stale);

                continue;
            }

            $this->outcomes[$row] = $this->outcome($row);
        }

        return $settle($row, $this->outcomes[$row]) ? false : true;
    }

    // The masked row, from the answers of its segments.
    private function outcome(int $row): MaskOutcome
    {
        $text = $this->rows[$row]->text;
        $extras = $this->rows[$row]->extras;
        $spans = [];
        $windowSpans = [];
        $found = [];

        foreach ($this->segments[$row] as $segment) {
            foreach ($segment['answer'] ?? [] as $position => [$masked, $itemSpans]) {
                $item = $this->items[$row][$segment['start'] + $position];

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

    /**
     * Sends one new job and takes in its answer. Null when the work goes on, or what stopped it.
     *
     * @param  list<array{row: int, start: int, count: int}>  $job
     */
    private function send(array $job): ?MaskOutcome
    {
        $texts = [];
        $parts = [];

        foreach ($job as $segment) {
            $parts[] = $segment + ['name' => $this->name($segment['row'], $segment['start'], $segment['count']), 'offset' => count($texts)];
            $texts = [...$texts, ...array_column(array_slice($this->items[$segment['row']], $segment['start'], $segment['count']), 'text')];
        }

        foreach ($parts as $part) {
            $this->segments[$part['row']][$part['name']] = ['start' => $part['start'], 'count' => $part['count'], 'answer' => null, 'model' => null];
        }

        $answer = $this->job($texts, $this->rows[$parts[0]['row']], null, $parts, count($texts));

        return $this->answered($parts, count($texts), $answer ?? MaskOutcome::later());
    }

    /**
     * Takes in what became of a job: each segment's checked answer is saved, all in one write. A
     * job of one text that failed gives its row its outcome; one of several texts gives none, and
     * its segments are forgotten, in the write that has their rows send their texts one to a job
     * from then on. A slice that fails the checks counts as that alone. Null when the work goes
     * on, or what stopped it.
     *
     * @param  non-empty-list<array{row: int, start: int, count: int, name: string, offset: int}>  $parts
     */
    private function answered(array $parts, int $total, Job|MaskOutcome $answer): ?MaskOutcome
    {
        if ($answer instanceof MaskOutcome && in_array($answer->kind, [MaskOutcome::PAUSED, MaskOutcome::LATER, MaskOutcome::INTERRUPTED], true)) {
            return $answer;
        }

        // A job of several texts, of one row or more: a text that fails only beside others must not decide the row.
        $shared = $total > 1;
        $done = [];
        $failed = [];

        foreach ($parts as $part) {
            $texts = array_column(array_slice($this->items[$part['row']], $part['start'], $part['count']), 'text');
            $read = $answer instanceof Job ? self::read($answer, $part['offset'], $texts, $total) : $answer;

            if ($read instanceof MaskOutcome) {
                if ($shared) {
                    unset($this->segments[$part['row']][$part['name']]);
                    $this->alone[$part['row']] = true;
                    $failed[] = $part;
                } else {
                    $this->outcomes[$part['row']] ??= $read;
                }

                continue;
            }

            $this->segments[$part['row']][$part['name']]['answer'] = $read['texts'];
            $this->segments[$part['row']][$part['name']]['model'] = $this->reported[$part['row']] = $read['model'];
            $done[] = [$part, $read];
        }

        // Checked: later steps and runs rebuild the segments from their spans and never ask the bridge again.
        ($this->together)(function () use ($done, $failed): void {
            foreach ($done as [$part, $read]) {
                $submissions = $this->rows[$part['row']]->submissions;
                $submissions->done($part['name'], $read['model'], array_column($read['texts'], 1));

                if (isset($this->alone[$part['row']]) && $this->answeredAll($part['row'])) {
                    $submissions->endAlone();
                }
            }

            foreach ($failed as $part) {
                $this->rows[$part['row']]->submissions->goAlone($part['name']);
            }
        });

        return null;
    }

    // Whether every text of the row has its answer.
    private function answeredAll(int $row): bool
    {
        return $this->missing($row) === [] && array_all($this->segments[$row], fn (array $segment): bool => $segment['answer'] !== null);
    }

    /**
     * The name of a segment of the row: where it starts, and a fingerprint of the row's key, the
     * model files, every setting that changes a text's answer (the split limit moves the cuts), the
     * start and the length of each text, never the text, so a saved job or answer is only read for
     * the texts and the model it was made for.
     */
    private function name(int $row, int $start, int $count): string
    {
        $lengths = array_map(fn (array $item): int => mb_strlen($item['text'], 'UTF-8'), array_slice($this->items[$row], $start, $count));
        $settings = $this->settings;

        return $start.':'.substr(hash('sha256', json_encode([$this->rows[$row]->key, $this->rows[$row]->model, $settings['entities'], $settings['min_score'], $settings['limit'], $settings['timeout'], $start, $lengths], JSON_THROW_ON_ERROR)), 0, 16);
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
     * @return Settings|null
     */
    private static function settings(): ?array
    {
        $entities = Config::array('masking.entities');
        $minScore = Config::float('masking.min_score');
        $timeout = Config::integer('masking.task_timeout_ms');
        $limit = min(Config::integer('masking.max_text_chars'), Client::MAX_TEXT_CHARACTERS);
        $perJob = Config::get('masking.texts_per_job');

        if (! array_is_list($entities) || array_diff($entities, ['PER', 'ORG', 'LOC']) !== [] || count(array_unique($entities)) !== count($entities)
            || ! is_finite($minScore) || $minScore < 0 || $minScore > 1
            // The wait allows two seconds past the bridge's deadline, within the client's 300000.
            || $timeout < 100 || $timeout > 298000
            || $limit < 1
            || ! is_int($perJob) || $perJob < 1 || $perJob > Client::MAX_TEXTS) {
            return null;
        }

        /** @var list<string> $entities */
        return [
            'entities' => $entities,
            'min_score' => $minScore,
            'timeout' => $timeout,
            'limit' => $limit,
            'per_job' => $perJob,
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
        $cuts = [];

        foreach ($pieces as [$offset, $piece, $boundary]) {
            $parts[] = [$offset, 0, $piece, null];

            if (! $boundary) {
                $cuts[] = $offset + mb_strlen($piece, 'UTF-8');
            }
        }

        foreach ($splitter->windows($text, $cuts) as $index => [$start, $window]) {
            $parts[] = [$start, 1, $window, $cuts[$index]];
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
     * The texts, in the order given, in jobs of at most the limit in code points (a longer text
     * alone) and `$perJob` texts; each job as its segments, runs of one row's texts in a row.
     *
     * @param  list<array{int, int}>  $texts  row and text
     * @param  array<int, list<Item>>  $items
     * @return list<non-empty-list<array{row: int, start: int, count: int}>>
     */
    private static function jobs(array $texts, array $items, int $limit, int $perJob): array
    {
        $jobs = [];
        $current = [];
        $size = 0;
        $count = 0;

        foreach ($texts as [$row, $index]) {
            $length = mb_strlen($items[$row][$index]['text'], 'UTF-8');

            if ($current !== [] && ($size + $length > $limit || $count >= $perJob)) {
                $jobs[] = $current;
                $current = [];
                $size = 0;
                $count = 0;
            }

            $last = count($current) - 1;

            if ($last >= 0 && $current[$last]['row'] === $row && $current[$last]['start'] + $current[$last]['count'] === $index) {
                $current[$last]['count']++;
            } else {
                $current[] = ['row' => $row, 'start' => $index, 'count' => 1];
            }

            $size += $length;
            $count++;
        }

        if ($current !== []) {
            $jobs[] = $current;
        }

        return $jobs;
    }

    /**
     * A segment's saved answer applied to its texts again, as read() would give it; null when it
     * does not fit the texts, and the segment goes to the bridge again.
     *
     * @param  list<list<Span>>  $saved
     * @param  list<string>  $texts
     * @return list<Answer>|null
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
                    || $span['score'] < 0 || $span['score'] > 1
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
    private function fits(int $requestTimeout): bool
    {
        return (int) floor(($this->deadline - self::MARGIN - $this->clock->now()) * 1000) >= $requestTimeout + 100;
    }

    /**
     * One job of the bridge for the given texts, retried as README.md says. A job the bridge
     * accepted before, in this run or an earlier one, is read again; only texts with no live job
     * are submitted, under a number of the first row's never used before, so the bridge never
     * meets a key twice, even one whose job it lost. The job is saved, as soon as the bridge
     * accepts it, for every segment it carries, in one write.
     *
     * @param  list<string>|null  $texts  the job's texts; null for a job saved by an earlier run, which is only read
     * @param  MaskRow  $lead  the row whose numbers name the job
     * @param  non-empty-list<array{row: int, start: int, count: int, name: string, offset: int}>  $parts
     * @return Job|MaskOutcome|null the job that succeeded, what ended it, or null when a saved job is gone
     */
    private function job(?array $texts, MaskRow $lead, ?string $id, array $parts, int $total): Job|MaskOutcome|null
    {
        $retries = max(0, Config::integer('masking.retries'));
        $requestTimeout = self::requestTimeout();
        $settings = $this->settings;
        $transient = 0;
        $lost = 0;
        $job = null;
        $dropped = fn () => ($this->together)(function () use ($parts): void {
            foreach ($parts as $part) {
                $this->rows[$part['row']]->submissions->drop($part['name']);
            }
        });

        while (true) {
            if ($id === null) {
                if ($texts === null || ! $this->fits($requestTimeout)) {
                    return MaskOutcome::later();
                }

                $number = $lead->submissions->next();

                // Saving the number may have waited on a lock: the request must still fit.
                if ($number === null || ! $this->fits($requestTimeout)) {
                    return MaskOutcome::later();
                }

                try {
                    $job = $this->client->submitRedactBatch($texts, $settings['entities'], $settings['min_score'], $settings['timeout'], "{$lead->key}-a{$number}");
                } catch (BridgeException $e) {
                    $kind = self::kindOf($e, submitting: true);

                    if ($kind === 'transient' || $kind === 'busy') {
                        $stop = $this->retryOrStop($kind, $e->retryAfterSeconds, $transient, $retries);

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
                ($this->together)(function () use ($parts, $id, $total): void {
                    foreach ($parts as $part) {
                        $this->rows[$part['row']]->submissions->accepted($part['name'], $id, $part['count'], $part['offset'], $total);
                    }
                });
            }

            while ($job === null || ! $job->isTerminal()) {
                $budget = (int) floor(($this->deadline - self::MARGIN - $this->clock->now()) * 1000);
                $cappedByRun = $budget < $settings['timeout'] + 2000;

                if ($budget < 1) {
                    return MaskOutcome::later();
                }

                try {
                    $job = $this->client->wait($id, min($budget, $settings['timeout'] + 2000));
                } catch (BridgeException $e) {
                    $kind = self::kindOf($e, submitting: false);

                    // The job is gone, as after a restart that kept nothing: a new submission, and a pause once that keeps happening.
                    if ($kind === 'lost') {
                        $dropped();
                        [$id, $job] = [null, null];

                        // A job of an earlier run that the bridge no longer has says nothing about this run's bridge.
                        if ($texts === null) {
                            return null;
                        }

                        if (++$lost > $retries) {
                            return MaskOutcome::paused(MaskOutcome::BRIDGE_UNAVAILABLE, Config::integer('masking.pause_seconds'));
                        }

                        continue 2;
                    }

                    // The run's time ran out, not the bridge's: the next run reads the same job.
                    if ($kind === 'slow' && $cappedByRun) {
                        return MaskOutcome::later();
                    }

                    if ($kind === 'transient' || $kind === 'busy' || $kind === 'slow') {
                        $stop = $this->retryOrStop($kind, $e->retryAfterSeconds, $transient, $retries);

                        if ($stop === null) {
                            continue;
                        }

                        return $stop;
                    }

                    return MaskOutcome::paused(MaskOutcome::BRIDGE_UNAVAILABLE, Config::integer('masking.pause_seconds'));
                }
            }

            if ($job->status === 'succeeded') {
                return $job;
            }

            $outcome = self::ending($job);

            // One charged to a row, or quarantining it, is forgotten in the transaction that records that.
            if ($outcome->kind === MaskOutcome::INTERRUPTED) {
                $dropped();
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
     * A successful answer's slice for one segment, held to the segment's texts: the answer holds a
     * result for each of the job's texts, each of the segment's spans fit, and its masked text is
     * the original with each span replaced by its label.
     *
     * @param  int  $offset  where the segment's first text is among the job's
     * @param  list<string>  $texts  the segment's texts
     * @param  int  $total  the job's texts
     * @return array{model: string, texts: list<Answer>}|MaskOutcome
     */
    private static function read(Job $job, int $offset, array $texts, int $total): array|MaskOutcome
    {
        $entries = $job->result['results'] ?? null;

        if (! is_array($entries) || ! array_is_list($entries) || count($entries) !== $total) {
            return MaskOutcome::quarantined(RowReason::MaskInvalidAnswer);
        }

        try {
            $slice = Job::fromArray(['result' => ['model' => $job->result['model'] ?? null, 'results' => array_slice($entries, $offset, count($texts))]] + $job->toArray());
            $batch = RedactBatchResult::fromJob($slice, $texts);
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
    private function retryOrStop(string $kind, ?int $retryAfter, int &$transient, int $retries): ?MaskOutcome
    {
        $retryAfter = $kind === 'busy' ? $retryAfter : null;

        if (++$transient > $retries || ($retryAfter !== null && $retryAfter * 1000 > Config::integer('masking.retry_max_ms'))) {
            return MaskOutcome::paused(
                $kind === 'busy' ? MaskOutcome::BRIDGE_BUSY : MaskOutcome::BRIDGE_UNREACHABLE,
                max(1, min(300, $retryAfter ?? Config::integer('masking.pause_seconds'))),
            );
        }

        return $this->backOff($transient, $retryAfter) ? null : MaskOutcome::later();
    }

    // Waits before a retry: doubling from the base, or what the bridge asked for. False when that would pass the deadline.
    private function backOff(int $try, ?int $retryAfter): bool
    {
        $base = max(1, Config::integer('masking.retry_base_ms'));
        $ms = min(Config::integer('masking.retry_max_ms'), $base * (2 ** max(0, $try - 1)));

        if ($retryAfter !== null) {
            $ms = max($ms, $retryAfter * 1000);
        }

        if ($this->clock->now() + $ms / 1000 + self::MARGIN >= $this->deadline) {
            return false;
        }

        $this->clock->sleep($ms);

        return true;
    }
}
