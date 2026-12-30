<?php

use App\Comments\CommentFilter;
use App\Comments\ListQuery;
use App\Enums\ImportStatus;
use App\Enums\Role;
use App\Jobs\GroupWorkspaceJob;
use App\Masking\MaskingClock;
use App\Models\Alert;
use App\Models\AnalysisRun;
use App\Models\Comment;
use App\Models\Embedding;
use App\Models\Import;
use App\Models\RegisteredModel;
use App\Models\Segment;
use App\Models\Sentiment;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Models\Workspace;
use App\Themes\GroupingProcessor;
use App\Themes\ThemeRequest;
use App\Themes\ThemesSchedule;
use App\Trends\WeeklyCounts;
use Carbon\CarbonImmutable;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PhpAiBridge\Client;
use Tests\Support\StillClock;

require_once __DIR__.'/../Support/trends.php';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-02-10 12:00:00', 'UTC'));
    $this->owner = actor();
    $this->workspace = $this->owner->workspace;
    $this->theme = themeIn($this->workspace, axis(0));
    $this->base = "api/v1/workspaces/{$this->workspace->id}";
    $this->url = $this->base."/themes/{$this->theme}/trend";
    $this->read = fn (string $suffix = '') => call($this->owner->token, 'GET', $this->url.$suffix)->assertOk()->json('data');
});

it('counts weekly mentions once with current labels and UTC boundaries', function () {
    $other = themeIn($this->workspace, axis(1));
    $source = sourceIn($this->workspace);
    $sunday = '2027-02-07 23:59:59';
    $monday = CarbonImmutable::parse('2027-02-08', 'UTC');
    inWorkspace($this->workspace, function () use ($sunday, $monday, $source, $other) {
        $run = AnalysisRun::query()->create(['kind' => 'themes_group', 'status' => 'succeeded']);
        $model = fn ($name) => RegisteredModel::query()->create(['task' => 'classify', 'name' => $name, 'revision' => 'r', 'file_hash' => 'h'])->id;
        $current = $model('current');
        $old = $model('old');
        Workspace::query()->whereKey($this->workspace->id)->update(['sentiment_model_id' => $current]);
        foreach ([
            [$sunday, [[$this->theme, 'negative'], [$this->theme, 'negative'], [$this->theme, null], [$other, 'positive']]],
            [$sunday, [[$this->theme, 'negative'], [$this->theme, 'neutral']]],
            [$sunday, [[$this->theme, null]]],
            [$sunday, []],
            [$monday, [[$this->theme, 'positive']]],
            [null, [[$this->theme, 'negative']]],
        ] as [$date, $parts]) {
            $comment = commentIn($this->workspace, $source, 'Parcel', [], ['commented_at' => $date]);
            foreach ($parts as $ordinal => [$theme, $label]) {
                $segment = Segment::query()->create(['comment_id' => $comment->id, 'ordinal' => $ordinal, 'start_offset' => 0, 'end_offset' => 6, 'masked_text' => 'Parcel']);
                ThemeAssignment::query()->create(['segment_id' => $segment->id, 'theme_id' => $theme, 'analysis_run_id' => $run->id]);
                Sentiment::query()->create(['segment_id' => $segment->id, 'label' => 'positive', 'model_id' => $old, 'score' => 1]);
                if ($label !== null) {
                    Sentiment::query()->create(['segment_id' => $segment->id, 'label' => $label, 'model_id' => $current, 'score' => 1]);
                }
            }
        }
        trendWeek($this->workspace, $sunday, 1, 0, $this->theme);
        $filter = CommentFilter::fromQuery(ListQuery::parse('source='.$source->id));
        $week = $monday->subWeek();
        $counts = WeeklyCounts::read($week, $monday, [$this->theme, $other], $filter);
        expect($counts->week($this->theme, $week))->toBe(['mentions' => 3, 'negative' => 1, 'mixed' => 1, 'comments' => 4, 'share' => 0.75])
            ->and($counts->week($other, $week)['share'])->toBe(0.25)
            ->and($counts->week($this->theme, $monday)['mentions'])->toBe(1)
            ->and(WeeklyCounts::read($week, $week, [$other])->week($other, $week)['comments'])->toBe(5);
    });
});

