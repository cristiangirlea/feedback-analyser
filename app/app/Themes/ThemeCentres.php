<?php

namespace App\Themes;

use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Models\ThemeSuggestion;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

final class ThemeCentres
{
    private static function members(int $modelId): string
    {
        return "from theme_assignments ta join embeddings e on e.segment_id = ta.segment_id and e.workspace_id = ta.workspace_id and e.model_id = {$modelId} where ta.theme_id = themes.id and ta.workspace_id = themes.workspace_id";
    }

    public static function count(int $modelId): Expression
    {
        return DB::raw('(select count(*) '.self::members($modelId).') as member_count');
    }

    /** @param list<int>|null $ids */
    public static function refresh(?int $modelId, ?array $ids = null): void
    {
        if ($ids === []) {
            return;
        }

        $themes = Theme::query()->when($ids !== null, fn ($query) => $query->whereIn('id', $ids));
        $assignments = ThemeAssignment::query()->when($ids !== null, fn ($query) => $query->whereIn('theme_id', $ids));
        $suggestions = ThemeSuggestion::query();
        if ($ids !== null) {
            $suggestions->where(fn ($query) => $query->whereIn('theme_id', $ids)->orWhereIn('other_theme_id', $ids));
        }
        $suggestions->delete();

        if ($modelId === null) {
            $themes->update(['centre' => null, 'centre_model_id' => null]);
            $assignments->update(['distance' => null]);

            return;
        }

        // A zero mean has no cosine direction. The centre and its model must be absent together.
        $centre = '(select case when vector_norm(avg(e.embedding)) > 0 then avg(e.embedding) end '.self::members($modelId).')';
        $themes->update([
            'centre' => DB::raw($centre),
            'centre_model_id' => DB::raw("case when {$centre} is not null then {$modelId} end"),
        ]);
        $assignments->update([
            'distance' => DB::raw("(select e.embedding <=> t.centre from embeddings e join themes t on t.id = theme_assignments.theme_id and t.workspace_id = theme_assignments.workspace_id where e.segment_id = theme_assignments.segment_id and e.workspace_id = theme_assignments.workspace_id and e.model_id = {$modelId} and t.centre is not null)"),
        ]);
    }
}
