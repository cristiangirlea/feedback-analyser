<?php

use App\Analyst\AnalystCalls;
use App\Enums\Role;
use App\Models\Theme;
use App\Themes\GroupingProcessor;
use Tests\RefreshDatabaseAsOwner;
use Tests\TestCase;

require_once __DIR__.'/../Support/themes.php';

pest()->extend(TestCase::class)->use(RefreshDatabaseAsOwner::class);

// Run explicitly against a live analyst with ANALYST_URL and ANALYST_TOKEN set.
it('reads 48 themes through the real bridge transport', function () {
    $workspace = actor(Role::Editor)->workspace;
    $ids = [];
    for ($i = 0; $i < 48; $i++) {
        $vector = axis($i);
        $ids[] = segmentIn($workspace, str_repeat('é', 65).' '.str_repeat('界', 64), $vector);
    }
    config(['themes.groups' => 48, 'themes.min_group_size' => 1, 'themes.task_timeout_ms' => 60000]);
    app()->instance(AnalystCalls::CLIENT, AnalystCalls::makeClient(getenv('ANALYST_URL'), getenv('ANALYST_TOKEN'), 5000));

    $outcome = inWorkspace($workspace, fn () => app(GroupingProcessor::class)->run($workspace->id, 'group', microtime(true) + 60, microtime(true) + 90));
    expect($outcome[0])->toBe(GroupingProcessor::DONE)
        ->and(array_column(assignmentsIn($workspace), 0))->toBe($ids)
        ->and(inWorkspace($workspace, fn () => Theme::query()->count()))->toBe(48)
        ->and(inWorkspace($workspace, fn () => Theme::query()->pluck('name')->unique()->all()))->toBe([str_repeat('界', 64)]);
});
