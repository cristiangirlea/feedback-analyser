<?php

namespace App\Masking;

use App\Models\ImportRow;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * A row's submissions as its own columns keep them: `mask_attempts` for the numbers, `mask_jobs`
 * for its segments. A segment in flight is one `segment:job id:texts:offset:job's texts`; a
 * segment done is `segment:done:texts:model`, with the model the bridge named, and one
 * `segment:text:start:end:LABEL:source:score` per span: offsets and codes, never text. The entry
 * `alone` says the row's texts go in jobs of their own. Every write goes through the processor, under the import's locks.
 *
 * @phpstan-import-type Span from Submissions
 * @phpstan-import-type Checkpoint from Submissions
 * @phpstan-import-type Flight from Submissions
 */
final class RowSubmissions implements Submissions
{
    // An empty column, as a row that is no longer pending keeps it.
    public const string NONE = '{}';

    // Each entry as the column's constraint takes it; anything else is not read.
    private const string JOB = '/\A([0-9]{1,6}:[0-9a-f]{16}):((?:[a-z0-9][a-z0-9-]{0,15}-)?[a-f0-9]{32}):([0-9]{1,2}):([0-9]{1,2}):([0-9]{1,2})\z/';

    private const string DONE = '/\A([0-9]{1,6}:[0-9a-f]{16}):done:([0-9]{1,2}):([A-Za-z0-9._:\/+-]{1,255})\z/';

    private const string SEGMENT = '/\A([0-9]{1,6}:[0-9a-f]{16}):/';

    private const string ALONE = 'alone';

    private const string SPAN = '/\A([0-9]{1,6}:[0-9a-f]{16}):([0-9]{1,2}):([0-9]{1,5}):([0-9]{1,5}):([A-Z][A-Z0-9_]{0,31}):(rule:[a-z][a-z0-9_]{0,63}|model:[A-Z][A-Z0-9_]{0,31}):([0-9](?:\.[0-9]{1,17})?(?:e-[0-9]{1,3})?)\z/';

    /** @var array<string, Flight|Checkpoint> */
    private array $batches;

    private bool $alone;

    // Whether the row's outcome is written, and its segments no longer held here.
    private bool $settled = false;

    /**
     * @param  Closure(Closure(ImportRow): mixed): mixed  $onRow  runs a change on the pending row under the import's locks; null when the row may no longer be written
     * @param  string  $saved  the row's `mask_jobs` as PostgreSQL gives it
     */
    public function __construct(private readonly Closure $onRow, string $saved)
    {
        [$this->batches, $this->alone] = self::decode($saved);
    }

    // The column with every job taken out and the answers kept: for a job that ended, in the transaction that charges the row for it.
    public static function withoutJobs(string $saved): string
    {
        [$batches, $alone] = self::decode($saved);

        return self::encode(array_filter($batches, fn (array $value): bool => ! isset($value['job'])), $alone);
    }

    /**
     * Every change that ends a row's masking, or its import, goes through here: what is no longer
     * pending keeps no checkpoint, in the same statement as the change.
     *
     * @param  ImportRow|Builder<ImportRow>  $rows
     * @param  array<string, mixed>  $changes
     */
    public static function end(ImportRow|Builder $rows, array $changes = []): void
    {
        $rows->update($changes + ['mask_jobs' => self::NONE]);
    }

    public function next(): ?int
    {
        $number = ($this->onRow)(function (ImportRow $row): int {
            $row->update(['mask_attempts' => $row->mask_attempts + 1]);

            return $row->mask_attempts;
        });

        return is_int($number) ? $number : null;
    }

    public function saved(): array
    {
        if ($this->settled) {
            throw new LogicException('A settled row keeps no segments here: a later run reads them from its column.');
        }

        return $this->batches;
    }

    public function accepted(string $segment, string $jobId, int $count, int $offset, int $total): void
    {
        $this->put($segment, ['job' => $jobId, 'count' => $count, 'offset' => $offset, 'total' => $total]);
    }

    public function drop(string $batch): void
    {
        $this->put($batch, null);
    }

    public function alone(): bool
    {
        return $this->alone;
    }

    public function goAlone(string $segment): void
    {
        unset($this->batches[$segment]);
        $this->alone = true;
        $this->write(function (array $saved) use ($segment): array {
            unset($saved[$segment]);

            return $saved;
        }, true);
    }

    public function endAlone(): void
    {
        if ($this->alone) {
            $this->alone = false;
            $this->write(fn (array $saved): array => $saved, false);
        }
    }

    public function done(string $batch, string $model, array $spans): void
    {
        // A row's checkpoints carry one model's name: one of another name goes in the same statement.
        $change = function (array $saved) use ($batch, $model, $spans): array {
            $saved = array_filter($saved, fn (array $value): bool => isset($value['job']) || $value['model'] === $model);
            $saved[$batch] = ['model' => $model, 'spans' => $spans];

            return $saved;
        };

        $this->batches = $change($this->batches);
        $this->write($change);
    }

    public function keep(array $batches): void
    {
        $kept = array_flip($batches);

        if (array_diff_key($this->batches, $kept) === []) {
            return;
        }

        $this->batches = array_intersect_key($this->batches, $kept);
        $this->write(fn (array $saved): array => array_intersect_key($saved, $kept));
    }

