<?php

namespace App\Jobs;

use App\Masking\MaskingClock;
use App\Support\WorkspaceLocks;
use App\Themes\GroupingProcessor;
use App\Themes\NamingProcessor;
use App\Themes\ThemesSettings;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

final class NameWorkspaceJob extends WorkspaceJob
{
    public int $tries = 3;

    public int $timeout;

    public function __construct(?int $workspaceId)
    {
        parent::__construct($workspaceId);
        $this->timeout = Config::integer('themes.name_job_timeout');
    }

    public function queue(Queue $queue, self $job): mixed
    {
        if (! $queue instanceof DatabaseQueue || $job->workspaceId === null) {
            return $queue->push($job);
        }

        return DB::transaction(function () use ($queue, $job) {
            if (app(WorkspaceLocks::class)->ifPresent() === null) {
                return false;
            }
            if (NamingProcessor::held() || DB::table('jobs')
                ->whereRaw("payload::jsonb ->> 'displayName' = ?", [self::class])
                ->whereRaw("payload::jsonb ->> 'workspaceId' = ?", [(string) $job->workspaceId])
                ->exists()) {
                return false;
            }

            return $job->pushTo($queue);
        });
    }

    private function pushTo(Queue $queue): mixed
    {
        return $this->delay === null ? $queue->push($this) : $queue->later($this->delay, $this);
    }

    public function handle(NamingProcessor $processor): void
    {
        if ($this->workspaceId === null) {
            return;
        }
        $started = app(MaskingClock::class)->now();
        $deadline = $started + $this->timeout - ThemesSettings::END_MARGIN_SECONDS;
        $delay = $processor->run($this->workspaceId, $started + Config::integer('themes.name_job_seconds'), $deadline);
        if ($delay === null || $this->job instanceof SyncJob) {
            return;
        }

        DB::transaction(function () use ($deadline, $delay) {
            GroupingProcessor::limit($deadline);
            app(WorkspaceLocks::class)->workspace();
            GroupingProcessor::limit($deadline);
            $this->job?->delete();
            dispatch((new self($this->workspaceId))->delay($delay));
        });
    }
}
