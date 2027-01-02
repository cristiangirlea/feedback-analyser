<?php

namespace App\Console\Commands;

use App\Jobs\RetainCommentsJob;
use App\Jobs\WorkspaceJob;
use App\Models\Workspace;
use App\Queue\WaitingJobs;
use App\Support\WorkspaceContext;
use App\Support\WorkspaceLocks;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class QueueRetentionCommand extends Command
{
    protected $signature = 'retention:queue';

    protected $description = 'Queue comment deletion for workspaces with retention on';

    public function handle(WorkspaceContext $context, WorkspaceLocks $locks): int
    {
        $failures = 0;
        $at = now()->getTimestamp();
        foreach (DB::select('select id from app_workspace_ids() as listed(id)') as $listed) {
            $id = (int) $listed->id;
            try {
                $context->run($id, function () use ($id, $locks, $at): void {
                    if (! Workspace::query()->whereKey($id)->whereNotNull('retention_months')->exists()) {
                        return;
                    }
                    // The lock covers both admission and the handover to the next batch.
                    DB::transaction(function () use ($id, $locks, $at): void {
                        if ($locks->ifPresent()?->retention_months !== null && ! WaitingJobs::has(RetainCommentsJob::class, WorkspaceJob::PAYLOAD_KEY, $id)) {
                            Bus::dispatch(new RetainCommentsJob($id, $at));
                        }
                    });
                });
            } catch (Throwable $failure) {
                $failures++;
                Log::error('Retention dispatch failed.', ['workspace_id' => $id, 'exception' => $failure::class]);
            }
        }

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }
}
