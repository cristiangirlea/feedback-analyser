<?php

namespace App\Themes;

use App\Models\Comment;
use App\Models\Segment;
use App\Models\Sentiment;
use App\Models\ThemeAssignment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Facades\DB;

final class Mentions
{
    private const string NEGATIVE = "low = 'negative' and high = 'negative'";

    private const string MIXED = 'low <> high';

    public const string SENTIMENT = 'count(*) filter (where '.self::NEGATIVE.') as negative, count(*) filter (where '.self::MIXED.') as mixed';

    /** @return Builder<Segment> */
    public static function segments(int|string $theme): Builder
    {
        $placed = ThemeAssignment::query()->select('segment_id', 'theme_id');

        return $theme === 'none'
            ? Segment::query()->whereNotExists(DB::query()->fromSub($placed, 'placed')->whereColumn('placed.segment_id', 'segments.id'))
            : Segment::query()->whereIn('id', $placed->where('theme_id', $theme)->select('segment_id'));
    }

    /** @return Builder<Segment>|Query */
    public static function matching(int|string $theme, ?string $sentiment): Builder|Query
    {
        $parts = self::segments($theme)->select('comment_id');
        if ($sentiment === null) {
            return $parts;
        }

        return DB::query()->fromSub(self::labelled($parts)->groupBy('comment_id'), 'mentions')
            ->select('comment_id')->whereRaw($sentiment === 'negative' ? self::NEGATIVE : self::MIXED);
    }

    /**
     * @param  Builder<Comment>  $comments
     * @return array{mentions: int, negative: int, mixed: int}
     */
    public static function counts(Builder $comments, int $theme): array
    {
        $row = self::totals($comments)->where('theme_id', $theme)->first();

        return ['mentions' => $row->total ?? 0, 'negative' => $row->negative ?? 0, 'mixed' => $row->mixed ?? 0];
    }

    /**
     * The number of comments one theme has in common with each of the others, in one query.
     *
     * @param  array<int, int|string>  $others
     * @return array<int, int>
     */
    public static function shared(int $theme, array $others): array
    {
        $placed = ThemeAssignment::query()->whereIn('theme_id', $others)->select('segment_id', 'theme_id');

        return Segment::query()->joinSub($placed, 'placed', 'placed.segment_id', '=', 'segments.id')
            ->whereIn('segments.comment_id', self::segments($theme)->select('comment_id'))
            ->select('placed.theme_id')->selectRaw('count(distinct segments.comment_id) as comments')->groupBy('placed.theme_id')
            ->pluck('comments', 'theme_id')->map(intval(...))->all();
    }

    /** @param Builder<Comment> $comments */
    public static function totals(Builder $comments): Query
    {
        $parts = Segment::query()
            ->joinSub($comments->select('id'), 'selected', 'selected.id', '=', 'segments.comment_id')
            ->leftJoinSub(ThemeAssignment::query()->select('segment_id', 'theme_id'), 'placed', 'placed.segment_id', '=', 'segments.id')
            ->select('segments.comment_id', 'placed.theme_id')
            ->groupBy('segments.comment_id', 'placed.theme_id');

        return DB::query()->fromSub(self::labelled($parts), 'mentions')
            ->select('theme_id')->selectRaw('count(*) as total, '.self::SENTIMENT)->groupBy('theme_id');
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<T>  $parts
     * @return Builder<T>
     */
    public static function labelled(Builder $parts, string $table = 'segments'): Builder
    {
        $labels = Sentiment::query()->ofCurrentModel()->whereNotNull('segment_id')->select('segment_id', 'label');

        return $parts->leftJoinSub($labels, 'labels', 'labels.segment_id', '=', $table.'.id')
            ->selectRaw('min(labels.label) as low, max(labels.label) as high');
    }
}
