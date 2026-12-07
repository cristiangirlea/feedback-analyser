<?php

namespace App\Jobs\Middleware;

use App\Jobs\DispatchGuard;
use App\Support\OpenTransactions;
use Closure;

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
        $outside = OpenTransactions::depths();

        try {
            app(DispatchGuard::class)->whileRunning($job, fn () => $next($job));
        } finally {
            OpenTransactions::rollBackTo($outside);
        }
    }
}
