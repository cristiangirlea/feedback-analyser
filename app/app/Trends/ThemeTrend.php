<?php

namespace App\Trends;

use App\Models\Alert;
use App\Models\Workspace;
use Carbon\CarbonImmutable;

final class ThemeTrend
{
    /** @return array<string, mixed> */
    public static function read(Workspace $current, int $theme, int $length): array
    {
        $now = CarbonImmutable::now('UTC');
        $last = WeeklyCounts::latest($now);
        $data = ['weeks' => [], 'alerts' => [], 'processing' => TrendReadiness::processing($current)];
        if ($last === null) {
            return $data;
        }
        $first = $last->subWeeks($length - 1);
        $counts = WeeklyCounts::read($first->subWeeks(Trend::BASELINE), $last, [$theme], asOf: $now);
        for ($week = $first; $week->lte($last); $week = $week->addWeek()) {
            $data['weeks'][] = [
                'week_start' => $week->toDateString(),
                'finished' => $week->addWeek()->lte($now),
            ] + $counts->week($theme, $week) + Trend::forWeek($counts, $theme, $week)->figures();
        }
        $data['alerts'] = Alert::query()->where('theme_id', $theme)
            ->whereBetween('week_start', [$first->toDateString(), $last->toDateString()])
            ->orderByDesc('week_start')->get()->map(self::present(...))->all();

        return $data;
    }

    /** @return array<string, mixed> */
    public static function present(Alert $alert): array
    {
        return $alert->only(['id', 'week_start', 'figures']);
    }
}
