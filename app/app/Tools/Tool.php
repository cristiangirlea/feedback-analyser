<?php

namespace App\Tools;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

enum Tool: string
{
    case ListThemes = 'list_themes';
    case ThemeStats = 'theme_stats';
    case ComparePeriods = 'compare_periods';
    case SearchComments = 'search_comments';
    case GetComment = 'get_comment';
    case RelatedThemes = 'related_themes';

    /**
     * @param  array<array-key, mixed>  $arguments
     * @return array<array-key, mixed>
     */
    public function call(array $arguments): array
    {
        return DB::transaction(function () use ($arguments): array {
            DB::statement('set transaction isolation level repeatable read'.($this === self::SearchComments ? '' : ', read only'));
            self::limitStatements();

            return match ($this) {
                self::ListThemes => ListThemes::read($arguments),
                self::ThemeStats => ThemeStats::read($arguments),
                self::ComparePeriods => ComparePeriods::read($arguments),
                self::SearchComments => SearchComments::read($arguments),
                self::GetComment => GetComment::read($arguments),
                self::RelatedThemes => RelatedThemes::read($arguments),
            };
        });
    }

    public static function limitStatements(): void
    {
        $timeout = Config::integer('agent.statement_timeout_ms');
        if ($timeout <= 0) {
            throw new InvalidArgumentException('A tool needs a positive statement timeout.');
        }
        DB::statement("set local statement_timeout = {$timeout}");
    }
}
