<?php

namespace App\Themes;

use App\Models\Segment;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Support\NestedLoops;
use stdClass;

final class KeywordMatches
{
    /**
     * @param  list<string>  $terms
     * @return array<string, int> Newest member segment per term, in order of recency.
     */
    public static function for(Theme $theme, array $terms): array
    {
        if ($terms === []) {
            return [];
        }

        $wanted = array_flip($terms);
        $members = Segment::query()->select('segments.id', 'segments.masked_text')
            ->whereIn('segments.id', ThemeAssignment::query()->where('theme_id', $theme->id)->select('segment_id'));
        $known = $theme->keyword_segment_ids;
        if ($known !== []) {
            // A moved segment can still support the description, but no longer proves a keyword.
            $cached = (clone $members)->whereKey($known)->orderByRaw('array_position(?::bigint[], segments.id)', ['{'.implode(',', $known).'}']);
            $matches = self::find($cached->plainRows(), $wanted);
            if (count($matches) === count($wanted)) {
                return $matches;
            }
        }

        $members->join('comments', fn ($join) => $join->on('comments.workspace_id', '=', 'segments.workspace_id')->on('comments.id', '=', 'segments.comment_id'))
            ->orderByDesc('comments.retention_date')->orderByDesc('comments.id')->orderByDesc('segments.id');

        return NestedLoops::without(fn () => self::find($members->plainRows(), $wanted));
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        $text = preg_replace('/\[[A-Z][A-Z0-9_]*\]/', ' ', $text);
        preg_match_all('/\p{L}{2,}/u', mb_convert_case((string) $text, MB_CASE_FOLD, 'UTF-8'), $words);

        return $words[0];
    }

    /**
     * @param  iterable<stdClass>  $members
     * @param  array<string, int>  $wanted
     * @return array<string, int>
     */
    private static function find(iterable $members, array $wanted): array
    {
        $matches = [];
        foreach ($members as $member) {
            foreach (self::words($member->masked_text) as $word) {
                if (isset($wanted[$word])) {
                    $matches[$word] ??= $member->id;
                }
            }
            if (count($matches) === count($wanted)) {
                break;
            }
        }

        return $matches;
    }
}