it('compares exact shares at the trend threshold', function () {
    foreach (['2027-01-04', '2027-01-11', '2027-01-18', '2027-01-25'] as $date) {
        trendWeek($this->workspace, $date, 20, 4, $this->theme);
    }
    trendWeek($this->workspace, '2027-02-01', 70, 21, $this->theme);
    judgeTrends($this->workspace);
    $weeks = ($this->read)('?weeks=5')['weeks'];
    expect(array_column($weeks, 'ratio'))->toBe([null, 1, 1, 1, 1.5])
        ->and((21 / 70) / (4 / 20))->toBeLessThan(1.5)
        ->and(everywhere('alerts')->pluck('week_start')->all())->toBe(['2027-02-01']);
    trendWeek($this->workspace, '2027-02-01', 1, 0, $this->theme);
    expect(($this->read)('?weeks=1')['weeks'][0]['ratio'])->toBeLessThan(1.5);
    expect(everywhere('alerts')->count())->toBe(1);
    $workspace = actor()->workspace;
    $below = themeIn($workspace, axis(1));
    $above = themeIn($workspace, axis(2));
    trendWeek($workspace, '2027-01-25', 30, 20, $below);
    trendWeek($workspace, '2027-01-25', 30, 20, $above);
    trendWeek($workspace, '2027-02-01', 40, 38, $below);
    trendWeek($workspace, '2027-02-01', 40, 39, $above);
    // The ratios are 1.425 and 1.4625 against the same baseline of two thirds.
    inWorkspace($workspace, fn () => $workspace->update(['trend_factor' => 1.45]));
    judgeTrends($workspace);
    expect(everywhere('alerts')->orderBy('id')->pluck('theme_id')->all())->toBe([$this->theme, $above]);
});

it('averages four calendar weeks and retains the baseline of an empty week', function () {
    trendWeek($this->workspace, '2026-12-28', 1, 1, $this->theme);
    trendWeek($this->workspace, '2027-01-04', 2, 1, $this->theme);
    trendWeek($this->workspace, '2027-01-18', 4, 1, $this->theme);
    trendWeek($this->workspace, '2027-01-25', 1, 0, $this->theme);
    trendWeek($this->workspace, '2027-02-08', 1, 1, $this->theme);
    $weeks = ($this->read)('?weeks=2')['weeks'];
    expect($weeks[0]['baseline_share'])->toBe(0.25)
        ->and($weeks[0]['share'])->toBeNull()->and($weeks[0]['ratio'])->toBeNull()
        ->and($weeks[1]['baseline_share'])->toBe(0.125)->and($weeks[1]['ratio'])->toBe(8);
});

it('distinguishes a new theme from a missing baseline and enforces the minimum', function () {
    $other = themeIn($this->workspace, axis(1), Theme::PROPOSED);
    $archived = themeIn($this->workspace, axis(2), Theme::ARCHIVED);
    trendWeek($this->workspace, '2027-01-25', 20, 20, $archived);
    trendWeek($this->workspace, '2027-01-18', 20, 20, $this->theme);
    trendWeek($this->workspace, '2027-01-25', 19, 19, $other);
    judgeTrends($this->workspace);
    expect(everywhere('alerts')->count())->toBe(0);
    trendWeek($this->workspace, '2027-01-25', 1, 1, $other);
    judgeTrends($this->workspace);
    judgeTrends($this->workspace);
    $alert = inWorkspace($this->workspace, fn () => Alert::query()->sole());
    expect($alert->theme_id)->toBe($other)
        ->and($alert->figures)->toEqual(['mentions' => 20, 'comments' => 40, 'share' => 0.5, 'baseline_share' => 0, 'ratio' => 'new', 'factor' => 1.5, 'minimum' => 20])
        ->and(everywhere('analysis_runs')->where('kind', 'trend')->count())->toBe(1);
});

it('returns no weeks for dates in year one', function () {
    trendWeek($this->workspace, '0001-01-01', 1, 1, $this->theme);

    judgeTrends($this->workspace);
    expect(($this->read)()['weeks'])->toBe([]);
});

