<?php

namespace App\Masking;

use App\Models\ImportRow;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * A row's submissions as its own columns keep them: `mask_attempts` for the numbers, `mask_jobs`
 * for its batches. A batch in flight is one `batch:job id`; a batch done is
 * `batch:done:texts:model`, with the model the bridge named, and one
 * `batch:text:start:end:LABEL:source:score` per span: offsets and codes, never text. Every write goes through the processor, under the import's locks.
 *
 * @phpstan-import-type Span from Submissions
 * @phpstan-import-type Checkpoint from Submissions
 */
final class RowSubmissions implements Submissions
{
    // An empty column, as a row that is no longer pending keeps it.
    public const string NONE = '{}';

    // Each entry as the column's constraint takes it; anything else is not read.
    private const string JOB = '/\A([0-9]{1,6}:[0-9a-f]{16}):((?:[a-z0-9][a-z0-9-]{0,15}-)?[a-f0-9]{32})\z/';

    private const string DONE = '/\A([0-9]{1,6}:[0-9a-f]{16}):done:([0-9]{1,2}):([A-Za-z0-9._:\/+-]{1,255})\z/';

    private const string SPAN = '/\A([0-9]{1,6}:[0-9a-f]{16}):([0-9]{1,2}):([0-9]{1,5}):([0-9]{1,5}):([A-Z][A-Z0-9_]{0,31}):(rule:[a-z][a-z0-9_]{0,63}|model:[A-Z][A-Z0-9_]{0,31}):([0-9](?:\.[0-9]{1,17})?(?:e-[0-9]{1,3})?)\z/';

    /** @var array<string, string|Checkpoint> */
    private array $batches;

    /**
     * @param  Closure(Closure(ImportRow): mixed): mixed  $onRow  runs a change on the pending row under the import's locks; null when the row may no longer be written
     * @param  string  $saved  the row's `mask_jobs` as PostgreSQL gives it
     */
    public function __construct(private readonly Closure $onRow, string $saved)
    {
        $this->batches = self::decode($saved);
    }

    // The column with every job taken out and the answers kept: for a job that ended, in the transaction that charges the row for it.
    public static function withoutJobs(string $saved): string
    {
        return self::encode(array_filter(self::decode($saved), is_array(...)));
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

    public function job(string $batch): ?string
    {
        $saved = $this->batches[$batch] ?? null;

        return is_string($saved) ? $saved : null;
    }

    public function accepted(string $batch, string $jobId): void
    {
        $this->put($batch, $jobId);
    }

    public function drop(string $batch): void
    {
        $this->put($batch, null);
    }

    public function done(string $batch, string $model, array $spans): void
    {
        // A row's checkpoints carry one model's name: one of another name goes in the same statement.
        $change = function (array $saved) use ($batch, $model, $spans): array {
            $saved = array_filter($saved, fn (string|array $value): bool => is_string($value) || $value['model'] === $model);
            $saved[$batch] = ['model' => $model, 'spans' => $spans];

            return $saved;
        };

        $this->batches = $change($this->batches);
        $this->write($change);
    }

    public function answer(string $batch): ?array
    {
        $saved = $this->batches[$batch] ?? null;

        return is_array($saved) ? $saved : null;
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

    /**
     * @param  string|Checkpoint|null  $value  a job, an answer, or nothing
     */
    private function put(string $batch, string|array|null $value): void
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
     * @param  Closure(array<string, string|Checkpoint>): array<string, string|Checkpoint>  $change
     */
    private function write(Closure $change): void
    {
        ($this->onRow)(function (ImportRow $row) use ($change): bool {
            $row->update(['mask_jobs' => self::encode($change(self::decode($row->mask_jobs)))]);

            return true;
        });
    }

    /**
     * @param  array<string, string|Checkpoint>  $batches
     */
    private static function encode(array $batches): string
    {
        $entries = [];

        foreach ($batches as $batch => $saved) {
            if (is_string($saved)) {
                $entries[] = "{$batch}:{$saved}";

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
     * @return array<string, string|Checkpoint>
     */
    private static function decode(string $saved): array
    {
        $jobs = [];
        $counts = [];
        $models = [];
        $spans = [];

        foreach (explode(',', trim($saved, '{}')) as $entry) {
            if (preg_match(self::JOB, $entry, $m) === 1) {
                $jobs[$m[1]] = $m[2];
            } elseif (preg_match(self::DONE, $entry, $m) === 1) {
                $counts[$m[1]] = (int) $m[2];
                $models[$m[1]] = $m[3];
            } elseif (preg_match(self::SPAN, $entry, $m) === 1) {
                $spans[$m[1]][(int) $m[2]][] = ['start' => (int) $m[3], 'end' => (int) $m[4], 'label' => $m[5], 'source' => $m[6], 'score' => (float) $m[7]];
            }
        }

        $batches = $jobs;

        foreach ($counts as $batch => $count) {
            if ($count < 1 || isset($jobs[$batch]) || array_any(array_keys($spans[$batch] ?? []), fn (int $index): bool => $index >= $count)) {
                // Not an answer this class wrote: the batch is sent again.
                unset($batches[$batch]);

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

        return $batches;
    }
}
