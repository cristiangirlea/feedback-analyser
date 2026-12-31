<?php

namespace App\Tools;

use App\Models\Comment;
use App\Models\Theme;
use App\Trends\ThemeBoard;

final class ListThemes
{
    /**
     * @param  array<array-key, mixed>  $arguments
     * @return array<string, mixed>
     */
    public static function read(array $arguments): array
    {
        Arguments::check($arguments, [
            'words' => 'sometimes|required|string|max:80|not_regex:/\x00/',
            'limit' => 'sometimes|required|integer:strict|between:1,50',
        ]);

        $open = Theme::query()->whereIn('status', Theme::OPEN)->select('id', 'name', 'status', 'description', 'keywords');
        if (isset($arguments['words'])) {
            // Search the terms literally, without matching the field names or weights.
            $open->whereRaw(<<<'SQL'
                (strpos(lower(name), lower(?)) > 0 or strpos(lower(description), lower(?)) > 0
                 or exists (select from jsonb_array_elements(keywords) word where strpos(lower(word->>'term'), lower(?)) > 0))
                SQL, array_fill(0, 3, $arguments['words']));
        }

        $rows = ThemeBoard::ranked($open, Comment::query())->whereNotNull('themes.id')
            ->selectRaw('count(*) over () as matched')->limit($arguments['limit'] ?? 20)->get();
        $themes = [];
        foreach ($rows as $row) {
            $row->keywords = json_decode($row->keywords, true, flags: JSON_THROW_ON_ERROR);
            $theme = (array) $row;
            unset($theme['matched']);
            $themes[] = $theme;
        }

        return ['themes' => $themes, 'total' => $rows->first()->matched ?? 0];
    }
}
