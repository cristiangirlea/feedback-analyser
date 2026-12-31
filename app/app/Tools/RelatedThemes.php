<?php

namespace App\Tools;

use App\Models\Theme;
use App\Themes\Mentions;

final class RelatedThemes
{
    /**
     * @param  array<array-key, mixed>  $arguments
     * @return list<array<string, mixed>>
     */
    public static function read(array $arguments): array
    {
        Arguments::check($arguments, ['theme_id' => Arguments::ID, 'limit' => 'sometimes|required|integer:strict|between:1,10']);
        $theme = Theme::query()->findOrFail($arguments['theme_id']);
        if ($theme->centre === null || $theme->centre_model_id === null) {
            return [];
        }

        $nearest = Theme::query()->whereIn('status', Theme::OPEN)->whereKeyNot($theme->id)
            ->where('centre_model_id', $theme->centre_model_id)->whereNotNull('centre')
            ->select(['id', 'name', 'status', 'description'])->selectRaw('centre <=> ?::vector as distance', [$theme->centre])
            ->orderBy('distance')->orderBy('id')->limit($arguments['limit'] ?? 5)->get();

        $shared = Mentions::shared($theme->id, $nearest->modelKeys());

        return array_values($nearest->map(fn (Theme $other): array => $other->only(['id', 'name', 'status', 'description', 'distance'])
            + ['shared_comments' => $shared[$other->id] ?? 0])->all());
    }
}
