<?php

namespace App\Support;

use Closure;
use Throwable;

/**
 * The workspace the current request, job or command acts in.
 *
 * Bound once per request or job. It is the only thing the query scope reads, and every change
 * is written to the database session, where the row-level security policies read it. A change
 * that cannot be written there does not happen here either.
 */
final class WorkspaceContext
{
    private ?int $workspaceId = null;

    /** @var list<int|null> */
    private array $outside = [];

    public function __construct(private readonly WorkspaceSession $session) {}

    public function id(): ?int
    {
        return $this->workspaceId;
    }

    public function set(int $workspaceId): void
    {
        $this->move($workspaceId, always: true);
    }

    public function clear(): void
    {
        $this->move(null, always: true);
    }

    // A job starts with the workspace its payload names or with none, whatever the code that dispatched it had set.
    public function enterJob(?int $workspaceId): void
    {
        $outside = $this->workspaceId;
        $this->move($workspaceId, always: true);
        $this->outside[] = $outside;
    }

    public function leaveJob(): void
    {
        $this->move(array_pop($this->outside), always: true);
    }

    /**
     * Run the callback in a workspace, then restore what was set before.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(int $workspaceId, Closure $callback): mixed
    {
        return $this->runIn($workspaceId, $callback);
    }

    /**
     * The same for a workspace or for none, which is what a job's own failure hook needs.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function runIn(?int $workspaceId, Closure $callback): mixed
    {
        $previous = $this->workspaceId;
        $this->move($workspaceId);

        try {
            return $callback();
        } finally {
            $this->move($previous);
        }
    }

    /**
     * The session is written first in effect: if that fails, the context is what it was, the
     * session is asked to be that again, and the failure goes to the caller.
     */
    private function move(?int $workspaceId, bool $always = false): void
    {
        if (! $always && $workspaceId === $this->workspaceId) {
            return;
        }

        $previous = $this->workspaceId;
        $this->workspaceId = $workspaceId;

        try {
            $this->session->apply($workspaceId);
        } catch (Throwable $e) {
            // Leaving a workspace always takes effect here: with none set the scope matches no row.
            if ($workspaceId !== null) {
                $this->workspaceId = $previous;
            }

            try {
                $this->session->apply($this->workspaceId);
            } catch (Throwable) {
                // The session is beyond writing; a new one begins in the workspace of the context.
            }

            throw $e;
        }
    }
}
