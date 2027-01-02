<?php

use App\Analyst\AnalystCalls;
use App\Enums\Role;
use App\Imports\SourceDeletion;
use App\Jobs\GroupWorkspaceJob;
use App\Jobs\NameWorkspaceJob;
use App\Jobs\TrendWorkspaceJob;
use App\Masking\MaskingClock;
use App\Models\AnalysisRun;
use App\Models\Comment;
use App\Models\Embedding;
use App\Models\Segment;
use App\Models\Source;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Models\ThemeRule;
use App\Models\ThemeSuggestion;
use App\Models\Workspace;
use App\Support\NestedLoops;
use App\Support\WorkspaceLocks;
use App\Themes\GroupingProcessor;
use App\Themes\ThemeCentres;
use App\Themes\ThemeEdits;
use App\Themes\ThemeRequest;
use App\Themes\ThemesSchedule;
use App\Themes\ThemesSettings;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeClock;
use Tests\Support\StillClock;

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
        ->and($sent['themes'][0]['member_count'])->toBe(1)
        ->and(array_column($sent['segments'], 'id'))->toBe([(string) $near, (string) $far])
        ->and(array_keys($sent['segments'][0]))->toBe(['id', 'vector'])
        ->and(strlen(base64_decode($sent['segments'][0]['vector'])))->toBe(384 * 4)
        ->and(array_column($sent['themes'], 'id'))->toBe([(string) $theme])
        ->and(implode('', $stub->bodies))->not->toContain('parcel')->not->toContain('staff')
        ->and(assignmentsIn($this->workspace))->toBe([[$near, $theme]]);

    inWorkspace($this->workspace, function () use ($near, $far) {
        $centre = Theme::query()->value('centre');
        expect(ThemeAssignment::query()->value('distance'))->toEqualWithDelta(DB::scalar('select embedding <=> ?::vector from embeddings where workspace_id = ? and segment_id = ?', [$centre, $this->workspace->id, $near]), 1e-6)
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
    $stub = stubAnalyst(fn (array $input): array => grouped(newThemes: [['id' => 'th_'.substr(md5(json_encode(array_column($input['segments'], 'id'))), 0, 24), 'members' => array_column($input['segments'], 'id'), 'keywords' => $keywords]]));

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
    stubAnalyst(fn (array $input): array => grouped(newThemes: [['id' => 'th_'.$input['segments'][0]['id'], 'members' => array_column($input['segments'], 'id'), 'keywords' => []]]));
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

    expect(groupIn($this->workspace, GroupingProcessor::GROUP)[0])->toBe(GroupingProcessor::DONE);
    expect(inWorkspace($this->workspace, fn () => AnalysisRun::query()->latest('id')->first()->counts['assigned_elsewhere'] ?? 0))->toBe(1);

    expect(array_column($stub->inputs[0]['segments'], 'id'))->toBe([(string) $meanwhile])
        ->and(assignmentsIn($this->workspace))->toBe([[$kept, $old], [$meanwhile, $other]]);
});

