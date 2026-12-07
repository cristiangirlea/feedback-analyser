<?php

namespace App\Jobs;

use App\Jobs\Middleware\LeaveNoTransactionOpen;
use App\Support\OpenTransactions;
use App\Support\WorkspaceContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * The base of every queued job that reads or writes workspace rows. The workspace id travels in
 * the payload, and the worker sets it before the job is rebuilt or runs a query and clears it
 * after. A job given no workspace runs with none, and reads no rows. A job can only be
 * dispatched for the workspace that is set at that moment, or for none.
 */
abstract class WorkspaceJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    // The payload key the id travels under: an id, never text.
    public const string PAYLOAD_KEY = 'workspaceId';

    public function __construct(public readonly ?int $workspaceId) {}

    /**
     * Final, so no job can drop it.
     *
     * @return list<object>
     */
    final public function middleware(): array
    {
        return [new LeaveNoTransactionOpen];
    }

    // The class name and nothing a job could put there: it is printed by the worker and kept in the failure record.
    final public function displayName(): string
    {
        return static::class;
    }

    /**
     * What the queue calls when the job has failed for good. It can be called before the job
     * ever started, so it sets the job's own workspace (or none) itself, and it rolls back any
     * transaction the hook left open, on any connection, before the failure is recorded and the
     * workspace cleared.
     */
    final public function failed(Throwable $e): void
    {
        $outside = OpenTransactions::depths();

        try {
            app(WorkspaceContext::class)->runIn($this->workspaceId, function () use ($e): void {
                $this->whenFailed($e);
            });
        } catch (Throwable $fromHook) {
            // Logged as a job's failure, by class names only, like the failure that came before it.
            app(JobFailures::class)->note($fromHook, static::class);

            throw $fromHook;
        } finally {
            OpenTransactions::rollBackTo($outside);
        }
    }

    // For a job to clean up after itself. It runs in the job's workspace; the exception's message may hold text, so it is not for logging.
    protected function whenFailed(Throwable $e): void {}
}
