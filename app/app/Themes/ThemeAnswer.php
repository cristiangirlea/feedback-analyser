<?php

namespace App\Themes;

use App\Models\ThemeRule;

/**
 * The analyst's answer to one request, held to that request: every segment is one it was sent,
 * placed at most once; every theme it names is one it was sent or one it proposes; every number
 * finite. Anything else is not stored.
 */
final class ThemeAnswer
{
    // A keyword is a run of letters; a longer one is no keyword of masked text.
    private const int KEYWORDS = 10;

    private const int MERGES = 1000;

    /**
     * The answer in the shape the store reads, or null when it does not fit the request. A list
     * that is missing reads as a list of one bad entry, so it fails as one.
     *
     * @param  array<mixed>  $result
     * @return array{outcome: string, assigned: list<array{int, int}>, new_themes: list<array{id: string, members: list<int>, keywords: list<array{term: string, weight: float}>}>, merges: list<array{string, string, float}>, splits: list<array{string, list<list<int>>}>, unassigned: int}|null
     */
    public static function check(array $result, ThemeRequest $request): ?array
    {
        $sent = array_flip($request->segmentIds);
        $themes = [];

        foreach ($request->input['themes'] ?? [] as $theme) {
            $themes[$theme['id']] = true;
        }

        $placed = [];
        $segment = function (mixed $id) use ($sent): ?int {
            return is_string($id) && preg_match('/\A[1-9][0-9]{0,18}\z/', $id) === 1 && isset($sent[(int) $id]) ? (int) $id : null;
        };
        $assigned = [];

        foreach (self::listOf($result['assigned'] ?? null) ?? [null] as $pair) {
            $item = is_array($pair) && count($pair) === 2 && array_is_list($pair) ? $segment($pair[0]) : null;

            if ($item === null || isset($placed[$item]) || ! is_string($pair[1]) || ! isset($themes[$pair[1]])) {
                return null;
            }

            $placed[$item] = true;
            $assigned[] = [$item, (int) $pair[1]];
        }

        if ($request->input['mode'] === GroupingProcessor::ASSIGN && ($result['new_themes'] ?? []) !== []) {
            return null;
        }

        $new = [];

        foreach (self::listOf($result['new_themes'] ?? null) ?? [null] as $theme) {
            if (! is_array($theme) || ! is_string($theme['id'] ?? null) || isset($themes[$theme['id']]) || preg_match('/\A[a-z]{1,8}_[0-9a-f]{1,64}\z/', $theme['id']) !== 1) {
                return null;
            }

            $members = [];

            foreach (self::listOf($theme['members'] ?? null) ?? [null] as $id) {
                $item = $segment($id);

                if ($item === null || isset($placed[$item])) {
                    return null;
                }

                $placed[$item] = true;
                $members[] = $item;
            }

            $keywords = [];

            foreach (self::listOf($theme['keywords'] ?? null) ?? [null] as $keyword) {
                $term = is_array($keyword) ? ($keyword['term'] ?? null) : null;
                $weight = is_array($keyword) ? ($keyword['weight'] ?? null) : null;

                if (! is_string($term) || preg_match('/\A[\p{L}\p{M}]{2,64}\z/u', $term) !== 1 || count($keywords) >= self::KEYWORDS || ! self::finite($weight)) {
                    return null;
                }

                $keywords[] = ['term' => $term, 'weight' => (float) $weight];
            }

            $themes[$theme['id']] = true;
            $new[] = ['id' => $theme['id'], 'members' => $members, 'keywords' => $keywords];
        }

        $unassigned = self::listOf($result['unassigned'] ?? null);

        if ($unassigned === null) {
            return null;
        }

        foreach ($unassigned as $id) {
            $item = $segment($id);

            if ($item === null || isset($placed[$item])) {
                return null;
            }
            $placed[$item] = true;
        }

        $merges = [];

        foreach (self::listOf($result['merge_suggestions'] ?? null) ?? [null] as $merge) {
            $pair = is_array($merge) ? self::listOf($merge['themes'] ?? null) : null;

            if (count($merges) >= self::MERGES || $pair === null || count($pair) !== 2 || ! is_string($pair[0]) || ! is_string($pair[1]) || ! isset($themes[$pair[0]], $themes[$pair[1]]) || ! self::finite($merge['distance'] ?? null)) {
                return null;
            }

            $merges[] = [$pair[0], $pair[1], (float) $merge['distance']];
        }

        $splits = [];

        foreach (self::listOf($result['split_suggestions'] ?? null) ?? [null] as $split) {
            $parts = is_array($split) ? self::listOf($split['parts'] ?? null) : null;

            if ($parts === null || ! is_string($split['theme'] ?? null) || ! isset($themes[$split['theme']])) {
                return null;
            }

            $groups = [];

            foreach ($parts as $part) {
                $ids = array_map($segment, self::listOf($part) ?? [null]);

                if (in_array(null, $ids, true)) {
                    return null;
                }

                /** @var list<int> $ids */
                $groups[] = $ids;
            }

            $splits[] = [$split['theme'], $groups];
        }

        return ['outcome' => 'grouped', 'assigned' => $assigned, 'new_themes' => $new, 'merges' => $merges, 'splits' => $splits, 'unassigned' => count($unassigned)];
    }

    /**
     * The rule a run could not keep, by the id it was sent with; null for any other name.
     *
     * @param  array<mixed>  $result
     */
    public static function ruleOf(array $result): ?int
    {
        $rule = $result['rule'] ?? null;

        return is_string($rule) && preg_match('/\A'.preg_quote(ThemeRule::PREFIX, '/').'([1-9][0-9]{0,17})\z/', $rule, $match) === 1 ? (int) $match[1] : null;
    }

    /**
     * @return list<mixed>|null
     */
    private static function listOf(mixed $value): ?array
    {
        return is_array($value) && array_is_list($value) ? $value : null;
    }

    private static function finite(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value);
    }
}
