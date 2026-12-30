<?php

use App\Models\AnalysisRun;
use App\Models\Segment;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use App\Support\WorkspaceLocks;
use App\Themes\ThemeCentres;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

// Only the browser stack's synthetic workspace can receive a new member.
$id = filter_input(INPUT_POST, 'theme', FILTER_VALIDATE_INT);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ! $id || $id < 1) {
    http_response_code(400);

    return;
}

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$workspace = (int) getenv('FIXTURE_WORKSPACE');
$joined = app(WorkspaceContext::class)->run($workspace, fn () => DB::transaction(function () use ($workspace, $id): int {
    app(WorkspaceLocks::class)->workspace();
    $model = Workspace::query()->findOrFail($workspace)->embedding_model_id;
    $theme = Theme::query()->whereIn('status', Theme::OPEN)->findOrFail($id);
    $segment = Segment::query()->whereNotIn('id', ThemeAssignment::query()->select('segment_id'))->orderBy('id')->firstOrFail();
    $run = AnalysisRun::query()->create(['kind' => 'themes_assign', 'status' => 'succeeded']);
    ThemeAssignment::query()->create(['theme_id' => $theme->id, 'segment_id' => $segment->id, 'analysis_run_id' => $run->id]);
    ThemeCentres::placed($model, $run->id);

    return $segment->id;
}));

echo $joined;
