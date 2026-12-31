<?php

namespace App\Tools;

use App\Comments\CommentFilter;
use App\Models\Theme;
use App\Themes\Mentions;
use stdClass;

final class ComparePeriods
{
    /**
     * @param  array<array-key, mixed>  $arguments
     * @return array<string, mixed>
     */
    public static function read(array $arguments): array
    {
        Arguments::check($arguments, ['theme_id' => Arguments::ID, 'first' => 'required', 'second' => 'required']);
        $first = self::period($arguments['first'], 'first');
        $second = self::period($arguments['second'], 'second');
        if ($first->from < $second->until && $second->from < $first->until) {
            Arguments::refuse('second');
        }

        $theme = Theme::query()->findOrFail($arguments['theme_id'], ['id']);

        return ['first' => self::counts($first, $theme->id), 'second' => self::counts($second, $theme->id)];
    }

    private static function period(mixed $value, string $field): CommentFilter
    {
        if (! $value instanceof stdClass) {
            Arguments::refuse($field);
        }
        $dates = (array) $value;
        Arguments::check($dates, ['from' => Arguments::DATE, 'to' => Arguments::DATE], $field.'.');
        if ($dates['from'] > $dates['to']) {
            Arguments::refuse($field.'.to');
        }

        $filter = CommentFilter::fromValues($dates);
        if ($filter->from === null || $filter->until === null || $filter->from->diffInDays($filter->until) > 366) {
            Arguments::refuse($field.'.to');
        }

        return $filter;
    }

    /** @return array<string, int|float|null> */
    private static function counts(CommentFilter $filter, int $theme): array
    {
        $total = $filter->comments()->count();
        $counts = Mentions::counts($filter->comments(), $theme);

        return ['comments' => $total] + $counts + ['share' => $total === 0 ? null : $counts['mentions'] / $total];
    }
}
