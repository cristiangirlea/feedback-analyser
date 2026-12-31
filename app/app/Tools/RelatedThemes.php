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

        $both = Mentions::segments($theme->id)->select('comment_id');
        $result = [];
        foreach ($nearest as $other) {
            $count = Mentions::segments($other->id)->whereIn('comment_id', $both)->distinct()->count('comment_id');
            $result[] = $other->only(['id', 'name', 'status', 'description', 'distance']) + ['shared_comments' => $count];
        }

        return $result;
    }
}
