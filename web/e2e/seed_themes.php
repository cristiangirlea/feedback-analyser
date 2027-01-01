<?php

use App\Investigations\Brief;
use App\Models\AgentRun;
use App\Models\Alert;
use App\Models\Draft;
use App\Models\Membership;
use App\Models\Sentiment;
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
        if ($bulk) {
            $comments[25]->update(['masked_text' => 'Umbrella number 26 leaked. <script>alert(1)</script> [link](https://example.invalid/)']);
        }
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
        seedInvestigations($themes, $comments, $bulk);
        if ($bulk) {
            // Two finished weeks with different denominators exercise each trend and an alert.
            $sentiment = RegisteredModel::query()->createOrFirst([
                'task' => 'classify', 'name' => 'stub-classifier', 'revision' => str_repeat('1', 40), 'file_hash' => str_repeat('d', 64),
            ]);
            Workspace::query()->whereKey($workspace)->update(['sentiment_model_id' => $sentiment->id]);
            foreach ($comments as $index => $comment) {
                if ($index >= 52) {
                    $comment->update(['commented_at' => $index < 54 ? '2026-11-12' : '2026-11-10']);
                }
            }
            foreach ([43 => [0, 52, 53], 44 => [1, 2, 3, 4, 5, 54, 55, 56], 45 => [6, 57], 46 => [58], 47 => [7, 8]] as $group => $indices) {
                foreach ($indices as $index) {
                    $part = Segment::query()->create([
                        'comment_id' => $comments[$index]->id, 'ordinal' => 1, 'start_offset' => 0, 'end_offset' => 8, 'masked_text' => 'Umbrella',
                    ]);
                    if ($group !== 47) {
                        ThemeAssignment::query()->create(['theme_id' => $themes[$group]->id, 'segment_id' => $part->id, 'analysis_run_id' => $run->id]);
                    }
                    Sentiment::query()->create(['segment_id' => $part->id, 'model_id' => $sentiment->id, 'label' => 'negative', 'score' => 1]);
                    if ($index === 53 || $index === 8) {
                        $extra = Segment::query()->create([
                            'comment_id' => $comments[$index]->id, 'ordinal' => 2, 'start_offset' => 9, 'end_offset' => 15, 'masked_text' => 'number',
                        ]);
                        if ($group !== 47) {
                            ThemeAssignment::query()->create(['theme_id' => $themes[$group]->id, 'segment_id' => $extra->id, 'analysis_run_id' => $run->id]);
                        }
                        Sentiment::query()->create(['segment_id' => $extra->id, 'model_id' => $sentiment->id, 'label' => 'positive', 'score' => 1]);
                    }
                }
            }
            Alert::query()->create(['theme_id' => $themes[43]->id, 'week_start' => '2026-11-09', 'figures' => ['mentions' => 2]]);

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

function seedInvestigations(array $themes, $comments, bool $bulk): void
{
    $owner = Membership::query()->where('role', 'owner')->sole()->user_id;
    $counts = ['mentions' => 2, 'negative' => 1, 'mixed' => 0];
    $brief = [
        'changed' => 'More reports of delays.', 'cause_guess' => 'A late dispatch.',
        'type' => 'internal_ticket', 'text' => 'Check the dispatch dates.', 'doubt' => true,
        'figures' => $counts + [
            'first' => $counts + ['from' => '2026-10-12', 'to' => '2026-11-08', 'comments' => 8, 'share' => 0.25],
            'second' => $counts + ['from' => '2026-11-09', 'to' => '2026-11-15', 'comments' => 4, 'share' => 0.5],
        ],
        'evidence' => [
            ['comment_id' => $comments[0]->id, 'quote' => $bulk ? 'Umbrella number 1' : 'parcel came late'],
            ['comment_id' => $comments[1]->id, 'quote' => $bulk ? 'Umbrella number 2' : 'Great fit'],
        ],
    ];
    $seed = function (int $theme, string $status, array $data, ?string $reason = null, bool $approved = false) use ($themes, $owner): void {
        $run = new AgentRun(['theme_id' => $themes[$theme]->id, 'started_by' => $owner, 'status' => $status]);
        $run->reason = $reason;
        $decision = $approved ? 'approved' : (in_array($status, ['approved', 'rejected'], true) ? $status : null);
        $run->decision = $decision;
        $run->saveOrFail();
        if ($data === []) {
            return;
        }
        $draft = new Draft(Brief::fields($data) + ['agent_run_id' => $run->id, 'status' => $decision ?? 'pending']);
        if ($decision !== null) {
            $draft->reviewer_id = $owner;
            $draft->reviewed_at = now();
        }
        $draft->saveOrFail();
    };
    if (! $bulk) {
        $seed(0, 'approved', $brief);

        return;
    }
    $seed(0, 'awaiting_approval', $brief);
    $seed(1, 'awaiting_approval', $brief);
    $seed(2, 'awaiting_approval', $brief);
    $seed(3, 'running', []);
    $seed(4, 'stopped', [], 'tool_calls');
    $seed(0, 'rejected', $brief);
    $seed(0, 'failed', $brief, 'analyst_failed', approved: true);
    $brief['evidence'][1] = ['comment_id' => $comments[25]->id, 'quote' => $comments[25]->masked_text];
    $seed(0, 'approved', $brief);
    foreach ($brief['evidence'] as &$citation) {
        $citation['quote'] = null;
    }
    $seed(0, 'approved', $brief);
    $seed(0, 'failed', [], 'age_limit');
}
