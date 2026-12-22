<?php

use App\Analyst\AnalystCalls;
use App\Enums\Role;
use App\Jobs\GroupWorkspaceJob;
use App\Models\AnalysisRun;
use App\Models\Embedding;
use App\Models\Segment;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Models\ThemeRule;
use App\Models\ThemeSuggestion;
use App\Models\Workspace;
use App\Themes\GroupingProcessor;
use App\Themes\ThemesSettings;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/*
 * The grouping stage against the real database, with an analyst stub whose answers each test
 * writes. What the analyst decides is tested in the analyst's own task tests
 * (analyst/tests/test_grouping.py); here: what is sent, what is stored, and what is not.
 */

require_once __DIR__.'/../Support/themes.php';

beforeEach(function () {
    $this->editor = actor(Role::Editor);
    $this->workspace = $this->editor->workspace;
});

it('offers new segments to the nearest themes and stores what the analyst places, with the distance', function () {
    $theme = themeIn($this->workspace, axis(0));
    $near = segmentIn($this->workspace, 'The parcel came late.', axis(0, 0.1));
    $far = segmentIn($this->workspace, 'Lovely staff at the till.', axis(5));
    $stub = stubAnalyst(fn (array $input): array => grouped([[(string) $near, (string) $theme]], [(string) $far]));

    expect(groupIn($this->workspace)[0])->toBe(GroupingProcessor::DONE);

    $sent = $stub->inputs[0];
    expect($sent['mode'])->toBe('assign')
        ->and(array_column($sent['segments'], 'id'))->toBe([(string) $near, (string) $far])
        ->and(array_keys($sent['segments'][0]))->toBe(['id', 'vector'])
        ->and(strlen(base64_decode($sent['segments'][0]['vector'])))->toBe(384 * 4)
        ->and(array_column($sent['themes'], 'id'))->toBe([(string) $theme])
        ->and(implode('', $stub->bodies))->not->toContain('parcel')->not->toContain('staff')
        ->and(assignmentsIn($this->workspace))->toBe([[$near, $theme]]);

    inWorkspace($this->workspace, function () use ($near, $far) {
        // The theme's centre is now the mean of its one member, so the member sits on it.
        expect(ThemeAssignment::query()->value('distance'))->toEqualWithDelta(0.0, 1e-6)
            ->and(Segment::query()->whereKey([$near, $far])->whereNotNull('theme_checked_at')->count())->toBe(2)
            ->and(Theme::query()->value('centre'))->not->toBeNull();
        $run = AnalysisRun::query()->sole();
        expect($run->kind)->toBe('themes_assign')
            ->and($run->status)->toBe('succeeded')
            ->and($run->counts)->toEqual(['segments_sent' => 2, 'assigned' => 1, 'unassigned' => 1, 'new_themes' => 0, 'suggestions' => 0]);
    });

    // Offered once: the next run finds nothing to send.
    expect(groupIn($this->workspace)[0])->toBe(GroupingProcessor::DONE)->and($stub->inputs)->toHaveCount(1);
});

it('makes the first grouping\'s themes active, named by their keywords, and a later one\'s proposed', function () {
    $first = [segmentIn($this->workspace, 'Late parcel.', axis(0)), segmentIn($this->workspace, 'Parcel late again.', axis(0, 0.05)), segmentIn($this->workspace, 'Very late box.', axis(0, 0.1))];
    $keywords = [['term' => 'late', 'weight' => 0.5], ['term' => 'parcel', 'weight' => 0.3], ['term' => 'box', 'weight' => 0.1], ['term' => 'again', 'weight' => 0.05]];
    $stub = stubAnalyst(fn (array $input): array => grouped(newThemes: [['id' => 'th_'.substr(md5(json_encode(array_column($input['segments'], 'id'))), 0, 24), 'members' => array_column($input['segments'], 'id'), 'centre' => [], 'keywords' => $keywords]]));

    [$outcome, , $after] = groupIn($this->workspace, GroupingProcessor::GROUP);

    expect($outcome)->toBe(GroupingProcessor::DONE)
        ->and($after)->toBe(max($first))
        ->and($stub->inputs[0]['segments'][0]['text'])->toBe('Late parcel.');
    $theme = inWorkspace($this->workspace, fn () => Theme::query()->sole());
    expect($theme->status)->toBe(Theme::ACTIVE)
        ->and($theme->name)->toBe('late, parcel, box')
        ->and($theme->keywords)->toBe($keywords)
        ->and($theme->centre)->not->toBeNull()
        ->and($theme->centre_model_id)->toBe(embeddingModelOf($this->workspace))
        ->and(assignmentsIn($this->workspace))->toBe(array_map(fn (int $segment): array => [$segment, $theme->id], $first));

    $later = [segmentIn($this->workspace, 'Rude cashier.', axis(7)), segmentIn($this->workspace, 'Rude staff.', axis(7, 0.05)), segmentIn($this->workspace, 'Staff were rude.', axis(7, 0.1))];
    groupIn($this->workspace, GroupingProcessor::GROUP);

    $proposed = inWorkspace($this->workspace, fn () => Theme::query()->whereKeyNot($theme->id)->sole());
    expect($proposed->status)->toBe(Theme::PROPOSED)
        ->and(array_column($stub->inputs[1]['segments'], 'id'))->toBe(array_map(strval(...), $later))
        ->and(array_column($stub->inputs[1]['themes'], 'id'))->toBe([(string) $theme->id]);
});