it('judges old and late comments but excludes unfinished and future weeks', function () {
    trendWeek($this->workspace, '2025-01-06', 1, 0, $this->theme);
    trendWeek($this->workspace, '2025-01-27', 20, 20, $this->theme);
    trendWeek($this->workspace, '2028-01-03', 20, 20, $this->theme);
    judgeTrends($this->workspace);
    trendWeek($this->workspace, '2025-01-13', 20, 20, $this->theme);
    judgeTrends($this->workspace);
    expect(everywhere('alerts')->orderBy('week_start')->pluck('week_start')->all())->toBe(['2025-01-13', '2025-01-27']);
    trendWeek($this->workspace, '2027-02-01', 1, 0, $this->theme);
    trendWeek($this->workspace, '2027-02-08', 20, 20, $this->theme);
    trendWeek($this->workspace, '2027-02-12', 1, 0, $this->theme);
    judgeTrends($this->workspace);
    $data = ($this->read)();
    expect($data['weeks'])->toHaveCount(12)
        ->and($data['weeks'][11]['finished'])->toBeFalse()
        ->and($data['weeks'][11]['comments'])->toBe(20)
        ->and($data['weeks'][11]['ratio'])->toBe('new')
        ->and($data['weeks'][10]['finished'])->toBeTrue()
        ->and($data['alerts'])->toBe([]);
    $this->travelTo(CarbonImmutable::parse('2027-02-15', 'UTC'));
    judgeTrends($this->workspace);
    expect(($this->read)('?weeks=1')['alerts'])->toHaveCount(1);
});

it('applies owner trend settings on the next judging and audits only changes', function () {
    $editor = actor(Role::Editor, $this->workspace);
    $settings = ['trend_factor' => 1.2, 'trend_minimum' => 3];
    call($editor->token, 'PATCH', $this->base, $settings)->assertForbidden();
    call($this->owner->token, 'GET', $this->base)->assertOk()->assertJsonPath('data.trend_factor', 1.5)->assertJsonPath('data.trend_minimum', 20);
    foreach ([[], ['trend_factor' => 1.09], ['trend_factor' => 100.01], ['trend_factor' => 1.234], ['trend_minimum' => 0], ['trend_minimum' => 1000001], ['trend_minimum' => 1.5]] as $body) {
        call($this->owner->token, 'PATCH', $this->base, $body)->assertUnprocessable();
    }
    trendWeek($this->workspace, '2027-01-25', 4, 2, $this->theme);
    trendWeek($this->workspace, '2027-02-01', 5, 3, $this->theme);
    config(['queue.default' => 'database']);
    call($this->owner->token, 'PATCH', $this->base, $settings)->assertOk()->assertJsonPath('data.trend_minimum', 3);
    call($this->owner->token, 'PATCH', $this->base, $settings)->assertOk();
    expect(trendJobs())->toBe(1)
        ->and(everywhere('audit_log')->pluck('action')->all())->toBe(['workspace.trend_updated']);
    judgeTrends($this->workspace);
    $figures = ($this->read)()['alerts'][0]['figures'];
    expect($figures['ratio'])->toBe(1.2)->and($figures['minimum'])->toBe(3);
    call($this->owner->token, 'PATCH', $this->base, ['trend_factor' => 100])->assertOk();
    judgeTrends($this->workspace);
    expect(($this->read)()['alerts'][0]['figures'])->toBe($figures);
});

it('recounts after a source is deleted and keeps the alert figures', function () {
    $source = sourceIn($this->workspace);
    trendWeek($this->workspace, '2027-01-25', 1, 0, $this->theme);
    trendWeek($this->workspace, '2027-02-01', 20, 20, $this->theme, $source);
    trendWeek($this->workspace, '2027-02-01', 2, 1, $this->theme);
    judgeTrends($this->workspace);
    call($this->owner->token, 'DELETE', $this->base."/sources/{$source->id}")->assertNoContent();
    $data = ($this->read)('?weeks=1');
    expect($data['weeks'][0]['share'])->toBe(0.5)
        ->and($data['weeks'][0]['mentions'])->toBe(1)
        ->and($data['alerts'][0]['figures']['mentions'])->toBe(21);
});

