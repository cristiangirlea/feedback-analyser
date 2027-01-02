<?php

namespace App\Themes;

use App\Models\ThemeSuggestion;
use App\Support\NestedLoops;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;

final class ThemeCentres
{
    public static function placed(int $modelId, int $runId): void
    {
        self::change($modelId, $runId, false);
        self::distances($modelId, $runId);
    }

    /** @param int|list<int> $sourceOrComments */
    public static function removing(int $modelId, int|array $sourceOrComments): void
    {
        self::change($modelId, $sourceOrComments, true);
    }

    /** @param int|list<int> $id */
    private static function change(int $modelId, int|array $id, bool $removing): void
    {
        $workspace = app(WorkspaceContext::class)->id();
        $joins = $removing
            ? 'join segments s on s.workspace_id = a.workspace_id and s.id = a.segment_id
               join comments c on c.workspace_id = s.workspace_id and c.id = s.comment_id'
            : '';
        $filter = $removing ? 'c.source_id = ?' : 'a.analysis_run_id = ?';
        if (is_array($id)) {
            $filter = 's.comment_id = any(?::bigint[])';
            $id = '{'.implode(',', $id).'}';
        }
        // Subtracting from a mean keeps its rounding error while the members shrink, so a removal reads what stays.
        $recalculate = $removing ? 'true' : 't.centre is null';
        $reset = $removing ? 'false' : 'true';
        $exclude = $removing ? 'and not exists (select 1 from changed x where x.segment_id = a.segment_id)' : '';
        NestedLoops::without(fn (): int => DB::update("
            with changed as (
                select a.theme_id, a.segment_id, e.embedding
                from theme_assignments a
                left join embeddings e on e.workspace_id = a.workspace_id and e.segment_id = a.segment_id and e.model_id = ?
                $joins
                where a.workspace_id = ? and $filter
            ), delta as (
                select theme_id, count(embedding) as n, sum(embedding) as total
                from changed group by theme_id
            ), missing as (
                select a.theme_id, count(e.embedding) as n, avg(e.embedding) as mean
                from delta d
                join themes t on t.workspace_id = ? and t.id = d.theme_id and $recalculate
                join theme_assignments a on a.workspace_id = t.workspace_id and a.theme_id = t.id
                join embeddings e on e.workspace_id = a.workspace_id and e.segment_id = a.segment_id and e.model_id = ?
                where true $exclude
                group by a.theme_id
            ), totals as (
                select t.id,
                    case when $recalculate then coalesce(m.n, 0) else t.member_count + d.n end as n,
                    case when $recalculate then m.mean
                         when d.n = 0 then t.centre
                         else (t.centre * array_fill(t.member_count::real, array[384])::vector + d.total)
                            * array_fill((1.0 / (t.member_count + d.n))::real, array[384])::vector
                    end as mean
                from delta d
                join themes t on t.workspace_id = ? and t.id = d.theme_id
                left join missing m on m.theme_id = t.id
            )
            update themes t set member_count = totals.n,
                keyword_segment_ids = case when $reset then '[]'::jsonb else t.keyword_segment_ids end,
                naming_failures = case when t.naming_failures = 3 and not t.model_named and $reset then 0 else t.naming_failures end,
                centre = case when vector_norm(totals.mean) > 0 then totals.mean end,
                centre_model_id = case when vector_norm(totals.mean) > 0 then ?::bigint end
            from totals where t.workspace_id = ? and t.id = totals.id
        ", [$modelId, $workspace, $id, $workspace, $modelId, $workspace, $modelId, $workspace]));
    }

    /** @param list<int> $ids */
    public static function edited(int $modelId, array $ids): void
    {
        self::recount($modelId, $ids);
        self::distances($modelId, null, $ids);
    }

    public static function rebuild(int $modelId): void
    {
        ThemeSuggestion::query()->where('kind', 'merge')->delete();
        self::recount($modelId, []);
        self::distances($modelId);
    }

    /** @param list<int> $ids */
    private static function recount(int $modelId, array $ids): void
    {
        $workspace = app(WorkspaceContext::class)->id();
        $filter = $ids === [] ? '' : 'and t.id = any(?::bigint[])';
        NestedLoops::without(fn (): int => DB::update("
            with totals as (
                select t.id, count(e.embedding) as n, avg(e.embedding) as mean
                from themes t
                left join theme_assignments a on a.workspace_id = t.workspace_id and a.theme_id = t.id
                left join embeddings e on e.workspace_id = a.workspace_id and e.segment_id = a.segment_id and e.model_id = ?
                where t.workspace_id = ? $filter
                group by t.id
            )
            update themes t set member_count = totals.n,
                centre = case when vector_norm(totals.mean) > 0 then totals.mean end,
                centre_model_id = case when vector_norm(totals.mean) > 0 then ?::bigint end
            from totals where t.workspace_id = ? and t.id = totals.id
        ", [$modelId, $workspace, ...self::array($ids), $modelId, $workspace]));
    }

    /** @param list<int> $ids */
    private static function distances(int $modelId, ?int $runId = null, array $ids = []): void
    {
        $filter = $runId === null ? '' : 'and a.analysis_run_id = ?';
        $bindings = [$modelId, app(WorkspaceContext::class)->id()];
        if ($runId !== null) {
            $bindings[] = $runId;
        }
        if ($ids !== []) {
            $filter .= ' and a.theme_id = any(?::bigint[])';
            array_push($bindings, ...self::array($ids));
        }
        $bindings[] = app(WorkspaceContext::class)->id();
        NestedLoops::without(fn (): int => DB::update("
            with distances as (
                select a.id, e.embedding <=> t.centre as distance
                from theme_assignments a
                join themes t on t.workspace_id = a.workspace_id and t.id = a.theme_id
                left join embeddings e on e.workspace_id = a.workspace_id and e.segment_id = a.segment_id and e.model_id = ?
                where a.workspace_id = ? $filter
            )
            update theme_assignments a set distance = distances.distance
            from distances where a.workspace_id = ? and a.id = distances.id
        ", $bindings));
    }

    /**
     * As an array, since PostgreSQL turns a list of one id into a constant and joins it by a nested loop.
     *
     * @param  list<int>  $ids
     * @return list<string>
     */
    private static function array(array $ids): array
    {
        return $ids === [] ? [] : ['{'.implode(',', $ids).'}'];
    }
}
