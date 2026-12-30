<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table workspaces add column sentiment_model_id bigint references models (id), add column sentiment_lease uuid, add column sentiment_lease_until timestamp(0), add column sentiment_paused_until timestamp(0), add column sentiment_idle_runs integer not null default 0 check (sentiment_idle_runs >= 0), add column sentiment_queued_until timestamp(0)');
        // Only a label derived from segments needs invalidating when the segments change.
        DB::statement('alter table sentiments add column derived boolean not null default false');
        DB::statement('create index sentiments_workspace_model_index on sentiments (workspace_id, model_id)');
    }

    public function down(): void
    {
        DB::statement('drop index sentiments_workspace_model_index');
        DB::statement('alter table sentiments drop column derived');
        DB::statement('alter table workspaces drop column sentiment_queued_until, drop column sentiment_idle_runs, drop column sentiment_paused_until, drop column sentiment_lease_until, drop column sentiment_lease, drop column sentiment_model_id');
    }
};
