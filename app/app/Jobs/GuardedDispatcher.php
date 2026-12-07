<?php

namespace App\Jobs;

use Illuminate\Bus\Dispatcher;

/**
 * The bus, with one question asked first of every workspace job and every chain: is it for the
 * workspace that is set right now? A workspace job that is run at once goes through the
 * synchronous queue, so it runs in its own workspace, as on a worker, and never in the caller's.
 */
final class GuardedDispatcher extends Dispatcher
{
    public function dispatchToQueue($command)
    {
        if ($this->isGuarded($command)) {
            $guard = $this->container->make(DispatchGuard::class);
            $guard->check($command);
            $guard->pass($command);
        }

        return parent::dispatchToQueue($command);
    }

    public function dispatchNow($command, $handler = null)
    {
        if (! $command instanceof WorkspaceJob) {
            return parent::dispatchNow($command, $handler);
        }

        // The queue itself, running the job it has just set the workspace for.
        if ($this->container->make(DispatchGuard::class)->isRunning($command)) {
            return parent::dispatchNow($command, $handler);
        }

        return $this->dispatchToQueue($command->onConnection('sync'));
    }

    // Asked now, not when the response has gone and the workspace with it.
    public function dispatchAfterResponse($command, $handler = null)
    {
        if ($this->isGuarded($command)) {
            $this->container->make(DispatchGuard::class)->check($command);
        }

        parent::dispatchAfterResponse($command, $handler);
    }

    private function isGuarded(mixed $command): bool
    {
        return $command instanceof WorkspaceJob || (is_object($command) && ($command->chained ?? []) !== []);
    }
}
