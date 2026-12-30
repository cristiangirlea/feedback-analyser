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
        $names = $bulk ? array_map(fn ($n) => 'Umbrellas '.$n, range(1, 48)) : [
            'Delivery', 'Shop', 'Depot', 'Refund', 'Returns', 'Exchange', 'Packing', 'Postage',
            'Bags', 'Baskets', 'Tracking', 'Labels', 'Dispatch',
        ];
        foreach ($names as $index => $name) {
            $themes[] = Theme::query()->create([
                'name' => $name, 'keywords' => [['term' => strtolower($name), 'weight' => 1]],
                'description' => $name === 'Delivery' ? "Late \u{202e}<b>parcels</b>" : null,
                'status' => $name === 'Delivery' || ($bulk && $index >= 43) ? Theme::PROPOSED : Theme::ACTIVE,
                'named_by' => $name === 'Shop' ? 'person' : 'model', 'analysis_run_id' => $run->id,
            ]);
        }

        $members = [];
        $comments = Comment::query()->orderBy('id')->get();
        foreach ($comments as $index => $comment) {
            $text = $comment->masked_text;
            $pieces = $bulk || $index < 3 ? [$text] : explode(' ', $text);
            if (! $bulk && $index === 1) {
                $pieces = [mb_substr($text, 0, -11), '##', '########', '.'];
            }
            if (! $bulk && $index === 5) {
                $pieces = [...array_slice($pieces, 0, 4), 'sad', 'ly', '.'];
            }
            $offset = 0;
            foreach ($pieces as $ordinal => $piece) {
                $end = $offset + mb_strlen($piece);
                $segment = Segment::query()->create([
                    'comment_id' => $comment->id, 'ordinal' => $ordinal, 'start_offset' => $offset, 'end_offset' => $end, 'masked_text' => $piece,
                ]);
                $offset = $end + (int) (mb_substr($text, $end, 1) === ' ');
                $vector = array_fill(0, 384, 0);
                $axis = $bulk ? (int) ($index === $comments->count() - 1) : (int) (count($members) % 2);
                $vector[$axis] = 1;
                Embedding::query()->create(['segment_id' => $segment->id, 'model_id' => $model->id, 'embedding' => '['.implode(',', $vector).']']);
                $members[] = $segment->id;
            }
        }
        $groups = $bulk ? [$members] : [
            [0, 1, 2, 3, 4, 5], [6], [7], [8], [9, 10], [11], [12], [13],
            [14, 15, 16], [17, 18, 19], [20, 21], [22], [23],
        ];
        foreach ($groups as $index => $ids) {
            foreach ($ids as $id) {
                ThemeAssignment::query()->create(['theme_id' => $themes[$index]->id, 'segment_id' => $bulk ? $id : $members[$id], 'analysis_run_id' => $run->id]);
            }
        }
        ThemeCentres::placed($model->id, $run->id);
        if ($bulk) {
            ThemeSuggestion::query()->create([
                'kind' => 'split', 'theme_id' => $themes[0]->id, 'parts' => array_chunk(array_slice($members, 0, 7), 1), 'analysis_run_id' => $run->id,
            ]);

            return;
        }
        ThemeExemplar::query()->create(['theme_id' => $themes[0]->id, 'segment_id' => $members[1]]);
        ThemeSuggestion::query()->create([
            'kind' => 'split', 'theme_id' => $themes[8]->id, 'parts' => [[$members[14]], [$members[15]]], 'analysis_run_id' => $run->id,
        ]);
        foreach ([7, 8, 9, 10, 11, 12] as $index) {
            ThemeSuggestion::query()->create([
                'kind' => 'merge', 'theme_id' => $themes[6]->id, 'other_theme_id' => $themes[$index]->id, 'distance' => 0.1, 'analysis_run_id' => $run->id,
            ]);
        }
    });
});
