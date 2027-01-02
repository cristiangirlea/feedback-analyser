<?php

use App\Enums\Role;
use App\Models\ThemeAssignment;
use App\Models\ThemeExemplar;
use App\Themes\NamingProcessor;
use App\Themes\ThemesSchedule;
use App\Themes\ThemesSettings;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../Support/themes.php';

beforeEach(function () {
    $this->editor = actor(Role::Editor);
    $this->workspace = $this->editor->workspace;
    $this->name = fn () => inWorkspace($this->workspace, fn () => app(NamingProcessor::class)->run($this->workspace->id, microtime(true) + 5, microtime(true) + 75));
});

it('names from the nearest eight and stores only sent exemplars', function () {
    $far = segmentIn($this->workspace, 'Far away', axis(1));
    $ids = [];
    for ($i = 0; $i < 9; $i++) {
        $ids[] = segmentIn($this->workspace, str_repeat('界', 501), axis(0));
    }
    $theme = themeFrom($this->workspace, [$far, ...$ids]);
    $stub = stubAnalyst(fn () => ['name' => 'Delivery delays', 'description' => 'Late parcels', 'exemplars' => [(string) $ids[1]], 'model' => 'stub-1']);
    expect(($this->name)())->toBeNull();
    $input = $stub->inputs[0];
    expect($input['keywords'])->toBe(['parcel'])
        ->and(array_column($input['segments'], 'id'))->toBe(array_map(strval(...), array_slice($ids, 0, 8)))
        ->and($input['segments'][0]['text'])->toBe(str_repeat('界', 500))
        ->and($stub->bodies[0])->toContain('themes.name');
    expect(inWorkspace($this->workspace, fn () => $theme->fresh()->naming_segment_ids))->toBe(array_slice($ids, 0, 8));
    $data = call($this->editor->token, 'GET', themeUrl($this->editor, $theme->id))->assertOk()->json('data');
    expect($data['version'])->toBe($theme->version + 1)->and($data['name'])->toBe('Delivery delays')->and($data['description'])->toBe('Late parcels')
        ->and($data['exemplars'][0]['id'])->toBe($ids[1])
        ->and($data['exemplars'][0]['masked_text'])->toBe(str_repeat('界', 501));
    $run = everywhere('analysis_runs')->where('kind', 'themes_name')->get()->sole();
    expect(json_decode($run->model_versions, true))->toBe(['name' => 'stub-1'])
        ->and(json_encode($run))->not->toContain('Delivery delays', 'Late parcels', 'parcel');
});

it('stops invalid names after three failures until grouping adds a member', function () {
    $id = segmentIn($this->workspace, 'Private marker', axis(0));
    $theme = themeFrom($this->workspace, [$id]);
    $stub = stubAnalyst(fn () => ['name' => 'Wrong', 'description' => 'Wrong', 'exemplars' => ['999']]);
    ($this->name)();
    ($this->name)();
    expect($stub->inputs)->toHaveCount(3)
        ->and(everywhere('themes')->value('name'))->toBe('parcel')
        ->and(everywhere('themes')->value('description'))->toBeNull()
        ->and(everywhere('theme_exemplars')->count())->toBe(0)
        ->and(everywhere('analysis_runs')->where('reason', 'model_invalid_answer')->count())->toBe(3);
    $added = segmentIn($this->workspace, 'More', axis(0));
    stubAnalyst(fn () => grouped([[(string) $added, (string) $theme->id]]));
    groupIn($this->workspace);
    expect(inWorkspace($this->workspace, fn () => NamingProcessor::waiting()->count()))->toBe(1);
});

it('holds the whole workspace for an hour on a missing or refusing server', function () {
    foreach ([0, 1] as $axis) {
        themeFrom($this->workspace, [segmentIn($this->workspace, 'Private marker', axis($axis))]);
    }
    $stub = stubAnalyst(fn () => ['error' => 'model_not_configured']);
    config(['queue.default' => 'database']);
    $schedule = app(ThemesSchedule::class);
    expect($schedule->queue('name'))->toBe(1)->and($schedule->queue('name'))->toBe(0);
    $job = Queue::pop();
    expect($job->getRawBody())->not->toContain('Private marker', 'parcel');
    inWorkspace($this->workspace, fn () => $job->fire());
    $job->delete();
    expect($stub->inputs)->toHaveCount(1)
        ->and($schedule->queue('name'))->toBe(0)
        ->and(everywhere('themes')->pluck('name')->all())->toBe(['parcel', 'parcel']);
    $this->travel(61)->minutes();
    expect($schedule->queue('name'))->toBe(1);
    stubAnalyst(fn () => ['error' => 'model_unavailable']);
    $job = Queue::pop();
    inWorkspace($this->workspace, fn () => $job->fire());
    $job->delete();
    expect($schedule->queue('name'))->toBe(0);
});

it('delays a busy or unreachable naming job without charging its theme', function () {
    themeFrom($this->workspace, [segmentIn($this->workspace, 'Private marker', axis(0))]);
    config(['queue.default' => 'database']);
    stubAnalyst(fn () => ['error' => 'model_busy']);
    app(ThemesSchedule::class)->queue('name');
    $job = Queue::pop();
    inWorkspace($this->workspace, fn () => $job->fire());
    expect(DB::table('jobs')->count())->toBe(1)
        ->and(DB::table('jobs')->value('available_at'))->toBeGreaterThanOrEqual(time() + 55)
        ->and(everywhere('themes')->value('naming_failures'))->toBe(0);
    stubAnalyst(fn () => ['error' => 'model_unreachable']);
    expect(($this->name)())->toBe(60)->and(everywhere('themes')->value('naming_failures'))->toBe(0);
});

