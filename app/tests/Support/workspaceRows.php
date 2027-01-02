<?php

use Illuminate\Support\Facades\DB;

// Both isolation and erasure need a row in every workspace table.
function plantRows(int $workspaceId, int $userId, int $modelId): void
{
    $insert = fn (string $table, array $values): int => DB::table($table)->insertGetId(['workspace_id' => $workspaceId] + $values);

    $source = $insert('sources', ['name' => 'Reviews']);
    $import = $insert('imports', ['source_id' => $source, 'file_hash' => str_repeat('a', 64), 'status' => 'done']);
    $insert('import_rows', ['import_id' => $import, 'line_number' => 1, 'dedup_key' => str_repeat('b', 64), 'status' => 'stored']);
    $comment = $insert('comments', ['source_id' => $source, 'masked_text' => 'Late again, says [PERSON].', 'dedup_key' => str_repeat('b', 64), 'search_vector' => DB::raw("to_tsvector('english', 'late again')")]);
    $insert('mask_spans', ['comment_id' => $comment, 'original_start' => 17, 'original_end' => 25, 'masked_start' => 17, 'masked_end' => 25, 'label' => 'PERSON', 'model_id' => $modelId, 'score' => 0.9]);
    $segment = $insert('segments', ['comment_id' => $comment, 'ordinal' => 0, 'start_offset' => 0, 'end_offset' => 10, 'masked_text' => 'Late again']);
    $insert('embeddings', ['segment_id' => $segment, 'model_id' => $modelId, 'embedding' => DB::raw('array_fill(0.5, array[384])::vector')]);
    $insert('sentiments', ['segment_id' => $segment, 'label' => 'negative', 'score' => 0.8, 'model_id' => $modelId]);
    $run = $insert('analysis_runs', ['kind' => 'group', 'status' => 'done']);
    $theme = $insert('themes', ['name' => 'Delivery delays', 'status' => 'active', 'named_by' => 'model']);
    $insert('theme_assignments', ['segment_id' => $segment, 'theme_id' => $theme, 'distance' => 0.2, 'analysis_run_id' => $run]);
    $insert('theme_exemplars', ['segment_id' => $segment, 'theme_id' => $theme]);
    $insert('theme_rules', ['kind' => 'items_in_theme', 'theme_id' => $theme, 'groups' => json_encode([[$segment]])]);
    $insert('theme_suggestions', ['analysis_run_id' => $run, 'kind' => 'split', 'theme_id' => $theme, 'parts' => json_encode([[$segment]])]);
    $alert = $insert('alerts', ['theme_id' => $theme, 'week_start' => '2026-11-30', 'figures' => '{"mentions": 24}']);
    $insert('questions', ['masked_question' => 'Why late?', 'retrieval_mode' => 'keyword', 'outcome' => 'nothing_found']);
    $agentRun = $insert('agent_runs', ['theme_id' => $theme, 'alert_id' => $alert, 'started_by' => $userId, 'status' => 'awaiting_approval']);
    $insert('agent_run_sources', ['agent_run_id' => $agentRun, 'source_id' => $source]);
    $insert('agent_run_tokens', ['agent_run_id' => $agentRun, 'prefix' => bin2hex(random_bytes(6)), 'token_hash' => bin2hex(random_bytes(32)), 'expires_at' => now()->addHour()]);
    $insert('drafts', ['agent_run_id' => $agentRun, 'type' => 'reply_template', 'text' => 'Sorry for the delay.', 'status' => 'pending']);
    $insert('audit_log', ['user_id' => $userId, 'action' => 'import.created', 'subject_type' => 'import', 'subject_id' => $import]);
}

function eraseTables(): array
{
    return asOwner()->select(<<<'SQL'
        with recursive scoped as (
            select attrelid, attnum from pg_attribute where attname = 'workspace_id' and not attisdropped
        ), cascade_tables(oid) as (
            select 'workspaces'::regclass::oid
            union
            select f.conrelid from pg_constraint f join cascade_tables parent on f.confrelid = parent.oid
            left join scoped s on s.attrelid = f.conrelid
            where f.contype = 'f' and f.confdeltype = 'c'
              and (s.attnum is null or (parent.oid = 'workspaces'::regclass and f.conkey = array[s.attnum]))
              and not exists (
                  select from pg_attribute a where a.attrelid = f.conrelid and a.attnum = any(f.conkey) and not a.attnotnull
              )
        )
        select c.oid::regclass::text as name, c.relforcerowsecurity as forced,
            c.oid in (select oid from cascade_tables) as cascades,
            exists (select from scoped where attrelid = c.oid) as scoped
        from pg_class c
        join pg_namespace n on n.oid = c.relnamespace
        -- Every schema, and a materialised view too: it keeps what it has read.
        where c.relkind in ('r', 'p', 'm', 'f') and n.nspname !~ '^pg_' and n.nspname <> 'information_schema'
        order by name
        SQL);
}
