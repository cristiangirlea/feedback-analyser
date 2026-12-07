<?php

namespace App\Support;

use Closure;

/**
 * The workspace the current request, job or command acts in.
 *
 * Bound once per request or job. It is the only thing the query scope reads,
 * and the one place a database-level session setting would hook into.
 */
final class WorkspaceContext
{
    private ?int $workspaceId = null;

    /** @var list<int|null> */
    private array $suspended = [];

    public function id(): ?int
    {
        return $this->workspaceId;
    }

    public function set(int $workspaceId): void
    {
        $this->workspaceId = $workspaceId;
    }

    public function clear(): void
    {
        $this->workspaceId = null;
    }

    // A job starts with no workspace, whatever the code that dispatched it had set.
    public function suspend(): void
    {
        $this->suspended[] = $this->workspaceId;
        $this->workspaceId = null;
    }

    public function resume(): void
    {
        if ($this->suspended !== []) {
            $this->workspaceId = array_pop($this->suspended);
        }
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
        $previous = $this->workspaceId;
        $this->workspaceId = $workspaceId;

        try {
            return $callback();
        } finally {
            $this->workspaceId = $previous;
        }
    }
}
