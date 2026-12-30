<?php

// What the grouping tests share: segments with vectors, themes, and the analyst stub bound in this process.

use App\Analyst\AnalystCalls;
use App\Models\AnalysisRun;
use App\Models\Embedding;
use App\Models\RegisteredModel;
use App\Models\Scopes\WorkspaceScope;
use App\Models\Segment;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use App\Themes\GroupingProcessor;
use App\Themes\ThemeCentres;
use Illuminate\Database\Eloquent\Model;
use PhpAiBridge\Client;
use Tests\Support\StubAnalyst;

// A unit vector of 384 values along one axis, tilted a little towards a second.
function axis(int $axis, float $tilt = 0.0, int $towards = 383): array
{
    $vector = array_fill(0, 384, 0.0);
    $vector[$axis] = 1.0;
    $vector[$towards] += $tilt;
    $length = sqrt(array_sum(array_map(fn (float $value): float => $value * $value, $vector)));

    return array_map(fn (float $value): float => $value / $length, $vector);
}

function inWorkspace(Workspace $workspace, Closure $work): mixed
{
    return app(WorkspaceContext::class)->run($workspace->id, $work);
}

// The workspace's embedding model, made current.
function embeddingModelOf(Workspace $workspace): int
{
    $model = RegisteredModel::query()->createOrFirst(['task' => 'embed', 'name' => 'stub-embed-not-a-model', 'revision' => str_repeat('1', 40), 'file_hash' => str_repeat('c', 64)]);
    inWorkspace($workspace, fn () => Workspace::withoutTimestamps(fn () => Workspace::query()->whereKey($workspace->id)->update(['embedding_model_id' => $model->id])));

    return $model->id;
}

// A comment of one segment with its vector under the workspace's model.
function segmentIn(Workspace $workspace, string $text, array $vector): int
{
    $comment = commentIn($workspace, sourceIn($workspace), $text);
    $modelId = embeddingModelOf($workspace);

    return inWorkspace($workspace, function () use ($comment, $text, $vector, $modelId): int {
        $segment = Segment::query()->create(['comment_id' => $comment->id, 'ordinal' => 0, 'start_offset' => 0, 'end_offset' => mb_strlen($text), 'masked_text' => $text]);
        Embedding::query()->create(['segment_id' => $segment->id, 'model_id' => $modelId, 'embedding' => '['.implode(',', $vector).']']);

        return $segment->id;
    });
}

function themeIn(Workspace $workspace, array $centre, string $status = Theme::ACTIVE): int
{
    $modelId = embeddingModelOf($workspace);

    return inWorkspace($workspace, fn (): int => Theme::query()->create(['name' => 'Delivery', 'keywords' => [], 'status' => $status, 'centre' => '['.implode(',', $centre).']', 'centre_model_id' => $modelId, 'member_count' => 1, 'named_by' => 'person'])->id);
}

// The analyst's client bound to a stub in this process, with short waits.
function stubAnalyst(Closure $answer): StubAnalyst
{
    $stub = new StubAnalyst($answer);
    config(['masking.retry_base_ms' => 1, 'masking.retry_max_ms' => 20, 'themes.task_timeout_ms' => 100, 'analyst.request_timeout_ms' => 200]);
    app()->instance(AnalystCalls::CLIENT, new Client('http://analyst.invalid:8080', StubAnalyst::TOKEN, 200, $stub));

    return $stub;
}

/**
 * @return array{string, string|null, int, int|null}
 */
function groupIn(Workspace $workspace, string $mode = GroupingProcessor::ASSIGN, int $after = 0, ?int $passStart = null): array
{
    return inWorkspace($workspace, fn (): array => app(GroupingProcessor::class)->run($workspace->id, $mode, microtime(true) + 20, microtime(true) + 30, $after, $passStart));
}