it('pauses before the next theme after a server failure', function (string $code, int $charge) {
    $first = segmentIn($this->workspace, 'First', axis(0));
    $second = segmentIn($this->workspace, 'Second', axis(1));
    themeFrom($this->workspace, [$first]);
    themeFrom($this->workspace, [$second]);
    $stub = stubAnalyst(fn ($input) => $input['segments'][0]['id'] === (string) $first
        ? ['error' => $code] : ['name' => 'Second theme', 'description' => 'Named', 'exemplars' => [(string) $second]]);
    config(['queue.default' => 'database']);
    app(ThemesSchedule::class)->queue('name');
    $job = Queue::pop();
    inWorkspace($this->workspace, fn () => $job->fire());
    expect($stub->inputs)->toHaveCount(1)
        ->and(everywhere('themes')->orderBy('id')->pluck('naming_failures')->all())->toBe([$charge, 0])
        ->and(DB::table('jobs')->value('available_at'))->toBeGreaterThanOrEqual(time() + 55)
        ->and(Queue::pop())->toBeNull();
})->with([
    'unreachable' => ['model_unreachable', 0],
    'failed' => ['model_failed', 1],
    'slow' => ['model_slow', 1],
]);

it('enforces exemplar membership in the database', function () {
    $id = segmentIn($this->workspace, 'Private marker', axis(0));
    $other = segmentIn($this->workspace, 'Other', axis(1));
    $theme = themeFrom($this->workspace, [$id]);
    themeFrom($this->workspace, [$other]);
    inWorkspace($this->workspace, function () use ($theme, $id, $other) {
        expect(fn () => DB::transaction(fn () => ThemeExemplar::query()->create(['theme_id' => $theme->id, 'segment_id' => $other])))->toThrow(QueryException::class);
        ThemeExemplar::query()->create(['theme_id' => $theme->id, 'segment_id' => $id]);
        ThemeAssignment::query()->where('segment_id', $id)->delete();
        expect(ThemeExemplar::query()->count())->toBe(0);
    });
});

it('checks the naming deadline at boot', function () {
    expect(ThemesSettings::namingProblems(60000, 5, 75, 2000, 90))->toBe([])
        ->and(ThemesSettings::namingProblems(60000, 5, 65, 2000, 90))->not->toBeEmpty()
        ->and(ThemesSettings::namingProblems(60000, 5, 75, 2000, 75))->not->toBeEmpty();
});

it('drops an answer whose sent member left while the analyst worked', function () {
    $id = segmentIn($this->workspace, 'Private marker', axis(0));
    $theme = themeFrom($this->workspace, [$id, segmentIn($this->workspace, 'Remaining', axis(0))]);
    $stub = stubAnalyst(fn () => ['name' => 'Wrong', 'description' => 'Wrong', 'exemplars' => [(string) $id]]);
    $stub->whileRunning = fn () => inWorkspace($this->workspace, fn () => ThemeAssignment::query()->where('segment_id', $id)->delete());
    expect(($this->name)())->toBe(60)
        ->and(everywhere('theme_exemplars')->count())->toBe(0)
        ->and(everywhere('themes')->where('id', $theme->id)->value('name'))->toBe('parcel')
        ->and(everywhere('analysis_runs')->where('reason', 'changed_meanwhile')->count())->toBe(1);
});

it('names the second theme before retrying the first', function (array|string $failure) {
    $first = segmentIn($this->workspace, 'First', axis(0));
    $second = segmentIn($this->workspace, 'Second', axis(1));
    $bad = themeFrom($this->workspace, [$first]);
    $good = themeFrom($this->workspace, [$second]);
    $stub = stubAnalyst(fn ($input) => $input['segments'][0]['id'] === (string) $first
        ? $failure : ['name' => 'Second theme', 'description' => 'Named', 'exemplars' => [(string) $second]]);
    if (in_array($failure, [['error' => 'model_slow'], ['error' => 'model_failed'], 'timed_out', 'failed'], true)) {
        foreach ([1, 3, 4] as $requests) {
            expect(($this->name)())->toBe(60)->and($stub->inputs)->toHaveCount($requests);
        }
    }
    expect(($this->name)())->toBeNull();
    $themes = everywhere('themes')->orderBy('id')->get();
    expect([$themes[0]->name, $themes[0]->naming_failures, $themes[0]->version])->toBe(['parcel', 3, $bad->version])
        ->and([$themes[1]->name, $themes[1]->naming_failures, $themes[1]->version])->toBe(['Second theme', 0, $good->version + 1])
        ->and(array_map(fn ($body) => json_decode($body, true)['input']['segments'][0]['id'], $stub->bodies))
        ->toBe(array_map(strval(...), [$first, $second, $first, $first]));
})->with([
    'refusal' => [['error' => 'model_refused']],
    'slow' => [['error' => 'model_slow']],
    'failed' => [['error' => 'model_failed']],
    'invalid' => [['name' => 'Incomplete']],
    'submission refused' => ['refuse'],
    'job timed out' => ['timed_out'],
    'job failed' => ['failed'],
]);
