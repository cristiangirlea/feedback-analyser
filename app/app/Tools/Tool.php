<?php

namespace App\Tools;

use App\Support\WorkspaceContext;
use App\Workspaces\ErasureLock;
use Citable\Retrieval\Exceptions\InvalidScope;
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
    public function call(array $arguments, ?ToolReads $reads = null): array
    {
        if ($this !== self::SearchComments) {
            return $this->read($arguments, $reads);
        }

        $workspace = app(WorkspaceContext::class)->id() ?? throw new InvalidScope('A search needs a workspace.');

        return app(ErasureLock::class)->during($workspace, Config::integer('agent.statement_timeout_ms'), fn (): array => $this->read($arguments, $reads));
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     * @return array<array-key, mixed>
     */
    private function read(array $arguments, ?ToolReads $reads): array
    {
        return DB::transaction(function () use ($arguments, $reads): array {
            DB::statement('set transaction isolation level repeatable read'.($this === self::SearchComments ? '' : ', read only'));
            self::limitStatements();

            $data = match ($this) {
                self::ListThemes => ListThemes::read($arguments),
                self::ThemeStats => ThemeStats::read($arguments),
                self::ComparePeriods => ComparePeriods::read($arguments),
                self::SearchComments => SearchComments::read($arguments),
                self::GetComment => GetComment::read($arguments),
                self::RelatedThemes => RelatedThemes::read($arguments),
            };
            $reads?->capture($this, $data);

            return $data;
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
