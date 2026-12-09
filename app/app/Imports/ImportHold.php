<?php

namespace App\Imports;

use App\Enums\ImportStatus;
use App\Enums\RowReason;
use App\Enums\RowStatus;
use App\Jobs\MaskImportJob;
use App\Masking\RowSubmissions;
use App\Models\Import;
use App\Models\ImportRow;
use App\Models\Source;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * What a person does about an import that masking holds for one row whose jobs kept ending
 * without an answer: skip that row, which is quarantined with its reason, or resume, which tries
 * it again with a fresh count of retries. Each names the hold it was meant for and runs under the
 * import's locks, which every masking write takes too; it ends the hold, writes the audit log and
 * queues the next run once committed. The caller holds the workspace's row already, the first
 * lock of the one lock order. Both are refused unless the import is held, by that hold, so a
 * second call or one from an older page changes nothing. Only a call that names the current hold
 * past its deadline ends it: the import fails then and there, and the caller is given it failed.
 */
final readonly class ImportHold
{
    private const array NO_HOLD = ['mask_hold_id' => null, 'mask_held_line' => null, 'mask_held_reason' => null, 'mask_held_at' => null];

    public function __construct(private ImportLifecycle $lifecycle) {}

    /**
     * @return Import|null the import, failed when its hold had run out; null when it or its source is gone
     *
     * @throws ImportNotHeld
     * @throws HoldChanged
     */
    public function skip(int $importId, string $holdId, int $userId): ?Import
    {
        return DB::transaction(function () use ($importId, $holdId, $userId): ?Import {
            $import = $this->held($importId, $holdId);

            if ($import === null || $import->status === ImportStatus::Failed) {
                return $import;
            }

            $row = $this->heldRow($import);

            if ($row !== null) {
                RowSubmissions::end($row, ['status' => RowStatus::Quarantined, 'reason' => RowReason::from((string) $import->mask_held_reason), 'mask_skipped' => true]);
                Audit::record(Audit::IMPORT_ROW_SKIPPED, Audit::SUBJECT_IMPORT_ROW, $row->id, $userId);
            }

            $import->update(self::NO_HOLD + ImportProcessor::counts($import->id));
            $this->goOn($import);

            return $import;
        });
    }

    /**
     * @return Import|null the import, failed when its hold had run out; null when it or its source is gone
     *
     * @throws ImportNotHeld
     * @throws HoldChanged
     */
    public function resume(int $importId, string $holdId, int $userId): ?Import
    {
        return DB::transaction(function () use ($importId, $holdId, $userId): ?Import {
            $import = $this->held($importId, $holdId);

            if ($import === null || $import->status === ImportStatus::Failed) {
                return $import;
            }

            $row = $this->heldRow($import);

            // The retries count again from here; the row's next job takes the next number, as every job does.
            $row?->update(['mask_retry_from' => $row->mask_faults]);
            $import->update(self::NO_HOLD);
            Audit::record(Audit::IMPORT_RESUMED, Audit::SUBJECT_IMPORT, $import->id, $userId);
            $this->goOn($import);

            return $import;
        });
    }

    /**
     * The import under the locks of its source and itself, after the workspace's, when it is held
     * by the hold named; failed, and its upload released once committed, when that hold has run out.
     */
    private function held(int $importId, string $holdId): ?Import
    {
        // Read without a lock, only to learn which source to lock; the import is read again under its own.
        $sourceId = Import::query()->whereKey($importId)->value('source_id');
        $source = $sourceId === null ? null : Source::query()->lockForUpdate()->find($sourceId);
        $import = $source === null ? null : Import::query()->lockForUpdate()->find($importId);

        if ($import === null) {
            return null;
        }

        if ($import->status !== ImportStatus::Parsed || ! $import->isHeld()) {
            throw new ImportNotHeld;
        }

        // Compared first: an action meant for an earlier hold must not end the current one.
        if ($import->mask_hold_id !== $holdId) {
            throw new HoldChanged;
        }

        // Its deadline is decided here, under the lock, not by the next sweep.
        $this->lifecycle->failIfHoldRanOut($import);

        return $import;
    }

    private function heldRow(Import $import): ?ImportRow
    {
        return ImportRow::query()
            ->where('import_id', $import->id)
            ->where('line_number', $import->mask_held_line)
            ->where('status', RowStatus::Pending)
            ->lockForUpdate()
            ->first();
    }

    // A person acted: the stall rule counts its hours from now, and the next run is queued once this commits.
    private function goOn(Import $import): void
    {
        $import->touch();
        DB::afterCommit(fn () => MaskImportJob::dispatch($import->workspace_id, $import->id));
    }
}