// An answer that groups nothing: the analyst's answer shape with the lists given.
function grouped(array $assigned = [], array $unassigned = [], array $newThemes = [], array $merges = [], array $splits = []): array
{
    return ['outcome' => 'grouped', 'assigned' => $assigned, 'unassigned' => $unassigned, 'new_themes' => $newThemes, 'merge_suggestions' => $merges, 'split_suggestions' => $splits];
}

function assignmentsIn(Workspace $workspace): array
{
    return inWorkspace($workspace, fn (): array => ThemeAssignment::query()->orderBy('segment_id')->get(['segment_id', 'theme_id'])->map(fn (ThemeAssignment $a): array => [$a->segment_id, $a->theme_id])->all());
}

/**
 * Takes the workspace scope off these models for the rest of the test, so only row security
 * keeps a workspace's rows apart.
 *
 * @param  list<class-string<Model>>  $models
 */
function withoutWorkspaceScope(array $models): void
{
    foreach ($models as $model) {
        new $model;
    }

    $scopes = new ReflectionProperty(Model::class, 'globalScopes');
    $before = $scopes->getValue();
    $without = $before;

    foreach ($models as $model) {
        unset($without[$model][WorkspaceScope::class]);
    }

    $scopes->setValue(null, $without);
    test()->beforeApplicationDestroyed(fn () => $scopes->setValue(null, $before));
}

function checkThemeMean(Workspace $workspace, int $id): void
{
    inWorkspace($workspace, function () use ($id) {
        $theme = Theme::query()->findOrFail($id);
        $mean = Embedding::query()->ofCurrentModel()->whereIn('segment_id', ThemeAssignment::query()->where('theme_id', $id)->select('segment_id'))
            ->selectRaw('count(*) as total, avg(embedding) <-> ?::vector as difference', [$theme->centre])->first();
        expect($theme->member_count)->toBe($mean->total)
            ->and($mean->difference)->toEqualWithDelta(0.0, 1e-6);
    });
}

function themeFrom(Workspace $workspace, array $members, string $status = Theme::ACTIVE): Theme
{
    $model = embeddingModelOf($workspace);

    return inWorkspace($workspace, function () use ($model, $members, $status): Theme {
        $run = AnalysisRun::query()->create(['kind' => 'themes_group', 'status' => 'succeeded']);
        $theme = Theme::query()->create(['name' => 'parcel', 'keywords' => [['term' => 'parcel', 'weight' => 1]], 'status' => $status, 'named_by' => 'model', 'analysis_run_id' => $run->id]);
        foreach ($members as $id) {
            ThemeAssignment::query()->create(['theme_id' => $theme->id, 'segment_id' => $id, 'analysis_run_id' => $run->id]);
        }
        ThemeCentres::placed($model, $run->id);

        return $theme->refresh();
    });
}

function themeUrl(object $actor, ?int $theme = null): string
{
    return "api/v1/workspaces/{$actor->workspace->id}/themes".($theme === null ? '' : "/{$theme}");
}

function themeWriteCases(object $owner): array
{
    $workspace = $owner->workspace;
    $member = segmentIn($workspace, 'Parcel', axis(0));
    $theme = themeFrom($workspace, [$member, segmentIn($workspace, 'Late', axis(0))], Theme::PROPOSED);
    $other = themeFrom($workspace, [segmentIn($workspace, 'Desk', axis(1))]);
    $url = themeUrl($owner, $theme->id);
    $version = ['version' => $theme->version];
    $into = ['into' => $other->id, 'into_version' => $other->version];

    return [
        'accept theme' => ['POST', $url.'/accept', $version],
        'archive theme' => ['POST', $url.'/archive', $version],
        'rename theme' => ['POST', $url.'/rename', $version + ['name' => 'Deliveries']],
        'move segments' => ['POST', $url.'/move', $version + $into + ['segments' => [$member]]],
        'merge themes' => ['POST', $url.'/merge', $version + $into],
        'split theme' => ['POST', $url.'/split', $version + ['groups' => [[$member]]]],
    ];
}
