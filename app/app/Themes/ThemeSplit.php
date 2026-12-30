<?php

namespace App\Themes;

use App\Models\Builders\WorkspaceBuilder;
use App\Models\Embedding;
use App\Models\Segment;
use App\Models\ThemeAssignment;

final class ThemeSplit
{
    /** @return WorkspaceBuilder<Embedding> */
    private static function vectors(int $theme): WorkspaceBuilder
    {
        return Embedding::query()->ofCurrentModel()->whereIn('segment_id', ThemeAssignment::query()->where('theme_id', $theme)->select('segment_id'));
    }

    /**
     * @param  list<list<int>>  $parts
     * @return list<list<int>>
     */
    public static function suggested(int $theme, array $parts): array
    {
        $ids = array_merge(...$parts);
        $present = ThemeAssignment::query()->where('theme_id', $theme)->whereIntegerInRaw('segment_id', $ids)->pluck('segment_id')->all();
        $remaining = array_flip($present);
        $offered = [];
        foreach ($parts as $part) {
            $group = [];
            foreach ($part as $id) {
                if (isset($remaining[$id])) {
                    $group[] = $id;
                    unset($remaining[$id]);
                }
            }
            if ($group !== []) {
                $offered[] = $group;
                if (count($offered) === 5) {
                    break;
                }
            }
        }

        return $offered;
    }

    /** @return list<list<int>> */
    public static function preview(int $theme, int $groups): array
    {
        $vectors = self::vectors($theme);
        $count = ThemeAssignment::query()->where('theme_id', $theme)->count();
        if ($count < 2 || $vectors->count() !== $count) {
            return [];
        }

        // Farthest first, with ties by id, so a second read of the same members starts alike.
        $first = (clone $vectors)->orderBy('segment_id')->limit(1)->plainRows()->firstOrFail();
        $centres = [$first->embedding];
        $chosen = [$first->segment_id];
        while (count($centres) < min($groups, $count)) {
            $terms = array_fill(0, count($centres), 'embedding <-> ?::vector');
            $next = (clone $vectors)->whereNotIn('segment_id', $chosen)
                ->orderByRaw('least('.implode(', ', $terms).') desc', $centres)
                ->orderBy('segment_id')->limit(1)->plainRows()->firstOrFail();
            $centres[] = $next->embedding;
            $chosen[] = $next->segment_id;
        }

        $parts = [];
        for ($round = 0; $round < 20; $round++) {
            $distances = implode(', ', array_fill(0, count($centres), 'embedding <-> ?::vector'));
            $rows = (clone $vectors)->select('segment_id')->selectRaw("array[$distances] as distances", $centres)
                ->orderBy('segment_id')->plainRows();
            $next = array_fill(0, count($centres), []);
            foreach ($rows as $row) {
                $values = array_map(floatval(...), explode(',', trim((string) $row->distances, '{}')));
                $index = array_search(min($values), $values, true);
                $next[$index][] = (int) $row->segment_id;
            }
            // Identical vectors can leave an empty cluster, so give it a member of the largest.
            foreach ($next as $index => $ids) {
                if ($ids === []) {
                    $sizes = array_map('count', $next);
                    $largest = array_search(max($sizes), $sizes, true);
                    $next[$index][] = array_pop($next[$largest]);
                }
            }
            if ($parts === $next) {
                break;
            }
            $parts = $next;
            foreach ($parts as $index => $ids) {
                if ($ids !== []) {
                    $centres[$index] = (clone $vectors)->whereIntegerInRaw('segment_id', $ids)->selectRaw('avg(embedding)::text as mean')->limit(1)->plainRows()->firstOrFail()->mean;
                }
            }
        }

        return array_values(array_filter($parts));
    }

    /**
     * @param  list<list<int>>  $parts
     * @return list<list<array{term: string, weight: float}>>
     */
    public static function keywords(array $parts): array
    {
        $counts = [];
        $all = [];
        foreach ($parts as $part) {
            $terms = [];
            foreach (Segment::query()->whereIntegerInRaw('id', $part)->cursor() as $segment) {
                $text = mb_substr($segment->masked_text, 0, 8192, 'UTF-8');
                $clean = preg_replace('/\[[A-Z][A-Z0-9_]*\]/', ' ', $text);
                preg_match_all('/\p{L}{2,}/u', mb_convert_case((string) $clean, MB_CASE_FOLD, 'UTF-8'), $words);
                foreach ($words[0] as $term) {
                    if (mb_strlen($term, 'UTF-8') <= 64) {
                        $terms[$term] = ($terms[$term] ?? 0) + 1;
                        $all[$term] = ($all[$term] ?? 0) + 1;
                    }
                }
            }
            $counts[] = $terms;
        }
        $average = array_sum($all) / count($parts);
        $result = [];
        foreach ($counts as $terms) {
            $total = array_sum($terms);
            $weights = [];
            foreach ($terms as $term => $count) {
                $weights[] = ['term' => $term, 'weight' => $count / $total * log(1 + $average / $all[$term])];
            }
            usort($weights, fn ($a, $b) => $b['weight'] <=> $a['weight'] ?: strcmp($a['term'], $b['term']));
            $result[] = array_slice($weights, 0, 10);
        }

        return $result;
    }
}