it('keeps every theme of the first pass active, also those of its later runs', function () {
    $first = segmentIn($this->workspace, 'Late parcel.', axis(0));
    stubAnalyst(fn (array $input): array => grouped(newThemes: [['id' => 'th_'.$input['segments'][0]['id'], 'members' => array_column($input['segments'], 'id'), 'centre' => [], 'keywords' => []]]));
    config(['themes.min_group_size' => 1]);

    [, , $after, $passStart] = groupIn($this->workspace, GroupingProcessor::GROUP);
    // The pass goes on in its next run, as the job queues it, after the segments it offered.
    $second = segmentIn($this->workspace, 'Rude staff.', axis(7));
    groupIn($this->workspace, GroupingProcessor::GROUP, $after, $passStart);
    // A new pass finds themes from before it.
    $third = segmentIn($this->workspace, 'Broken lid.', axis(9));
    groupIn($this->workspace, GroupingProcessor::GROUP);

    $statusOf = fn (int $segment): string => inWorkspace($this->workspace, fn () => Theme::query()->whereKey(ThemeAssignment::query()->where('segment_id', $segment)->value('theme_id'))->value('status'));
    expect([$statusOf($first), $statusOf($second), $statusOf($third)])->toBe([Theme::ACTIVE, Theme::ACTIVE, Theme::PROPOSED]);
});

it('never changes an existing assignment, also one made while the analyst worked', function () {
    $old = themeIn($this->workspace, axis(0));
    $other = themeIn($this->workspace, axis(9));
    $kept = segmentIn($this->workspace, 'Late parcel.', axis(0));
    inWorkspace($this->workspace, fn () => ThemeAssignment::query()->create(['segment_id' => $kept, 'theme_id' => $old, 'distance' => 0.0, 'analysis_run_id' => AnalysisRun::query()->create(['kind' => 'themes_group', 'status' => 'succeeded'])->id]));
    $meanwhile = segmentIn($this->workspace, 'Late again.', axis(0, 0.05));
    $stub = stubAnalyst(fn (array $input): array => grouped([[(string) $meanwhile, (string) $old]]));
    // Another run places it first; this run's answer must not move it, nor store it twice.
    $stub->whileRunning = fn () => inWorkspace($this->workspace, fn () => ThemeAssignment::query()->create(['segment_id' => $meanwhile, 'theme_id' => $other, 'distance' => 0.0, 'analysis_run_id' => AnalysisRun::query()->value('id')]));

    groupIn($this->workspace, GroupingProcessor::GROUP);

    expect(array_column($stub->inputs[0]['segments'], 'id'))->toBe([(string) $meanwhile])
        ->and(assignmentsIn($this->workspace))->toBe([[$kept, $old], [$meanwhile, $other]]);
});

it('stores nothing for a theme that was closed while the analyst worked', function () {
    $theme = themeIn($this->workspace, axis(0));
    $segment = segmentIn($this->workspace, 'Late parcel.', axis(0));
    $stub = stubAnalyst(fn (array $input): array => grouped([[(string) $segment, (string) $theme]]));
    $stub->whileRunning = fn () => inWorkspace($this->workspace, fn () => Theme::query()->whereKey($theme)->update(['status' => Theme::ARCHIVED]));

    groupIn($this->workspace);

    expect(assignmentsIn($this->workspace))->toBe([]);
});

