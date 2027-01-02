<?php

namespace App\Jobs\Middleware;

use App\Jobs\DispatchGuard;
use App\Jobs\WorkspaceJob;
use App\Models\Workspace;
use App\Support\OpenTransactions;
use Closure;
use Throwable;

/**
 * Wraps the job's `handle()`. While it runs, the job is known to be running, so the queue
 * leaves a transaction the job is still inside alone. When it ends, well or badly, whatever
 * transaction it left open is rolled back, on every open connection, before the workspace is
 * cleared: a transaction that failed takes no statement, and one left open would never commit.
 */
final class LeaveNoTransactionOpen
{
    /**
     * @param  Closure(object): void  $next
     */
    public function handle(object $job, Closure $next): void
    {
        $id = $job instanceof WorkspaceJob ? $job->workspaceId : null;
        if ($id !== null && ! Workspace::query()->whereKey($id)->exists()) {
            return;
        }

        $outside = OpenTransactions::depths();

        try {
            app(DispatchGuard::class)->whileRunning($job, fn () => $next($job));
        } catch (Throwable $e) {
            // An erase can win the lock while a worker is waiting for a reply.
            OpenTransactions::rollBackTo($outside);
            if ($id === null || Workspace::query()->whereKey($id)->exists()) {
                throw $e;
            }
        } finally {
            OpenTransactions::rollBackTo($outside);
        }
    }
}
