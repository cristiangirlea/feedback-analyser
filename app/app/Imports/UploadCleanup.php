<?php

namespace App\Imports;

use App\Enums\ImportStatus;
use App\Models\Import;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Deletes uploads that are no longer needed. An upload is kept while rows of its import wait
 * for masking, because they are read from it by line number. It goes when the import is
 * finished; within the configured hours of a failure; and when an import was never started, or
 * stopped moving, for that long, which then fails.
 */
final class UploadCleanup
{
    /**
     * How often the schedule runs the sweep, in minutes. An upload is due that much before its
     * hours are over, so the sweep that finds it is never later than the hours say.
     */
    public const int SWEEP_MINUTES = 10;

    // A file on the disk that no import names is given this long, in seconds: an upload is written before its row.
    private const int ORPHAN_GRACE = 3600;

    // How many uploads the last sweep could not deal with.
    private int $failures = 0;

    public function __construct(private readonly Uploads $uploads, private readonly WorkspaceContext $context, private readonly ImportLifecycle $lifecycle) {}

    /**
     * Walks the disk, which names the workspace of every upload, and deletes what is due. Each
     * file is dealt with on its own: one that fails is reported and counted, and the walk goes
     * on to the rest, in this workspace and the others.
     *
     * @return int how many uploads were deleted
     */
    public function sweep(): int
    {
        $deleted = 0;
        $this->failures = 0;

        foreach ($this->uploads->all() as [$workspaceId, $storedName, $age]) {
            try {
                $deleted += $this->context->run($workspaceId, fn (): bool => $this->consider($workspaceId, $storedName, $age)) ? 1 : 0;
            } catch (Throwable $e) {
                $this->failures++;
                report($e);
            }
        }

        return $deleted;
    }

    public function failures(): int
    {
        return $this->failures;
    }

    private function consider(int $workspaceId, string $storedName, int $age): bool
    {
        $id = Import::query()->where('stored_name', $storedName)->value('id');

        if ($id === null) {
            if ($age < self::ORPHAN_GRACE) {
                return false;
            }

            $this->uploads->delete($workspaceId, $storedName);

            return true;
        }

        if ($this->lifecycle->finishWhenMasked((int) $id)) {
            return true;
        }

        return DB::transaction(function () use ($id): bool {
            $import = $this->lifecycle->lock((int) $id);
            $due = now()->utc()->subMinutes(Config::integer('imports.failed_upload_hours') * 60 - self::SWEEP_MINUTES);

            if ($import === null || $import->stored_name === null) {
                return false;
            }

            if ($import->status === ImportStatus::Failed && ($import->finished_at === null || $import->finished_at->lte($due))) {
                $this->lifecycle->release($import);

                return true;
            }

            // Never given its columns, or its turn has come and nothing has moved in all that
            // time: it fails, with the reason. An import that waits behind another has not
            // stalled; its hours begin when it becomes the one whose turn it is.
            $waiting = $import->status === ImportStatus::Uploaded
                || $import->status === ImportStatus::Running
                || ($import->status === ImportStatus::Queued && $this->lifecycle->isNext($import));

            if ($waiting && ($import->updated_at === null || $import->updated_at->lte($due))) {
                $reason = $import->status === ImportStatus::Uploaded ? ImportLifecycle::NOT_STARTED : ImportLifecycle::STALLED;
                // Ending a running import wakes the one that waits for it, which starts its hours afresh.
                $this->lifecycle->end($import, ImportStatus::Failed, $reason);
                $this->lifecycle->release($import);

                return true;
            }

            return false;
        });
    }
}