it('queues one trend check on placements and one per workspace each day', function () {
    $other = actor()->workspace;
    commentIn($other, sourceIn($other), 'Undated');
    $segment = segmentIn($this->workspace, 'Parcel', axis(0));
    inWorkspace($this->workspace, fn () => Comment::query()->update(['commented_at' => '2027-02-01']));
    trendWeek($this->workspace, '2027-01-25', 1, 0, $this->theme);
    inWorkspace($this->workspace, fn () => $this->workspace->update(['trend_minimum' => 1]));
    config(['queue.default' => 'database', 'themes.min_group_size' => 1]);
    DB::table('jobs')->delete();
    stubAnalyst(fn () => grouped([[(string) $segment, (string) $this->theme]]));
    inWorkspace($this->workspace, fn () => (new GroupWorkspaceJob($this->workspace->id))->handle(app(GroupingProcessor::class)));
    expect(trendJobs())->toBe(1);
    $this->artisan('trends:queue')->expectsOutput('workspaces queued: 2')->assertSuccessful();
    expect(trendJobs())->toBe(3);
    $ids = [];
    for ($i = 0; $i < 3; $i++) {
        $job = Queue::pop();
        $ids[] = $job->payload()['workspaceId'];
        app('queue.worker')->process('database', $job, new WorkerOptions);
    }
    sort($ids);
    expect($ids)->toBe([$this->workspace->id, $this->workspace->id, $other->id])
        ->and(everywhere('alerts')->count())->toBe(1)
        ->and(everywhere('analysis_runs')->where('kind', 'trend')->count())->toBe(1)
        ->and(trendJobs())->toBe(0);
    $second = segmentIn($this->workspace, 'Late', axis(1));
    stubAnalyst(fn () => grouped(newThemes: [['id' => 'th_1', 'members' => [(string) $second], 'keywords' => []]]));
    inWorkspace($this->workspace, fn () => (new GroupWorkspaceJob($this->workspace->id, GroupingProcessor::GROUP))->handle(app(GroupingProcessor::class)));
    expect(trendJobs())->toBe(1);
});

it('leaves stored alerts and runs untouched on a second check', function () {
    trendWeek($this->workspace, '2027-01-25', 1, 0, $this->theme);
    trendWeek($this->workspace, '2027-02-01', 20, 20, $this->theme);
    judgeTrends($this->workspace);
    $alerts = everywhere('alerts')->get()->all();
    $runs = everywhere('analysis_runs')->where('kind', 'trend')->get()->all();
    expect($alerts)->toHaveCount(1)->and($runs)->toHaveCount(1);

    judgeTrends($this->workspace);
    expect(everywhere('alerts')->get()->all())->toEqual($alerts)
        ->and(everywhere('analysis_runs')->where('kind', 'trend')->get()->all())->toEqual($runs);
});

it('keeps merged alerts and judges the destination separately', function () {
    $target = themeIn($this->workspace, axis(1));
    trendWeek($this->workspace, '2027-01-25', 1, 0, $target);
    trendWeek($this->workspace, '2027-02-01', 20, 20, $this->theme);
    trendWeek($this->workspace, '2027-02-01', 1, 1, $target);
    judgeTrends($this->workspace);
    config(['queue.default' => 'database']);
    call($this->owner->token, 'POST', themeUrl($this->owner, $this->theme).'/merge', ['version' => 1, 'into' => $target, 'into_version' => 1])->assertOk();
    expect(trendJobs())->toBe(1);
    judgeTrends($this->workspace);
    $url = $this->base.'/alerts';
    $open = call($this->owner->token, 'GET', $url)->assertOk()->json('data');
    $closed = call($this->owner->token, 'GET', $url.'?status=merged')->assertOk()->json('data');
    expect($open)->toHaveCount(1)->and($open[0]['theme']['id'])->toBe($target)
        ->and($open[0]['figures']['mentions'])->toBe(21)
        ->and($closed)->toHaveCount(1)->and($closed[0]['figures']['mentions'])->toBe(20);
});

