<?php

use App\Enums\RowStatus;
use App\Models\AnalysisRun;
use App\Models\ImportRow;
use App\Models\RegisteredModel;
use App\Models\Segment;
use App\Models\Sentiment;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Support/trends.php';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-02-10', 'UTC'));
    $this->owner = actor();
    $this->workspace = $this->owner->workspace;
    $this->base = "api/v1/workspaces/{$this->workspace->id}";
    $this->read = fn (string $path) => call($this->owner->token, 'GET', $this->base.$path);
    $this->board = fn (string $query = '') => ($this->read)('/themes/board?'.$query)->assertOk()->json('data');
});

it('links every board count to all pages of its comments for single and paired filters', function () {
    config(['limits.api.per_token' => 1000, 'limits.api.per_user' => 1000]);
    $workspace = $this->workspace;
    $first = themeIn($workspace, axis(0));
    $second = themeIn($workspace, axis(1), Theme::PROPOSED);
    $archived = themeIn($workspace, axis(2), Theme::ARCHIVED);
    $source = sourceIn($workspace);
    $other = sourceIn($workspace, 'Mail');
    $import = importFile($this->owner, $source, "comment\nfirst\nsecond\n");
    $ids = inWorkspace($workspace, function () use ($workspace, $first, $second, $archived, $source, $other, $import) {
        $ids = [];
        $run = AnalysisRun::query()->create(['kind' => 'themes_group', 'status' => 'succeeded']);
        $model = fn ($name) => RegisteredModel::query()->create(['task' => 'classify', 'name' => $name, 'revision' => 'r', 'file_hash' => 'h'])->id;
        $current = $model('current');
        $old = $model('old');
        Workspace::query()->whereKey($workspace->id)->update(['sentiment_model_id' => $current]);
        $rows = ImportRow::query()->where('import_id', $import)->orderBy('line_number')->get();
        foreach ([
            [[$first, 'negative'], [$first, 'negative'], [$first, null], [$second, 'positive'], [null, 'negative']],
            [[$first, 'negative'], [$first, 'neutral'], [null, 'positive'], [null, 'negative']],
            [[$first, null], [$archived, 'negative']],
            [[$second, 'negative'], [$first, 'negative']],
            [[$archived, 'positive']],
            [],
        ] as $index => $parts) {
            $comment = commentIn($workspace, $index < 3 ? $source : $other, '😀##ABC', [[1, 3, 'PERSON']], [
                'commented_at' => $index === 3 ? null : ($index < 2 ? '2027-02-01' : '2027-01-01'),
                'rating' => $index < 3 ? 1 : 2,
                'language' => $index === 1 ? 'fr' : 'en',
                'labels' => ['channel' => $index === 0 ? 'web' : 'mail'],
                'dedup_key' => $rows[$index]->dedup_key ?? bin2hex(random_bytes(32)),
            ]);
            $ids[] = $comment->id;
            if (isset($rows[$index])) {
                $rows[$index]->update(['status' => RowStatus::Stored]);
            }
            foreach ($parts as $ordinal => [$theme, $label]) {
                $start = [0, 1, 3, 4, 5][$ordinal];
                $end = $ordinal === 1 ? 3 : $start + 1;
                $part = Segment::query()->create(['comment_id' => $comment->id, 'ordinal' => $ordinal, 'start_offset' => $start, 'end_offset' => $end, 'masked_text' => mb_substr($comment->masked_text, $start, $end - $start)]);
                if ($theme !== null) {
                    ThemeAssignment::query()->create(['theme_id' => $theme, 'segment_id' => $part->id, 'analysis_run_id' => $run->id]);
                }
                Sentiment::query()->create(['segment_id' => $part->id, 'model_id' => $old, 'label' => 'positive', 'score' => 1]);
                if ($label !== null) {
                    Sentiment::query()->create(['segment_id' => $part->id, 'model_id' => $current, 'label' => $label, 'score' => 1]);
                }
            }
        }

        return $ids;
    });
    $board = ($this->board)();
    expect($board['comments'])->toBe(6)
        ->and(array_column($board['themes'], 'id'))->toBe([$first, $second])
        ->and(array_column($board['themes'], 'mentions'))->toBe([4, 2])
        ->and(array_column($board['themes'], 'negative'))->toBe([2, 1])
        ->and(array_column($board['themes'], 'mixed'))->toBe([1, 0])
        ->and($board['unassigned'])->toBe(['mentions' => 2, 'negative' => 1, 'mixed' => 1])
        ->and($board['processing'])->toBeTrue();
    $list = ($this->read)("/comments?theme={$first}&theme_sentiment=negative")->assertOk();
    $list->assertJsonPath('meta.query.theme', $first)->assertJsonPath('meta.query.theme_sentiment', 'negative');
    expect($list->json('data.0.theme_ranges'))->toBe([['start' => 0, 'end' => 1], ['start' => 1, 'end' => 3], ['start' => 3, 'end' => 4]]);
    ($this->read)("/comments?theme={$archived}")->assertOk()->assertJsonPath('meta.total', 2);

    $chosen = ($this->read)("/comments?theme={$first}&source={$source->id}&language=fr&rating=1&import={$import}")->assertOk();
    expect(array_column($chosen->json('data'), 'id'))->toBe([$ids[1]]);

    $filters = ["source={$source->id}", "import={$import}", 'from=2027-02-01', 'to=2027-02-01', 'rating=1', 'language=en', 'label[0][name]=channel&label[0][value]=web'];
    $cases = ['', ...$filters];
    foreach ($filters as $i => $filter) {
        foreach (array_slice($filters, $i + 1) as $otherFilter) {
            $cases[] = $filter.'&'.$otherFilter;
        }
    }
    foreach ($cases as $query) {
        $board = ($this->board)($query);
        $links = ['' => $board['comments'], 'theme=none' => $board['unassigned']['mentions']];
        foreach ($board['themes'] as $row) {
            $theme = 'theme='.$row['id'];
            $links[$theme] = $row['mentions'];
            foreach (['negative', 'mixed'] as $sentiment) {
                $links[$theme.'&theme_sentiment='.$sentiment] = $row[$sentiment];
            }
        }
        foreach ($links as $link => $count) {
            $ids = [];
            $cursor = null;
            do {
                $path = "/comments?per_page=1&{$query}&{$link}".($cursor ? '&cursor='.urlencode($cursor) : '');
                $page = ($this->read)($path)->assertOk()->assertJsonPath('meta.total', $count);
                $ids = [...$ids, ...array_column($page->json('data'), 'id')];
                $cursor = $page->json('meta.next_cursor');
                expect(count($ids))->toBeLessThanOrEqual($count);
            } while ($cursor);
            expect(array_unique($ids))->toHaveCount($count);
        }
    }
});