it('sends the engine the settings name, the plain one by default, and refuses an unknown one at boot', function () {
    segmentIn($this->workspace, 'Late parcel.', axis(0));
    $stub = stubAnalyst(fn (array $input): array => grouped(unassigned: array_column($input['segments'], 'id')));
    $defaults = require config_path('themes.php');

    foreach (['own', 'standard', 'plain'] as $engine) {
        config(['themes.engine' => $engine]);
        groupIn($this->workspace, GroupingProcessor::GROUP);
    }

    expect($defaults['engine'])->toBe('plain')
        ->and(array_column($stub->inputs, 'engine'))->toBe(['own', 'standard', 'plain'])
        ->and(inWorkspace($this->workspace, fn () => AnalysisRun::query()->orderBy('id')->get()->map(fn (AnalysisRun $run) => $run->settings['engine'])->all()))->toBe(['own', 'standard', 'plain'])
        ->and(ThemesSettings::problems('magic', 0.3, 3, 8, '30 2 * * *', 30000, 40, 85, 2000, 90))->toBe(['THEMES_ENGINE must be one of plain, standard, own.'])
        ->and(ThemesSettings::problems('plain', 0.3, 3, 8, '30 2 * * *', 30000, 40, 85, 2000, 90))->toBe([]);
});

it('refuses at boot each grouping setting that would fail later, by its name and never its value', function (array $changed, string $named) {
    $settings = array_replace(['plain', 0.3, 3, 8, '30 2 * * *', 30000, 40, 85, 2000, 90], $changed);
    $problems = ThemesSettings::problems(...$settings);

    expect($problems)->toHaveCount(1)
        ->and($problems[0])->toStartWith($named);
})->with([
    'a bound of zero' => [[1 => 0.0], 'THEMES_BOUND'],
    'a bound of two' => [[1 => 2.0], 'THEMES_BOUND'],
    'a bound that is no number' => [[1 => NAN], 'THEMES_BOUND'],
    'no group size' => [[2 => 0], 'THEMES_MIN_GROUP_SIZE'],
    'too many groups' => [[3 => 1001], 'THEMES_GROUPS'],
    'a schedule that is no cron expression' => [[4 => 'every night'], 'THEMES_GROUP_CRON'],
    'a task timeout past the protocol' => [[5 => 298001, 7 => 400, 9 => 500], 'THEMES_TASK_TIMEOUT_MS'],
    'a job timeout that cannot wait out one call' => [[7 => 70], 'THEMES_JOB_TIMEOUT'],
    'a request timeout of nothing' => [[8 => 0], 'ANALYST_REQUEST_TIMEOUT_MS'],
    'a retry that comes before the job ends' => [[9 => 85], 'QUEUE_RETRY_AFTER'],
]);

