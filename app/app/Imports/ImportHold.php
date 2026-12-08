<?php

namespace App\Imports;

use App\Enums\ImportStatus;
use App\Enums\RowReason;
use App\Enums\RowStatus;
use App\Jobs\MaskImportJob;
use App\Models\Import;
use App\Models\ImportRow;
use App\Models\Source;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * What a person does about an import that masking holds for one row whose jobs kept ending
 * without an answer: skip that row, which is quarantined with its reason, or resume, which tries
 * it again with a fresh count of retries. Each runs under the import's locks, which every masking
 * write takes too, ends the hold, writes the audit log and queues the next run once committed.
 * The caller holds the workspace's row already, the first lock of the one lock order.
 * Both are refused unless the import is held, so a second call changes nothing.
 */
final readonly class ImportHold
{
    private const array NO_HOLD = ['mask_held_line' => null, 'mask_held_reason' => null, 'mask_held_at' => null];

    /**
     * @return Import|null the import, or null when it or its source is gone
     *
     * @throws ImportNotHeld
     */
    public function skip(int $importId, int $userId): ?Import
    {
        return DB::transaction(function () use ($importId, $userId): ?Import {
            $import = $this->held($importId);

            if ($import === null) {
                return null;
            }

            $row = $this->heldRow($import);

            if ($row !== null) {
                $row->update(['status' => RowStatus::Quarantined, 'reason' => RowReason::from((string) $import->mask_held_reason), 'mask_skipped' => true]);
                Audit::record(Audit::IMPORT_ROW_SKIPPED, Audit::SUBJECT_IMPORT_ROW, $row->id, $userId);
            }

            $import->update(self::NO_HOLD + ImportProcessor::counts($import->id));
            $this->goOn($import);

            return $import;
        });
    }

    /**
     * @return Import|null the import, or null when it or its source is gone
     *
     * @throws ImportNotHeld
     */
    public function resume(int $importId, int $userId): ?Import
    {
        return DB::transaction(function () use ($importId, $userId): ?Import {
            $import = $this->held($importId);

            if ($import === null) {
                return null;
            }

            $row = $this->heldRow($import);

            // The retries count again from here; the row's next key still follows on from all its jobs, so the bridge never answers with an old one.
            $row?->update(['mask_retry_from' => $row->mask_faults]);
            $import->update(self::NO_HOLD);
            Audit::record(Audit::IMPORT_RESUMED, Audit::SUBJECT_IMPORT, $import->id, $userId);
            $this->goOn($import);

            return $import;
        });
    }

    // The import under the locks of its source and itself, after the workspace's, when it is held.
    private function held(int $importId): ?Import
    {
        // Read without a lock, only to learn which source to lock; the import is read again under its own.
        $sourceId = Import::query()->whereKey($importId)->value('source_id');
        $source = $sourceId === null ? null : Source::query()->lockForUpdate()->find($sourceId);
        $import = $source === null ? null : Import::query()->lockForUpdate()->find($importId);

        if ($import !== null && ($import->status !== ImportStatus::Parsed || ! $import->isHeld())) {
            throw new ImportNotHeld;
        }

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
