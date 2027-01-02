<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            alter table workspaces add column retention_months smallint check (retention_months between 1 and 120);
            alter table agent_runs add column tracks_theme_reads boolean not null default false;
            alter table agent_runs alter column tracks_theme_reads set default true;
            alter table agent_run_sources add column comment_ids jsonb, add column theme_ids jsonb;
            alter table themes add column naming_segment_ids jsonb, add column keyword_segment_ids jsonb not null default '[]';
            alter table imports add column comments_expired boolean not null default false;
            alter table comments add column retention_date timestamp generated always as (coalesce(commented_at, created_at)) stored;
            create index comments_by_age on comments (workspace_id, retention_date, id);
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            alter table comments drop column retention_date;
            alter table imports drop column comments_expired;
            alter table themes drop column naming_segment_ids, drop column keyword_segment_ids;
            alter table agent_runs drop column tracks_theme_reads;
            alter table agent_run_sources drop column comment_ids, drop column theme_ids;
            alter table workspaces drop column retention_months;
            SQL);
    }
};
