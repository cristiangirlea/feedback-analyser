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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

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

    public function __construct(private ImportFile $file, private ImportLifecycle $lifecycle, private Masker $masker) {}

    /**
     * @param  float  $until  clock time after which no new row is started
     * @param  float  $deadline  clock time by which every wait for the bridge has ended
     * @return array{string, int} the outcome, and for a pause the seconds to wait
     */
    public function run(int $importId, float $until, float $deadline): array
    {
        $import = Import::query()->find($importId);

        if ($import === null || $import->status !== ImportStatus::Parsed) {
            return [self::DONE, 0];
        }

        $pending = ImportRow::query()
            ->where('import_id', $import->id)
            ->where('status', RowStatus::Pending)
            ->orderBy('line_number')
            ->limit(max(1, Config::integer('masking.batch_rows')))
            ->get(['id', 'line_number', 'dedup_key', 'mask_faults']);

        if ($pending->isEmpty()) {
            $this->lifecycle->finishWhenMasked($import->id);

            return [self::DONE, 0];
        }

        $provenance = ModelProvenance::redact();

        if ($provenance === null) {
            return $this->stop($import, MaskOutcome::paused(MaskOutcome::PROVENANCE_MISSING, Config::integer('masking.pause_seconds')), false);
        }

        try {
            $rows = $this->file->rows($import, $pending->map(fn (ImportRow $row): int => $row->line_number)->values()->all());
        } catch (UploadUnavailable $e) {
            $this->lifecycle->fail($import->id, $e->reason);

            return [self::DONE, 0];
        }

        $moved = false;
        $stored = 0;
        $faulted = false;
        $stop = null;

        foreach ($pending as $row) {
            if (microtime(true) >= $until) {
                $stop = MaskOutcome::later();
                break;
            }

            $mapped = $rows[$row->line_number] ?? null;

            if ($mapped === null) {
                // The file no longer reads this line as a good row; there is nothing to mask.
                $moved = $this->quarantine($import->id, $row->id, RowReason::MalformedRow) || $moved;

                continue;
            }

            $outcome = $this->masker->mask($mapped->text, self::extras($mapped), self::keyOf($row), $row->mask_faults, $deadline);

            if ($outcome->kind === MaskOutcome::MASKED) {
                if ($this->store($import, $row->id, $mapped, $outcome, $provenance)) {
                    $moved = true;
                    $stored++;
                }
            } elseif ($outcome->kind === MaskOutcome::QUARANTINED) {
                $moved = $this->quarantine($import->id, $row->id, $outcome->reason ?? RowReason::MaskFailed) || $moved;
            } elseif ($outcome->kind === MaskOutcome::FAULTED) {
                // Left pending for a later run; the rows after it may show whether the bridge or the text is at fault.
                $quarantined = $this->fault($import->id, $row->id, $outcome->reason ?? RowReason::MaskFailed);
                $moved = $quarantined || $moved;
                $faulted = $faulted || ! $quarantined;
            } else {
                $stop = $outcome;
                break;
            }
        }

        if ($this->lifecycle->finishWhenMasked($import->id)) {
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

        return $this->stop($import, $stop, $moved);
    }

    /**
     * The end of a run that leaves rows pending. One that moved nothing counts toward the stall
     * rule: an import that has not moved for the hours an upload is kept after a failure fails,
     * decided under its lock, so a row another run stored meanwhile counts.
     *
     * @return array{string, int}
     */
    private function stop(Import $import, MaskOutcome $outcome, bool $moved): array
    {
        $since = now()->utc()->subHours(Config::integer('imports.failed_upload_hours'));
        // The timestamp only moves forward: one that was fresh when the run began still is, and needs no lock.
        $mayHaveStalled = $import->updated_at === null || $import->updated_at->lte($since);

        if (! $moved && $mayHaveStalled && $this->lifecycle->failIfStalled($import->id, $since)) {
            return [self::DONE, 0];
        }

        if ($outcome->kind !== MaskOutcome::PAUSED) {
            return [self::MORE, 0];
        }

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
     * A job of the row that ended without an answer. The row is quarantined only once its jobs
     * have ended so more than the retries allow and other rows of the import were masked since
     * the first: a text the bridge cannot get through. Otherwise it stays pending, counted, and
     * the next attempt has a new key. True when it was quarantined.
     */
    private function fault(int $importId, int $rowId, RowReason $reason): bool
    {
        return DB::transaction(function () use ($importId, $rowId, $reason): bool {
            $current = $this->lifecycle->lock($importId);
            $row = $current === null ? null : ImportRow::query()->lockForUpdate()->find($rowId);

            if ($current === null || $current->status !== ImportStatus::Parsed || $row === null || $row->status !== RowStatus::Pending) {
                return false;
            }

            $masked = ImportRow::query()->where('import_id', $importId)->where('status', RowStatus::Stored)->count();
            $faults = $row->mask_faults + 1;
            $mark = $row->mask_fault_mark ?? $masked;

            if ($faults > max(0, Config::integer('masking.retries')) && $masked > $mark) {
                $row->update(['status' => RowStatus::Quarantined, 'reason' => $reason, 'mask_faults' => $faults]);
                $current->update(ImportProcessor::counts($current->id));
                $current->touch();

                return true;
            }

            $row->update(['mask_faults' => $faults, 'mask_fault_mark' => $mark]);

            return false;
        });
    }

    /**
     * The comment, its spans and the row's new status, in one transaction under the import's
     * locks. A row another run has stored meanwhile, or an import that has ended or is gone, is
     * left as it is. True when the row moved on (stored, or marked a duplicate).
     *
     * @param  array{revision: string, file_hash: string}  $provenance
     */
    private function store(Import $import, int $rowId, MappedRow $mapped, MaskOutcome $outcome, array $provenance): bool
    {
        $models = [];

        // The registry sits above a workspace and is written outside the row's transaction.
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

        $labels = [];

        foreach ($mapped->labels as $name => $value) {
            $labels[$name] = $outcome->extras[self::LABEL.$name]['text'] ?? $value;
        }

        // An id in which the bridge found anything is not kept; the dedup key was made before and stays.
        $externalId = ($outcome->extras[self::EXTERNAL_ID]['found'] ?? false) ? null : $mapped->externalId;

        return DB::transaction(function () use ($import, $rowId, $mapped, $outcome, $models, $labels, $externalId): bool {
            $current = $this->lifecycle->lock($import->id);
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

    // True when the row was quarantined by this call.
    private function quarantine(int $importId, int $rowId, RowReason $reason): bool
    {
        return DB::transaction(function () use ($importId, $rowId, $reason): bool {
            $current = $this->lifecycle->lock($importId);
            $row = $current === null ? null : ImportRow::query()->lockForUpdate()->find($rowId);

            if ($current === null || $current->status !== ImportStatus::Parsed || $row === null || $row->status !== RowStatus::Pending) {
                return false;
            }

            $row->update(['status' => RowStatus::Quarantined, 'reason' => $reason]);
            $current->update(ImportProcessor::counts($current->id));
            $current->touch();

            return true;
        });
    }
}
