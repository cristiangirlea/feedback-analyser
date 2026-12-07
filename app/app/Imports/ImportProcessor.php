<?php

namespace App\Imports;

use App\Enums\ImportStatus;
use App\Enums\RowStatus;
use App\Models\Comment;
use App\Models\Import;
use App\Models\ImportRow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * The work of the import job. A run goes on at the byte of the file where the last one
 * stopped and writes a row per record, in batches. A batch is one transaction that first
 * checks, under the locks, that nobody else has written since: so a run that crashed is taken
 * up where it stopped, and a second worker on the same import stops at its first batch. The
 * imports of one source are read one at a time. Nothing of a row's content is written, logged
 * or thrown.
 */
final readonly class ImportProcessor
{
    public const string DONE = 'done';

    // The time for one run is used up; the job hands over to another run.
    public const string MORE = 'more';

    // Import-level failures, as codes for the report.
    public const string TOO_MANY_BAD_ROWS = 'too_many_bad_rows';

    public const string TOO_MANY_ROWS = 'too_many_rows';

    public const string JOB_FAILED = 'job_failed';

    public function __construct(private ImportFile $file, private ImportLifecycle $lifecycle) {}

    /**
     * @param  float  $deadline  the clock time, in seconds, after which the run hands over
     */
    public function run(int $importId, float $deadline): string
    {
        $claimed = $this->begin($importId);

        if ($claimed === null) {
            return self::DONE;
        }

        // The place in the file and the highest line written, as they were at one moment under the lock.
        [$import, $from, $through] = $claimed;
        $batchSize = max(1, Config::integer('imports.batch_rows'));
        // A file read from its start counts its twins itself; a later run asks the rows already written.
        $keys = new DedupKeys($import->workspace_id, $import->source_id, $through === 0 ? null : fn (array $asked): array => ImportRow::query()
            ->where('import_id', $import->id)
            ->whereIn('dedup_key', $asked)
            ->pluck('dedup_key')
            ->all());
        $batch = [];

        try {
            foreach ($this->file->mapped($import, $from) as $row) {
                $batch[] = $row;

                if (count($batch) < $batchSize) {
                    continue;
                }

                if (! $this->write($import, $keys, $batch, $from, $through)) {
                    return self::DONE;
                }

                $from = $row->next;
                $through = $row->line;
                $batch = [];

                if (microtime(true) >= $deadline) {
                    return self::MORE;
                }
            }
        } catch (UploadUnavailable $e) {
            $this->lifecycle->fail($import->id, $e->reason);

            return self::DONE;
        }

        $this->write($import, $keys, $batch, $from, $through, last: true);

        return self::DONE;
    }

    // After the job failed for good: the import says so, and its upload waits for the clean-up.
    public function fail(int $importId, string $reason): void
    {
        $this->lifecycle->fail($importId, $reason);
    }

    /**
     * The import, marked as running, with the place in its file and the highest line written,
     * all read in one transaction under its lock; or null when there is nothing for this run to
     * do. It is gone or has ended, or it is not its turn: the imports of a source are read in
     * the order they were started, and the one that ends wakes the next.
     *
     * @return array{Import, array{int, int}, int}|null
     */
    private function begin(int $importId): ?array
    {
        return DB::transaction(function () use ($importId): ?array {
            $import = $this->lifecycle->lock($importId);

            if ($import === null || ! in_array($import->status, [ImportStatus::Queued, ImportStatus::Running], true)) {
                return null;
            }

            // A job that arrives before its import's turn leaves it queued; it is queued again when the turn comes.
            if ($import->status === ImportStatus::Queued && ! $this->lifecycle->isNext($import)) {
                return null;
            }

            $import->update(['status' => ImportStatus::Running]);

            return [
                $import,
                [$import->resume_offset, $import->resume_line],
                (int) ImportRow::query()->where('import_id', $import->id)->max('line_number'),
            ];
        });
    }

    /**
     * One batch in one transaction. False when the import is gone, has ended, or another attempt
     * has moved it on since this run read its place: nothing is written then, and the run ends
     * quietly. Both the place in the file and the highest line must be the ones this run started
     * the batch from; either alone could pair an old place with new rows.
     *
     * @param  list<MappedRow>  $batch
     * @param  array{int, int}  $from
     */
    private function write(Import $import, DedupKeys $keys, array $batch, array $from, int $through, bool $last = false): bool
    {
        return DB::transaction(function () use ($import, $keys, $batch, $from, $through, $last): bool {
            $current = $this->lifecycle->lock($import->id);

            if ($current === null || $current->status !== ImportStatus::Running) {
                return false;
            }

            if ([$current->resume_offset, $current->resume_line] !== $from) {
                return false;
            }

            if ((int) ImportRow::query()->where('import_id', $current->id)->max('line_number') !== $through) {
                return false;
            }

            $maxRows = Config::integer('imports.max_rows');
            $room = max(0, $maxRows - ImportRow::query()->where('import_id', $current->id)->count());
            $tooMany = count($batch) > $room;
            $batch = array_slice($batch, 0, $room);
            $rowKeys = $keys->forBatch($batch);
            $known = $this->knownKeys(array_values(array_filter($rowKeys)));

            foreach ($batch as $index => $row) {
                $key = $rowKeys[$index];
                $status = match (true) {
                    $key === null => RowStatus::Quarantined,
                    isset($known[$key]) => RowStatus::Duplicate,
                    default => RowStatus::Pending,
                };

                if ($key !== null) {
                    $known[$key] = true;
                }

                ImportRow::query()->create([
                    'import_id' => $current->id,
                    'line_number' => $row->line,
                    'dedup_key' => $key,
                    'status' => $status,
                    'reason' => $row->problem,
                ]);
            }

            $counts = self::counts($current->id);
            $place = $batch === [] ? [] : ['resume_offset' => end($batch)->next[0], 'resume_line' => end($batch)->next[1]];
            $current->update($counts + $place);

            if ($tooMany) {
                $this->lifecycle->end($current, ImportStatus::Failed, self::TOO_MANY_ROWS);

                return false;
            }

            // The share is of the whole file. Before its end the import stops only when no
            // number of good rows still to come, up to the most a file may have, could bring
            // the share back under the threshold.
            $share = Config::float('imports.failure_share');
            $mostlyBad = self::overShare($counts['rows_rejected'], $last ? $counts['rows_read'] : $maxRows, $share);

            if ($mostlyBad) {
                $this->lifecycle->end($current, ImportStatus::Failed, self::TOO_MANY_BAD_ROWS);

                return false;
            }

            if ($last) {
                $pending = ImportRow::query()->where('import_id', $current->id)->where('status', RowStatus::Pending)->exists();
                $this->lifecycle->end($current, $pending ? ImportStatus::Parsed : ImportStatus::Finished);
            }

            return true;
        });
    }

    /**
     * The keys of the batch that a stored comment already carries, or a row that can still
     * become one: pending or stored, in an import that did not fail. Imports of one source are
     * read one at a time, so no import that could still fail holds such a row.
     *
     * @param  list<string>  $keys
     * @return array<string, true>
     */
    private function knownKeys(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $inRows = ImportRow::query()
            ->whereIn('dedup_key', $keys)
            ->whereIn('status', [RowStatus::Pending, RowStatus::Stored])
            ->whereIn('import_id', Import::query()->select('id')->where('status', '!=', ImportStatus::Failed))
            ->pluck('dedup_key')
            ->all();
        $inComments = Comment::query()->whereIn('dedup_key', $keys)->pluck('dedup_key')->all();

        return array_fill_keys([...$inRows, ...$inComments], true);
    }

    /**
     * Whether so many bad rows are more than the share of so many rows. Compared in whole
     * numbers, the share taken to a millionth: a product of fractions can fall a hair short of
     * the number it stands for, and a file exactly at the threshold would then fail.
     */
    public static function overShare(int $bad, int $of, float $share): bool
    {
        return $bad * 1_000_000 > (int) round($share * 1_000_000) * $of;
    }

    /**
     * The four counts of an import, taken from its rows.
     *
     * @return array{rows_read: int, rows_new: int, rows_duplicate: int, rows_rejected: int}
     */
    public static function counts(int $importId): array
    {
        $count = fn (RowStatus ...$statuses): int => ImportRow::query()
            ->where('import_id', $importId)
            ->when($statuses !== [], fn (Builder $query) => $query->whereIn('status', $statuses))
            ->count();

        return [
            'rows_read' => $count(),
            'rows_new' => $count(RowStatus::Pending, RowStatus::Stored),
            'rows_duplicate' => $count(RowStatus::Duplicate),
            'rows_rejected' => $count(RowStatus::Quarantined),
        ];
    }
}
