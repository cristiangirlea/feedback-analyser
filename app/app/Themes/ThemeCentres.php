<?php

namespace App\Themes;

use App\Models\ThemeSuggestion;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;

final class ThemeCentres
{
    public static function placed(int $modelId, int $runId): void
    {
        self::change($modelId, $runId, false);
        self::distances($modelId, $runId);
    }

    public static function removing(int $modelId, int $sourceId): void
    {
        self::change($modelId, $sourceId, true);
    }

    private static function change(int $modelId, int $id, bool $removing): void
    {
        $workspace = app(WorkspaceContext::class)->id();
        $joins = $removing
            ? 'join segments s on s.workspace_id = a.workspace_id and s.id = a.segment_id
               join comments c on c.workspace_id = s.workspace_id and c.id = s.comment_id'
            : '';
        $filter = $removing ? 'c.source_id = ?' : 'a.analysis_run_id = ?';
        $sign = $removing ? '-' : '+';
        // Subtracting most of a sum can leave its rounding error larger than the remaining vectors allow.
        $recalculate = $removing ? '(t.centre is null or d.n >= t.member_count - d.n)' : 't.centre is null';
        $exclude = $removing ? 'and not exists (select 1 from changed x where x.segment_id = a.segment_id)' : '';
        DB::update("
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
                    case when $recalculate then coalesce(m.n, 0) else t.member_count $sign d.n end as n,
                    case when $recalculate then m.mean
                         when d.n = 0 then t.centre
                         when t.member_count $sign d.n > 0 then
                            (t.centre * array_fill(t.member_count::real, array[384])::vector $sign d.total)
                            * array_fill((1.0 / (t.member_count $sign d.n))::real, array[384])::vector
                    end as mean
                from delta d
                join themes t on t.workspace_id = ? and t.id = d.theme_id
                left join missing m on m.theme_id = t.id
            )
            update themes t set member_count = totals.n,
                centre = case when vector_norm(totals.mean) > 0 then totals.mean end,
                centre_model_id = case when vector_norm(totals.mean) > 0 then ?::bigint end
            from totals where t.workspace_id = ? and t.id = totals.id
        ", [$modelId, $workspace, $id, $workspace, $modelId, $workspace, $modelId, $workspace]);
    }

    public static function rebuild(int $modelId): void
    {
        $workspace = app(WorkspaceContext::class)->id();
        ThemeSuggestion::query()->where('kind', 'merge')->delete();
        DB::update('
            with totals as (
                select t.id, count(e.embedding) as n, avg(e.embedding) as mean
                from themes t
                left join theme_assignments a on a.workspace_id = t.workspace_id and a.theme_id = t.id
                left join embeddings e on e.workspace_id = a.workspace_id and e.segment_id = a.segment_id and e.model_id = ?
                where t.workspace_id = ?
                group by t.id
            )
            update themes t set member_count = totals.n,
                centre = case when vector_norm(totals.mean) > 0 then totals.mean end,
                centre_model_id = case when vector_norm(totals.mean) > 0 then ?::bigint end
            from totals where t.workspace_id = ? and t.id = totals.id
        ', [$modelId, $workspace, $modelId, $workspace]);
        self::distances($modelId);
    }

    private static function distances(int $modelId, ?int $runId = null): void
    {
        $filter = $runId === null ? '' : 'and a.analysis_run_id = ?';
        $bindings = [$modelId, app(WorkspaceContext::class)->id()];
        if ($runId !== null) {
            $bindings[] = $runId;
        }
        $bindings[] = app(WorkspaceContext::class)->id();
        DB::update("
            with distances as (
                select a.id, e.embedding <=> t.centre as distance
                from theme_assignments a
                join themes t on t.workspace_id = a.workspace_id and t.id = a.theme_id
                left join embeddings e on e.workspace_id = a.workspace_id and e.segment_id = a.segment_id and e.model_id = ?
                where a.workspace_id = ? $filter
            )
            update theme_assignments a set distance = distances.distance
            from distances where a.workspace_id = ? and a.id = distances.id
        ", $bindings);
    }
}
