<?php

namespace App\Masking;

use App\Enums\ImportStatus;
use App\Enums\RowReason;
use App\Enums\RowStatus;
use App\Imports\ImportFile;
use App\Imports\ImportLifecycle;
use App\Imports\ImportProcessor;
use App\Imports\MappedRow;
use App\Imports\UploadUnavailable;
use App\Models\Comment;
use App\Models\Import;
use App\Models\ImportRow;
use App\Models\MaskSpan;
use App\Models\RegisteredModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The work of the masking job for one parsed import. A run reads a batch of pending rows from
 * the upload by line number, masks each row's texts through the bridge, and stores each answer
 * as a comment with its spans, in one transaction with the row's new status. A row the bridge
 * refuses or answers wrongly is quarantined with a code. A row whose jobs keep ending without an
 * answer is never judged here: it holds the import until a person skips or resumes it. When no
 * row is pending the import is finished and its upload deleted. Nothing of a row's text is
 * written anywhere but, masked, to `comments`.
 */
final readonly class MaskingProcessor
{
    public const string DONE = 'done';

    // The run's time is up with rows still pending; the next run goes on at once.
    public const string MORE = 'more';

    // The bridge is out of reach, full or failing; the next run waits.
    public const string PAUSED = 'paused';

    // The extra text that holds the external id; a label's is its name after this prefix.
    private const string EXTERNAL_ID = 'external_id';

    private const string LABEL = 'label:';

    public function __construct(private ImportFile $file, private ImportLifecycle $lifecycle, private Masker $masker, private MaskingLease $lease, private MaskingClock $clock) {}

    /**
     * One run under the import's lease. A run that finds a pause in force or another run's lease
     * touches nothing and ends at once, to be queued again for when that is over: a run killed at
     * its timeout leaves its lease behind until then. A run whose lease passed to another while it
     * worked writes nothing more and ends; the other queues what comes next. A run that fails on
     * the job's last attempt fails the import while it still holds the lease.
     *
     * @param  float  $until  clock time after which no new row is started
     * @param  float  $deadline  clock time by which every wait for the bridge has ended
     * @param  bool  $lastAttempt  whether the queue gives up on the job when this run fails
     * @return array{string, int} the outcome, and for a pause the seconds to wait
     */
    public function run(int $importId, float $until, float $deadline, bool $lastAttempt = false): array
    {
        $import = Import::query()->find($importId);

        if ($import === null || $import->status !== ImportStatus::Parsed) {
            return [self::DONE, 0];
        }

        $token = $this->lease->take($import->id);

        if ($token === null) {
            $wait = $this->lease->waitFor($import->id);

            return $wait > 0 ? [self::PAUSED, $wait] : [self::DONE, 0];
        }

        try {
            return $this->work($import, $token, $until, $deadline);
        } catch (LeaseLost) {
            return [self::DONE, 0];
        } catch (Throwable $e) {
            if ($lastAttempt) {
                $this->failOwned($import->id, $token);
            }

            throw $e;
        } finally {
            $this->lease->release($import->id, $token);
        }
    }

    // The queue's own failure hook runs without the lease, so the run records its last failure itself.
    private function failOwned(int $importId, string $token): void
    {
        try {
            $this->lifecycle->fail($importId, ImportProcessor::JOB_FAILED, $token);
        } catch (LeaseLost) {
            // Another run holds the import now and goes on from where this one stopped.
        }
    }

    /**
     * @return array{string, int}
     */
    private function work(Import $import, string $token, float $until, float $deadline): array
    {
        // Read again now that the run holds the lease: a hold the run before wrote counts.
        $import->refresh();

        if ($import->status !== ImportStatus::Parsed) {
            return [self::DONE, 0];
        }

        // A held import waits for a person; only the end of its hold is this run's to write.
        if ($import->isHeld()) {
            $this->failIfHoldRanOut($import->id, $token);

            return [self::DONE, 0];
        }

        $moved = false;

        // Rows whose jobs ended without an answer come last, the least recently tried first, so one never holds the others back.
        $pending = self::unblocked(ImportRow::query()->where('import_id', $import->id)->where('status', RowStatus::Pending))
            ->orderByRaw('mask_fault_at asc nulls first')
            ->orderBy('line_number')
            ->limit(max(1, Config::integer('masking.batch_rows')))
            ->get(['id', 'line_number', 'dedup_key', 'mask_faults', 'mask_attempts', 'mask_retry_from']);

        if ($pending->isEmpty()) {
            if ($this->lifecycle->finishWhenMasked($import->id, $token)) {
                return [self::DONE, 0];
            }

            return $this->waitForEarlier($import->id, $token);
        }

        $provenance = ModelProvenance::redact();

        if ($provenance === null) {
            return $this->stop($import, $token, MaskOutcome::paused(MaskOutcome::PROVENANCE_MISSING, Config::integer('masking.pause_seconds')), false);
        }

        try {
            $rows = $this->file->rows($import, $pending->map(fn (ImportRow $row): int => $row->line_number)->values()->all());
        } catch (UploadUnavailable $e) {
            $this->lifecycle->fail($import->id, $e->reason, $token);

            return [self::DONE, 0];
        }

        $stored = 0;
        $faulted = false;
        $stop = null;
        $retries = max(0, Config::integer('masking.retries'));

        foreach ($pending as $row) {
            if ($this->clock->now() >= $until) {
                $stop = MaskOutcome::later();
                break;
            }

            $mapped = $rows[$row->line_number] ?? null;

            if ($mapped === null) {
                // The file no longer reads this line as a good row; there is nothing to mask.
                $moved = $this->quarantine($import->id, $token, $row->id, RowReason::MalformedRow) || $moved;

                continue;
            }

            // A comment of its key was stored meanwhile, perhaps by the earlier import it waited for: nothing to send.
            if (Comment::query()->where('dedup_key', $row->dedup_key)->exists()) {
                $moved = $this->duplicate($import->id, $token, $row->id) || $moved;

                continue;
            }

            $outcome = $this->masker->mask($mapped->text, self::extras($mapped), self::keyOf($row), $row->mask_attempts, $deadline);

            if ($outcome->kind === MaskOutcome::MASKED) {
                if ($this->store($import, $token, $row->id, $mapped, $outcome, $provenance)) {
                    $moved = true;
                    $stored++;
                }
            } elseif ($outcome->kind === MaskOutcome::QUARANTINED) {
                $moved = $this->quarantine($import->id, $token, $row->id, $outcome->reason ?? RowReason::MaskFailed) || $moved;
            } elseif ($outcome->kind === MaskOutcome::FAULTED) {
                // Past the retries a person decides: the import is held, and no run does row work until then.
                if ($row->mask_faults + 1 - $row->mask_retry_from > $retries) {
                    $this->hold($import->id, $token, $row, $outcome->reason ?? RowReason::MaskFailed);

                    return [self::DONE, 0];
                }

                // Left pending, counted, for a later run under the next key.
                $this->fault($import->id, $token, $row->id);
                $faulted = true;
            } elseif ($outcome->kind === MaskOutcome::INTERRUPTED) {
                // Not the row's fault: it is not charged, its next job gets a new key, and the import waits.
                $this->fault($import->id, $token, $row->id, charged: false);
                $stop = MaskOutcome::paused(MaskOutcome::BRIDGE_INTERRUPTED, $outcome->delaySeconds);
                break;
            } else {
                $stop = $outcome;
                break;
            }
        }

        if ($this->lifecycle->finishWhenMasked($import->id, $token)) {
            return [self::DONE, 0];
        }

        if ($stop === null) {
            if (! ImportRow::query()->where('import_id', $import->id)->where('status', RowStatus::Pending)->exists()) {
                return [self::DONE, 0];
            }

            // Jobs ended without an answer and no row was masked: the bridge, not a text, is the likelier fault.
            $stop = $faulted && $stored === 0
                ? MaskOutcome::paused(MaskOutcome::BRIDGE_FAILING, Config::integer('masking.pause_seconds'))
                : MaskOutcome::later();
        }

        return $this->stop($import, $token, $stop, $moved);
    }

    /**
     * The end of a run that leaves rows pending. One that moved nothing counts toward the stall
     * rule: an import that has not moved for the hours an upload is kept after a failure fails,
     * decided under its lock, so a row another run stored meanwhile counts.
     *
     * @return array{string, int}
     */
    private function stop(Import $import, string $token, MaskOutcome $outcome, bool $moved): array
    {
        $since = now()->utc()->subHours(Config::integer('imports.failed_upload_hours'));
        // The timestamp only moves forward: one that was fresh when the run began still is, and needs no lock.
        $mayHaveStalled = $import->updated_at === null || $import->updated_at->lte($since);

        if (! $moved && $mayHaveStalled && $this->lifecycle->failIfStalled($import->id, $since, $token)) {
            return [self::DONE, 0];
        }

        if ($outcome->kind !== MaskOutcome::PAUSED) {
            return [self::MORE, 0];
        }

        DB::transaction(function () use ($import, $token, $outcome): void {
            $current = $this->lifecycle->lock($import->id);

            if ($current === null) {
                throw new LeaseLost;
            }

            $this->lease->pause($current, $token, $outcome->delaySeconds);
        });
        Log::warning('Masking paused.', ['import' => $import->id, 'reason' => $outcome->pauseReason, 'seconds' => $outcome->delaySeconds]);

        return [self::PAUSED, $outcome->delaySeconds];
    }

    /**
     * The row's texts besides the comment that are stored: its label values and its external id.
     *
     * @return array<string, string>
     */
    private static function extras(MappedRow $mapped): array
    {
        $extras = [];

        foreach ($mapped->labels as $name => $value) {
            $extras[self::LABEL.$name] = $value;
        }

        if ($mapped->externalId !== null) {
            $extras[self::EXTERNAL_ID] = $mapped->externalId;
        }

        return $extras;
    }

    // The idempotency key of a row at the bridge: its id and part of its keyed hash, so a reused id never meets an old job.
    private static function keyOf(ImportRow $row): string
    {
        return 'fa-mask-'.$row->id.'-'.substr((string) $row->dedup_key, 0, 16);
    }

    // The end of a hold nobody acted on, written under the lease.
    private function failIfHoldRanOut(int $importId, string $token): void
    {
        DB::transaction(function () use ($importId, $token): void {
            $current = $this->locked($importId, $token);

            if ($current !== null) {
                $this->lifecycle->failIfHoldRanOut($current);
            }
        });
    }

    // A row past the retries: its fault is counted, it stays pending, and the import is held for a person, by line and reason.
    private function hold(int $importId, string $token, ImportRow $pending, RowReason $reason): void
    {
        $held = DB::transaction(function () use ($importId, $token, $pending, $reason): bool {
            $current = $this->locked($importId, $token);
            $row = $current === null ? null : ImportRow::query()->lockForUpdate()->find($pending->id);

            if (! self::writable($current) || $row === null || $row->status !== RowStatus::Pending) {
                return false;
            }

            $row->update(['mask_faults' => $row->mask_faults + 1, 'mask_attempts' => $row->mask_attempts + 1, 'mask_fault_at' => now()->utc()->format('Y-m-d H:i:s.u')]);
            // A new id for each hold: an action sent for an earlier one is refused.
            $current->update(['mask_hold_id' => (string) Str::uuid(), 'mask_held_line' => $row->line_number, 'mask_held_reason' => $reason->value, 'mask_held_at' => now()->utc()]);

            return true;
        });

        if ($held) {
            Log::warning('Masking held for a person.', ['import' => $importId, 'line' => $pending->line_number, 'reason' => $reason->value]);
        }
    }

    // A job of the row that ended without an answer: the row stays pending, its next job has a new key, and it counts toward the retries when charged.
    private function fault(int $importId, string $token, int $rowId, bool $charged = true): void
    {
        DB::transaction(function () use ($importId, $token, $rowId, $charged): void {
            $current = $this->locked($importId, $token);
            $row = $current === null ? null : ImportRow::query()->lockForUpdate()->find($rowId);

            if (! self::writable($current) || $row === null || $row->status !== RowStatus::Pending) {
                return;
            }

            $row->update(['mask_attempts' => $row->mask_attempts + 1] + ($charged
                ? ['mask_faults' => $row->mask_faults + 1, 'mask_fault_at' => now()->utc()->format('Y-m-d H:i:s.u')]
                : []));
        });
    }

    /**
     * The pending rows that may be masked now: not one whose key a pending row of an earlier
     * import that has not failed carries. That row decides what this one is: a duplicate once it
     * is stored, a row like any other once it is quarantined or its import fails.
     *
     * @param  Builder<ImportRow>  $rows
     * @return Builder<ImportRow>
     */
    public static function unblocked(Builder $rows): Builder
    {
        return $rows->whereNotExists(fn (QueryBuilder $earlier) => $earlier->selectRaw('1')
            ->from('import_rows as earlier')
            ->join('imports as other', 'other.id', '=', 'earlier.import_id')
            ->whereColumn('earlier.workspace_id', 'import_rows.workspace_id')
            ->whereColumn('earlier.dedup_key', 'import_rows.dedup_key')
            ->whereColumn('earlier.id', '<', 'import_rows.id')
            ->where('earlier.status', RowStatus::Pending->value)
            ->where('other.status', '!=', ImportStatus::Failed->value));
    }

    /**
     * Every pending row left waits for an earlier import's row: a pause, and the import counts as
     * moving, so the stall rule leaves it and its upload alone until that import's own end.
     *
     * @return array{string, int}
     */
    private function waitForEarlier(int $importId, string $token): array
    {
        $seconds = Config::integer('masking.pause_seconds');

        $waits = DB::transaction(function () use ($importId, $token, $seconds): bool {
            $current = $this->locked($importId, $token);

            if (! self::writable($current)) {
                return false;
            }

            $current->touch();
            $this->lease->pause($current, $token, $seconds);

            return true;
        });

        return $waits ? [self::PAUSED, $seconds] : [self::DONE, 0];
    }

    // A row whose key a comment carries now, marked a duplicate under the import's locks. True when it was.
    private function duplicate(int $importId, string $token, int $rowId): bool
    {
        return DB::transaction(function () use ($importId, $token, $rowId): bool {
            $current = $this->locked($importId, $token);
            $row = $current === null ? null : ImportRow::query()->lockForUpdate()->find($rowId);

            if (! self::writable($current) || $row === null || $row->status !== RowStatus::Pending) {
                return false;
            }

            return $this->markDuplicateIfStored($current, $row);
        });
    }

    // Under the locks: a comment of the row's key from elsewhere makes this one a copy.
    private function markDuplicateIfStored(Import $current, ImportRow $row): bool
    {
        if (! Comment::query()->where('dedup_key', $row->dedup_key)->exists()) {
            return false;
        }

        $row->update(['status' => RowStatus::Duplicate]);
        $current->update(ImportProcessor::counts($current->id));
        $current->touch();

        return true;
    }

    /**
     * The comment, its spans and the row's new status, in one transaction under the import's
     * locks. A row another run has stored meanwhile, or an import that has ended or is gone, is
     * left as it is. True when the row moved on (stored, or marked a duplicate).
     *
     * @param  array{revision: string, file_hash: string}  $provenance
     */
    private function store(Import $import, string $token, int $rowId, MappedRow $mapped, MaskOutcome $outcome, array $provenance): bool
    {
        $labels = [];

        foreach ($mapped->labels as $name => $value) {
            $labels[$name] = $outcome->extras[self::LABEL.$name]['text'] ?? $value;
        }

        // An id in which the bridge found anything is not kept; the dedup key was made before and stays.
        $externalId = ($outcome->extras[self::EXTERNAL_ID]['found'] ?? false) ? null : $mapped->externalId;

        return DB::transaction(function () use ($import, $token, $rowId, $mapped, $outcome, $provenance, $labels, $externalId): bool {
            $current = $this->locked($import->id, $token);
            $row = $current === null ? null : ImportRow::query()->lockForUpdate()->find($rowId);

            if (! self::writable($current) || $row === null || $row->status !== RowStatus::Pending) {
                return false;
            }

            // Only the earliest pending row of a key is masked; a comment of that key stored meanwhile makes this one a copy.
            if ($this->markDuplicateIfStored($current, $row)) {
                return true;
            }

            // Registered only by a run that may store the row; the registry sits above a workspace.
            $models = [];

            foreach ($outcome->spans as $span) {
                if (str_starts_with($span['source'], 'model:') && ! isset($models[$span['model']])) {
                    $models[$span['model']] = RegisteredModel::query()->createOrFirst([
                        'task' => 'redact',
                        'name' => $span['model'],
                        'revision' => $provenance['revision'],
                        'file_hash' => $provenance['file_hash'],
                    ])->id;
                }
            }

            $comment = Comment::query()->create([
                'source_id' => $current->source_id,
                'masked_text' => $outcome->maskedText,
                'external_id' => $externalId,
                'dedup_key' => $row->dedup_key,
                'commented_at' => $mapped->date === null ? null : Carbon::parse($mapped->date)->utc(),
                'rating' => $mapped->rating,
                'language' => $mapped->language,
                'labels' => json_encode((object) $labels, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]);

            foreach ($outcome->spans as $span) {
                $byModel = str_starts_with($span['source'], 'model:');

                MaskSpan::query()->create([
                    'comment_id' => $comment->id,
                    'start_offset' => $span['start'],
                    'end_offset' => $span['end'],
                    'label' => $span['label'],
                    'rule' => $byModel ? null : substr($span['source'], strlen('rule:')),
                    'model_id' => $byModel ? $models[$span['model']] : null,
                    'score' => $span['score'],
                ]);
            }

            $row->update(['status' => RowStatus::Stored]);
            // A step forward: an import that waits for the bridge counts its hours from here.
            $current->touch();

            return true;
        });
    }

    // True when the row was quarantined by this call; with its count of jobs that ended without an answer, when that is why.
    private function quarantine(int $importId, string $token, int $rowId, RowReason $reason, ?int $faults = null): bool
    {
        return DB::transaction(function () use ($importId, $token, $rowId, $reason, $faults): bool {
            $current = $this->locked($importId, $token);
            $row = $current === null ? null : ImportRow::query()->lockForUpdate()->find($rowId);

            if (! self::writable($current) || $row === null || $row->status !== RowStatus::Pending) {
                return false;
            }

            $row->update(['status' => RowStatus::Quarantined, 'reason' => $reason] + ($faults === null ? [] : ['mask_faults' => $faults]));
            $current->update(ImportProcessor::counts($current->id));
            $current->touch();

            return true;
        });
    }

    // A parsed import that is not held: rows of a held one wait for a person.
    private static function writable(?Import $current): bool
    {
        return $current !== null && $current->status === ImportStatus::Parsed && ! $current->isHeld();
    }

    // The import under its locks, for a write of the run that holds its lease; LeaseLost when the run no longer does.
    private function locked(int $importId, string $token): ?Import
    {
        $current = $this->lifecycle->lock($importId);

        if ($current !== null) {
            MaskingLease::hold($current, $token);
        }

        return $current;
    }
}
