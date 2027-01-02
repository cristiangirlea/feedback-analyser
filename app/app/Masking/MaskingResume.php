<?php

namespace App\Masking;

use App\Enums\ImportStatus;
use App\Enums\RowStatus;
use App\Imports\Uploads;
use App\Jobs\MaskImportJob;
use App\Models\Import;
use App\Models\ImportRow;
use App\Queue\WaitingJobs;
use App\Support\WorkspaceContext;
use Throwable;

/**
 * Queues the masking of every parsed import with pending rows that no run works on and that is
 * neither paused nor held for a person, unless that hold has run out. The job is unique per
 * import only while its lock lives, so the queue itself is asked first: one already queued is
 * not queued twice. This picks up an import whose run was never queued: one parsed before an
 * upgrade, a dispatch that was lost, a run that stopped on the synchronous queue. A parsed
 * import keeps its upload, so the disk names every one.
 */
final class MaskingResume
{
    // How often the schedule runs it, in minutes.
    public const int MINUTES = 5;

    private int $failures = 0;

    public function __construct(private readonly Uploads $uploads, private readonly WorkspaceContext $context) {}

    // How many imports were looked at and had their masking queued, whether or not one was already waiting.
    public function resume(): int
    {
        $resumed = 0;
        $this->failures = 0;

        foreach ($this->uploads->all() as [$workspaceId, $storedName]) {
            try {
                $resumed += $this->context->run($workspaceId, fn (): bool => $this->consider($workspaceId, $storedName)) ? 1 : 0;
            } catch (Throwable $e) {
                $this->failures++;
                report($e);
            }
        }

        return $resumed;
    }

    public function failures(): int
    {
        return $this->failures;
    }

    private function consider(int $workspaceId, string $storedName): bool
    {
        // One a run works on, or one paused, gets its next run from that run.
        $import = MaskingLease::free(Import::query()->where('stored_name', $storedName)->where('status', ImportStatus::Parsed))->first(['id', 'mask_held_line', 'mask_held_reason', 'mask_held_at']);

        if ($import === null || ! ImportRow::query()->where('import_id', $import->id)->where('status', RowStatus::Pending)->exists()) {
            return false;
        }

        // A held import waits for a person; once its hold has run out, a run ends it.
        if ($import->isHeld() && ! $import->holdRanOut()) {
            return false;
        }

        // Workers stopped for longer than the unique lock lives leave the one run waiting, and it is enough.
        if (! WaitingJobs::has(MaskImportJob::class, MaskImportJob::IMPORT_KEY, $import->id)) {
            MaskImportJob::dispatch($workspaceId, $import->id);
        }

        return true;
    }
}
