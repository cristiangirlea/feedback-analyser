<?php

namespace App\Console\Commands;

use App\Imports\Uploads;
use App\Models\FailedJob;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SweepWorkspacesCommand extends Command
{
    protected $signature = 'workspaces:sweep';

    protected $description = 'Remove search records, job failures and uploads left after workspace erasure';

    public function handle(Uploads $uploads, WorkspaceContext $context): int
    {
        $searches = DB::scalar('select sweep_workspace_searches()');
        $jobs = FailedJob::query()->whereNotNull('job_workspace_id')
            ->whereRaw('not exists (select from app_workspace_ids() as live(id) where live.id = job_workspace_id)')
            ->delete();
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

        $this->line("search records deleted: {$searches}, job failures deleted: {$jobs}, uploads deleted: {$files}");
        if ($failures > 0) {
            $this->line("could not be dealt with: {$failures}");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