it('pages tied themes and keeps empty themes and the unassigned row', function () {
    $empty = ($this->board)();
    expect($empty['comments'])->toBe(0)->and($empty['themes'])->toBe([])
        ->and($empty['unassigned'])->toBe(['mentions' => 0, 'negative' => 0, 'mixed' => 0]);
    $workspace = $this->workspace;
    $comment = commentIn($workspace, sourceIn($workspace), 'Lost');
    inWorkspace($workspace, fn () => Segment::query()->create(['comment_id' => $comment->id, 'ordinal' => 0, 'start_offset' => 0, 'end_offset' => 4, 'masked_text' => 'Lost']));
    expect(($this->board)()['unassigned']['mentions'])->toBe(1);
    $archived = themeIn($workspace, axis(3), Theme::ARCHIVED);
    $zero = themeIn($workspace, axis(0));
    $a = themeIn($workspace, axis(1));
    $b = themeIn($workspace, axis(2));
    expect(($this->board)()['themes'][0]['week_start'])->toBeNull();
    trendWeek($workspace, '2027-01-25', 1, 1, $archived);
    trendWeek($workspace, '2027-01-25', 2, 2, $a);
    trendWeek($workspace, '2027-01-25', 2, 2, $b);
    $ids = [];
    $cursor = null;
    do {
        $page = ($this->read)('/themes/board?per_page=1&cursor='.urlencode($cursor ?? ''))->assertOk()
            ->assertJsonPath('meta.total', 3)->assertJsonPath('data.unassigned.mentions', 1);
        $ids[] = $page->json('data.themes.0.id');
        $cursor = $page->json('meta.next_cursor');
        expect(count($ids))->toBeLessThanOrEqual(3);
    } while ($cursor);
    expect($ids)->toBe([$a, $b, $zero])->and($page->json('data.themes.0.mentions'))->toBe(0);
});

it('uses the finished week outside the period and preserves workspace alerts', function () {
    $workspace = $this->workspace;
    $theme = themeIn($workspace, axis(0));
    $source = sourceIn($workspace);
    trendWeek($workspace, '2027-01-25', 2, 1, $theme, $source);
    trendWeek($workspace, '2027-02-01', 20, 20, $theme, $source);
    judgeTrends($workspace);
    trendWeek($workspace, '2027-02-08', 1, 1, $theme);
    $row = ($this->board)("source={$source->id}&to=2027-01-31")['themes'][0];
    expect($row['week_start'])->toBe('2027-02-01')->and($row['ratio'])->toBe(2)
        ->and($row['mentions'])->toBe(1)->and($row['alert'])->toBeTrue();
    $other = ($this->board)('source=99999')['themes'][0];
    expect($other['ratio'])->toBeNull()->and($other['alert'])->toBeTrue();
});

it('bounds queries as the number of open themes grows', function () {
    $theme = themeIn($this->workspace, axis(0));
    trendWeek($this->workspace, '2027-01-25', 1, 1, $theme);
    $queries = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $rows = ($this->board)()['themes'];
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$count, count($rows)];
    };
    ($this->board)();
    [$one] = $queries();
    foreach (range(1, 10) as $axis) {
        themeIn($this->workspace, axis($axis));
    }
    expect($queries())->toBe([$one, 11])->and($one)->toBeLessThan(25);
});

it('refuses incompatible theme filters and shares the API limit', function () {
    foreach (['theme=0', 'theme=01', 'theme=1&theme=2', 'theme=1&q=late', 'theme=none&q=late', 'theme=1234567890123456789'] as $query) {
        ($this->read)('/comments?'.$query)->assertUnprocessable()->assertJsonValidationErrors('theme');
    }
    foreach (['theme_sentiment=mixed', 'theme=none&theme_sentiment=negative', 'theme=1&theme_sentiment=neutral'] as $query) {
        ($this->read)('/comments?'.$query)->assertUnprocessable()->assertJsonValidationErrors('theme_sentiment');
    }
    foreach (['q', 'theme', 'theme_sentiment', 'cursor'] as $key) {
        ($this->read)("/themes/board?{$key}=1")->assertUnprocessable()->assertJsonValidationErrors($key);
    }
    ($this->read)('/comments?theme=99999')->assertOk()->assertJsonPath('meta.total', 0);
    config(['limits.api.per_token' => 1]);
    ($this->read)('/themes/board')->assertStatus(429);
});
