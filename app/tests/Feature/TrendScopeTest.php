<?php

use App\Models\Alert;
use App\Models\AnalysisRun;
use App\Models\Comment;
use App\Models\Segment;
use App\Models\Sentiment;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use Carbon\CarbonImmutable;

require_once __DIR__.'/../Support/trends.php';

it('isolates weekly counts and alerts with either layer alone', function (bool $policies) {
    if ($policies) {
        withoutWorkspaceScope([Alert::class, Comment::class, Segment::class, Sentiment::class, Theme::class, ThemeAssignment::class, AnalysisRun::class]);
    } else {
        withoutDatabasePolicies(['alerts', 'comments', 'segments', 'sentiments', 'themes', 'theme_assignments', 'analysis_runs']);
    }
    $this->travelTo(CarbonImmutable::parse('2027-02-10 12:00:00', 'UTC'));
    $this->owner = actor();
    $this->workspace = $this->owner->workspace;
    $this->theme = themeIn($this->workspace, axis(0));
    $this->base = "api/v1/workspaces/{$this->workspace->id}";
    $other = actor()->workspace;
    $theirTheme = themeIn($other, axis(0));
    trendWeek($other, '2027-01-25', 1, 0, $theirTheme);
    trendWeek($other, '2027-02-01', 21, 21, $theirTheme);
    judgeTrends($other);
    trendWeek($this->workspace, '2027-01-25', 1, 0, $this->theme);
    trendWeek($this->workspace, '2027-02-01', 20, 20, $this->theme);
    judgeTrends($this->workspace);
    $board = call($this->owner->token, 'GET', $this->base.'/themes/board')->assertOk()->json('data');
    expect($board['comments'])->toBe(21)->and($board['themes'])->toHaveCount(1)
        ->and($board['themes'][0]['mentions'])->toBe(20)->and($board['themes'][0]['alert'])->toBeTrue();
    call($this->owner->token, 'GET', $this->base.'/comments?theme='.$theirTheme)->assertOk()->assertJsonPath('meta.total', 0);
    $alerts = call($this->owner->token, 'GET', $this->base.'/alerts')->assertOk()->json('data');
    expect($alerts)->toHaveCount(1)->and($alerts[0]['theme']['id'])->toBe($this->theme)
        ->and($alerts[0]['figures']['comments'])->toBe(20)
        ->and(everywhere('alerts')->count())->toBe(2);
})->with(['row security' => true, 'query scope' => false]);
