<?php

use App\Enums\Role;
use App\Models\AnalysisRun;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Models\ThemeRule;
use App\Themes\GroupingProcessor;
use App\Themes\ThemeCentres;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Support/themes.php';

/*
 * The grouping stage with the database's layer taken away: a policy lets the application role
 * see and write every row of these tables, so only the query scope keeps one workspace's run
 * from another workspace's segments, vectors, themes, rules and runs.
 */

beforeEach(function () {
    withoutDatabasePolicies(['workspaces', 'comments', 'segments', 'embeddings', 'themes', 'theme_assignments', 'theme_rules', 'theme_suggestions', 'analysis_runs']);

    $this->workspace = actor(Role::Editor)->workspace;
});

it('reads and writes only its own workspace when the query scope stands alone', function () {
    $theirs = actor(Role::Editor)->workspace;
    $theirTheme = themeIn($theirs, axis(0));
    $theirSegment = segmentIn($theirs, 'Theirs came late.', axis(0));
    $mine = segmentIn($this->workspace, 'Mine came late.', axis(0));
    // Another workspace's rule that names this workspace's segment must never reach its request.
    inWorkspace($theirs, fn () => ThemeRule::query()->create(['kind' => ThemeRule::MUST_LINK, 'groups' => [[$theirSegment, $mine]]]));
    $stub = stubAnalyst(fn (array $input): array => grouped(newThemes: [['id' => 'th_1', 'members' => [(string) $mine], 'keywords' => []]]));
    config(['themes.min_group_size' => 1]);

    groupIn($this->workspace, GroupingProcessor::GROUP);

    expect(array_column($stub->inputs[0]['segments'], 'id'))->toBe([(string) $mine])
        ->and($stub->inputs[0]['themes'])->toBe([])
        ->and($stub->inputs[0]['rules'])->toBe([])
        ->and(implode('', $stub->bodies))->not->toContain('Theirs')
        ->and(everywhere('themes')->where('workspace_id', $theirs->id)->count())->toBe(1)
        ->and(everywhere('theme_assignments')->pluck('workspace_id')->all())->toBe([$this->workspace->id])
        ->and(everywhere('themes')->where('id', $theirTheme)->value('analysis_run_id'))->toBeNull()
        ->and(everywhere('segments')->where('id', $theirSegment)->value('theme_checked_at'))->toBeNull()
        ->and(everywhere('analysis_runs')->pluck('workspace_id')->all())->toBe([$this->workspace->id]);
});

it('rewrites no centre, count or distance of another workspace', function () {
    $theirs = actor(Role::Editor)->workspace;
    $made = [];
    foreach ([$theirs, $this->workspace] as $workspace) {
        $segment = segmentIn($workspace, 'It came late.', axis(0));
        // A centre and a distance that a recount would change.
        $theme = themeIn($workspace, axis(5));
        $run = inWorkspace($workspace, function () use ($segment, $theme): int {
            Theme::query()->whereKey($theme)->update(['member_count' => 7]);
            $run = AnalysisRun::query()->create(['kind' => 'themes_assign', 'settings' => [], 'model_versions' => [], 'status' => 'succeeded', 'started_at' => now()->utc()])->id;
            ThemeAssignment::query()->create(['segment_id' => $segment, 'theme_id' => $theme, 'distance' => 0.25, 'analysis_run_id' => $run]);

            return $run;
        });
        $made[] = ['theme' => $theme, 'run' => $run, 'source' => everywhere('comments')->where('workspace_id', $workspace->id)->value('source_id'), 'model' => embeddingModelOf($workspace)];
    }
    $rows = fn (): array => [
        (array) everywhere('themes')->where('workspace_id', $theirs->id)->select([DB::raw('xmin::text as version'), 'member_count', 'centre'])->first(),
        (array) everywhere('theme_assignments')->where('workspace_id', $theirs->id)->select([DB::raw('xmin::text as version'), 'distance'])->first(),
    ];
    $before = $rows();
    [$their, $mine] = $made;

    inWorkspace($this->workspace, function () use ($their, $mine): void {
        // Their ids, as a mistake elsewhere could pass them: the workspace in the statement must still hold.
        ThemeCentres::placed($their['model'], $their['run']);
        ThemeCentres::removing($their['model'], $their['source']);
        ThemeCentres::rebuild($mine['model']);
    });

    expect($rows())->toBe($before)
        ->and(everywhere('themes')->where('id', $mine['theme'])->value('member_count'))->toBe(1);
});
