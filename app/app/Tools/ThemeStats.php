<?php

namespace App\Tools;

use App\Models\Comment;
use App\Models\Theme;
use App\Models\Workspace;
use App\Themes\Mentions;
use App\Trends\ThemeTrend;

final class ThemeStats
{
    /**
     * @param  array<array-key, mixed>  $arguments
     * @return array<string, mixed>
     */
    public static function read(array $arguments): array
    {
        Arguments::check($arguments, ['theme_id' => Arguments::ID, 'weeks' => 'sometimes|required|integer:strict|between:1,52']);
        $theme = Theme::query()->findOrFail($arguments['theme_id']);
        $workspace = Workspace::query()->findOrFail($theme->workspace_id);

        return $theme->only(['id', 'name', 'status', 'description', 'keywords', 'merged_into_id'])
            + Mentions::counts(Comment::query(), $theme->id)
            + ThemeTrend::read($workspace, $theme->id, $arguments['weeks'] ?? 12);
    }
}