it('stores nothing for a theme that was closed while the analyst worked', function () {
    $theme = themeIn($this->workspace, axis(0));
    $segment = segmentIn($this->workspace, 'Late parcel.', axis(0));
    $stub = stubAnalyst(fn (array $input): array => $input['themes'] === []
        ? grouped(unassigned: [(string) $segment])
        : grouped([[(string) $segment, (string) $theme]]));
    $stub->whileRunning = fn () => inWorkspace($this->workspace, fn () => Theme::query()->whereKey($theme)->update(['status' => Theme::ARCHIVED]));

    expect(groupIn($this->workspace)[0])->toBe(GroupingProcessor::DONE)
        ->and($stub->inputs)->toHaveCount(2)
        ->and(inWorkspace($this->workspace, fn () => AnalysisRun::query()->oldest('id')->first()->reason))->toBe(GroupingProcessor::CHANGED);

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
    $stub = stubAnalyst(fn (array $input): array => $input['rules'] === []
        ? grouped([[(string) $segment, (string) $theme]])
        : grouped(unassigned: [(string) $segment]));
    $stub->whileRunning = fn () => inWorkspace($this->workspace, fn () => ThemeRule::query()->create(['kind' => ThemeRule::MUST_LINK, 'groups' => [[$segment, 999999]]]));

    expect(groupIn($this->workspace)[0])->toBe(GroupingProcessor::DONE)
        ->and($stub->inputs)->toHaveCount(2)
        ->and($stub->inputs[1]['rules'])->toHaveCount(1)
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
    'duplicate unassigned' => [['unassigned' => ['SEGMENT', 'SEGMENT']], GroupingProcessor::INVALID_ANSWER],
    'new theme in assign' => [['new_themes' => [['id' => 'th_1', 'members' => ['SEGMENT'], 'keywords' => []]]], GroupingProcessor::INVALID_ANSWER],
    'one segment twice' => [['assigned' => [['SEGMENT', 'THEME']], 'unassigned' => ['SEGMENT']], GroupingProcessor::INVALID_ANSWER],
    'a distance that is no number' => [['merge_suggestions' => [['themes' => ['THEME', 'THEME'], 'distance' => 'near']]], GroupingProcessor::INVALID_ANSWER],
    'a keyword that is no word' => [['new_themes' => [['id' => 'th_1', 'members' => ['SEGMENT'], 'keywords' => [['term' => str_repeat('x', 65), 'weight' => 1.0]]]]], GroupingProcessor::INVALID_ANSWER],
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
    $stub = stubAnalyst(fn (array $input): array => grouped(newThemes: [['id' => 'th_1', 'members' => [(string) $mine], 'keywords' => []]]));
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

it('bounds long masked text and continues', function () {
    $one = segmentIn($this->workspace, str_repeat('é', 9002), axis(0));
    $two = segmentIn($this->workspace, 'Late parcel.', axis(0));
    $stub = stubAnalyst(fn ($input) => mb_strlen($input['segments'][0]['text']) > 8192
        ? 'refuse' : grouped(unassigned: array_column($input['segments'], 'id')));
    expect(groupIn($this->workspace, GroupingProcessor::GROUP)[0])->toBe(GroupingProcessor::DONE)
        ->and(mb_strlen($stub->inputs[0]['segments'][0]['text']))->toBe(8192)
        ->and(array_column($stub->inputs[0]['segments'], 'id'))->toBe([(string) $one, (string) $two]);
});

it('holds only the failed mode', function () {
    segmentIn($this->workspace, 'Late parcel.', axis(0));
    stubAnalyst(fn () => 'refuse');
    groupIn($this->workspace, GroupingProcessor::GROUP);
    Bus::fake([GroupWorkspaceJob::class]);
    $schedule = app(ThemesSchedule::class);
    expect($schedule->queue('group'))->toBe(0)->and($schedule->queue('assign'))->toBe(1);
});

it('rejects a deadline that cannot fit a call', function () {
    expect(ThemesSettings::problems('plain', 0.3, 3, 8, '30 2 * * *', 100, 1, 6, 100, 90))
        ->toHaveCount(1);
});

it('reserves the next submission before backing off', function () {
    $stub = stubAnalyst(fn () => 'busy');
    $clock = new FakeClock;
    $calls = new AnalystCalls(app(), $clock);
    expect($calls->call($calls->client(), 'themes.group', [], 100, 'test', $clock->now() + 2.1))
        ->toBe(AnalystCalls::BUSY)->and($stub->bodies)->toHaveCount(1);
});

it('retries a moved centre after a concurrent assignment', function () {
    $theme = themeIn($this->workspace, axis(0));
    $first = segmentIn($this->workspace, 'Parcel.', axis(0));
    $second = segmentIn($this->workspace, 'Parcel again.', axis(1));
    config(['queue.default' => 'database']);
    $stub = stubAnalyst(fn () => grouped([[(string) $first, (string) $theme]], [(string) $second]));
    inWorkspace($this->workspace, function () use ($first, $second, $theme, $stub) {
        GroupWorkspaceJob::dispatch($this->workspace->id, 'assign');
        GroupWorkspaceJob::dispatch($this->workspace->id, 'group', $first);
        $one = Queue::pop();
        $two = Queue::pop();
        $stub->whileRunning = function () use ($theme, $second, $two, $first) {
            stubAnalyst(fn () => grouped([[(string) $second, (string) $theme]]));
            $two->fire();
            $two->delete();
            stubAnalyst(fn () => grouped([[(string) $first, (string) $theme]]));
        };
        $one->fire();
        $one->delete();
        expect(AnalysisRun::query()->where('reason', GroupingProcessor::CHANGED)->count())->toBe(1)
            ->and(Segment::query()->whereKey($first)->value('theme_checked_at'))->not->toBeNull();
    });
    expect(assignmentsIn($this->workspace))->toBe([[$first, $theme], [$second, $theme]])
        ->and(DB::table('jobs')->count())->toBe(1)
        ->and(Queue::pop()->resolveName())->toBe(TrendWorkspaceJob::class);
});

it('stores cancellation without a direction or distance', function () {
    $ids = [];
    foreach ([axis(0), axis(1), axis(0), axis(1)] as $n => $vector) {
        $ids[] = segmentIn($this->workspace, 'Parcel.', $n < 2 ? $vector : array_map(fn ($x) => -$x, $vector));
    }
    stubAnalyst(fn () => grouped(newThemes: [['id' => 'th_1', 'members' => array_map(strval(...), $ids), 'keywords' => []]]));
    expect(groupIn($this->workspace, 'group')[0])->toBe(GroupingProcessor::DONE);
    inWorkspace($this->workspace, function () {
        $theme = Theme::query()->sole();
        expect([$theme->centre, $theme->centre_model_id])->toBe([null, null])
            ->and(ThemeAssignment::query()->whereNull('distance')->count())->toBe(4);
    });
    $new = segmentIn($this->workspace, 'Again.', axis(0));
    $stub = stubAnalyst(fn () => grouped(unassigned: [(string) $new]));
    groupIn($this->workspace);
    expect($stub->inputs[0]['themes'])->toBe([]);
});

it('refreshes evidence when deleting a source', function () {
    $one = segmentIn($this->workspace, 'Parcel.', axis(0));
    $two = segmentIn($this->workspace, 'Box.', axis(1));
    $theme = themeIn($this->workspace, axis(0));
    inWorkspace($this->workspace, fn () => ThemeRule::query()->create(['kind' => 'items_in_theme', 'theme_id' => $theme, 'groups' => [[$one, $two]]]));
    inWorkspace($this->workspace, fn () => Theme::query()->whereKey($theme)->update(['centre' => null, 'centre_model_id' => null, 'member_count' => 0]));
    stubAnalyst(fn () => grouped([[(string) $one, (string) $theme], [(string) $two, (string) $theme]],
        splits: [['theme' => (string) $theme, 'parts' => [[(string) $one], [(string) $two]]]]));
    groupIn($this->workspace, 'group');
    inWorkspace($this->workspace, function () use ($one, $two) {
        $distance = ThemeAssignment::query()->where('segment_id', $two)->value('distance');
        $source = Source::query()->findOrFail(Comment::query()->whereKey(Segment::query()->findOrFail($one)->comment_id)->value('source_id'));
        DB::transaction(function () use ($source) {
            app(WorkspaceLocks::class)->workspace();
            app(SourceDeletion::class)->delete($source, null);
        });
        expect(ThemeSuggestion::query()->count())->toBe(0)
            ->and(ThemeAssignment::query()->sole()->distance)->toBe($distance);
    });
    checkThemeMean($this->workspace, $theme);
    $new = segmentIn($this->workspace, 'Another box.', axis(1));
    $stub = stubAnalyst(fn () => grouped(unassigned: [(string) $new]));
    groupIn($this->workspace);
    $sent = $stub->inputs[0]['themes'][0];
    expect($sent['member_count'])->toBe(1)
        ->and(unpack('g*', base64_decode($sent['centre']))[2])->toBe(1.0);
});

it('locks the workspace before recording a failure', function () {
    segmentIn($this->workspace, 'Parcel.', axis(0));
    $stub = stubAnalyst(fn () => 'failed');
    $queries = [];
    $stub->whileRunning = function () use (&$queries) {
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
    };
    groupIn($this->workspace);
    expect(implode(' ', $queries))->toMatch('/workspaces.*for update.*insert into "analysis_runs"/');
});

it('collects a topic across request boundaries', function () {
    $topic = [segmentIn($this->workspace, 'Parcel.', axis(0))];
    for ($i = 1; $i <= 32; $i++) {
        segmentIn($this->workspace, str_repeat('x', 8192), axis($i));
    }
    $topic[] = segmentIn($this->workspace, 'Late.', axis(0, 0.01));
    $topic[] = segmentIn($this->workspace, 'Box.', axis(0, 0.02));
    $stub = stubAnalyst(fn ($input) => grouped(unassigned: array_column($input['segments'], 'id')));
    groupIn($this->workspace, 'group');
    expect(array_column($stub->inputs[0]['segments'], 'id'))->toContain(...array_map(strval(...), $topic))
        ->and(array_merge(...array_map(fn ($input) => array_column($input['segments'], 'id'), $stub->inputs)))->toHaveCount(35);
});

it('rechecks a changed rule assignment', function () {
    $theme = themeIn($this->workspace, axis(0));
    $first = segmentIn($this->workspace, 'Parcel.', axis(0));
    $named = segmentIn($this->workspace, 'Named.', axis(1));
    inWorkspace($this->workspace, function () use ($first, $named) {
        Segment::query()->whereKey($named)->update(['theme_checked_at' => now(), 'theme_checked_model_id' => Workspace::query()->whereKey($this->workspace->id)->value('embedding_model_id')]);
        ThemeRule::query()->create(['kind' => 'must_link', 'groups' => [[$first, $named]]]);
    });
    $stub = stubAnalyst(fn ($input) => $input['assignments'] === []
        ? grouped([[(string) $first, (string) $theme]])
        : grouped(unassigned: [(string) $first]));
    $stub->whileRunning = fn () => inWorkspace($this->workspace, fn () => ThemeAssignment::query()->create([
        'segment_id' => $named, 'theme_id' => $theme, 'distance' => 0.0,
        'analysis_run_id' => AnalysisRun::query()->create(['kind' => 'themes_group', 'status' => 'succeeded'])->id,
    ]));
    expect(groupIn($this->workspace)[0])->toBe(GroupingProcessor::DONE)
        ->and($stub->inputs)->toHaveCount(2)
        ->and($stub->inputs[1]['assignments'])->toBe([[(string) $named, (string) $theme]])
        ->and(assignmentsIn($this->workspace))->toBe([[$named, $theme]]);
});

it('deduplicates stopped and running workers', function () {
    config(['queue.default' => 'database']);
    segmentIn($this->workspace, 'Parcel.', axis(0));
    DB::table('jobs')->delete();
    $schedule = app(ThemesSchedule::class);
    expect($schedule->queue('assign'))->toBe(1);
    $this->travel(2)->hours();
    expect($schedule->queue('assign'))->toBe(0);
    $running = Queue::pop();
    expect($running)->not->toBeNull()->and($schedule->queue('assign'))->toBe(0);
    inWorkspace($this->workspace, fn () => Bus::dispatch(new GroupWorkspaceJob($this->workspace->id)));
    expect(DB::table('jobs')->count())->toBe(1)
        ->and($schedule->queue('group'))->toBe(1);
});

it('resumes a queued pass after a committed batch', function (bool $crash) {
    config(['queue.default' => 'database', 'themes.min_group_size' => 1, 'themes.job_seconds' => 1]);
    $clock = new StillClock;
    app()->instance(MaskingClock::class, $clock);
    $ids = [];
    for ($i = 0; $i < 10; $i++) {
        $ids[] = segmentIn($this->workspace, str_repeat('界', 8192), axis($i));
    }
    $stub = stubAnalyst(fn ($input) => grouped(newThemes: [['id' => 'th_1', 'members' => array_column($input['segments'], 'id'), 'keywords' => []]]));
    $stub->whileRunning = function () use ($clock) {
        $clock->advance(2);
    };
    DB::table('jobs')->delete();
    $schedule = app(ThemesSchedule::class);
    expect($schedule->queue('group'))->toBe(1);
    $job = Queue::pop();
    if ($crash) {
        $clock->onRead = function ($clock) {
            if (DB::table('workspaces')->whereNotNull('theme_passes')->exists()) {
                throw new RuntimeException('worker stopped');
            }
        };
        expect(fn () => inWorkspace($this->workspace, fn () => $job->fire()))->toThrow(RuntimeException::class, 'worker stopped');
        $clock->onRead = null;
        $job->release(0);
    } else {
        inWorkspace($this->workspace, fn () => $job->fire());
        $job->delete();
    }
    expect(DB::table('jobs')->count())->toBe(1);
    $late = segmentIn($this->workspace, 'New arrival.', axis(10));
    $next = Queue::pop();
    inWorkspace($this->workspace, fn () => $next->fire());
    $next->delete();
    expect(DB::table('jobs')->count())->toBe(2)
        ->and(Queue::pop()->resolveName())->toBe(NameWorkspaceJob::class)
        ->and(Queue::pop()->resolveName())->toBe(TrendWorkspaceJob::class)
        ->and(array_column(assignmentsIn($this->workspace), 0))->toBe($ids)
        ->and(inWorkspace($this->workspace, fn () => Theme::query()->pluck('status')->all()))->toBe([Theme::ACTIVE, Theme::ACTIVE])
        ->and(inWorkspace($this->workspace, fn () => Segment::query()->whereKey($late)->value('theme_checked_at')))->toBeNull()
        ->and($stub->inputs)->toHaveCount(2);
})->with(['continuation' => false, 'crash' => true]);

it('rebuilds centres and reoffers segments on a model switch', function () {
    $old = segmentIn($this->workspace, 'Parcel.', axis(0));
    $extra = segmentIn($this->workspace, 'Parcel again.', axis(0, 0.1));
    $left = segmentIn($this->workspace, 'Other.', axis(1));
    $theme = themeIn($this->workspace, axis(0));
    $other = themeIn($this->workspace, axis(0, 0.01));
    stubAnalyst(fn () => grouped([[(string) $old, (string) $theme], [(string) $extra, (string) $theme]], [(string) $left],
        merges: [['themes' => [(string) $theme, (string) $other], 'distance' => 0.01]],
        splits: [['theme' => (string) $theme, 'parts' => [[(string) $old], [(string) $extra]]]]));
    groupIn($this->workspace);
    $bridge = stubBridge($transport);
    $bridge->reportEmbedModel('stub-embed-model-b');
    config(['embedding.model_manifest_dir' => embeddingManifest('2')]);
    $stub = stubAnalyst(fn () => grouped(unassigned: [(string) $left]));
    $stub->whileRunning = function () {
        expect(Artisan::call('embeddings:rebuild', ['--workspace' => $this->workspace->id]))->toBe(0);
    };
    expect(groupIn($this->workspace, 'group')[1])->toBe(GroupingProcessor::CHANGED);
    $model = inWorkspace($this->workspace, fn () => Workspace::query()->findOrFail($this->workspace->id)->embedding_model_id);
    inWorkspace($this->workspace, function () use ($model, $theme, $left) {
        expect(Theme::query()->findOrFail($theme)->centre_model_id)->toBe($model)
            ->and(ThemeSuggestion::query()->pluck('kind')->all())->toBe(['split'])
            ->and(Theme::query()->findOrFail($theme)->member_count)->toBe(2)
            ->and(Segment::query()->whereKey($left)->value('theme_checked_model_id'))->not->toBe($model);
    });
    checkThemeMean($this->workspace, $theme);
    inWorkspace($this->workspace, function () use ($theme) {
        $centre = Theme::query()->findOrFail($theme)->centre;
        foreach (ThemeAssignment::query()->where('theme_id', $theme)->get() as $assignment) {
            $distance = Embedding::query()->ofCurrentModel()->where('segment_id', $assignment->segment_id)
                ->selectRaw('embedding <=> ?::vector as distance', [$centre])->first()->distance;
            expect($assignment->distance)->toEqualWithDelta($distance, 1e-6);
        }
    });
    $request = inWorkspace($this->workspace, fn () => ThemeRequest::next('assign', $model));
    expect($request?->segmentIds)->toBe([$left]);
    Bus::fake([GroupWorkspaceJob::class]);
    expect(app(ThemesSchedule::class)->queue('assign'))->toBe(1);
    $comment = commentIn($this->workspace, sourceIn($this->workspace), 'Parcel.');
    $new = inWorkspace($this->workspace, function () use ($comment, $model, $old) {
        $segment = Segment::query()->create(['comment_id' => $comment->id, 'ordinal' => 0, 'start_offset' => 0, 'end_offset' => 7, 'masked_text' => 'Parcel.']);
        Embedding::query()->create(['segment_id' => $segment->id, 'model_id' => $model, 'embedding' => Embedding::query()->where('segment_id', $old)->value('embedding')]);

        return $segment->id;
    });
    $stub = stubAnalyst(fn () => grouped([[(string) $new, (string) $theme]], [(string) $left]));
    groupIn($this->workspace);
    expect(array_column($stub->inputs[0]['themes'], 'id'))->toBe([(string) $theme])
        ->and(assignmentsIn($this->workspace))->toBe([[$old, $theme], [$extra, $theme], [$new, $theme]]);
});

it('keeps a split and replaces a reversed merge on a later assignment', function () {
    $one = themeIn($this->workspace, axis(0));
    $two = themeIn($this->workspace, axis(0, 0.1));
    $ids = [segmentIn($this->workspace, 'Parcel', axis(0)), segmentIn($this->workspace, 'Box', axis(0))];
    stubAnalyst(fn () => grouped(
        array_map(fn ($id) => [(string) $id, (string) $one], $ids),
        merges: [['themes' => [(string) $one, (string) $two], 'distance' => 0.01]],
        splits: [['theme' => (string) $one, 'parts' => [[(string) $ids[0]], [(string) $ids[1]]]]],
    ));
    groupIn($this->workspace, 'group');
    $new = segmentIn($this->workspace, 'Late', axis(0));
    stubAnalyst(fn () => grouped([[(string) $new, (string) $one]], merges: [['themes' => [(string) $two, (string) $one], 'distance' => 0.02]]));
    groupIn($this->workspace);
    inWorkspace($this->workspace, function () use ($one, $two) {
        $merge = ThemeSuggestion::query()->where('kind', 'merge')->sole();
        expect($merge->distance)->toBe(0.02)
            ->and($merge->analysis_run_id)->toBe(AnalysisRun::query()->max('id'))
            ->and(ThemeSuggestion::query()->where('kind', 'split')->sole()->theme_id)->toBe($one);
        expect(fn () => DB::transaction(fn () => ThemeSuggestion::query()->create([
            'kind' => 'merge', 'theme_id' => $two, 'other_theme_id' => $one, 'distance' => 0.03, 'analysis_run_id' => $merge->analysis_run_id,
        ])))->toThrow(UniqueConstraintViolationException::class);
    });
});

it('accepts a batch when a nearer segment gets its vector meanwhile', function () {
    $one = segmentIn($this->workspace, 'Parcel', axis(0));
    $two = segmentIn($this->workspace, 'Box', axis(1));
    $three = segmentIn($this->workspace, 'Late', axis(0));
    $vector = inWorkspace($this->workspace, function () use ($three) {
        $vector = Embedding::query()->where('segment_id', $three)->sole();
        $vector->delete();

        return $vector;
    });
    $stub = stubAnalyst(fn ($input) => grouped(unassigned: array_column($input['segments'], 'id')));
    $stub->whileRunning = fn () => inWorkspace($this->workspace, fn () => Embedding::query()->create($vector->only('segment_id', 'model_id', 'embedding')));
    expect(groupIn($this->workspace, 'group')[0])->toBe(GroupingProcessor::DONE)
        ->and(array_column($stub->inputs[0]['segments'], 'id'))->toBe([(string) $one, (string) $two])
        ->and(array_column($stub->inputs[1]['segments'], 'id'))->toBe([(string) $three])
        ->and($stub->inputs)->toHaveCount(2);
});

it('rejects a deleted segment and sends the remaining batch again', function () {
    $one = segmentIn($this->workspace, 'Parcel', axis(0));
    $two = segmentIn($this->workspace, 'Box', axis(1));
    $stub = stubAnalyst(fn ($input) => grouped(unassigned: array_column($input['segments'], 'id')));
    $stub->whileRunning = fn () => inWorkspace($this->workspace, fn () => Segment::query()->whereKey($one)->delete());
    expect(groupIn($this->workspace, 'group')[0])->toBe(GroupingProcessor::DONE)
        ->and(array_column($stub->inputs[1]['segments'], 'id'))->toBe([(string) $two])
        ->and(inWorkspace($this->workspace, fn () => AnalysisRun::query()->orderBy('id')->pluck('status')->all()))->toBe(['failed', 'succeeded']);
});

it('resumes the first pass after a failed second request', function () {
    config(['queue.default' => 'database', 'themes.min_group_size' => 1]);
    for ($i = 0; $i < 10; $i++) {
        segmentIn($this->workspace, str_repeat('界', 8192), axis($i));
    }
    $calls = 0;
    $stub = stubAnalyst(function ($input) use (&$calls) {
        $ids = array_column($input['segments'], 'id');

        return ++$calls === 2 ? 'failed' : grouped(newThemes: [['id' => 'th_1', 'members' => $ids, 'keywords' => []]]);
    });
    DB::table('jobs')->delete();
    $schedule = app(ThemesSchedule::class);
    foreach ([1, 2] as $run) {
        expect($schedule->queue('group'))->toBe(1);
        if ($run === 2) {
            $late = segmentIn($this->workspace, 'New arrival.', axis(10));
        }
        $job = Queue::pop();
        inWorkspace($this->workspace, fn () => $job->fire());
        $job->delete();
        expect(DB::table('jobs')->count())->toBe($run);
        $name = Queue::pop();
        expect($name->resolveName())->toBe(NameWorkspaceJob::class);
        // This stub only speaks grouping.
        $name->delete();
        if ($run === 2) {
            expect(Queue::pop()->resolveName())->toBe(TrendWorkspaceJob::class);
        }
    }
    $sent = array_map(fn ($input) => array_column($input['segments'], 'id'), $stub->inputs);
    expect($sent)->toHaveCount(3)
        ->and($sent[2])->toBe([...$sent[1], (string) $late])
        ->and(array_intersect($sent[0], $sent[2]))->toBe([])
        ->and(inWorkspace($this->workspace, fn () => Theme::query()->pluck('status')->all()))->toBe([Theme::ACTIVE, Theme::ACTIVE])
        ->and(assignmentsIn($this->workspace))->toHaveCount(11);
});

it('keeps the expanded bound when the first batch of a resumed pass fails', function (bool $busy) {
    config(['queue.default' => 'database', 'masking.retries' => 0]);
    $first = segmentIn($this->workspace, 'Parcel', axis(0));
    stubAnalyst(fn () => grouped(unassigned: [(string) $first]));
    inWorkspace($this->workspace, fn () => app(GroupingProcessor::class)->run($this->workspace->id, 'group', microtime(true) + 20, microtime(true) + 30, queued: true));
    $pending = segmentIn($this->workspace, 'Box', axis(1));
    $stub = stubAnalyst(fn () => $busy ? 'busy' : grouped(unassigned: [(string) $pending]));
    if (! $busy) {
        $stub->whileRunning = fn () => throw new RuntimeException('worker stopped');
    }
    DB::table('jobs')->delete();
    expect(app(ThemesSchedule::class)->queue('group'))->toBe(1);
    $job = Queue::pop();
    inWorkspace($this->workspace, function () use ($busy, $job, $pending) {
        if ($busy) {
            $job->fire();
            $job->delete();
            $this->travel(GroupWorkspaceJob::RETRY_SECONDS + 1)->seconds();
        } else {
            expect(fn () => $job->fire())->toThrow(RuntimeException::class, 'worker stopped');
            $job->release(0);
        }
        expect(Workspace::query()->findOrFail($this->workspace->id)->theme_passes['group']['upper'])->toBe($pending);
    });
    $later = segmentIn($this->workspace, 'Delivery', axis(2));
    $retry = stubAnalyst(fn () => grouped(unassigned: [(string) $pending]));
    $next = Queue::pop();
    inWorkspace($this->workspace, fn () => $next->fire());
    $next->delete();
    expect(array_column($retry->inputs[0]['segments'], 'id'))->toBe([(string) $pending])
        ->and(inWorkspace($this->workspace, fn () => Segment::query()->findOrFail($later)->theme_group_pass_id))->toBeNull();
})->with(['delayed continuation' => true, 'worker retry' => false]);

it('rejects malformed keywords and excessive suggestions in grouping', function (array $keywords, int $merges) {
    $id = segmentIn($this->workspace, 'Parcel', axis(0));
    $theme = themeIn($this->workspace, axis(1));
    stubAnalyst(fn () => grouped(newThemes: [['id' => 'th_1', 'members' => [(string) $id], 'keywords' => $keywords]],
        merges: array_fill(0, $merges, ['themes' => [(string) $theme, 'th_1'], 'distance' => 0.1])));
    expect(groupIn($this->workspace, 'group')[1])->toBe(GroupingProcessor::INVALID_ANSWER);
})->with([
    'sentence' => [[['term' => 'The parcel arrived', 'weight' => 1.0]], 0],
    'NUL' => [[['term' => "box\0", 'weight' => 1.0]], 0],
    'one letter' => [[['term' => 'a', 'weight' => 1.0]], 0],
    'eleven terms' => [array_fill(0, 11, ['term' => 'parcel', 'weight' => 1.0]), 0],
    'too many merges' => [[], 1001],
]);

it('uses an anti-join for both pending queries with little work memory', function () {
    $id = segmentIn($this->workspace, 'Parcel', axis(0));
    $model = embeddingModelOf($this->workspace);
    $theme = themeIn($this->workspace, axis(0));
    $queries = [];
    inWorkspace($this->workspace, function () use ($id, $model, $theme, &$queries) {
        $run = AnalysisRun::query()->create(['kind' => 'themes_group', 'status' => 'succeeded']);
        $workspace = $this->workspace->id;
        DB::statement("set local work_mem = '64kB'");
        DB::insert('insert into segments (workspace_id, comment_id, ordinal, start_offset, end_offset, masked_text)
            select workspace_id, comment_id, n, 0, 6, masked_text from segments cross join generate_series(1, 4000) n where workspace_id = ? and id = ?', [$workspace, $id]);
        DB::insert('insert into embeddings (workspace_id, segment_id, model_id, embedding)
            select s.workspace_id, s.id, e.model_id, e.embedding from segments s join embeddings e on e.workspace_id = s.workspace_id where s.workspace_id = ? and e.segment_id = ? and s.id <> ?', [$workspace, $id, $id]);
        DB::insert('insert into theme_assignments (workspace_id, theme_id, segment_id, analysis_run_id)
            select workspace_id, ?, id, ? from segments where workspace_id = ? and id <> ?', [$theme, $run->id, $workspace, $id]);
        DB::listen(function ($query) use (&$queries) {
            if (str_contains($query->sql, 'from "segments"') && str_contains($query->sql, 'theme_assignments')) {
                $queries[] = [$query->sql, $query->bindings];
            }
        });
        ThemeRequest::next('assign', $model);
        Bus::fake([GroupWorkspaceJob::class]);
        app(ThemesSchedule::class)->queue('assign');
        $pending = array_filter($queries, fn ($query) => ! str_contains($query[0], 'masked_text'));
        expect($pending)->toHaveCount(2);
        foreach ($pending as [$sql, $bindings]) {
            $plan = implode("\n", array_column(DB::select('explain '.$sql, $bindings), 'QUERY PLAN'));
            expect($plan)->toContain('Anti Join')->not->toContain('SubPlan');
        }
    });
});

it('reads a batch inside the open transaction without changing its settings', function () {
    $id = segmentIn($this->workspace, 'Parcel', axis(0));
    $model = embeddingModelOf($this->workspace);
    inWorkspace($this->workspace, function () use ($model, $id) {
        $level = DB::transactionLevel();
        $isolation = DB::scalar("select current_setting('transaction_isolation')");
        $readLevel = null;
        DB::listen(function ($query) use (&$readLevel) {
            if (str_contains($query->sql, 'from "segments"')) {
                $readLevel = DB::transactionLevel();
            }
        });
        expect(ThemeRequest::next('assign', $model)?->segmentIds)->toBe([$id])
            ->and($readLevel)->toBe($level + 1)
            ->and(DB::transactionLevel())->toBe($level)
            ->and(DB::scalar("select current_setting('transaction_isolation')"))->toBe($isolation)
            ->and(DB::scalar("select current_setting('transaction_read_only')"))->toBe('off');
    });
});

it('only rewrites themes placed in this run', function () {
    config(['themes.min_group_size' => 1]);
    $ids = [];
    foreach ([0, 1, 2, 2] as $i => $axis) {
        $ids[] = (string) segmentIn($this->workspace, 'Parcel', axis($axis, $i === 3 ? -2.0 : 0.0, 2));
    }
    stubAnalyst(fn () => grouped(newThemes: [
        ['id' => 'th_1', 'members' => [$ids[0]], 'keywords' => []],
        ['id' => 'th_2', 'members' => [$ids[1]], 'keywords' => []],
        ['id' => 'th_3', 'members' => [$ids[2], $ids[3]], 'keywords' => []],
    ]));
    expect(groupIn($this->workspace, 'group')[0])->toBe(GroupingProcessor::DONE);

    inWorkspace($this->workspace, function () {
        $themes = Theme::query()->orderBy('id')->get();
        expect($themes->pluck('member_count')->all())->toBe([1, 1, 2])
            ->and($themes[1]->centre)->not->toBeNull()
            ->and($themes[2]->centre)->toBeNull();
        $versions = fn () => DB::select('select ctid::text, xmin::text from themes where workspace_id = ? and id in (?, ?) order by id', [$this->workspace->id, $themes[1]->id, $themes[2]->id]);
        $before = $versions();
        $new = segmentIn($this->workspace, 'Box', axis(0));
        stubAnalyst(fn () => grouped([[(string) $new, (string) $themes[0]->id]]));
        expect(groupIn($this->workspace)[0])->toBe(GroupingProcessor::DONE)
            ->and($versions())->toEqual($before)
            ->and($themes[0]->refresh()->member_count)->toBe(2);
    });
});

it('recovers the last vector after deleting most of a theme built in batches', function () {
    $last = segmentIn($this->workspace, 'Box', axis(0));
    $removed = segmentIn($this->workspace, 'Parcel', axis(0, 0.2));
    inWorkspace($this->workspace, function () use ($last, $removed) {
        $workspace = $this->workspace->id;
        $model = embeddingModelOf($this->workspace);
        $theme = themeIn($this->workspace, axis(0));
        $source = Source::query()->findOrFail(Comment::query()->whereKey(Segment::query()->findOrFail($removed)->comment_id)->value('source_id'));
        DB::insert('insert into segments (workspace_id, comment_id, ordinal, start_offset, end_offset, masked_text)
            select workspace_id, comment_id, n, 0, 6, masked_text from segments cross join generate_series(1, 4095) n where workspace_id = ? and id = ?', [$workspace, $removed]);
        DB::insert('insert into embeddings (workspace_id, segment_id, model_id, embedding)
            select s.workspace_id, s.id, e.model_id, e.embedding from segments s join embeddings e on e.workspace_id = s.workspace_id where s.workspace_id = ? and e.segment_id = ? and s.id not in (?, ?)', [$workspace, $removed, $last, $removed]);
        $first = AnalysisRun::query()->create(['kind' => 'themes_group', 'status' => 'succeeded']);
        ThemeAssignment::query()->create(['theme_id' => $theme, 'segment_id' => $last, 'analysis_run_id' => $first->id]);
        for ($batch = 0; $batch < 64; $batch++) {
            $run = AnalysisRun::query()->create(['kind' => 'themes_assign', 'status' => 'succeeded']);
            DB::insert('insert into theme_assignments (workspace_id, theme_id, segment_id, analysis_run_id)
                select workspace_id, ?, id, ? from segments where workspace_id = ? and id <> ? and ordinal between ? and ?', [$theme, $run->id, $workspace, $last, $batch * 64, $batch * 64 + 63]);
            ThemeCentres::placed($model, $run->id);
        }
        expect(Theme::query()->findOrFail($theme)->member_count)->toBe(4097);
        DB::transaction(function () use ($source) {
            app(WorkspaceLocks::class)->workspace();
            app(SourceDeletion::class)->delete($source, null);
        });
        $kept = Theme::query()->findOrFail($theme);
        expect($kept->member_count)->toBe(1)
            ->and(DB::scalar('select embedding <-> ?::vector from embeddings where workspace_id = ? and segment_id = ?', [$kept->centre, $workspace, $last]))->toEqualWithDelta(0.0, 0.001);
    });
    segmentIn($this->workspace, 'Delivery', axis(0));
    stubAnalyst(fn () => grouped());
    expect(groupIn($this->workspace)[0])->toBe(GroupingProcessor::DONE);
});

it('joins whole themes and sources without nested loops and leaves the setting as it was', function (string $setting) {
    $ids = [segmentIn($this->workspace, 'Parcel', axis(0)), segmentIn($this->workspace, 'Box', axis(0, 0.2)), segmentIn($this->workspace, 'Delivery', axis(0, 0.4))];
    $theme = themeFrom($this->workspace, $ids);
    $merged = themeFrom($this->workspace, [segmentIn($this->workspace, 'Late', axis(1))]);
    inWorkspace($this->workspace, function () use ($theme, $merged, $ids, $setting) {
        $model = embeddingModelOf($this->workspace);
        $source = Source::query()->findOrFail(Comment::query()->whereKey(Segment::query()->findOrFail($ids[2])->comment_id)->value('source_id'));
        $current = fn (): string => DB::scalar("select current_setting('enable_nestloop')");
        $plans = $ran = [];
        DB::listen(function (QueryExecuted $query) use (&$plans, &$ran, $current) {
            $kind = match (1) {
                preg_match('/^\s*with .*\bupdate theme/s', $query->sql) => 'update',
                preg_match('/^select distinct "theme_id" from "theme_assignments"/', $query->sql) => 'themes of a source',
                preg_match('/^select distinct "source_id" from "comments"/', $query->sql) => 'sources of a theme',
                preg_match('/^select .* from "segments" inner join "comments".*order by "comments"."retention_date" desc/', $query->sql) => 'words of a theme',
                default => null,
            };
            if ($kind !== null) {
                // Read before the setting is put back, so both are what the statement ran with.
                $ran[$kind][] = $current();
                $plans[$kind][] = implode("\n", array_column(DB::select('explain '.$query->sql, $query->bindings), 'QUERY PLAN'));
            }
        });
        DB::select("select set_config('enable_nestloop', ?, true)", [$setting]);
        ThemeCentres::placed($model, $theme->analysis_run_id);
        expect($current())->toBe($setting);
        ThemeCentres::edited($model, [$theme->id]);
        ThemeCentres::rebuild($model);
        ThemeEdits::move($merged, $theme->refresh(), [], 'merge');
        DB::transaction(function () use ($source) {
            app(WorkspaceLocks::class)->workspace();
            app(SourceDeletion::class)->delete($source, null);
        });
        expect($current())->toBe($setting)
            // Two updates each to place, edit, rebuild and merge, and one to delete.
            ->and($ran)->toBe(['update' => array_fill(0, 9, 'off'), 'sources of a theme' => ['off'], 'themes of a source' => ['off'], 'words of a theme' => ['off']])
            ->and([...$plans['update'], ...$plans['themes of a source'], ...$plans['words of a theme']])->each->toContain('Join')->not->toContain('Nested Loop');
        expect(fn () => NestedLoops::without(fn () => DB::select('select 1/0')))->toThrow(QueryException::class, 'division by zero')
            ->and($current())->toBe($setting);
    });
})->with(['on', 'off']);

it('takes the mean from what stays after deleting a small part of a theme', function () {
    $theme = themeIn($this->workspace, axis(5));
    $ids = [segmentIn($this->workspace, 'Parcel', axis(0)), segmentIn($this->workspace, 'Box', axis(0, 0.2)), segmentIn($this->workspace, 'Delivery', axis(0, 0.4))];
    inWorkspace($this->workspace, function () use ($theme, $ids) {
        $run = AnalysisRun::query()->create(['kind' => 'themes_assign', 'status' => 'succeeded']);
        foreach ($ids as $id) {
            ThemeAssignment::query()->create(['theme_id' => $theme, 'segment_id' => $id, 'analysis_run_id' => $run->id]);
        }
        // The stored centre is off, as rounding leaves it; subtracting would carry that on.
        Theme::query()->whereKey($theme)->update(['member_count' => 3]);
        $source = Source::query()->findOrFail(Comment::query()->whereKey(Segment::query()->findOrFail($ids[2])->comment_id)->value('source_id'));
        DB::transaction(function () use ($source) {
            app(WorkspaceLocks::class)->workspace();
            app(SourceDeletion::class)->delete($source, null);
        });
        expect(ThemeAssignment::query()->where('theme_id', $theme)->count())->toBe(2);
    });
    checkThemeMean($this->workspace, $theme);
});

it('updates only the new distance and keeps the mean across placements and deletion', function () {
    $ids = [];
    for ($i = 0; $i < 25; $i++) {
        $ids[] = segmentIn($this->workspace, 'Parcel', axis(0, $i / 100));
    }
    stubAnalyst(fn () => grouped(newThemes: [['id' => 'th_1', 'members' => array_map(strval(...), $ids), 'keywords' => []]]));
    groupIn($this->workspace, 'group');
    $theme = inWorkspace($this->workspace, fn () => Theme::query()->sole()->id);
    checkThemeMean($this->workspace, $theme);
    $new = segmentIn($this->workspace, 'Box', axis(0, 0.4));
    $stub = stubAnalyst(fn () => grouped([[(string) $new, (string) $theme]]));
    $before = inWorkspace($this->workspace, fn () => ThemeAssignment::query()->orderBy('id')->pluck('distance')->all());
    $versions = inWorkspace($this->workspace, fn () => DB::select('select ctid::text as version from theme_assignments where workspace_id = ? order by id', [$this->workspace->id]));
    groupIn($this->workspace);
    checkThemeMean($this->workspace, $theme);
    expect($stub->inputs[0]['themes'][0]['member_count'])->toBe(25);
    inWorkspace($this->workspace, function () use ($before, $new, $theme, $versions) {
        $distances = ThemeAssignment::query()->orderBy('id')->pluck('distance')->all();
        $current = DB::select('select ctid::text as version from theme_assignments where workspace_id = ? order by id', [$this->workspace->id]);
        expect(array_column($current, 'version'))->toHaveCount(26)
            ->and(array_slice(array_column($current, 'version'), 0, -1))->toBe(array_column($versions, 'version'));
        expect(array_slice($distances, 0, -1))->toBe($before)
            ->and(end($distances))->toBeGreaterThan(0.0)
            ->and(Theme::query()->findOrFail($theme)->member_count)->toBe(26);
        $source = Source::query()->findOrFail(Comment::query()->whereKey(Segment::query()->findOrFail($new)->comment_id)->value('source_id'));
        DB::transaction(function () use ($source) {
            app(WorkspaceLocks::class)->workspace();
            app(SourceDeletion::class)->delete($source, null);
        });
    });
    checkThemeMean($this->workspace, $theme);
});

it('removes words from all three kinds of affected theme on source deletion', function () {
    $ids = [];
    foreach ([0, 1, 2, 2, 3] as $i => $axis) {
        $ids[] = segmentIn($this->workspace, $i === 3 ? 'PARCELS and Box [NAME]' : 'Orchid Box', axis($axis));
    }
    $keywords = [['term' => 'orchid', 'weight' => 1.0], ['term' => 'box', 'weight' => 0.5], ['term' => 'parcel', 'weight' => 0.4], ['term' => 'name', 'weight' => 0.2]];
    config(['themes.min_group_size' => 1]);
    stubAnalyst(fn () => grouped(newThemes: [
        ['id' => 'th_1', 'members' => [(string) $ids[0]], 'keywords' => $keywords],
        ['id' => 'th_2', 'members' => [(string) $ids[1]], 'keywords' => $keywords],
        ['id' => 'th_3', 'members' => [(string) $ids[2], (string) $ids[3]], 'keywords' => $keywords],
        ['id' => 'th_4', 'members' => [(string) $ids[4]], 'keywords' => $keywords],
    ]));
    groupIn($this->workspace, 'group');
    inWorkspace($this->workspace, function () use ($ids, $keywords) {
        $themes = Theme::query()->orderBy('id')->get();
        $themes[1]->update(['named_by' => 'person', 'name' => 'Delivery']);
        $rule = ThemeRule::query()->create(['kind' => ThemeRule::ITEMS_IN_THEME, 'theme_id' => $themes[3]->id, 'groups' => [[$ids[3]]]]);
        $sources = Comment::query()->whereIn('id', Segment::query()->whereKey([$ids[0], $ids[1], $ids[2], $ids[4]])->select('comment_id'))->pluck('source_id');
        $source = Source::query()->findOrFail($sources[0]);
        Comment::query()->whereIn('source_id', $sources)->update(['source_id' => $source->id]);
        DB::transaction(function () use ($source) {
            app(WorkspaceLocks::class)->workspace();
            app(SourceDeletion::class)->delete($source, null);
        });
        expect(Theme::query()->find($themes[0]->id))->toBeNull();
        $person = $themes[1]->refresh();
        expect([$person->name, $person->keywords, $person->centre, $person->centre_model_id, $person->member_count])->toBe(['Delivery', [], null, null, 0]);
        $named = $themes[3]->refresh();
        expect([$named->name, $named->keywords, $named->centre, $named->centre_model_id, $named->member_count])->toBe([Theme::nameFrom([]), [], null, null, 0])
            ->and($rule->refresh()->theme_id)->toBe($named->id);
        $kept = $themes[2]->refresh();
        expect([$kept->name, $kept->keywords])->toBe(['box', [$keywords[1]]])
            ->and(Theme::query()->get()->toJson())->not->toContain('orchid');
    });
});

it('limits the time spent under the workspace lock and reads the batch without it', function () {
    segmentIn($this->workspace, 'Parcel', axis(0));
    $clock = new StillClock;
    app()->instance(MaskingClock::class, $clock);
    $locks = [];
    $timeouts = [];
    DB::listen(function ($query) use (&$locks, &$timeouts) {
        if (str_contains($query->sql, 'for update')) {
            $locks[] = $query->sql;
        }
        if (str_contains($query->sql, "set_config('statement_timeout'")) {
            $timeouts[] = (int) $query->bindings[0];
        }
    });
    $stub = stubAnalyst(fn () => grouped());
    $stub->whileRunning = function () use ($clock, &$locks) {
        expect($locks)->toBe([]);
        $clock->advance(10);
    };
    $now = $clock->now();
    inWorkspace($this->workspace, fn () => app(GroupingProcessor::class)->run($this->workspace->id, 'assign', $now + 20, $now + 30));
    expect($locks)->toHaveCount(1)
        ->and($timeouts)->not->toBeEmpty()
        ->and(max($timeouts))->toBeLessThanOrEqual(20000);
});

it('limits both sides of the workspace lock when queuing and finishing a job', function (bool $queuing) {
    config(['queue.default' => 'database', 'themes.job_timeout' => 20]);
    $clock = new StillClock;
    app()->instance(MaskingClock::class, $clock);
    $limits = [];
    DB::listen(function ($query) use ($clock, &$limits) {
        if (str_contains($query->sql, 'for update') && str_contains($query->sql, '"workspaces"')) {
            $limits[] = DB::scalar("select current_setting('statement_timeout')");
            $clock->advance(5);
        }
        if (str_contains($query->sql, "set_config('statement_timeout'")) {
            $limits[] = (int) $query->bindings[0];
        }
    });
    inWorkspace($this->workspace, function () use ($queuing) {
        $job = new GroupWorkspaceJob($this->workspace->id);
        if ($queuing) {
            Bus::dispatch($job);
        } else {
            $job->handle(app(GroupingProcessor::class));
        }
    });
    $seconds = $queuing ? 20 : 17;
    expect($limits)->toBe([$seconds * 1000, $seconds.'s', ($seconds - 5) * 1000]);
})->with(['queue' => true, 'handle' => false]);

it('rolls back a store cancelled by PostgreSQL and lets the worker retry', function () {
    config(['queue.default' => 'database', 'themes.job_timeout' => 20]);
    $clock = new StillClock;
    app()->instance(MaskingClock::class, $clock);
    $theme = themeIn($this->workspace, axis(0));
    $id = segmentIn($this->workspace, 'Parcel', axis(0));
    stubAnalyst(fn () => grouped([[(string) $id, (string) $theme]]));
    DB::table('jobs')->delete();
    app(ThemesSchedule::class)->queue('assign');
    $job = Queue::pop();
    $slow = true;
    DB::listen(function ($query) use ($clock, &$slow) {
        if ($slow && str_starts_with($query->sql, 'insert into "theme_assignments"')) {
            $clock->advance(16.8);
        }
        if ($slow && str_contains($query->sql, 'with changed as')) {
            $slow = false;
            DB::select('select pg_sleep(0.5)');
        }
    });
    $worker = app('queue.worker');
    $options = new WorkerOptions;
    inWorkspace($this->workspace, function () use ($job, $theme, $worker, $options) {
        try {
            $worker->process('database', $job, $options);
            $this->fail('The statement ran past the deadline.');
        } catch (QueryException $e) {
            expect((string) $e->getCode())->toBe('57014')
                ->and($e->getMessage())->toContain('statement timeout');
        }
        expect(AnalysisRun::query()->count())->toBe(0)
            ->and(ThemeAssignment::query()->count())->toBe(0)
            ->and(Theme::query()->findOrFail($theme)->member_count)->toBe(1)
            ->and(Workspace::query()->findOrFail($this->workspace->id)->theme_passes)->toBeNull();
        expect($job->isReleased())->toBeTrue();
        $retry = Queue::pop();
        $worker->process('database', $retry, $options);
        expect(AnalysisRun::query()->sole()->status)->toBe('succeeded')
            ->and(ThemeAssignment::query()->count())->toBe(1);
    });
});

it('delays the job after three immediate retries of a stale batch', function () {
    config(['queue.default' => 'database']);
    $id = segmentIn($this->workspace, 'Parcel', axis(0));
    $stub = stubAnalyst(function () use ($id) {
        inWorkspace($this->workspace, fn () => ThemeRule::query()->create(['kind' => 'must_link', 'groups' => [[$id, 999999]]]));

        return grouped(unassigned: [(string) $id]);
    });
    DB::table('jobs')->delete();
    app(ThemesSchedule::class)->queue('group');
    $job = Queue::pop();
    inWorkspace($this->workspace, fn () => $job->fire());
    expect($stub->inputs)->toHaveCount(4)
        ->and(DB::table('jobs')->count())->toBe(1)
        ->and(DB::table('jobs')->value('available_at'))->toBeGreaterThan(time())
        ->and(inWorkspace($this->workspace, fn () => AnalysisRun::query()->where('reason', GroupingProcessor::CHANGED)->count()))->toBe(4);
});

it('refuses a centre without members in the analyst stub', function () {
    $id = themeIn($this->workspace, axis(0));
    segmentIn($this->workspace, 'Parcel', axis(0));
    inWorkspace($this->workspace, fn () => Theme::query()->whereKey($id)->update(['member_count' => 0]));
    $stub = stubAnalyst(fn () => grouped());
    expect(groupIn($this->workspace)[1])->toBe(AnalystCalls::REFUSED)
        ->and($stub->inputs)->toBe([]);
});

it('rechecks the sent vector and text before storing', function (string $field) {
    $id = segmentIn($this->workspace, 'Parcel', axis(0));
    $stub = stubAnalyst(fn () => grouped(unassigned: [(string) $id]));
    $stub->whileRunning = fn () => inWorkspace($this->workspace, fn () => $field === 'vector'
        ? Embedding::query()->where('segment_id', $id)->update(['embedding' => '['.implode(',', axis(1)).']'])
        : Segment::query()->whereKey($id)->update(['masked_text' => 'Ticket']));
    expect(groupIn($this->workspace, 'group')[0])->toBe(GroupingProcessor::DONE)
        ->and($stub->inputs)->toHaveCount(2)
        ->and($stub->inputs[0]['segments'])->not->toBe($stub->inputs[1]['segments'])
        ->and(inWorkspace($this->workspace, fn () => AnalysisRun::query()->oldest('id')->first()->reason))->toBe(GroupingProcessor::CHANGED);
})->with(['vector', 'text']);

it('resends only the original batch when a rule and the waiting list change', function () {
    $one = segmentIn($this->workspace, 'Parcel', axis(0));
    $two = segmentIn($this->workspace, 'Box', axis(1));
    $three = segmentIn($this->workspace, 'Late', axis(0));
    $vector = inWorkspace($this->workspace, function () use ($three) {
        $vector = Embedding::query()->where('segment_id', $three)->sole();
        $vector->delete();

        return $vector;
    });
    $stub = stubAnalyst(fn ($input) => grouped(unassigned: array_column($input['segments'], 'id')));
    $stub->whileRunning = fn () => inWorkspace($this->workspace, function () use ($one, $two, $vector) {
        Embedding::query()->create($vector->only('segment_id', 'model_id', 'embedding'));
        ThemeRule::query()->create(['kind' => 'cannot_link', 'groups' => [[$one], [$two]]]);
    });
    expect(groupIn($this->workspace, 'group')[0])->toBe(GroupingProcessor::DONE)
        ->and($stub->inputs)->toHaveCount(3)
        ->and($stub->inputs[1]['segments'])->toBe($stub->inputs[0]['segments'])
        ->and($stub->inputs[1]['rules'])->toHaveCount(1)
        ->and(array_column($stub->inputs[2]['segments'], 'id'))->toBe([(string) $three]);
});

it('replaces a split suggestion with the one from the newest run', function () {
    $theme = themeIn($this->workspace, axis(0));
    $url = themeUrl($this->editor, $theme);
    $suggest = function (string $text) use ($theme): ThemeSuggestion {
        $ids = [segmentIn($this->workspace, $text, axis(0)), segmentIn($this->workspace, 'Box', axis(1))];
        stubAnalyst(fn () => grouped(
            array_map(fn ($id) => [(string) $id, (string) $theme], $ids),
            splits: [['theme' => (string) $theme, 'parts' => [[(string) $ids[0]], [(string) $ids[1]]]]],
        ));
        expect(groupIn($this->workspace, 'group')[0])->toBe(GroupingProcessor::DONE);

        return inWorkspace($this->workspace, fn () => ThemeSuggestion::query()->sole());
    };

    $old = $suggest('Parcel');
    $new = $suggest('Late');
    expect($new->analysis_run_id)->toBe(inWorkspace($this->workspace, fn () => AnalysisRun::query()->max('id')))
        ->and($new->id)->not->toBe($old->id);
    call($this->editor->token, 'GET', $url)->assertOk()->assertJsonCount(1, 'data.suggestions')
        ->assertJsonPath('data.suggestions.0.id', $new->id);
    call($this->editor->token, 'GET', $url.'/split?suggestion_id='.$old->id)->assertStatus(409);
});
