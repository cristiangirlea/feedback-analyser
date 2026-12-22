<?php

namespace App\Themes;

use App\Jobs\GroupWorkspaceJob;
use App\Models\AnalysisRun;
use App\Models\Embedding;
use App\Models\Segment;
use App\Models\ThemeAssignment;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Queues the grouping stage in every workspace with work for it: `assign` where a segment with a
 * vector of the current model was never offered to the themes, `group` where one has no theme.
 * A workspace whose last run failed for a reason a person must deal with waits an hour.
 */
final class ThemesSchedule
{
    // How often the schedule offers new segments to the themes, in minutes.
    public const int ASSIGN_MINUTES = 5;

    // How long a workspace waits after a failure a person must deal with.
    public const int HOLD_MINUTES = 60;

    private int $failures = 0;

    public function __construct(private readonly WorkspaceContext $context) {}

    // How many workspaces had a run queued.
    public function queue(string $mode): int
    {
        $queued = 0;
        $this->failures = 0;

        // Ids only, through the one database function that lists them; each is read inside itself.
        foreach (DB::select('select id from app_workspace_ids() as listed(id)') as $listed) {
            $workspaceId = (int) $listed->id;

            try {
                $queued += $this->context->run($workspaceId, fn (): bool => $this->consider($workspaceId, $mode)) ? 1 : 0;
            } catch (Throwable $e) {
                $this->failures++;
                report($e);
            }
        }

        return $queued;
    }

    public function failures(): int
    {
        return $this->failures;
    }

    private function consider(int $workspaceId, string $mode): bool
    {
        $last = AnalysisRun::query()->whereIn('kind', GroupingProcessor::KINDS)->orderByDesc('id')->first(['status', 'reason', 'finished_at']);

        if ($last !== null && $last->status === 'failed' && in_array($last->reason, GroupingProcessor::FOR_A_PERSON, true)
            && $last->finished_at !== null && $last->finished_at->gt(now()->utc()->subMinutes(self::HOLD_MINUTES))) {
            return false;
        }

        $waiting = Segment::query()
            ->whereIn('id', Embedding::query()->ofCurrentModel()->whereNotNull('segment_id')->select('segment_id'))
            ->whereNotIn('id', ThemeAssignment::query()->select('segment_id'))
            ->when($mode === GroupingProcessor::ASSIGN, fn ($query) => $query->whereNull('theme_checked_at'))
            ->exists();

        if (! $waiting) {
            return false;
        }

        GroupWorkspaceJob::dispatch($workspaceId, $mode);

        return true;
    }
}
