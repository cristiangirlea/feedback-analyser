<?php

namespace App\Console\Commands;

use App\Console\WorkspaceCommand;
use App\Jobs\ProbeWorkspace;
use App\Models\Membership;

final class ProbeWorkspaceCommand extends WorkspaceCommand
{
    protected $signature = 'workspace:probe {--without-context : Queue the job with no workspace, to see it read nothing}';

    protected $description = 'Count the members a command can read, and queue a job that logs what a worker can read';

    protected function handleInWorkspace(int $workspaceId): int
    {
        $this->line(sprintf('command: workspace=%d members=%d', $workspaceId, Membership::query()->count()));

        ProbeWorkspace::dispatch($this->option('without-context') === true ? null : $workspaceId);

        $this->line('queued: the worker logs what the job could read');

        return self::SUCCESS;
    }
}