it('sends the rules that name a segment, with the themes and assignments they hold, and obeys their outcome', function () {
    $theme = themeIn($this->workspace, axis(0));
    $placed = segmentIn($this->workspace, 'Late parcel.', axis(0));
    inWorkspace($this->workspace, fn () => ThemeAssignment::query()->create(['segment_id' => $placed, 'theme_id' => $theme, 'distance' => 0.0, 'analysis_run_id' => AnalysisRun::query()->create(['kind' => 'themes_group', 'status' => 'succeeded'])->id]));
    $far = themeIn($this->workspace, axis(40));
    $new = segmentIn($this->workspace, 'Never arrived.', axis(20));
    [$apart, $into, $unrelated] = inWorkspace($this->workspace, fn () => [
        ThemeRule::query()->create(['kind' => ThemeRule::CANNOT_LINK, 'groups' => [[$placed], [$new]]])->id,
        ThemeRule::query()->create(['kind' => ThemeRule::ITEMS_IN_THEME, 'theme_id' => $far, 'groups' => [[$new]]])->id,
        ThemeRule::query()->create(['kind' => ThemeRule::MUST_LINK, 'groups' => [[999998, 999999]]])->id,
    ]);
    $stub = stubAnalyst(fn (array $input): array => ['outcome' => 'rule_conflict', 'rule' => 'rule-'.$into, 'conflicts_with' => []]);

    expect(groupIn($this->workspace))->toBe([GroupingProcessor::FAILED, GroupingProcessor::RULE_CONFLICT, 0, null]);

    $sent = $stub->inputs[0];
    expect($sent['rules'])->toBe([
        ['id' => 'rule-'.$apart, 'kind' => 'cannot_link', 'groups' => [[(string) $placed], [(string) $new]]],
        ['id' => 'rule-'.$into, 'kind' => 'items_in_theme', 'theme' => (string) $far, 'items' => [(string) $new]],
    ])->and($sent['assignments'])->toBe([[(string) $placed, (string) $theme]])
        ->and(array_column($sent['themes'], 'id'))->toBe([(string) $theme, (string) $far])
        ->and($unrelated)->toBeInt();

    // Nothing stored, the segment is offered again, and the run names the rule by its id.
    $run = inWorkspace($this->workspace, fn () => AnalysisRun::query()->where('kind', 'themes_assign')->sole());
    expect($run->status)->toBe('failed')
        ->and($run->reason)->toBe('rule_conflict')
        ->and($run->counts)->toEqual(['segments_sent' => 1, 'rule' => $into])
        ->and(assignmentsIn($this->workspace))->toBe([[$placed, $theme]])
        ->and(inWorkspace($this->workspace, fn () => Segment::query()->whereKey($new)->value('theme_checked_at')))->toBeNull();
});

it('stores nothing when a rule changed while the analyst worked', function () {
    $theme = themeIn($this->workspace, axis(0));
    $segment = segmentIn($this->workspace, 'Late parcel.', axis(0));
    $stub = stubAnalyst(fn (array $input): array => grouped([[(string) $segment, (string) $theme]]));
    $stub->whileRunning = fn () => inWorkspace($this->workspace, fn () => ThemeRule::query()->create(['kind' => ThemeRule::MUST_LINK, 'groups' => [[$segment, 999999]]]));

    expect(groupIn($this->workspace)[1])->toBe(GroupingProcessor::CHANGED)
        ->and(assignmentsIn($this->workspace))->toBe([]);
});

it('ends a run on a failing, busy, slow or refusing analyst as a typed failure, with nothing stored and no text kept', function (string|array $answer, string $reason) {
    $theme = themeIn($this->workspace, axis(0));
    $segment = segmentIn($this->workspace, 'Ada wrote: the parcel came late.', axis(0));
    // The placeholders stand for the ids of this test's segment and theme.
    $fill = function (mixed $value) use (&$fill, $segment, $theme): mixed {
        return is_array($value) ? array_map($fill, $value) : ($value === 'SEGMENT' ? (string) $segment : ($value === 'THEME' ? (string) $theme : $value));
    };
    stubAnalyst(fn (array $input): string|array => is_array($answer) ? $fill($answer) + grouped() : $answer);

    expect(groupIn($this->workspace))->toBe([GroupingProcessor::FAILED, $reason, 0, null])
        ->and(assignmentsIn($this->workspace))->toBe([])
        ->and(inWorkspace($this->workspace, fn () => Theme::query()->pluck('id')->all()))->toBe([$theme])
        ->and(inWorkspace($this->workspace, fn () => Segment::query()->whereKey($segment)->value('theme_checked_at')))->toBeNull()
        ->and(inWorkspace($this->workspace, fn () => ThemeSuggestion::query()->count()))->toBe(0);

    $run = inWorkspace($this->workspace, fn () => AnalysisRun::query()->sole());
    expect([$run->status, $run->reason])->toBe(['failed', $reason])
        ->and(json_encode($run->getAttributes()))->not->toContain('parcel')->not->toContain('Ada');
})->with([
    'busy' => ['busy', AnalystCalls::BUSY],
    'unreachable' => ['unreachable', AnalystCalls::UNREACHABLE],
    'failed' => ['failed', AnalystCalls::FAILED],
    'timed out' => ['timed_out', AnalystCalls::SLOW],
    'slow' => ['slow', AnalystCalls::SLOW],
    'refused' => ['refuse', AnalystCalls::REFUSED],
    'a segment it was not sent' => [['assigned' => [['999999', 'THEME']]], GroupingProcessor::INVALID_ANSWER],
    'a theme it was not sent' => [['assigned' => [['SEGMENT', '999999']]], GroupingProcessor::INVALID_ANSWER],
    'one segment twice' => [['assigned' => [['SEGMENT', 'THEME']], 'unassigned' => ['SEGMENT']], GroupingProcessor::INVALID_ANSWER],
    'a distance that is no number' => [['merge_suggestions' => [['themes' => ['THEME', 'THEME'], 'distance' => 'near']]], GroupingProcessor::INVALID_ANSWER],
    'a keyword that is no word' => [['new_themes' => [['id' => 'th_1', 'members' => ['SEGMENT'], 'centre' => [], 'keywords' => [['term' => str_repeat('x', 65), 'weight' => 1.0]]]]], GroupingProcessor::INVALID_ANSWER],
    'no outcome' => [['outcome' => 'other'], GroupingProcessor::INVALID_ANSWER],
    'a rule it was not sent' => [['outcome' => 'rule_conflict', 'rule' => 'Ada'], GroupingProcessor::INVALID_ANSWER],
    'an engine it lacks' => [['outcome' => 'engine_unavailable', 'extra' => 'bertopic'], GroupingProcessor::ENGINE_UNAVAILABLE],
]);

