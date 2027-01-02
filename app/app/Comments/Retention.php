<?php

namespace App\Comments;

use App\Models\Comment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final readonly class Retention
{
    public const string DAILY_AT = '01:15';

    public CarbonImmutable $before;

    public function __construct(int $months, CarbonImmutable $at)
    {
        $this->before = $at->utc()->startOfDay()->subMonthsNoOverflow($months);
    }

    /** @return array{months: int, before: string, count: int} */
    public static function preview(int $months): array
    {
        $now = CarbonImmutable::now('UTC');
        $today = $now->setTimeFromTimeString(self::DAILY_AT);
        $next = new self($months, $today->gt($now) ? $today : $today->addDay());

        return ['months' => $months, 'before' => $next->before->toDateString(), 'count' => $next->comments()->count()];
    }

    /** @return Builder<Comment> */
    public function comments(): Builder
    {
        return Comment::query()->where('retention_date', '<', $this->before)->orderBy('retention_date')->orderBy('id');
    }
}
