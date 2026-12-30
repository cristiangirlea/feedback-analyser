<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table workspaces
            add column trend_factor numeric(5,2) not null default 1.5 check (trend_factor between 1.1 and 100),
            add column trend_pending boolean not null default false,
            add column trend_minimum integer not null default 20 check (trend_minimum between 1 and 1000000)');
        DB::statement('create unique index alerts_theme_week_unique on alerts (workspace_id, theme_id, week_start)');
        DB::statement('drop index alerts_workspace_id_theme_id_week_start_index');
        DB::statement('create index alerts_newest on alerts (workspace_id, week_start desc, id desc)');
    }

    public function down(): void
    {
        DB::statement('drop index alerts_newest');
        DB::statement('create index alerts_workspace_id_theme_id_week_start_index on alerts (workspace_id, theme_id, week_start)');
        DB::statement('drop index alerts_theme_week_unique');
        DB::statement('alter table workspaces drop column trend_pending, drop column trend_factor, drop column trend_minimum');
    }
};