it('fails with a code when the analyst has no address', function () {
    segmentIn($this->workspace, 'Late parcel.', axis(0));
    app()->forgetInstance(AnalystCalls::CLIENT);
    config(['analyst.url' => '', 'analyst.token' => '', 'themes.task_timeout_ms' => 100]);

    expect(groupIn($this->workspace)[1])->toBe(AnalystCalls::NOT_CONFIGURED);
});

it('stores each assignment once when a run is tried again after a failure', function () {
    $theme = themeIn($this->workspace, axis(0));
    $segments = [segmentIn($this->workspace, 'Late parcel.', axis(0)), segmentIn($this->workspace, 'Late box.', axis(0, 0.05))];
    $answers = ['failed', 'ok', 'ok'];
    $stub = stubAnalyst(function (array $input) use (&$answers, $theme): string|array {
        $step = array_shift($answers);

        return $step === 'failed' ? 'failed' : grouped(array_map(fn (array $segment): array => [$segment['id'], (string) $theme], $input['segments']));
    });

    expect(groupIn($this->workspace)[1])->toBe(AnalystCalls::FAILED)
        ->and(groupIn($this->workspace)[0])->toBe(GroupingProcessor::DONE)
        ->and(groupIn($this->workspace, GroupingProcessor::GROUP)[0])->toBe(GroupingProcessor::DONE)
        ->and($stub->inputs)->toHaveCount(2)
        ->and(assignmentsIn($this->workspace))->toBe(array_map(fn (int $segment): array => [$segment, $theme], $segments));
});

it('stores the merges and splits a run suggests and applies none', function () {
    $one = themeIn($this->workspace, axis(0));
    $two = themeIn($this->workspace, axis(0, 0.05));
    $segments = [segmentIn($this->workspace, 'Late parcel.', axis(0)), segmentIn($this->workspace, 'Late box.', axis(0, 0.01))];
    stubAnalyst(fn (array $input): array => grouped(
        [[(string) $segments[0], (string) $one], [(string) $segments[1], (string) $one]],
        merges: [['themes' => [(string) $one, (string) $two], 'distance' => 0.001]],
        splits: [['theme' => (string) $one, 'parts' => [[(string) $segments[0]], [(string) $segments[1]]]]],
    ));

    groupIn($this->workspace, GroupingProcessor::GROUP);

    $suggestions = inWorkspace($this->workspace, fn () => ThemeSuggestion::query()->orderBy('id')->get());
    expect($suggestions->map(fn (ThemeSuggestion $s): array => [$s->kind, $s->theme_id, $s->other_theme_id, $s->parts])->all())->toBe([
        ['merge', $one, $two, null],
        ['split', $one, null, [[$segments[0]], [$segments[1]]]],
    ])->and(inWorkspace($this->workspace, fn () => Theme::query()->orderBy('id')->pluck('status')->all()))->toBe([Theme::ACTIVE, Theme::ACTIVE])
        ->and(assignmentsIn($this->workspace))->toBe([[$segments[0], $one], [$segments[1], $one]]);
});

