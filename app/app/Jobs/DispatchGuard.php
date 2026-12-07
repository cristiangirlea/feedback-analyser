<?php

namespace App\Jobs;

use App\Exceptions\WorkspaceContextException;
use App\Support\WorkspaceContext;
use Throwable;
use WeakMap;

/**
 * A workspace job is dispatched for the workspace that is set when dispatch is called, or for
 * none; a chain is judged whole, so its head never runs when a later member would be refused.
 * The question is asked on every call. The only thing kept is one pass for the payload of that
 * one dispatch, because a queue may build it later: after the transaction commits, when another
 * workspace, or none, can be set.
 */
final class DispatchGuard
{
    /** @var WeakMap<object, true> jobs the bus has let through and whose payload is still to be built */
    private WeakMap $passed;

    /** @var WeakMap<object, int> jobs a queue is running right now, by how deep */
    private WeakMap $running;

    public function __construct()
    {
        $this->passed = new WeakMap;
        $this->running = new WeakMap;
    }

    // Asked by the bus on every dispatch.
    public function check(object $job): void
    {
        $current = app(WorkspaceContext::class)->id();

        foreach ($this->workspacesOf($job) as $workspaceId) {
            if ($workspaceId !== null && $workspaceId !== $current) {
                throw WorkspaceContextException::dispatch(class_basename($job));
            }
        }
    }

    public function pass(object $job): void
    {
        $this->passed[$job] = true;
    }

    // Asked when the payload is built: once for a job the bus let through, and in full for one pushed on a queue directly.
    public function checkPayload(object $job): void
    {
        if (isset($this->passed[$job])) {
            unset($this->passed[$job]);

            return;
        }

        $this->check($job);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $run
     * @return T
     */
    public function whileRunning(object $job, callable $run): mixed
    {
        $this->running[$job] = ($this->running[$job] ?? 0) + 1;

        try {
            return $run();
        } finally {
            if (--$this->running[$job] <= 0) {
                unset($this->running[$job]);
            }
        }
    }

    public function isRunning(object $job): bool
    {
        return isset($this->running[$job]);
    }

    public function anyRunning(): bool
    {
        return count($this->running) > 0;
    }

    /**
     * The workspace of the job and of every member of its chain. A member that is not a
     * workspace job runs with none. A chain is for one workspace or for none, never both.
     *
     * @return list<int|null>
     */
    private function workspacesOf(object $job): array
    {
        $workspaces = [$job instanceof WorkspaceJob ? $job->workspaceId : null];

        foreach ($job->chained ?? [] as $serialised) {
            try {
                $member = is_string($serialised) ? unserialize($serialised) : $serialised;
            } catch (Throwable) {
                $member = null;
            }

            $workspaces[] = $member instanceof WorkspaceJob ? $member->workspaceId : null;
        }

        if (count(array_unique($workspaces, SORT_REGULAR)) > 1) {
            throw WorkspaceContextException::dispatch(class_basename($job).' chain');
        }

        return $workspaces;
    }
}
