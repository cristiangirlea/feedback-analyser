<?php

use App\Comments\CommentFilter;
use App\Comments\ListQuery;
use App\Enums\Role;
use App\Models\Alert;
use App\Models\AnalysisRun;
use App\Models\Comment;
use App\Models\RegisteredModel;
use App\Models\Segment;
use App\Models\Sentiment;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Models\Workspace;
use App\Themes\GroupingProcessor;
use App\Trends\WeeklyCounts;
use Carbon\CarbonImmutable;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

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

it('compares exact shares at the trend threshold and skips empty weeks', function () {
    foreach (['2027-01-04', '2027-01-18', '2027-01-25'] as $date) {
        trendWeek($this->workspace, $date, 30, 20, $this->theme);
    }
    trendWeek($this->workspace, '2027-02-01', 20, 20, $this->theme);
    judgeTrends($this->workspace);
    $weeks = ($this->read)('?weeks=5')['weeks'];
    expect(array_column($weeks, 'ratio'))->toBe([null, null, 1, 1, 1.5])
        ->and($weeks[1]['share'])->toBeNull()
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
    // The ratios are 1.425 and 1.4625 against the same baseline of one third.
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

it('queues one trend check on placements and daily only for dated workspaces', function () {
    $other = actor()->workspace;
    commentIn($other, sourceIn($other), 'Undated');
    $segment = segmentIn($this->workspace, 'Parcel', axis(0));
    inWorkspace($this->workspace, fn () => Comment::query()->update(['commented_at' => '2027-02-01']));
    trendWeek($this->workspace, '2027-01-25', 1, 0, $this->theme);
    inWorkspace($this->workspace, fn () => $this->workspace->update(['trend_minimum' => 1]));
    config(['queue.default' => 'database', 'themes.min_group_size' => 1]);
    DB::table('jobs')->delete();
    stubAnalyst(fn () => grouped([[(string) $segment, (string) $this->theme]]));
    groupIn($this->workspace);
    expect(trendJobs())->toBe(1);
    $this->artisan('trends:queue')->assertSuccessful();
    expect(trendJobs())->toBe(1);
    $job = Queue::pop();
    $this->artisan('trends:queue')->assertSuccessful();
    expect(trendJobs())->toBe(1);
    app('queue.worker')->process('database', $job, new WorkerOptions);
    expect(everywhere('alerts')->count())->toBe(1);
    expect(trendJobs())->toBe(0);
    $this->artisan('trends:queue')->assertSuccessful();
    expect(trendJobs())->toBe(1);
    DB::table('jobs')->delete();
    $second = segmentIn($this->workspace, 'Late', axis(1));
    stubAnalyst(fn () => grouped(newThemes: [['id' => 'th_1', 'members' => [(string) $second], 'keywords' => []]]));
    groupIn($this->workspace, GroupingProcessor::GROUP);
    expect(trendJobs())->toBe(1);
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

it('rolls back a failed trend check and records counts only', function () {
    trendWeek($this->workspace, '2027-01-25', 1, 0, $this->theme);
    trendWeek($this->workspace, '2027-02-01', 20, 20, $this->theme);
    Alert::created(fn () => throw new RuntimeException('Parcel'));
    expect(fn () => judgeTrends($this->workspace))->toThrow(RuntimeException::class);
    $run = inWorkspace($this->workspace, fn () => AnalysisRun::query()->where('kind', 'trend')->sole());
    expect($run->status)->toBe('failed')->and($run->counts)->toBe(['alerts' => 0])
        ->and($run->reason)->toBeNull()->and(everywhere('alerts')->count())->toBe(0);
});
