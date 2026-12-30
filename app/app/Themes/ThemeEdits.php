<?php

namespace App\Themes;

use App\Models\Segment;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Models\ThemeExemplar;
use App\Models\ThemeRule;
use App\Models\ThemeSuggestion;
use App\Models\Workspace;
use Illuminate\Http\Exceptions\HttpResponseException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ThemeEdits
{
    public static function refuse(string $code, int $status = 422, ?int $rule = null): never
    {
        throw new HttpResponseException(response()->json(['code' => $code] + ($rule === null ? [] : ['rule' => $rule]), $status));
    }

    public static function open(int $id, int $version): Theme
    {
        $theme = Theme::query()->find($id);
        if ($theme === null) {
            throw new NotFoundHttpException;
        }
        if ($theme->version !== $version) {
            self::refuse('stale_theme', 409);
        }
        if (! in_array($theme->status, Theme::OPEN, true)) {
            self::refuse('theme_closed', 409);
        }

        return $theme;
    }

    /** @param list<list<int>> $parts
     * @return list<int>
     */
    public static function move(Theme $source, ?Theme $target, array $parts, string $action): array
    {
        $model = Workspace::query()->findOrFail($source->workspace_id)->embedding_model_id;
        if ($model === null) {
            self::refuse('no_embedding_model', 409);
        }
        if ($target?->id === $source->id) {
            self::refuse('same_theme');
        }

        $ids = array_merge(...$parts);
        if ($action === 'merge' && $target !== null) {
            $ids = ThemeAssignment::query()->whereIn('theme_id', [$source->id, $target->id])->orderBy('segment_id')->pluck('segment_id')->all();
            $parts = [$ids];
            if ($ids === []) {
                self::refuse('empty_merge');
            }
        } elseif (Segment::query()->whereIntegerInRaw('id', $ids)->count() !== count($ids)) {
            throw new NotFoundHttpException;
        } elseif (ThemeAssignment::query()->where('theme_id', $source->id)->whereIntegerInRaw('segment_id', $ids)->count() !== count($ids)) {
            self::refuse('segment_moved', 409);
        }

        if ($action === 'split' && count($parts) === 1 && ThemeAssignment::query()->where('theme_id', $source->id)->count() === count($ids)) {
            self::refuse('empty_remainder');
        }
        $changed = [$source->id];
        $keywords = $target === null ? ThemeSplit::keywords($parts) : [];
        foreach ($parts as $index => $part) {
            $to = $target ?? Theme::query()->create([
                'name' => Theme::nameFrom($keywords[$index]),
                'keywords' => $keywords[$index],
                'named_by' => 'model',
                'status' => Theme::ACTIVE,
            ]);
            $changed[] = $to->id;
            ThemeExemplar::query()->where('theme_id', $source->id)->whereIntegerInRaw('segment_id', $part)->delete();
            ThemeAssignment::query()->where('theme_id', $source->id)
                ->whereIntegerInRaw('segment_id', $part)->update(['theme_id' => $to->id]);
        }

        self::checkRules($ids);
        if ($action === 'merge' && $target !== null) {
            $source->update(['status' => Theme::MERGED, 'merged_into_id' => $target->id]);
            if (count($ids) > 1) {
                ThemeRule::query()->create(['kind' => ThemeRule::MUST_LINK, 'groups' => [$ids]]);
            }
        } else {
            foreach ($parts as $index => $part) {
                ThemeRule::query()->create(['kind' => ThemeRule::ITEMS_IN_THEME, 'theme_id' => $changed[$index + 1], 'groups' => [$part]]);
            }
            if (count($parts) > 1) {
                ThemeRule::query()->create(['kind' => ThemeRule::CANNOT_LINK, 'groups' => $parts]);
            }
        }

        self::clearSuggestions($changed);
        ThemeCentres::edited($model, $changed);

        return array_slice($changed, 1);
    }

    /** @param list<int> $themes */
    public static function clearSuggestions(array $themes): void
    {
        ThemeSuggestion::query()->where(fn ($query) => $query->whereIn('theme_id', $themes)->orWhereIn('other_theme_id', $themes))->delete();
    }

    /** @param list<int> $changed */
    private static function checkRules(array $changed): void
    {
        $moved = array_flip($changed);
        foreach (ThemeRule::query()->orderBy('id')->cursor() as $rule) {
            $ids = $rule->segmentIds();
            if (array_intersect_key(array_flip($ids), $moved) === []) {
                continue;
            }

            $assignments = ThemeAssignment::query()->whereIntegerInRaw('segment_id', $ids)->pluck('theme_id', 'segment_id')->all();
            $seen = [];
            foreach ($rule->groups as $group) {
                $labels = array_unique(array_intersect_key($assignments, array_flip($group)));
                if ($rule->kind === ThemeRule::CANNOT_LINK) {
                    if (array_intersect($seen, $labels) !== []) {
                        self::refuse('rule_conflict', 409, $rule->id);
                    }
                    $seen = [...$seen, ...$labels];
                } elseif (count($labels) > 1 || ($rule->kind === ThemeRule::ITEMS_IN_THEME && $labels !== [] && reset($labels) !== $rule->theme_id)) {
                    self::refuse('rule_conflict', 409, $rule->id);
                }
            }
        }
    }
}
