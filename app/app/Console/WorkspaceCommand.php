<?php

namespace App\Console;

use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Symfony\Component\Console\Input\InputOption;

/**
 * The base of every console command that reads or writes workspace rows. The workspace is
 * given with --workspace and set for the length of the command; a command that is not built
 * on this runs with no workspace, and reads no rows.
 */
abstract class WorkspaceCommand extends Command
{
    public function __construct()
    {
        parent::__construct();

        $this->addOption('workspace', null, InputOption::VALUE_REQUIRED, 'The id of the workspace to act in');
    }

    final public function handle(WorkspaceContext $context): int
    {
        $given = $this->option('workspace');
        $given = is_scalar($given) ? (string) $given : '';

        if (preg_match('/\A[1-9][0-9]{0,17}\z/', $given) !== 1) {
            $this->error('Give the workspace with --workspace=<id>.');

            return self::INVALID;
        }

        return $context->run((int) $given, function () use ($given): int {
            if (Workspace::query()->find((int) $given) === null) {
                $this->error("There is no workspace {$given}.");

                return self::FAILURE;
            }

            return $this->handleInWorkspace((int) $given);
        });
    }

    abstract protected function handleInWorkspace(int $workspaceId): int;
}
