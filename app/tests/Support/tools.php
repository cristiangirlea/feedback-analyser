<?php

use App\Enums\AgentRunStatus;
use App\Investigations\Brief;
use App\Models\AgentRun;
use App\Models\Alert;
use App\Models\AnalysisRun;
use App\Models\Comment;
use App\Models\Draft;
use App\Models\RegisteredModel;
use App\Models\Segment;
use App\Models\Sentiment;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Models\Workspace;
use App\Services\RunTokens;
use App\Themes\Mentions;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/themes.php';

function investigation(string $tag = 'North'): object
{
    $owner = actor(userAttributes: ['name' => "Person {$tag}"]);
    $workspace = $owner->workspace;
    renameWorkspace($workspace, "Company {$tag}");
    $source = sourceIn($workspace, "File {$tag}");
    $theme = themeIn($workspace, axis(0));
    $other = themeIn($workspace, axis(0, 0.75), Theme::PROPOSED);
    $closed = themeIn($workspace, axis(0), Theme::ARCHIVED);
    $merged = themeIn($workspace, axis(0), Theme::MERGED);
    $foreignModel = themeIn($workspace, axis(0));
    $text = "Parcel {$tag} [PERSON] ".str_repeat('猫', 510);

    return inWorkspace($workspace, function () use ($owner, $workspace, $source, $theme, $other, $closed, $merged, $foreignModel, $text, $tag) {
        $model = fn ($task) => RegisteredModel::query()->createOrFirst(['task' => $task, 'name' => 'different', 'revision' => 'r', 'file_hash' => 'h'])->id;
        $sentiment = $model('classify');
        Workspace::query()->whereKey($workspace->id)->update(['sentiment_model_id' => $sentiment]);
        Theme::query()->whereKey($theme)->update(['name' => "Delivery {$tag}", 'description' => "Delay {$tag}"]);
        Theme::query()->whereKey($other)->update(['name' => "Timing {$tag}"]);
        Theme::query()->whereKey($merged)->update(['merged_into_id' => $theme]);
        Theme::query()->whereKey($foreignModel)->update(['centre_model_id' => $model('embed')]);
        $analysis = AnalysisRun::query()->create(['kind' => 'themes_group', 'status' => 'succeeded']);
        $ids = [];
        foreach ([
            ['2026-01-04 23:59:59', [[$theme, 'negative'], [$theme, 'negative'], [$other, 'negative'], [$other, 'neutral'], [$closed, 'negative']]],
            ['2026-01-05 00:00:00', [[$theme, 'positive'], [$theme, 'negative']]],
            [null, [[$theme, 'negative']]],
            ['2026-01-04', []],
        ] as $index => [$date, $parts]) {
            $comment = commentIn($workspace, $source, $index === 0 ? $text : "Parcel {$tag} {$index}", [], [
                'commented_at' => $date, 'external_id' => "external-{$tag}-{$index}", 'rating' => $index + 1,
                'language' => 'en', 'labels' => ['private' => "label-{$tag}"],
            ]);
            $ids[] = $comment->id;
            foreach ($parts as $ordinal => [$id, $label]) {
                $part = Segment::query()->create(['comment_id' => $comment->id, 'ordinal' => $ordinal, 'start_offset' => 0, 'end_offset' => 6, 'masked_text' => 'Parcel']);
                ThemeAssignment::query()->create(['segment_id' => $part->id, 'theme_id' => $id, 'analysis_run_id' => $analysis->id]);
                Sentiment::query()->create(['segment_id' => $part->id, 'label' => $label, 'model_id' => $sentiment, 'score' => 1]);
            }
        }
        Alert::query()->create(['theme_id' => $theme, 'week_start' => '2026-01-05', 'figures' => ['mentions' => 1]]);
        $run = AgentRun::query()->create(['theme_id' => $theme, 'started_by' => $owner->user->id, 'status' => AgentRunStatus::Running]);
        $issued = app(RunTokens::class)->issue($run);

        return (object) compact('owner', 'workspace', 'run', 'issued', 'theme', 'other', 'merged', 'ids', 'text', 'tag');
    });
}

function toolArguments(object $case): array
{
    $theme = ['theme_id' => $case->theme];

    return [
        'compare_periods' => $theme + [
            'first' => ['from' => '2026-01-04', 'to' => '2026-01-04'],
            'second' => ['from' => '2026-01-05', 'to' => '2026-01-05'],
        ],
        'get_comment' => ['comment_id' => $case->ids[0]],
        'related_themes' => $theme,
        'search_comments' => $theme,
        'theme_stats' => $theme,
    ];
}

function invokeTool(object $case, string $tool, ?array $arguments = null): TestResponse
{
    return call($case->issued->plainText, 'POST', 'internal/v1/tools/'.$tool, $arguments ?? toolArguments($case)[$tool]);
}

function exampleBrief(object $case): array
{
    $counts = ['mentions' => 2, 'negative' => 1, 'mixed' => 0];
    $period = $counts + ['comments' => 4, 'share' => 0.5];

    return [
        'changed' => 'More delays', 'cause_guess' => 'Possibly a shortage', 'text' => 'Review deliveries', 'type' => 'internal_ticket',
        'evidence' => [
            ['comment_id' => $case->ids[0], 'quote' => 'Parcel '.$case->tag],
            ['comment_id' => $case->ids[1], 'quote' => 'Parcel '.$case->tag.' 1'],
        ],
        'doubt' => false,
        'figures' => $counts + [
            'first' => $period + ['from' => '2025-12-08', 'to' => '2026-01-04'],
            'second' => $period + ['from' => '2026-01-05', 'to' => '2026-01-11'],
        ],
    ];
}

function reviewFixture(object $owner, int $theme, string $status = 'awaiting_approval'): int
{
    return inWorkspace($owner->workspace, function () use ($owner, $theme, $status) {
        $run = AgentRun::query()->create(['theme_id' => $theme, 'started_by' => $owner->user->id, 'status' => $status]);
        $comments = Comment::query()->whereIn('id', Mentions::matching($theme, null))->orderBy('id')->get();
        $brief = exampleBrief((object) ['ids' => $comments->modelKeys(), 'tag' => '']);
        foreach ($comments->take(2) as $index => $comment) {
            $brief['evidence'][$index]['quote'] = $comment->masked_text;
        }
        expect(Brief::store($run, $brief))->toBe(AgentRunStatus::AwaitingApproval);
        if ($status === 'approved') {
            $run->decision = 'approved';
            $run->save();
            Draft::query()->where('agent_run_id', $run->id)->update([
                'status' => 'approved', 'reviewer_id' => $owner->user->id, 'reviewed_at' => now(),
            ]);
        }

        return $run->id;
    });
}
