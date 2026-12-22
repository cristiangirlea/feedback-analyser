<?php

use App\Support\RowSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const string LIST_FUNCTION = 'app_workspace_ids()';

    public function up(): void
    {
        // The one embedding model whose vectors a workspace reads; the stage's lease, pause and runs in a row that stored nothing, kept beside it.
        DB::statement('alter table workspaces add column embedding_model_id bigint references models (id), add column embed_lease uuid, add column embed_lease_until timestamp(0), add column embed_paused_until timestamp(0), add column embed_idle_runs integer not null default 0 check (embed_idle_runs >= 0)');

        // The vectors of one model in a workspace: what the read helper, the guard and the rebuild ask for.
        DB::statement('create index embeddings_workspace_model_index on embeddings (workspace_id, model_id)');
        // The window size a comment's windows were cut with, so a set cut short is never finished with another size.
        DB::statement('alter table embeddings add column window_chars integer, add constraint embeddings_window_chars_check check (window_chars between 1 and 8192)');

        // What a run did, as counts, and the code it paused with; text has no shape that fits either.
        DB::statement("alter table analysis_runs add column counts jsonb not null default '{}', add column reason varchar(32)");
        DB::statement("alter table analysis_runs add constraint analysis_runs_reason_check check (reason ~ '^[a-z][a-z0-9_]{0,31}$')");
        // Counts only: an object of numbers under keys shaped like codes.
        DB::statement('alter table analysis_runs add constraint analysis_runs_counts_check check (jsonb_typeof(counts) = \'object\' and not jsonb_path_exists(counts, \'$.keyvalue() ? (@.value.type() != "number" || !(@.key like_regex "^[a-z][a-z0-9_]{0,31}$"))\'))');
        DB::statement('create index analysis_runs_workspace_kind_index on analysis_runs (workspace_id, kind, id)');

        // The scheduled resume of the embedding stage needs the workspaces by id, and nothing else of them.
        $schema = RowSecurity::schema();
        $on = "perform set_config('".RowSecurity::LOOKUP_SETTING."', 'on', true);";
        $off = "perform set_config('".RowSecurity::LOOKUP_SETTING."', 'off', true);";

        DB::statement(<<<SQL
            create or replace function app_workspace_ids() returns setof bigint
            language plpgsql security definer set search_path = pg_catalog, pg_temp
            as \$\$
            begin
                {$on}
                return query select w.id from {$schema}.workspaces w order by w.id;
                {$off}
            end
            \$\$
            SQL);

        DB::statement('revoke all on function '.self::LIST_FUNCTION.' from public');
        DB::statement('grant execute on function '.self::LIST_FUNCTION.' to '.RowSecurity::applicationRole());
    }

    public function down(): void
    {
        DB::statement('drop function if exists '.self::LIST_FUNCTION);
        DB::statement('drop index if exists analysis_runs_workspace_kind_index');
        DB::statement('alter table analysis_runs drop constraint analysis_runs_counts_check');
        DB::statement('alter table analysis_runs drop constraint analysis_runs_reason_check');
        DB::statement('alter table analysis_runs drop column reason, drop column counts');
        DB::statement('alter table embeddings drop column window_chars');
        DB::statement('drop index if exists embeddings_workspace_model_index');
        DB::statement('alter table workspaces drop column embed_idle_runs, drop column embed_paused_until, drop column embed_lease_until, drop column embed_lease, drop column embedding_model_id');
    }
};
