<?php

namespace App\Masking;

use App\Models\ImportRow;
use Closure;

/**
 * A row's submissions as its own columns keep them: `mask_attempts` for the numbers, `mask_jobs`
 * for the accepted jobs, one `batch:job id` each. Every write goes through the processor, under
 * the import's locks.
 */
final class RowSubmissions implements Submissions
{
    // One entry as the column's constraint takes it; anything else is not read.
    private const string ENTRY = '/\A([0-9]{1,6}:[0-9a-f]{16}):((?:[a-z0-9][a-z0-9-]{0,15}-)?[a-f0-9]{32})\z/';

    /** @var array<string, string> */
    private array $jobs;

    /**
     * @param  Closure(Closure(ImportRow): mixed): mixed  $onRow  runs a change on the pending row under the import's locks; null when the row may no longer be written
     * @param  string  $saved  the row's `mask_jobs` as PostgreSQL gives it
     */
    public function __construct(private readonly Closure $onRow, string $saved)
    {
        $this->jobs = self::decode($saved);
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
        return $this->jobs[$batch] ?? null;
    }

    public function accepted(string $batch, string $jobId): void
    {
        $this->jobs[$batch] = $jobId;
        $this->write(fn (array $jobs): array => [$batch => $jobId] + $jobs);
    }

    public function drop(string $batch): void
    {
        unset($this->jobs[$batch]);
        $this->write(function (array $jobs) use ($batch): array {
            unset($jobs[$batch]);

            return $jobs;
        });
    }

    /**
     * @param  Closure(array<string, string>): array<string, string>  $change
     */
    private function write(Closure $change): void
    {
        ($this->onRow)(function (ImportRow $row) use ($change): bool {
            $entries = [];

            foreach ($change(self::decode($row->mask_jobs)) as $batch => $id) {
                $entries[] = "{$batch}:{$id}";
            }

            // Entries are digits, hex, colons and hyphens: none needs quoting in an array literal.
            $row->update(['mask_jobs' => '{'.implode(',', $entries).'}']);

            return true;
        });
    }

    /**
     * @return array<string, string>
     */
    private static function decode(string $saved): array
    {
        $jobs = [];

        foreach (explode(',', trim($saved, '{}')) as $entry) {
            if (preg_match(self::ENTRY, $entry, $m) === 1) {
                $jobs[$m[1]] = $m[2];
            }
        }

        return $jobs;
    }
}
