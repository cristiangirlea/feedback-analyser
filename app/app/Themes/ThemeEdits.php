<?php

namespace App\Themes;

use App\Jobs\TrendWorkspaceJob;
use App\Models\Comment;
use App\Models\Segment;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Models\ThemeExemplar;
use App\Models\ThemeRule;
use App\Models\ThemeSuggestion;
use App\Models\Workspace;
use App\Support\NestedLoops;
use Illuminate\Http\Exceptions\HttpResponseException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ThemeEdits
{
    public static function refuse(string $code, int $status = 422): never
    {
        throw new HttpResponseException(response()->json(['code' => $code], $status));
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
        // A merge also lists the destination's members, so only count the source theme's assignments.
        $leaving = ThemeAssignment::query()->where('theme_id', $source->id)->whereIntegerInRaw('segment_id', $ids)->select('segment_id');
        $comments = Segment::query()->whereIn('id', $leaving)->select('comment_id');
        $departing = NestedLoops::without(fn () => Comment::query()->whereIn('id', $comments)->distinct()->pluck('source_id')->all());
        $source->keyword_segment_ids = [];
        $source->departed_source_ids = array_values(array_unique([...$source->departed_source_ids, ...$departing]));
        if (! $source->save()) {
            throw new \LogicException('The departed sources could not be saved.');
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

        self::reviseRules($ids, $action === 'merge' ? $target : null);
        if ($action === 'merge' && $target !== null) {
            Theme::query()->whereKey($target->id)->increment('version', 1, ['keyword_segment_ids' => '[]']);
            $source->update(['status' => Theme::MERGED, 'merged_into_id' => $target->id]);
            if (count($ids) > 1) {
                ThemeRule::query()->create(['kind' => ThemeRule::MUST_LINK, 'groups' => [$ids]]);
            }
        } else {
            Theme::query()->whereIn('id', $changed)->increment('version', 1, ['keyword_segment_ids' => '[]']);
            foreach ($parts as $index => $part) {
                ThemeRule::query()->create(['kind' => ThemeRule::ITEMS_IN_THEME, 'theme_id' => $changed[$index + 1], 'groups' => [$part]]);
            }
            if (count($parts) > 1) {
                ThemeRule::query()->create(['kind' => ThemeRule::CANNOT_LINK, 'groups' => $parts]);
            }
        }

        self::clearSuggestions($changed);
        ThemeCentres::edited($model, $changed);

        TrendWorkspaceJob::dispatchAfterCommit($source->workspace_id);

        return array_slice($changed, 1);
    }

    /** @param list<int> $themes */
    public static function clearSuggestions(array $themes): void
    {
        ThemeSuggestion::query()->where(fn ($query) => $query->whereIn('theme_id', $themes)->orWhereIn('other_theme_id', $themes))->delete();
    }

    /** @param list<int> $changed */
    private static function reviseRules(array $changed, ?Theme $mergedInto): void
    {
        $moved = array_flip($changed);
        foreach (ThemeRule::query()->orderBy('id')->cursor() as $rule) {
            $ids = $rule->segmentIds();
            if (array_intersect_key(array_flip($ids), $moved) === []) {
                continue;
            }

            $assignments = ThemeAssignment::query()->whereIntegerInRaw('segment_id', $ids)->pluck('theme_id', 'segment_id')->all();
            $groups = $rule->groups;
            if ($rule->kind === ThemeRule::ITEMS_IN_THEME) {
                if ($mergedInto !== null) {
                    $rule->theme_id = $mergedInto->id;
                }
                $groups = [array_values(array_filter($groups[0], fn (int $id) => ($assignments[$id] ?? null) === $rule->theme_id))];
            } elseif ($rule->kind === ThemeRule::MUST_LINK) {
                if (count(array_unique($assignments)) > 1) {
                    $groups = [array_values(array_diff($groups[0], $changed))];
                }
            } else {
                $groups = self::separate($groups, $assignments, $moved, $mergedInto !== null);
            }

            if ($groups === [] || $groups[0] === [] || ($rule->kind === ThemeRule::MUST_LINK && count($groups[0]) < 2)
                || ($rule->kind === ThemeRule::CANNOT_LINK && count($groups) < 2)) {
                $rule->delete();
            } else {
                $rule->groups = $groups;
                $rule->save();
            }
        }
    }

    /**
     * @param  list<list<int>>  $groups
     * @param  array<int, int>  $assignments
     * @param  array<int, int>  $moved
     * @return list<list<int>>
     */
    private static function separate(array $groups, array $assignments, array $moved, bool $merge): array
    {
        $owners = [];
        foreach ($groups as $index => $group) {
            foreach ($group as $id) {
                if (isset($assignments[$id])) {
                    $owners[$assignments[$id]][$index] = true;
                }
            }
        }

        $kept = [];
        $joined = [];
        foreach ($groups as $group) {
            $remaining = [];
            foreach ($group as $id) {
                if (! isset($assignments[$id])) {
                    continue;
                }
                $theme = $assignments[$id];
                if (count($owners[$theme]) > 1) {
                    if ($merge) {
                        // Only the joined members cross the separation when a group has since split.
                        $joined[$theme] ??= count($kept);
                        $kept[$joined[$theme]][] = $id;

                        continue;
                    }
                    if (isset($moved[$id])) {
                        continue;
                    }
                }
                $remaining[] = $id;
            }
            if ($remaining !== []) {
                $kept[] = $remaining;
            }
        }

        return $kept;
    }
}