it('queues trends after moves and splits', function () {
    $target = themeIn($this->workspace, axis(1));
    $parts = [segmentIn($this->workspace, 'Parcel', axis(0)), segmentIn($this->workspace, 'Late', axis(0)), segmentIn($this->workspace, 'Box', axis(0))];
    $from = themeFrom($this->workspace, $parts);
    inWorkspace($this->workspace, fn () => Comment::query()->update(['commented_at' => '2027-02-01']));
    config(['queue.default' => 'database']);
    $url = themeUrl($this->owner, $from->id);
    call($this->owner->token, 'POST', $url.'/move', ['version' => $from->version, 'into' => $target, 'into_version' => 1, 'segments' => [$parts[0]]])->assertOk();
    expect(trendJobs())->toBe(1);
    DB::table('jobs')->delete();
    call($this->owner->token, 'POST', $url.'/split', ['version' => $from->version + 1, 'groups' => [[$parts[1]]]])->assertOk();
    expect(trendJobs())->toBe(1);
});

it('pages alerts by week then id and validates the trend window', function () {
    $other = themeIn($this->workspace, axis(1));
    $closed = themeIn($this->workspace, axis(2), Theme::ARCHIVED);
    inWorkspace($this->workspace, function () use ($other, $closed) {
        foreach ([[$this->theme, '2027-02-01'], [$other, '2027-02-01'], [$this->theme, '2027-01-25'], [$closed, '2027-02-01']] as [$theme, $week]) {
            Alert::query()->create(['theme_id' => $theme, 'week_start' => $week, 'figures' => ['mentions' => 20]]);
        }
    });
    $url = $this->base.'/alerts';
    $page = call($this->owner->token, 'GET', $url.'?per_page=1')->assertOk();
    expect($page->json('data.0.theme.id'))->toBe($other);
    $next = call($this->owner->token, 'GET', $url.'?cursor='.$page->json('meta.next_cursor'))->assertOk();
    expect($next->json('data.*.week_start'))->toBe(['2027-02-01', '2027-01-25']);
    call($this->owner->token, 'GET', $url.'?status=archived')->assertOk()->assertJsonCount(1, 'data');
    call($this->owner->token, 'GET', $url.'?status=invalid')->assertUnprocessable();
    call($this->owner->token, 'GET', $url.'?cursor=bad')->assertUnprocessable();
    foreach ([0, 53, '1.5'] as $weeks) {
        call($this->owner->token, 'GET', $this->url.'?weeks='.$weeks)->assertUnprocessable();
    }
    expect(($this->read)()['weeks'])->toBe([]);
    trendWeek($this->workspace, '2027-02-01', 1, 1, $this->theme);
    expect(($this->read)('?weeks=52')['weeks'])->toHaveCount(52);
});

it('limits both trend reads per token', function () {
    config(['limits.api.per_token' => 1]);
    foreach ([$this->url, $this->base.'/alerts'] as $url) {
        $viewer = actor(Role::Viewer, $this->workspace);
        call($viewer->token, 'GET', $url)->assertOk();
        call($viewer->token, 'GET', $url)->assertStatus(429);
    }
});

it('queues a factor change alone and skips a name change', function () {
    config(['queue.default' => 'database']);
    call($this->owner->token, 'PATCH', $this->base, ['name' => 'Returns'])->assertOk();
    expect(trendJobs())->toBe(0);
    call($this->owner->token, 'PATCH', $this->base, ['trend_factor' => 2])->assertOk();
    expect(trendJobs())->toBe(1);
});

it('changes the workspace name and trend setting together', function () {
    call($this->owner->token, 'PATCH', $this->base, ['name' => 'Returns', 'trend_minimum' => 7])->assertOk();
    call($this->owner->token, 'GET', $this->base)->assertOk()
        ->assertJsonPath('data.name', 'Returns')->assertJsonPath('data.trend_minimum', 7);
});

it('rejects a bad name beside a trend setting without changing either', function (?string $name) {
    call($this->owner->token, 'PATCH', $this->base, ['name' => $name, 'trend_minimum' => 7])
        ->assertUnprocessable()->assertJsonValidationErrors(['name']);
    call($this->owner->token, 'GET', $this->base)->assertOk()
        ->assertJsonPath('data.name', $this->workspace->name)->assertJsonPath('data.trend_minimum', 20);
})->with(['empty' => [''], 'null' => [null]]);

