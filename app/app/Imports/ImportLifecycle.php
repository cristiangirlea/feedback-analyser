<?php

namespace App\Imports;

use App\Enums\ImportStatus;
use App\Enums\RowStatus;
use App\Jobs\ImportFileJob;
use App\Jobs\MaskImportJob;
use App\Masking\MaskingLease;
use App\Masking\RowSubmissions;
use App\Models\Import;
use App\Models\ImportRow;
use App\Models\Source;
use App\Support\Audit;
use App\Support\WorkspaceLocks;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The locks and the endings of an import, for the worker, the clean-up and the masking stage
 * alike. Every one of them takes its locks in the order the requests do: the workspace
 * row, then the source, then the import. A worker that took the source first would wait for a
 * deletion that holds the workspace, while that deletion waits for the worker.
 */
final readonly class ImportLifecycle
{
    public const string STALLED = 'stalled';

    public const string NOT_STARTED = 'not_started';

    // Held for a row that kept ending without an answer, and nobody skipped or resumed it in time.
    public const string HELD_UNRESOLVED = 'held_unresolved';

    public function __construct(private Uploads $uploads, private WorkspaceLocks $locks) {}

    // The import under its three locks, or null when it or its source is gone. Call inside a transaction.
    public function lock(int $importId): ?Import
    {
        // Read without a lock, only to learn which source to lock; the import is read again under its own.
        $sourceId = Import::query()->whereKey($importId)->value('source_id');

        if ($sourceId === null) {
            return null;
        }

        if ($this->locks->ifPresent() === null || Source::query()->lockForUpdate()->find($sourceId) === null) {
            return null;
        }

        return Import::query()->lockForUpdate()->find($importId);
    }

    // A masking run passes its lease's token: one that no longer holds the lease fails nothing.
    public function fail(int $importId, string $reason, ?string $lease = null): void
    {
        DB::transaction(function () use ($importId, $reason, $lease): void {
            $import = $this->lock($importId);

            if ($import !== null && $lease !== null) {
                MaskingLease::hold($import, $lease);
            }

            if ($import !== null && ! $import->status->hasEnded()) {
                $this->end($import, ImportStatus::Failed, $reason);
            }
        });
    }

    /**
     * For the masking stage: a parsed import that has not moved since the given time fails as
     * stalled and its upload goes. Decided under the import's lock on the row as it is now, so
     * a row stored by another run meanwhile keeps it going. True when it failed.
     */
    public function failIfStalled(int $importId, CarbonInterface $since, ?string $lease = null): bool
    {
        return DB::transaction(function () use ($importId, $since, $lease): bool {
            $import = $this->lock($importId);

            if ($import !== null && $lease !== null) {
                MaskingLease::hold($import, $lease);
            }

            // A held import waits for a person, not for the bridge; its hold has its own end.
            if ($import === null || $import->status !== ImportStatus::Parsed || $import->isHeld() || ($import->updated_at !== null && $import->updated_at->gt($since))) {
                return false;
            }

            $this->end($import, ImportStatus::Failed, self::STALLED);
            $this->release($import);

            return true;
        });
    }

    /**
     * A locked, parsed import whose hold has lasted the hours an upload is kept after a failure
     * fails, its upload deleted at once, and its report names the held row by line and reason.
     * True when it failed.
     */
    public function failIfHoldRanOut(Import $locked): bool
    {
        if ($locked->status !== ImportStatus::Parsed || ! $locked->holdRanOut()) {
            return false;
        }

        $this->end($locked, ImportStatus::Failed, self::HELD_UNRESOLVED, ['held' => [
            'line' => $locked->mask_held_line,
            'reason' => $locked->mask_held_reason,
            'until' => $locked->holdEndsAt()?->toIso8601ZuluString(),
        ]]);
        $this->release($locked);

        return true;
    }

    /**
     * For the masking stage, after it stored or quarantined rows of an import: when no row is
     * pending any more, the import is finished and its upload deleted. True when that happened.
     * A masking run passes its lease's token, as for fail().
     */
    public function finishWhenMasked(int $importId, ?string $lease = null): bool
    {
        return DB::transaction(function () use ($importId, $lease): bool {
            $import = $this->lock($importId);

            if ($import !== null && $lease !== null) {
                MaskingLease::hold($import, $lease);
            }

            if ($import === null || $import->status !== ImportStatus::Parsed) {
                return false;
            }

            if (ImportRow::query()->where('import_id', $import->id)->where('status', RowStatus::Pending)->exists()) {
                return false;
            }

            $this->end($import, ImportStatus::Finished);

            return true;
        });
    }

    /**
     * Whether it is this queued import's turn: nothing of its source is being read, and no
     * import of its source was started before it and still waits.
     */
    public function isNext(Import $import): bool
    {
        $reading = Import::query()->where('source_id', $import->source_id)->where('status', ImportStatus::Running)->exists();

        return ! $reading && $this->nextWaiting($import->source_id)?->id === $import->id;
    }

    /**
     * Gives a locked import its next status. The upload goes when the import is finished; after
     * a failure it waits for the clean-up. An import that leaves the queue of its source makes
     * room for the one that was started next, which is woken here, with the same transaction.
     */
    /**
     * @param  array<string, mixed>  $detail  codes and line numbers kept in the report beside the reason
     */
    public function end(Import $import, ImportStatus $status, ?string $reason = null, array $detail = []): void
    {
        $hadItsPlace = in_array($import->status, [ImportStatus::Queued, ImportStatus::Running], true);

        $import->update([
            'status' => $status,
            'report' => $reason === null ? null : ['reason' => $reason] + $detail,
            'finished_at' => $status->hasEnded() ? now()->utc() : null,
        ]);

        Audit::record(match ($status) {
            ImportStatus::Failed => Audit::IMPORT_FAILED,
            ImportStatus::Finished => Audit::IMPORT_FINISHED,
            default => Audit::IMPORT_PARSED,
        }, Audit::SUBJECT_IMPORT, $import->id);

        if ($status === ImportStatus::Finished) {
            if ($import->comments_expired) {
                $import->update(['file_hash' => 'expired:'.$import->id]);
            }
            $this->release($import);
        }

        // No row of an ended import is masked again: none keeps a checkpoint.
        if ($status->hasEnded()) {
            RowSubmissions::end(ImportRow::query()->where('import_id', $import->id)->where('mask_jobs', '!=', RowSubmissions::NONE));
        }

        // Queued, and its unique lock taken, only once this transaction commits: a rollback leaves no lock without a run.
        if ($status === ImportStatus::Parsed) {
            DB::afterCommit(fn () => MaskImportJob::dispatch($import->workspace_id, $import->id));
        }

        $waiting = $hadItsPlace ? $this->nextWaiting($import->source_id) : null;

        if ($waiting !== null && $this->isNext($waiting)) {
            // Its turn begins now: the hours after which it would count as stalled are counted from here.
            $waiting->touch();
            ImportFileJob::dispatch($waiting->workspace_id, $waiting->id);
        }
    }

    // The queued import of a source that was started first.
    private function nextWaiting(int $sourceId): ?Import
    {
        return Import::query()
            ->where('source_id', $sourceId)
            ->where('status', ImportStatus::Queued)
            ->orderBy('queued_at')
            ->orderBy('id')
            ->first();
    }

    // The row forgets the file first; the file goes once that is committed. A file left by a rollback is found by the clean-up.
    public function release(Import $import): void
    {
        $workspaceId = $import->workspace_id;
        $storedName = $import->stored_name;

        if ($storedName === null) {
            return;
        }

        $import->update(['stored_name' => null]);
        DB::afterCommit(fn () => $this->uploads->delete($workspaceId, $storedName));
    }
}
