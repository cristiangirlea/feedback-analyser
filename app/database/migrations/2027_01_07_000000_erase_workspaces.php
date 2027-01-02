<?php

use App\Support\RowSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** @return array<string, string> */
    private function indexes(): array
    {
        $store = DB::scalar("select quote_ident(current_schema() || '_checkpoints')");

        return [
            'theme_rules_by_theme' => 'theme_rules (workspace_id, theme_id)',
            'theme_suggestions_by_run' => 'theme_suggestions (workspace_id, analysis_run_id)',
            'theme_suggestions_by_other' => 'theme_suggestions (workspace_id, other_theme_id)',
            'agent_runs_by_alert' => 'agent_runs (workspace_id, alert_id)',
            'themes_by_run' => 'themes (workspace_id, analysis_run_id)',
            'themes_by_merge' => 'themes (workspace_id, merged_into_id)',
            'checkpoints_by_run' => "{$store}.checkpoints (run_id)",
            'checkpoint_blobs_by_run' => "{$store}.checkpoint_blobs (run_id)",
            'checkpoint_writes_by_run' => "{$store}.checkpoint_writes (run_id)",
        ];
    }

    private function checkpointKeys(string $action): void
    {
        $store = DB::scalar("select quote_ident(current_schema() || '_checkpoints')");
        // Each run id is generated from a required thread id.
        foreach (['checkpoints', 'checkpoint_blobs', 'checkpoint_writes'] as $table) {
            DB::statement("alter table {$store}.{$table} alter column run_id {$action}");
        }
    }

    public function up(): void
    {
        foreach ($this->indexes() as $index => $columns) {
            DB::statement("create index {$index} on {$columns}");
        }

        $schema = RowSecurity::schema();
        $role = RowSecurity::applicationRole();
        $this->checkpointKeys('set not null');
        DB::unprepared(<<<SQL
            create or replace function {$schema}.forget_workspace_searches() returns trigger
            language plpgsql security definer set search_path = pg_catalog, pg_temp as $$
            begin
                delete from {$schema}.retrieval_searches
                where corpus = 'comments' and scope_column = 'workspace_id' and scope_value = old.id::text;
                return old;
            end
            $$;
            revoke all on function {$schema}.forget_workspace_searches() from public;
            create trigger forget_workspace_searches after delete on workspaces
                for each row execute function {$schema}.forget_workspace_searches();

            create policy sweep_select on retrieval_searches for select to current_user
                using (current_setting('app.sweep_searches', true) = 'on');
            create policy sweep_delete on retrieval_searches for delete to current_user
                using (current_setting('app.sweep_searches', true) = 'on');

            create or replace function {$schema}.sweep_workspace_searches() returns bigint
            language plpgsql security definer set search_path = pg_catalog, pg_temp
            as $$
            declare removed bigint;
            begin
                perform set_config('app.sweep_searches', 'on', true);
                delete from {$schema}.retrieval_searches s
                where s.corpus = 'comments' and s.scope_column = 'workspace_id'
                  and not exists (select from {$schema}.app_workspace_ids() as live(id) where live.id::text = s.scope_value);
                get diagnostics removed = row_count;
                perform set_config('app.sweep_searches', 'off', true);
                return removed;
            end
            $$;
            revoke all on function {$schema}.sweep_workspace_searches() from public;
            grant execute on function {$schema}.sweep_workspace_searches() to {$role};
            SQL);
    }

    public function down(): void
    {
        $this->checkpointKeys('drop not null');
        DB::unprepared(<<<'SQL'
            drop function sweep_workspace_searches();
            drop policy sweep_delete on retrieval_searches;
            drop policy sweep_select on retrieval_searches;
            drop trigger forget_workspace_searches on workspaces;
            drop function forget_workspace_searches();
            SQL);

        foreach ($this->indexes() as $index => $columns) {
            $schema = str_contains($columns, '.') ? explode('.', $columns)[0].'.' : '';
            DB::statement("drop index {$schema}{$index}");
        }
    }
};
