<?php

namespace App\Console\Commands;

use App\Imports\Uploads;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SweepWorkspacesCommand extends Command
{
    protected $signature = 'workspaces:sweep';

    protected $description = 'Remove uploads left after a workspace was erased';

    public function handle(Uploads $uploads, WorkspaceContext $context): int
    {
        $files = 0;
        $failures = 0;
        foreach ($uploads->workspaces() as $id) {
            try {
                if (! $context->run($id, fn () => Workspace::query()->whereKey($id)->exists())) {
                    $files += $uploads->sweepWorkspace($id);
                }
            } catch (Throwable $e) {
                $failures++;
                Log::error('Workspace upload sweep failed.', ['exception' => $e::class]);
            }
        }

        $this->line("uploads deleted: {$files}");
        if ($failures > 0) {
            $this->line("could not be dealt with: {$failures}");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
