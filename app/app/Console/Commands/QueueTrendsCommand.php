<?php

namespace App\Console\Commands;

use App\Jobs\TrendWorkspaceJob;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Throwable;

final class QueueTrendsCommand extends Command
{
    protected $signature = 'trends:queue';

    protected $description = 'Queue trend checks for workspaces with dated comments';

    public function handle(WorkspaceContext $context): int
    {
        $queued = 0;
        $failures = 0;
        foreach (DB::select('select id from app_workspace_ids() as listed(id)') as $listed) {
            $id = (int) $listed->id;
            try {
                if ($context->run($id, fn () => Bus::dispatch(new TrendWorkspaceJob($id))) !== false) {
                    $queued++;
                }
            } catch (Throwable $e) {
                $failures++;
                report($e);
            }
        }
        $this->line("workspaces queued: {$queued}");

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }
}
