<?php

use App\Jobs\TrendWorkspaceJob;
use App\Models\AnalysisRun;
use App\Models\Comment;
use App\Models\Segment;
use App\Models\Source;
use App\Models\ThemeAssignment;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/themes.php';

function trendWeek(Workspace $workspace, string $date, int $total, int $mentions, int $theme, ?Source $source = null): void
{
    $source ??= sourceIn($workspace);
    inWorkspace($workspace, function () use ($date, $total, $mentions, $theme, $source) {
        $run = AnalysisRun::query()->create(['kind' => 'themes_group', 'status' => 'succeeded']);
        for ($i = 0; $i < $total; $i++) {
            $comment = Comment::query()->create(['source_id' => $source->id, 'masked_text' => 'Parcel', 'dedup_key' => bin2hex(random_bytes(32)), 'commented_at' => $date]);
            if ($i < $mentions) {
                $part = Segment::query()->create(['comment_id' => $comment->id, 'ordinal' => 0, 'start_offset' => 0, 'end_offset' => 6, 'masked_text' => 'Parcel']);
                ThemeAssignment::query()->create(['segment_id' => $part->id, 'theme_id' => $theme, 'analysis_run_id' => $run->id]);
            }
        }
    });
}

function judgeTrends(Workspace $workspace): void
{
    inWorkspace($workspace, fn () => (new TrendWorkspaceJob($workspace->id))->handle());
}

function trendJobs(): int
{
    return DB::table('jobs')->whereRaw("payload::jsonb ->> 'displayName' = ?", [TrendWorkspaceJob::class])->count();
}
