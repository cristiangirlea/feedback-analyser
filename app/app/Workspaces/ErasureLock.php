<?php

namespace App\Workspaces;

use App\Models\Workspace;
use Citable\Retrieval\Exceptions\SearchFailed;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Keeps rows with no foreign key to their workspace from outliving it. Who writes one shares
 * the lock, so they never wait for each other; only an erase holds it alone. Imports and
 * grouping never take it.
 */
final class ErasureLock
{
    private const string KEY = "hashtextextended('workspace-erasure', ?)";

    /** Until the transaction ends. False when the workspace is gone. */
    public function share(int $workspace): bool
    {
        DB::select('select pg_advisory_xact_lock_shared('.self::KEY.')', [$workspace], false);

        return Workspace::query()->whereKey($workspace)->exists();
    }

    /** Until the transaction ends, after the workspace row. */
    public function own(int $workspace): void
    {
        DB::select('select pg_advisory_xact_lock('.self::KEY.')', [$workspace], false);
    }

    /**
     * For a search in one snapshot, which would still show a workspace erased after it was taken:
     * the lock and the check come before the search opens its transaction.
     *
     * @template T
     *
     * @param  Closure(): T  $search
     * @return T
     */
    public function during(int $workspace, int $timeoutMilliseconds, Closure $search): mixed
    {
        $held = false;
        try {
            try {
                DB::transaction(function () use ($workspace, $timeoutMilliseconds, &$held): void {
                    // Inside a caller's transaction the limit would outlive this one.
                    if (DB::transactionLevel() === 1) {
                        DB::select("select set_config('statement_timeout', ?, true)", [$timeoutMilliseconds.'ms'], false);
                    }
                    DB::select('select pg_advisory_lock_shared('.self::KEY.')', [$workspace], false);
                    $held = true;
                    Workspace::query()->findOrFail($workspace);
                });
            } catch (QueryException $failure) {
                throw new SearchFailed($failure->getCode());
            }

            return $search();
        } finally {
            if ($held) {
                $this->release($workspace);
            }
        }
    }

    private function release(int $workspace): void
    {
        try {
            DB::select('select pg_advisory_unlock_shared('.self::KEY.')', [$workspace], false);
        } catch (Throwable) {
            // The lock belongs to the session, so it must not outlive a failed release.
            DB::disconnect();
        }
    }
}