it('uses only the requested weeks for the period of a filtered count', function () {
    $source = sourceIn($this->workspace);
    trendWeek($this->workspace, '2027-01-25', 2, 1, $this->theme, $source);
    trendWeek($this->workspace, '2027-02-02', 2, 2, $this->theme, $source);
    trendWeek($this->workspace, '2027-01-25', 2, 0, $this->theme);
    $last = CarbonImmutable::parse('2027-02-01', 'UTC');
    $filter = CommentFilter::fromQuery(ListQuery::parse("source={$source->id}&from=2027-02-01&to=2027-02-01"));
    inWorkspace($this->workspace, function () use ($last, $filter) {
        $counts = WeeklyCounts::read($last->subWeeks(4), $last, [$this->theme], $filter);
        expect($counts->week($this->theme, $last->subWeek())['share'])->toBe(0.5)
            ->and($counts->week($this->theme, $last)['share'])->toBe(1.0)
            ->and($filter->comments()->count())->toBe(0);
    });
});

it('waits for the four earlier weeks before judging a newest first import', function (int $mentions, array $ratios) {
    trendWeek($this->workspace, '2027-02-01', 40, 20, $this->theme);
    foreach (['2027-01-25', '2027-01-18', '2027-01-11', '2027-01-04'] as $date) {
        trendWeek($this->workspace, $date, 40, $mentions, $this->theme);
    }
    inWorkspace($this->workspace, function () {
        $earlier = Comment::query()->where('commented_at', '<', '2027-02-01')->select('id');
        $parts = Segment::query()->whereIn('comment_id', $earlier)->select('id');
        ThemeAssignment::query()->whereIn('segment_id', $parts)->delete();
    });
    judgeTrends($this->workspace);
    expect(($this->read)()['processing'])->toBeTrue()
        ->and(everywhere('alerts')->count())->toBe(0)
        ->and(everywhere('analysis_runs')->where('kind', 'trend')->count())->toBe(0);
    inWorkspace($this->workspace, function () {
        $run = AnalysisRun::query()->create(['kind' => 'themes_assign', 'status' => 'succeeded']);
        foreach (ThemeRequest::unassigned()->get() as $part) {
            ThemeAssignment::query()->create(['segment_id' => $part->id, 'theme_id' => $this->theme, 'analysis_run_id' => $run->id]);
        }
    });
    judgeTrends($this->workspace);
    $data = ($this->read)();
    expect($data['processing'])->toBeFalse()
        ->and(array_column(array_column($data['alerts'], 'figures'), 'ratio'))->toEqual($ratios)
        ->and(everywhere('alerts')->count())->toBe(count($ratios));
})->with(['steady' => [20, []], 'rise' => [10, [2]]]);

it('reports processing and defers alerts only for imports in progress', function (ImportStatus $status, bool $held, bool $waiting) {
    $id = upload($this->owner, sourceIn($this->workspace), "comment\nParcel\n")->assertCreated()->json('data.id');
    inWorkspace($this->workspace, function () use ($id, $status, $held) {
        $import = Import::query()->findOrFail($id);
        $import->update(['status' => $status, 'finished_at' => $status->hasEnded() ? now() : null] + ($held ? [
            'mask_hold_id' => (string) Str::uuid(), 'mask_held_line' => 2, 'mask_held_reason' => 'mask_failed', 'mask_held_at' => now(),
        ] : []));
    });
    expect(($this->read)()['processing'])->toBe($waiting);
    trendWeek($this->workspace, '2027-01-25', 1, 0, $this->theme);
    trendWeek($this->workspace, '2027-02-01', 20, 20, $this->theme);
    judgeTrends($this->workspace);
    call($this->owner->token, 'GET', $this->base.'/alerts')->assertOk()->assertJsonPath('meta.processing', $waiting);
    expect(($this->read)()['processing'])->toBe($waiting)
        ->and(everywhere('alerts')->count())->toBe($waiting ? 0 : 1)
        ->and(everywhere('analysis_runs')->where('kind', 'trend')->count())->toBe($waiting ? 0 : 1);
})->with([
    'queued' => [ImportStatus::Queued, false, true],
    'running' => [ImportStatus::Running, false, true],
    'parsed' => [ImportStatus::Parsed, false, true],
    'held' => [ImportStatus::Parsed, true, true],
    'uploaded' => [ImportStatus::Uploaded, false, false],
    'failed' => [ImportStatus::Failed, false, false],
    'finished' => [ImportStatus::Finished, false, false],
]);