    public function settled(): void
    {
        // The column keeps what a later run restores; a batch of long rows must not hold every settled row's spans.
        [$this->batches, $this->settled] = [[], true];
    }

    /**
     * @param  Flight|Checkpoint|null  $value  a job, an answer, or nothing
     */
    private function put(string $batch, ?array $value): void
    {
        if ($value === null) {
            unset($this->batches[$batch]);
        } else {
            $this->batches[$batch] = $value;
        }

        $this->write(function (array $saved) use ($batch, $value): array {
            if ($value === null) {
                unset($saved[$batch]);
            } else {
                $saved[$batch] = $value;
            }

            return $saved;
        });
    }

    /**
     * @param  Closure(array<string, Flight|Checkpoint>): array<string, Flight|Checkpoint>  $change
     * @param  bool|null  $alone  the row's texts go alone from now on, or no longer; null keeps what the column says
     */
    private function write(Closure $change, ?bool $alone = null): void
    {
        ($this->onRow)(function (ImportRow $row) use ($change, $alone): bool {
            [$batches, $saved] = self::decode($row->mask_jobs);
            $row->update(['mask_jobs' => self::encode($change($batches), $alone ?? $saved)]);

            return true;
        });
    }

    /**
     * @param  array<string, Flight|Checkpoint>  $batches
     */
    private static function encode(array $batches, bool $alone): string
    {
        $entries = $alone ? [self::ALONE] : [];

        foreach ($batches as $batch => $saved) {
            if (isset($saved['job'])) {
                $entries[] = "{$batch}:{$saved['job']}:{$saved['count']}:{$saved['offset']}:{$saved['total']}";

                continue;
            }

            foreach ($saved['spans'] as $index => $spans) {
                foreach ($spans as $span) {
                    // The shortest form that reads back as the same number; abs() keeps a negative zero out.
                    $score = json_encode(abs($span['score']), JSON_THROW_ON_ERROR);
                    $entries[] = "{$batch}:{$index}:{$span['start']}:{$span['end']}:{$span['label']}:{$span['source']}:{$score}";
                }
            }

            $entries[] = "{$batch}:done:".count($saved['spans']).":{$saved['model']}";
        }

        // Entries are digits, letters, codes and the marks of a model's name: none needs quoting in an array literal.
        return '{'.implode(',', $entries).'}';
    }

    /**
     * The column's segments, and whether the row's texts go alone. A segment with any record that
     * does not read, or that disagrees with its others, is left out whole and sent again, never
     * rebuilt from fewer spans; a record that names no segment leaves every segment out.
     *
     * @return array{array<string, Flight|Checkpoint>, bool}
     */
    private static function decode(string $saved): array
    {
        $jobs = [];
        $counts = [];
        $models = [];
        $spans = [];
        $bad = [];
        $alone = false;

        foreach (explode(',', trim($saved, '{}')) as $entry) {
            if ($entry === '') {
                continue;
            }

            if ($entry === self::ALONE) {
                $alone = true;
            } elseif (preg_match(self::JOB, $entry, $m) === 1) {
                $bad[$m[1]] = ($bad[$m[1]] ?? false) || isset($jobs[$m[1]]);
                $jobs[$m[1]] = ['job' => $m[2], 'count' => (int) $m[3], 'offset' => (int) $m[4], 'total' => (int) $m[5]];
            } elseif (preg_match(self::DONE, $entry, $m) === 1) {
                $bad[$m[1]] = ($bad[$m[1]] ?? false) || isset($counts[$m[1]]);
                $counts[$m[1]] = (int) $m[2];
                $models[$m[1]] = $m[3];
            } elseif (preg_match(self::SPAN, $entry, $m) === 1) {
                $spans[$m[1]][(int) $m[2]][] = ['start' => (int) $m[3], 'end' => (int) $m[4], 'label' => $m[5], 'source' => $m[6], 'score' => (float) $m[7]];
            } elseif (preg_match(self::SEGMENT, $entry, $m) === 1) {
                $bad[$m[1]] = true;
            } else {
                return [[], $alone];
            }
        }

        $batches = [];

        foreach ($jobs as $batch => $job) {
            // A job and an answer, or spans, for one segment: not what this class wrote.
            if (! $bad[$batch] && ! isset($counts[$batch]) && ! isset($spans[$batch])) {
                $batches[$batch] = $job;
            }
        }

        foreach ($counts as $batch => $count) {
            if ($bad[$batch] || $count < 1 || isset($jobs[$batch]) || array_any(array_keys($spans[$batch] ?? []), fn (int $index): bool => $index >= $count)) {
                // Not an answer this class wrote: the batch is sent again.
                continue;
            }

            $texts = [];

            for ($index = 0; $index < $count; $index++) {
                $list = $spans[$batch][$index] ?? [];
                usort($list, fn (array $a, array $b): int => $a['start'] <=> $b['start']);
                $texts[] = array_map(fn (array $span): array => $span + ['model' => $models[$batch]], $list);
            }

            $batches[$batch] = ['model' => $models[$batch], 'spans' => $texts];
        }

        return [$batches, $alone];
    }
}
