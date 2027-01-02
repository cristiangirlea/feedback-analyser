<?php

namespace App\Jobs;

use App\Comments\CommentDeletion;
use App\Comments\Retention;
use App\Support\Audit;
use App\Support\WorkspaceContext;
use App\Support\WorkspaceLocks;
use Carbon\CarbonImmutable;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class RetainCommentsJob extends WorkspaceJob
{
    public int $tries = 3;

    public int $timeout = 60;

    public int $backoff = 60;

    public function __construct(?int $workspaceId, public readonly ?int $scheduledAt = null)
    {
        parent::__construct($workspaceId);
    }

    public function handle(): void
    {
        if ($this->workspaceId === null || $this->workspaceId !== app(WorkspaceContext::class)->id()) {
            return;
        }

        DB::transaction(function (): void {
            DB::select("select set_config('statement_timeout', '30s', true), set_config('lock_timeout', '10s', true)");
            $workspace = app(WorkspaceLocks::class)->ifPresent();
            if ($workspace?->retention_months === null) {
                return;
            }

            $limit = Config::integer('retention.batch_size');
            $at = $this->scheduledAt ?? now()->getTimestamp();
            $retention = new Retention($workspace->retention_months, CarbonImmutable::createFromTimestampUTC($at));
            $ids = $retention->comments()->limit($limit + 1)->pluck('id')->all();
            $more = count($ids) > $limit;
            if ($more) {
                array_pop($ids);
            }
            if ($ids === []) {
                return;
            }

            CommentDeletion::batch($ids);
            $count = count($ids);
            Audit::record('comments.expired', 'comment_count', $count);
            if ($more && ! $this->job instanceof SyncJob) {
                // A worker lost after commit must leave only the next batch to be picked up.
                self::dispatch($workspace->id, $at);
                $this->job?->delete();
            }
            DB::afterCommit(fn () => Log::info('comments.expired', ['workspace_id' => $this->workspaceId, 'count' => $count]));
        });
    }
}
