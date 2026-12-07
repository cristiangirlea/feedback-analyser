<?php

namespace App\Jobs;

use App\Models\Membership;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Shows that a worker runs and what a job can read: the members of its workspace, counted
 * through the model and again with a bare query that only the database's policies confine.
 */
final class ProbeWorkspace extends WorkspaceJob
{
    public function handle(): void
    {
        Log::info(sprintf(
            'workspace probe: workspace=%s members=%d rows=%d',
            $this->workspaceId ?? 'none',
            Membership::query()->count(),
            DB::table('memberships')->count(),
        ));
    }
}
