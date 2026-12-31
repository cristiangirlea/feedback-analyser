<?php

namespace App\Trends;

use App\Comments\CommentFilter;
use App\Models\Alert;
use App\Models\Comment;
use App\Models\Theme;
use App\Models\Workspace;
use App\Themes\Mentions;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ThemeBoard
{
    /**
     * @param  Builder<Theme>  $open
     * @param  Builder<Comment>  $comments
     */
    public static function ranked(Builder $open, Builder $comments): Query
    {
        return DB::query()->fromSub($open, 'themes')
            ->joinSub(Mentions::totals($comments), 'counts', 'counts.theme_id', '=', 'themes.id', 'full outer')
            ->where(fn ($query) => $query->whereNotNull('themes.id')->orWhereNull('counts.theme_id'))
            ->select('themes.*')
            ->selectRaw('coalesce(counts.total, 0) as mentions, coalesce(negative, 0) as negative, coalesce(mixed, 0) as mixed')
            ->orderByRaw('themes.id is not null, mentions desc, themes.id');
    }

    /** @return array<string, mixed> */
    public static function read(Workspace $workspace, CommentFilter $filter, int $size, ?string $encoded): array
    {
        $cursor = self::cursor($encoded);
        $open = Theme::query()->whereIn('status', Theme::OPEN);
        $total = (clone $open)->count();
        $comments = $filter->comments();
        $count = (clone $comments)->count();

        // Keep the unassigned group on every page, even beyond the last theme.
        $rows = self::ranked($open->select('id', 'name', 'status', 'version', 'named_by'), $comments)
            ->limit($size + 2);
        if ($cursor !== null) {
            $rows->whereRaw('(themes.id is null or (-coalesce(counts.total, 0), themes.id) > (?, ?))', [-$cursor['mentions'], $cursor['id']]);
        }

        $page = $rows->get();
        $unassigned = ['mentions' => 0, 'negative' => 0, 'mixed' => 0];
        if ($page->first() !== null && $page->first()->id === null) {
            $unassigned = array_intersect_key((array) $page->shift(), $unassigned);
        }
        $items = $page->take($size);
        $last = $items->last();
        $next = $page->count() > $size && $last !== null
            ? (new Cursor(['mentions' => $last->mentions, 'id' => $last->id], true))->encode()
            : null;

        $now = CarbonImmutable::now('UTC');
        $week = WeeklyCounts::latest($now);
        if ($week !== null && $week->addWeek()->gt($now)) {
            $week = $week->subWeek();
        }
        $ids = $items->pluck('id')->all();
        $weekly = $week !== null && $ids !== []
            ? WeeklyCounts::read($week->subWeeks(Trend::BASELINE), $week, $ids, $filter, $now)
            : null;
        $alerts = $weekly === null ? [] : Alert::query()->where('week_start', $week->toDateString())
            ->whereIntegerInRaw('theme_id', $ids)->pluck('theme_id')->all();

        $themes = [];
        foreach ($items as $item) {
            $themes[] = (array) $item + [
                'week_start' => $week?->toDateString(),
                'ratio' => $weekly !== null ? Trend::forWeek($weekly, $item->id, $week)->figures()['ratio'] : null,
                'alert' => in_array($item->id, $alerts, true),
            ];
        }

        return [
            'data' => [
                'comments' => $count,
                'themes' => $themes,
                'unassigned' => $unassigned,
                'processing' => TrendReadiness::processing($workspace),
            ],
            'meta' => [
                'total' => $total,
                'per_page' => $size,
                'next_cursor' => $next,
                'query' => $filter->applied() + ['sort' => 'mentions', 'cursor' => $next],
            ],
        ];
    }

    /** @return array{mentions: int, id: int}|null */
    private static function cursor(?string $encoded): ?array
    {
        if ($encoded === null) {
            return null;
        }
        $fields = Cursor::fromEncoded($encoded)?->toArray() ?? [];
        if (count($fields) !== 3 || ($fields['_pointsToNextItems'] ?? null) !== true
            || ! is_int($fields['mentions'] ?? null) || $fields['mentions'] < 0
            || ! is_int($fields['id'] ?? null) || $fields['id'] < 1) {
            throw ValidationException::withMessages(['cursor' => ['The cursor is not one this list gave out.']]);
        }

        return ['mentions' => $fields['mentions'], 'id' => $fields['id']];
    }
}