it('queues a job that carries the workspace, the mode and ids, and no text', function () {
    $segment = segmentIn($this->workspace, 'Ada wrote: the parcel came late.', axis(0));
    config(['queue.default' => 'database']);

    // A statement, so the dispatch happens inside the workspace and not when the result is let go.
    inWorkspace($this->workspace, function () use ($segment): void {
        GroupWorkspaceJob::dispatch($this->workspace->id, GroupingProcessor::GROUP, $segment, 7);
    });

    $payload = (string) DB::table('jobs')->value('payload');
    expect($payload)->toContain('"workspaceId":'.$this->workspace->id)
        ->and($payload)->not->toContain('parcel')->not->toContain('Ada')
        ->and(unserialize(json_decode($payload, true)['data']['command']))->toBeInstanceOf(GroupWorkspaceJob::class);
});

it('runs through the job on the queue, in the job\'s workspace', function () {
    $theme = themeIn($this->workspace, axis(0));
    $segment = segmentIn($this->workspace, 'Late parcel.', axis(0));
    stubAnalyst(fn (array $input): array => grouped([[(string) $segment, (string) $theme]]));

    inWorkspace($this->workspace, function (): void {
        GroupWorkspaceJob::dispatch($this->workspace->id, GroupingProcessor::ASSIGN);
    });

    expect(assignmentsIn($this->workspace))->toBe([[$segment, $theme]]);
});

it('queues the stage only where segments wait, and holds a workspace a person must look at', function () {
    $other = actor(Role::Editor)->workspace;
    $idle = actor(Role::Editor)->workspace;
    segmentIn($this->workspace, 'Late parcel.', axis(0));
    segmentIn($other, 'Late box.', axis(0));
    embeddingModelOf($idle);
    inWorkspace($other, fn () => AnalysisRun::query()->create(['kind' => 'themes_assign', 'status' => 'failed', 'reason' => GroupingProcessor::RULE_CONFLICT, 'finished_at' => now()->utc()]));
    Bus::fake([GroupWorkspaceJob::class]);

    $this->artisan('themes:queue', ['mode' => 'assign'])->expectsOutput('workspaces queued: 1')->assertSuccessful();

    Bus::assertDispatchedTimes(GroupWorkspaceJob::class, 1);
    Bus::assertDispatched(GroupWorkspaceJob::class, fn (GroupWorkspaceJob $job): bool => $job->workspaceId === $this->workspace->id && $job->mode === 'assign');
});

it('reads and writes only its own workspace when row security stands alone', function () {
    $theirs = actor(Role::Editor)->workspace;
    $theirTheme = themeIn($theirs, axis(0));
    $theirSegment = segmentIn($theirs, 'Theirs came late.', axis(0));
    $mine = segmentIn($this->workspace, 'Mine came late.', axis(0));
    // Another workspace's rule that names this workspace's segment must never reach its request.
    inWorkspace($theirs, fn () => ThemeRule::query()->create(['kind' => ThemeRule::MUST_LINK, 'groups' => [[$theirSegment, $mine]]]));
    $stub = stubAnalyst(fn (array $input): array => grouped(newThemes: [['id' => 'th_1', 'members' => [(string) $mine], 'centre' => [], 'keywords' => []]]));
    config(['themes.min_group_size' => 1]);
    withoutWorkspaceScope([Segment::class, Embedding::class, Theme::class, ThemeAssignment::class, ThemeRule::class, ThemeSuggestion::class, AnalysisRun::class]);

    groupIn($this->workspace, GroupingProcessor::GROUP);

    expect(array_column($stub->inputs[0]['segments'], 'id'))->toBe([(string) $mine])
        ->and($stub->inputs[0]['themes'])->toBe([])
        ->and($stub->inputs[0]['rules'])->toBe([])
        ->and(implode('', $stub->bodies))->not->toContain('Theirs')
        ->and(everywhere('theme_assignments')->pluck('workspace_id')->all())->toBe([$this->workspace->id])
        ->and(everywhere('themes')->where('id', $theirTheme)->value('centre'))->not->toBeNull()
        ->and(everywhere('segments')->where('id', $theirSegment)->value('theme_checked_at'))->toBeNull();
});
