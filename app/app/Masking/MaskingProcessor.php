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
 * cannot mask is quarantined with a code. When no row is pending the import is finished and its
 * upload deleted. Nothing of a row's text is written anywhere but, masked, to `comments`.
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
        [$diagnosis, $moved] = $this->diagnose($import->id, $token, $deadline);

        if ($diagnosis !== null) {
            return $this->stop($import, $token, $diagnosis, false);
        }

        // Rows whose jobs ended without an answer come last, the least recently tried first, so one never holds the others back.
        $pending = ImportRow::query()
            ->where('import_id', $import->id)
            ->where('status', RowStatus::Pending)
            ->whereNull('mask_diagnosis')
            ->orderByRaw('mask_fault_at asc nulls first')
            ->orderBy('line_number')
            ->limit(max(1, Config::integer('masking.batch_rows')))
            ->get(['id', 'line_number', 'dedup_key', 'mask_faults']);

        if ($pending->isEmpty()) {
            $this->lifecycle->finishWhenMasked($import->id, $token);

            return [self::DONE, 0];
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
        $diagnosed = false;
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

            $outcome = $this->masker->mask($mapped->text, self::extras($mapped), self::keyOf($row), $row->mask_faults, $deadline);

            if ($outcome->kind === MaskOutcome::MASKED) {
                if ($this->store($import, $token, $row->id, $mapped, $outcome, $provenance)) {
                    $moved = true;
                    $stored++;
                }
            } elseif ($outcome->kind === MaskOutcome::QUARANTINED) {
                $moved = $this->quarantine($import->id, $token, $row->id, $outcome->reason ?? RowReason::MaskFailed) || $moved;
            } elseif ($outcome->kind === MaskOutcome::FAULTED) {
                // Past the retries the probe decides, as the first step of the next run with all of its time.
                if ($row->mask_faults + 1 > $retries) {
                    $diagnosed = $this->awaitProbe($import->id, $token, $row->id, $outcome->reason ?? RowReason::MaskFailed) || $diagnosed;

                    continue;
                }

                // Left pending, counted, for a later run under the next key.
                $this->fault($import->id, $token, $row->id);
                $faulted = true;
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

            // Jobs ended without an answer and no row was masked: the bridge, not a text, is the likelier fault, unless the probe is to tell.
            $stop = $faulted && $stored === 0 && ! $diagnosed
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

    /**
     * The probe, before any row, for the rows past the retries that wait for it. Masked: each
     * such row is quarantined, but one whose fault came while a probe failed goes back to the
     * rows, counted. Failed, or out of the run's time: the bridge is failing, the import pauses,
     * and the rows go on waiting; the time running out keeps the probe's key for the next run.
     *
     * @return array{MaskOutcome|null, bool} the pause, or null to go on; whether a row moved
     */
    private function diagnose(int $importId, string $token, float $deadline): array
    {
        if (! self::waiting($importId)->exists()) {
            return [null, false];
        }

        $outcome = $this->masker->probe($this->probeKey($importId, $token), $deadline);

        if ($outcome !== null && $outcome->kind === MaskOutcome::LATER) {
            return [MaskOutcome::paused(MaskOutcome::BRIDGE_FAILING, Config::integer('masking.pause_seconds')), false];
        }

        $moved = $this->settle($importId, $token, $outcome === null);

        return [$outcome, $moved];
    }

    /**
     * The import's rows that wait for the probe.
     *
     * @return Builder<ImportRow>
     */
    private static function waiting(int $importId): Builder
    {
        return ImportRow::query()->where('import_id', $importId)->where('status', RowStatus::Pending)->whereNotNull('mask_diagnosis');
    }

    // The probe's key, kept on the import until the probe has an outcome, so a slow answer is read and not asked for again.
    private function probeKey(int $importId, string $token): string
    {
        return DB::transaction(function () use ($importId, $token): string {
            $current = $this->locked($importId, $token);

            if ($current === null || $current->status !== ImportStatus::Parsed) {
                throw new LeaseLost;
            }

            if (is_string($current->mask_probe_key)) {
                return $current->mask_probe_key;
            }

            $key = (string) Str::uuid();
            Import::withoutTimestamps(fn (): int => Import::query()->whereKey($importId)->update(['mask_probe_key' => $key]));

            return $key;
        });
    }

    // The probe's outcome on the rows that waited for it; true when a row was quarantined.
    private function settle(int $importId, string $token, bool $masked): bool
    {
        return DB::transaction(function () use ($importId, $token, $masked): bool {
            $current = $this->locked($importId, $token);

            if ($current === null || $current->status !== ImportStatus::Parsed) {
                return false;
            }

            Import::withoutTimestamps(fn (): int => Import::query()->whereKey($importId)->update(['mask_probe_key' => null]));

            if (! $masked) {
                // The bridge failed too, so the fault is counted as the bridge's, and the row's next job has a new key.
                self::waiting($importId)->where('mask_probe_failed', false)->update([
                    'mask_faults' => DB::raw('mask_faults + 1'),
                    'mask_fault_at' => now()->utc()->format('Y-m-d H:i:s.u'),
                    'mask_probe_failed' => true,
                ]);

                return false;
            }

            self::waiting($importId)->where('mask_probe_failed', true)->update(['mask_diagnosis' => null, 'mask_probe_failed' => false]);
            $quarantined = self::waiting($importId)->where('mask_probe_failed', false)->update([
                'status' => RowStatus::Quarantined->value,
                'reason' => DB::raw('mask_diagnosis'),
                'mask_faults' => DB::raw('mask_faults + 1'),
                'mask_diagnosis' => null,
            ]);

            if ($quarantined === 0) {
                return false;
            }

            $current->update(ImportProcessor::counts($current->id));
            $current->touch();

            return true;
        });
    }

    // A row past the retries: it waits, its fault not yet counted, for the probe to tell the text's fault from the bridge's.
    private function awaitProbe(int $importId, string $token, int $rowId, RowReason $reason): bool
    {
        return DB::transaction(function () use ($importId, $token, $rowId, $reason): bool {
            $current = $this->locked($importId, $token);
            $row = $current === null ? null : ImportRow::query()->lockForUpdate()->find($rowId);

            if ($current === null || $current->status !== ImportStatus::Parsed || $row === null || $row->status !== RowStatus::Pending) {
                return false;
            }

            $row->update(['mask_diagnosis' => $reason->value, 'mask_probe_failed' => false]);

            return true;
        });
    }

    // A job of the row that ended without an answer: the row stays pending, counted, and its next attempt has a new key.
    private function fault(int $importId, string $token, int $rowId): void
    {
        DB::transaction(function () use ($importId, $token, $rowId): void {
            $current = $this->locked($importId, $token);
            $row = $current === null ? null : ImportRow::query()->lockForUpdate()->find($rowId);

            if ($current === null || $current->status !== ImportStatus::Parsed || $row === null || $row->status !== RowStatus::Pending) {
                return;
            }

            $row->update(['mask_faults' => $row->mask_faults + 1, 'mask_fault_at' => now()->utc()->format('Y-m-d H:i:s.u')]);
        });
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

            if ($current === null || $current->status !== ImportStatus::Parsed || $row === null || $row->status !== RowStatus::Pending) {
                return false;
            }

            // Two rows of one key are never both pending; a comment of that key from elsewhere makes this one a copy.
            if (Comment::query()->where('dedup_key', $row->dedup_key)->exists()) {
                $row->update(['status' => RowStatus::Duplicate]);
                $current->update(ImportProcessor::counts($current->id));
                $current->touch();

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

            if ($current === null || $current->status !== ImportStatus::Parsed || $row === null || $row->status !== RowStatus::Pending) {
                return false;
            }

            $row->update(['status' => RowStatus::Quarantined, 'reason' => $reason] + ($faults === null ? [] : ['mask_faults' => $faults]));
            $current->update(ImportProcessor::counts($current->id));
            $current->touch();

            return true;
        });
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
