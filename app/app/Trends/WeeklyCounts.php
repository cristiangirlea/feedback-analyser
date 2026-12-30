<?php

namespace App\Trends;

use App\Comments\CommentFilter;
use App\Models\Comment;
use App\Models\Segment;
use App\Models\Sentiment;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class WeeklyCounts
{
    /** @var array<string, int> */
    private array $comments = [];

    /** @var array<int, array<string, array{mentions: int, negative: int, mixed: int}>> */
    private array $mentions = [];

    public static function latest(CarbonImmutable $now): ?CarbonImmutable
    {
        $date = Comment::query()->where('commented_at', '<=', $now)->max('commented_at');

        return is_string($date) ? CarbonImmutable::parse($date, 'UTC')->startOfWeek(CarbonImmutable::MONDAY) : null;
    }

    public static function firstWeek(CarbonImmutable $first): CarbonImmutable
    {
        // The earliest supported date is a Monday and PostgreSQL has no year zero.
        return $first->max(CarbonImmutable::parse('0001-01-01', 'UTC'));
    }

    /** @param list<int>|null $themes */
    public static function read(CarbonImmutable $first, CarbonImmutable $last, ?array $themes = null, ?CommentFilter $filter = null, ?CarbonImmutable $asOf = null): self
    {
        $selected = Theme::query()->select('id');
        if ($themes === null) {
            $selected->whereIn('status', Theme::OPEN);
        } else {
            $selected->whereIntegerInRaw('id', $themes);
        }

        $assignments = ThemeAssignment::query()->select('segment_id', 'theme_id')->whereIn('theme_id', $selected);
        $labels = Sentiment::query()->ofCurrentModel()->whereNotNull('segment_id')->select('segment_id', 'label');
        // Only the requested weeks set the period so the baseline stays in the count.
        $comments = $filter?->comments(withPeriod: false) ?? Comment::query();
        if ($asOf !== null) {
            $comments->where('commented_at', '<=', $asOf);
        }
        // Keep comments without a matching segment for the weekly denominator.
        $mentions = $comments->where('commented_at', '>=', self::firstWeek($first))->where('commented_at', '<', $last->addWeek())
            ->leftJoinSub(Segment::query()->select('id', 'comment_id'), 'parts', 'parts.comment_id', '=', 'comments.id')
            ->leftJoinSub($assignments, 'placed', 'placed.segment_id', '=', 'parts.id')
            ->leftJoinSub($labels, 'labels', 'labels.segment_id', '=', 'parts.id')
            ->selectRaw("date_trunc('week', commented_at)::date as week_start, comments.id as comment_id, placed.theme_id, min(labels.label) as low, max(labels.label) as high")
            ->groupBy('week_start', 'comments.id', 'placed.theme_id');

        // The roll-up counts a comment shared by several themes only once.
        $rows = DB::query()->fromSub($mentions, 'mentions')
            ->selectRaw("week_start, theme_id, count(distinct comment_id) as total, count(*) filter (where low = 'negative' and high = 'negative') as negative, count(*) filter (where low <> high) as mixed")
            ->groupByRaw('week_start, rollup(theme_id)')
            ->havingRaw('grouping(theme_id) = 1 or theme_id is not null')
            ->get();

        $counts = new self;
        foreach ($rows as $row) {
            if ($row->theme_id === null) {
                $counts->comments[$row->week_start] = $row->total;
            } else {
                $counts->mentions[$row->theme_id][$row->week_start] = ['mentions' => $row->total, 'negative' => $row->negative, 'mixed' => $row->mixed];
            }
        }

        return $counts;
    }

    /** @return list<int> */
    public function mentionedThemes(): array
    {
        return array_keys($this->mentions);
    }

    /** @return array{mentions: int, negative: int, mixed: int, comments: int, share: float|null} */
    public function week(int $theme, CarbonImmutable $week): array
    {
        $date = $week->toDateString();
        $counts = $this->mentions[$theme][$date] ?? ['mentions' => 0, 'negative' => 0, 'mixed' => 0];
        $total = $this->comments[$date] ?? 0;

        return $counts + ['comments' => $total, 'share' => $total === 0 ? null : (float) ($counts['mentions'] / $total)];
    }
}