it('waits only for segments that can still receive a first offer', function (string $state, bool $waiting) {
    trendWeek($this->workspace, '2027-01-25', 1, 0, $this->theme);
    trendWeek($this->workspace, '2027-02-01', 20, 20, $this->theme);
    $part = segmentIn($this->workspace, 'Other', axis(1));
    inWorkspace($this->workspace, function () use ($state, $part) {
        $segment = Segment::query()->findOrFail($part);
        if (in_array($state, ['offered', 'old offer'], true)) {
            $model = $state === 'offered' ? embeddingModelOf($this->workspace)
                : RegisteredModel::query()->create(['task' => 'embed', 'name' => 'Earlier', 'revision' => 'r', 'file_hash' => 'h'])->id;
            $segment->forceFill(['theme_checked_model_id' => $model, 'theme_checked_at' => now()])->save();
        }
        if (in_array($state, ['blank', 'unsplittable', 'unembedded', 'long'], true)) {
            Embedding::query()->where('segment_id', $part)->delete();
            $text = match ($state) {
                'long' => str_repeat('a', Client::MAX_TEXT_CHARACTERS + 1),
                'blank' => " \u{00a0}\u{2003}\n",
                'unsplittable' => 'a'.str_repeat("\u{0301}", Client::MAX_TEXT_CHARACTERS),
                default => 'Other',
            };
            $segment->update(['masked_text' => $text, 'end_offset' => mb_strlen($text)]);
        }
    });
    judgeTrends($this->workspace);
    expect(($this->read)()['processing'])->toBe($waiting)
        ->and(everywhere('alerts')->count())->toBe($waiting ? 0 : 1);
    call($this->owner->token, 'GET', $this->base.'/alerts')->assertOk()->assertJsonPath('meta.processing', $waiting);
})->with([
    'unembedded' => ['unembedded', true],
    'unoffered' => ['unoffered', true],
    'offered' => ['offered', false],
    'old offer' => ['old offer', true],
    'blank' => ['blank', false],
    'long' => ['long', false],
    'unsplittable' => ['unsplittable', false],
]);

it('does not wait for offers in a workspace without open themes', function (bool $archived, bool $import) {
    $owner = actor();
    if ($archived) {
        themeIn($owner->workspace, axis(0), Theme::ARCHIVED);
    }
    if ($import) {
        $id = upload($owner, sourceIn($owner->workspace), "comment\nParcel\n")->assertCreated()->json('data.id');
        inWorkspace($owner->workspace, fn () => Import::query()->findOrFail($id)->update(['status' => ImportStatus::Queued]));
    }
    segmentIn($owner->workspace, 'Parcel', axis(0));
    judgeTrends($owner->workspace);
    call($owner->token, 'GET', "api/v1/workspaces/{$owner->workspace->id}/alerts")->assertOk()
        ->assertJsonPath('meta.processing', $import)->assertJsonCount(0, 'data');
})->with(['none' => [false, false], 'archived' => [true, false], 'queued import' => [false, true]]);

