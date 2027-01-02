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
use App\Segmentation\SegmentWriter;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The work of the masking job for one parsed import. A run reads a batch of pending rows from
 * the upload by line number, masks their texts through the bridge, several rows to a job, and
 * stores each row's answer as a comment with its spans and segments, in one transaction with the row's new status. A row the bridge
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

    public function __construct(private ImportFile $file, private ImportLifecycle $lifecycle, private Masker $masker, private MaskingLease $lease, private MaskingClock $clock, private SegmentWriter $segments) {}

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
        $pending = ImportRow::query()->where('import_id', $import->id)->where('status', RowStatus::Pending)
            ->orderByRaw('mask_fault_at asc nulls first')
            ->orderBy('line_number')
            ->limit(max(1, Config::integer('masking.batch_rows')))
            ->get(['id', 'line_number', 'dedup_key', 'mask_faults', 'mask_retry_from', 'mask_jobs']);

        if ($pending->isEmpty()) {
            $this->lifecycle->finishWhenMasked($import->id, $token);

            return [self::DONE, 0];
        }

        try {
            $rows = $this->file->rows($import, $pending->map(fn (ImportRow $row): int => $row->line_number)->values()->all());
        } catch (UploadUnavailable $e) {
            $this->lifecycle->fail($import->id, $e->reason, $token);

            return [self::DONE, 0];
        }

        $stored = 0;
        $faulted = false;
        $held = false;
        $stop = null;
        // Read when a row first needs the bridge: a row that needs no masking never waits for it.
        $provenance = null;
        $retries = max(0, Config::integer('masking.retries'));
        // The rows that go to the bridge, in order, with what they are masked from.
        $ready = [];
        $masked = [];
        /** @var array<int, list<array{ImportRow, bool}>> $plain the rows that need no bridge (malformed or not), by how many rows that do come before them: each is written once those have their outcomes */
        $plain = [];
        $writePlain = function (int $before) use ($import, $token, &$plain, &$moved): void {
            foreach ($plain[$before] ?? [] as [$row, $malformed]) {
                $moved = ($malformed
                    ? $this->quarantine($import->id, $token, $row->id, RowReason::MalformedRow)
                    : $this->duplicate($import->id, $token, $row->id)) || $moved;
            }

            unset($plain[$before]);
        };

        foreach ($pending as $row) {
            if ($this->clock->now() >= $until) {
                $stop = MaskOutcome::later();
                break;
            }

            $mapped = $rows[$row->line_number] ?? null;

            if ($mapped === null) {
                // The file no longer reads this line as a good row; there is nothing to mask, unless another import stored its key.
                $plain[count($masked)][] = [$row, true];

                continue;
            }

            // A comment of its key was stored meanwhile, perhaps by another import: nothing to send.
            if (Comment::query()->where('dedup_key', $row->dedup_key)->exists()) {
                $plain[count($masked)][] = [$row, false];

                continue;
            }

            $provenance ??= ModelProvenance::redact();

            if ($provenance === null) {
                $stop = MaskOutcome::paused(MaskOutcome::PROVENANCE_MISSING, Config::integer('masking.pause_seconds'));
                break;
            }

            $ready[] = [$row, $mapped];
            $submissions = new RowSubmissions(fn (Closure $change): mixed => $this->onRow($import->id, $token, $row->id, $change), $row->mask_jobs);
            $masked[] = new MaskRow($mapped->text, self::extras($mapped), self::keyOf($row), $provenance['revision'].' '.$provenance['file_hash'], $submissions);
        }

        // The rows before the first that needs the bridge have their outcomes now, whatever stops the run.
        $writePlain(0);

        if ($stop === null && $masked !== [] && $provenance !== null) {
            // Each row's outcome, in row order, written in its own transaction as it comes; false ends the work.
            $writeRow = function (int $index, MaskOutcome $outcome) use ($import, $token, $ready, $retries, $provenance, &$moved, &$stored, &$faulted, &$held): bool {
                [$row, $mapped] = $ready[$index];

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
                        if (! $this->hold($import->id, $token, $row, $outcome->reason ?? RowReason::MaskFailed)) {
                            $held = true;

                            return false;
                        }

                        // Another import stored the row's key meanwhile: a copy, which holds nothing.
                        $moved = true;

                        return true;
                    }

                    // Left pending, counted, for a later run under the next key; or a copy of a comment stored meanwhile.
                    if ($this->fault($import->id, $token, $row->id)) {
                        $moved = true;
                    } else {
                        $faulted = true;
                    }
                }

                return true;
            };
            // The rows that need no bridge and come next are written with it, before the next job is sent.
            $settle = function (int $index, MaskOutcome $outcome) use ($writeRow, $writePlain): bool {
                if (! $writeRow($index, $outcome)) {
                    return false;
                }

                $writePlain($index + 1);

                return true;
            };

            // Writes to several rows' submissions at once, as for a job that carries them all, go in one transaction.
            $stop = $this->masker->maskRows($masked, $until, $deadline, $settle, fn (Closure $write) => DB::transaction($write));

            if ($held) {
                return [self::DONE, 0];
            }

            // A job ended for a reason of the bridge as a whole: no row is charged, and the import waits.
            if ($stop?->kind === MaskOutcome::INTERRUPTED) {
                $stop = MaskOutcome::paused(MaskOutcome::BRIDGE_INTERRUPTED, $stop->delaySeconds);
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

    /**
     * A row past the retries: its fault is counted, it stays pending, and the import is held for a
     * person, by line and reason. True when the row was a copy of a comment stored meanwhile instead.
     */
    private function hold(int $importId, string $token, ImportRow $pending, RowReason $reason): bool
    {
        $held = DB::transaction(function () use ($importId, $token, $pending, $reason): ?bool {
            $current = $this->locked($importId, $token);
            $row = $current === null ? null : ImportRow::query()->lockForUpdate()->find($pending->id);

            if (! self::writable($current) || $row === null || $row->status !== RowStatus::Pending) {
                return null;
            }

            if ($this->markDuplicateIfStored($current, $row)) {
                return false;
            }

            // The job that ended goes with the count of it: a worker that dies before this commit leaves it to be read again.
            $row->update(['mask_faults' => $row->mask_faults + 1, 'mask_fault_at' => now()->utc()->format('Y-m-d H:i:s.u'), 'mask_jobs' => RowSubmissions::withoutJobs($row->mask_jobs)]);
            // A new id for each hold: an action sent for an earlier one is refused.
            $current->update(['mask_hold_id' => (string) Str::uuid(), 'mask_held_line' => $row->line_number, 'mask_held_reason' => $reason->value, 'mask_held_at' => now()->utc()]);

            return true;
        });

        if ($held === true) {
            Log::warning('Masking held for a person.', ['import' => $importId, 'line' => $pending->line_number, 'reason' => $reason->value]);
        }

        return $held === false;
    }

    // A job of the row that ended without an answer: the row stays pending, counted toward the retries. True when it was a copy of a comment stored meanwhile instead.
    private function fault(int $importId, string $token, int $rowId): bool
    {
        return DB::transaction(function () use ($importId, $token, $rowId): bool {
            $current = $this->locked($importId, $token);
            $row = $current === null ? null : ImportRow::query()->lockForUpdate()->find($rowId);

            if (! self::writable($current) || $row === null || $row->status !== RowStatus::Pending) {
                return false;
            }

            if ($this->markDuplicateIfStored($current, $row)) {
                return true;
            }

            $row->update(['mask_faults' => $row->mask_faults + 1, 'mask_fault_at' => now()->utc()->format('Y-m-d H:i:s.u'), 'mask_jobs' => RowSubmissions::withoutJobs($row->mask_jobs)]);

            return false;
        });
    }

    /**
     * A change of the row's submissions, under the lease and the import's locks, so no key is sent
     * twice; null, and nothing changed, when the row is no longer to be sent.
     *
     * @param  Closure(ImportRow): mixed  $change
     */
    private function onRow(int $importId, string $token, int $rowId, Closure $change): mixed
    {
        return DB::transaction(function () use ($importId, $token, $rowId, $change): mixed {
            // A missing import has lost its lease, so it needs no further submission.
            $current = $this->locked($importId, $token) ?? throw new LeaseLost;
            $row = ImportRow::query()->lockForUpdate()->find($rowId);

            if (! self::writable($current) || $row === null || $row->status !== RowStatus::Pending) {
                return null;
            }

            return $change($row);
        });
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

        RowSubmissions::end($row, ['status' => RowStatus::Duplicate]);
        $current->update(ImportProcessor::counts($current->id));
        $current->touch();

        return true;
    }

    /**
     * The comment, its spans, its segments and the row's new status, in one transaction under the import's
     * locks. A row another run has stored meanwhile, or an import that has ended or is gone, is
     * left as it is. True when the row moved on (stored, or marked a duplicate).
     *
     * @param  array{revision: string, file_hash: string}  $provenance
     */
    private function store(Import $import, string $token, int $rowId, MappedRow $mapped, MaskOutcome $outcome, array $provenance): bool
    {
        return DB::transaction(function () use ($import, $token, $rowId, $mapped, $outcome, $provenance): bool {
            $current = $this->locked($import->id, $token);
            $row = $current === null ? null : ImportRow::query()->lockForUpdate()->find($rowId);

            if (! self::writable($current) || $row === null || $row->status !== RowStatus::Pending) {
                return false;
            }

            // The first import to store a key wins: under the workspace's lock, a comment of that key stored meanwhile makes this one a copy.
            if ($this->markDuplicateIfStored($current, $row)) {
                return true;
            }

            $this->storeComment($current->source_id, $row->dedup_key, $mapped, $outcome, $provenance);

            RowSubmissions::end($row, ['status' => RowStatus::Stored]);
            // A step forward: an import that waits for the bridge counts its hours from here.
            $current->touch();

            return true;
        });
    }

    /** @param  array{revision: string, file_hash: string}  $provenance */
    public function storeComment(int $sourceId, string $dedupKey, MappedRow $mapped, MaskOutcome $outcome, array $provenance): Comment
    {
        $labels = [];

        foreach ($mapped->labels as $name => $value) {
            $labels[$name] = $outcome->extras[self::LABEL.$name]['text'] ?? $value;
        }

        // An id in which the bridge found anything is not kept; the dedup key was made before and stays.
        $externalId = ($outcome->extras[self::EXTERNAL_ID]['found'] ?? false) ? null : $mapped->externalId;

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
            'source_id' => $sourceId,
            'masked_text' => $outcome->maskedText,
            'external_id' => $externalId,
            'dedup_key' => $dedupKey,
            'commented_at' => $mapped->date === null ? null : Carbon::parse($mapped->date)->utc(),
            'rating' => $mapped->rating,
            'language' => $mapped->language,
            'labels' => json_encode((object) $labels, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);

        foreach ($outcome->spans as $span) {
            $byModel = str_starts_with($span['source'], 'model:');

            MaskSpan::query()->create([
                'comment_id' => $comment->id,
                'original_start' => $span['start'],
                'original_end' => $span['end'],
                'masked_start' => $span['masked_start'],
                'masked_end' => $span['masked_end'],
                'label' => $span['label'],
                'rule' => $byModel ? null : substr($span['source'], strlen('rule:')),
                'model_id' => $byModel ? $models[$span['model']] : null,
                'score' => $span['score'],
            ]);
        }

        $this->segments->write($comment);

        return $comment;
    }

    // True when the row moved: quarantined by this call, or a copy of a comment stored meanwhile, which is looked up first.
    private function quarantine(int $importId, string $token, int $rowId, RowReason $reason): bool
    {
        return DB::transaction(function () use ($importId, $token, $rowId, $reason): bool {
            $current = $this->locked($importId, $token);
            $row = $current === null ? null : ImportRow::query()->lockForUpdate()->find($rowId);

            if (! self::writable($current) || $row === null || $row->status !== RowStatus::Pending) {
                return false;
            }

            if ($this->markDuplicateIfStored($current, $row)) {
                return true;
            }

            RowSubmissions::end($row, ['status' => RowStatus::Quarantined, 'reason' => $reason]);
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
