<?php

use App\Models\AnalysisRun;
use App\Models\Comment;
use App\Models\Embedding;
use App\Models\RegisteredModel;
use App\Models\Segment;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Models\ThemeExemplar;
use App\Models\ThemeSuggestion;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use App\Themes\ThemeCentres;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$workspace = (int) $argv[1];
app(WorkspaceContext::class)->run($workspace, function () use ($workspace): void {
    DB::transaction(function () use ($workspace): void {
        $model = RegisteredModel::query()->createOrFirst([
            'task' => 'embed', 'name' => 'stub-embed-not-a-model', 'revision' => str_repeat('1', 40), 'file_hash' => str_repeat('c', 64),
        ]);
        Workspace::query()->whereKey($workspace)->update(['embedding_model_id' => $model->id]);
        $run = AnalysisRun::query()->create(['kind' => 'themes_group', 'status' => 'succeeded']);
        $themes = [];
        $bulk = Comment::query()->count() > 6;
        $names = $bulk ? array_map(fn ($n) => 'Umbrellas '.$n, range(1, 48)) : ['Delivery', 'Shop', 'Depot', 'Refund'];
        foreach ($names as $index => $name) {
            $themes[] = Theme::query()->create([
                'name' => $name, 'keywords' => [['term' => strtolower($name), 'weight' => 1]],
                'description' => $name === 'Delivery' ? "Late \u{202e}<b>parcels</b>" : null,
                'status' => $name === 'Delivery' || $index >= 43 ? Theme::PROPOSED : Theme::ACTIVE,
                'named_by' => $name === 'Shop' ? 'person' : 'model', 'analysis_run_id' => $run->id,
            ]);
        }

        // Two equal vectors and a third direction give a repeatable split with a multi-member group.
        $members = [];
        $comments = Comment::query()->orderBy('id')->get();
        foreach ($comments as $index => $comment) {
            $text = $comment->masked_text;
            $segment = Segment::query()->create([
                'comment_id' => $comment->id, 'ordinal' => 0, 'start_offset' => 0, 'end_offset' => mb_strlen($text), 'masked_text' => $text,
            ]);
            $vector = array_fill(0, 384, 0);
            $axis = $bulk ? (int) ($index === $comments->count() - 1) : max(0, $index - 1);
            $vector[$axis] = 1;
            Embedding::query()->create(['segment_id' => $segment->id, 'model_id' => $model->id, 'embedding' => '['.implode(',', $vector).']']);
            $theme = $themes[$bulk ? 0 : max(0, $index - 2)];
            ThemeAssignment::query()->create(['theme_id' => $theme->id, 'segment_id' => $segment->id, 'analysis_run_id' => $run->id]);
            $members[] = $segment->id;
        }
        ThemeCentres::placed($model->id, $run->id);
        if ($bulk) {
            return;
        }
        ThemeExemplar::query()->create(['theme_id' => $themes[0]->id, 'segment_id' => $members[1]]);
        ThemeSuggestion::query()->create([
            'kind' => 'split', 'theme_id' => $themes[0]->id, 'parts' => [[$members[0], $members[1]], [$members[2]]], 'analysis_run_id' => $run->id,
        ]);
        ThemeSuggestion::query()->create([
            'kind' => 'merge', 'theme_id' => $themes[1]->id, 'other_theme_id' => $themes[2]->id, 'distance' => 0.1, 'analysis_run_id' => $run->id,
        ]);
    });
});