it('queues trends only at the end of a pass with several batches', function (bool $busy) {
    config(['queue.default' => 'database', 'themes.job_seconds' => 1, 'masking.retries' => 0]);
    $clock = new StillClock;
    app()->instance(MaskingClock::class, $clock);
    for ($i = 0; $i < 10; $i++) {
        $last = segmentIn($this->workspace, str_repeat('界', 8192), axis($i));
    }
    inWorkspace($this->workspace, function () use ($last) {
        $this->workspace->update(['trend_minimum' => 1]);
        Segment::query()->update(['theme_checked_model_id' => embeddingModelOf($this->workspace), 'theme_checked_at' => now()]);
        Comment::query()->update(['commented_at' => '2027-02-01']);
        Comment::query()->whereKey(Segment::query()->findOrFail($last)->comment_id)->update(['commented_at' => '2027-01-25']);
    });
    DB::table('jobs')->delete();
    $stub = stubAnalyst(function ($input) use (&$busy, $last) {
        $ids = array_column($input['segments'], 'id');
        if ($busy && in_array((string) $last, $ids, true)) {
            $busy = false;

            return 'busy';
        }

        return grouped(array_map(fn ($id) => [$id, (string) $this->theme], $ids));
    });
    $stub->whileRunning = fn () => $clock->advance(2);
    inWorkspace($this->workspace, fn () => Bus::dispatch(new GroupWorkspaceJob($this->workspace->id, GroupingProcessor::GROUP)));
    $work = fn () => app('queue.worker')->process('database', Queue::pop(), new WorkerOptions);
    $work();
    expect(trendJobs())->toBe(0)->and(array_column(assignmentsIn($this->workspace), 0))->not->toContain($last);
    judgeTrends($this->workspace);
    expect(everywhere('alerts')->count())->toBe(0)
        ->and(($this->read)()['processing'])->toBeTrue();
    call($this->owner->token, 'GET', $this->base.'/alerts')->assertOk()->assertJsonPath('meta.processing', true);
    $work();
    if (count($stub->inputs) === 1) {
        expect(trendJobs())->toBe(0);
        $this->travel(GroupWorkspaceJob::RETRY_SECONDS + 1)->seconds();
        $work();
    }
    expect($stub->inputs)->toHaveCount(2);
    expect(trendJobs())->toBe(1);
    $work();
    $data = ($this->read)();
    expect($data['processing'])->toBeFalse()
        ->and(collect($data['weeks'])->firstWhere('week_start', '2027-02-01')['ratio'])->toBe(1)
        ->and(everywhere('alerts')->count())->toBe(0);
})->with(['continuation' => false, 'retry' => true]);

it('resumes a marked group pass with no segments left', function () {
    config(['queue.default' => 'database', 'themes.job_seconds' => 1]);
    $clock = new StillClock;
    app()->instance(MaskingClock::class, $clock);
    $part = segmentIn($this->workspace, 'Parcel', axis(0));
    $stub = stubAnalyst(fn () => grouped([[(string) $part, (string) $this->theme]]));
    $stub->whileRunning = fn () => $clock->advance(2);
    DB::table('jobs')->delete();
    $schedule = app(ThemesSchedule::class);
    $schedule->queue('group');
    app('queue.worker')->process('database', Queue::pop(), new WorkerOptions);
    Queue::pop()->delete();
    expect(($this->read)()['processing'])->toBeTrue()
        ->and($schedule->queue('group'))->toBe(1);
    app('queue.worker')->process('database', Queue::pop(), new WorkerOptions);
    expect(($this->read)()['processing'])->toBeFalse()
        ->and($stub->inputs)->toHaveCount(1)
        ->and(trendJobs())->toBe(1);
});

it('checks a held rise after an assignment pass places nothing', function () {
    trendWeek($this->workspace, '2027-01-25', 1, 0, $this->theme);
    trendWeek($this->workspace, '2027-02-01', 20, 20, $this->theme);
    $part = segmentIn($this->workspace, 'Other', axis(1));
    judgeTrends($this->workspace);
    expect(everywhere('alerts')->count())->toBe(0);

    config(['queue.default' => 'database']);
    DB::table('jobs')->delete();
    stubAnalyst(fn () => grouped([], [(string) $part]));
    inWorkspace($this->workspace, fn () => Bus::dispatch(new GroupWorkspaceJob($this->workspace->id)));
    app('queue.worker')->process('database', Queue::pop(), new WorkerOptions);
    expect(trendJobs())->toBe(1);
    app('queue.worker')->process('database', Queue::pop(), new WorkerOptions);
    expect(everywhere('alerts')->count())->toBe(1);
});
