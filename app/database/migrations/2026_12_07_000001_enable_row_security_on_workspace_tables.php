<?php

use App\Support\RowSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // What a request needs before its workspace is known. Each runs as the owning role and returns only what it is named for.
    private const array FUNCTIONS = [
        'app_token_by_secret(text, text)',
        'app_invitation_by_secret(text, text)',
        'app_memberships_of(bigint)',
    ];

    public function up(): void
    {
        $schema = RowSecurity::schema();
        $role = RowSecurity::applicationRole();

        RowSecurity::enable('workspaces', 'id');

        foreach (['memberships', 'api_tokens', 'invitations'] as $table) {
            RowSecurity::enable($table);
        }

        // Only now, with its policy in place, does each table reach the application.
        foreach (['workspaces', 'memberships', 'api_tokens', 'invitations'] as $table) {
            RowSecurity::allowLookup($table);
            RowSecurity::grant($table);
        }

        // A fixed search path, so nothing the caller creates can stand in for a table or an operator.
        $definer = 'language plpgsql security definer set search_path = pg_catalog, pg_temp';
        // The switch the lookup policy reads, on for the one query and off again before the function returns.
        $on = "perform set_config('".RowSecurity::LOOKUP_SETTING."', 'on', true);";
        $off = "perform set_config('".RowSecurity::LOOKUP_SETTING."', 'off', true);";

        // The one token whose prefix and hash both match: nothing comes back without the whole token.
        DB::statement(<<<SQL
            create or replace function app_token_by_secret(p_prefix text, p_hash text) returns setof {$schema}.api_tokens
            {$definer}
            as \$\$
            begin
                {$on}
                return query select t.* from {$schema}.api_tokens t where t.prefix = p_prefix and t.token_hash = p_hash;
                {$off}
            end
            \$\$
            SQL);

        // The one invitation whose prefix and hash both match.
        DB::statement(<<<SQL
            create or replace function app_invitation_by_secret(p_prefix text, p_hash text) returns setof {$schema}.invitations
            {$definer}
            as \$\$
            begin
                {$on}
                return query select i.* from {$schema}.invitations i where i.prefix = p_prefix and i.secret_hash = p_hash;
                {$off}
            end
            \$\$
            SQL);

        // One person's own workspaces: the id, their role there and the name. No other member, no other column.
        DB::statement(<<<SQL
            create or replace function app_memberships_of(p_user_id bigint)
            returns table (workspace_id bigint, user_id bigint, role character varying, workspace_name character varying)
            {$definer}
            as \$\$
            begin
                {$on}
                return query
                    select m.workspace_id, m.user_id, m.role, w.name
                    from {$schema}.memberships m
                    join {$schema}.workspaces w on w.id = m.workspace_id
                    where m.user_id = p_user_id;
                {$off}
            end
            \$\$
            SQL);

        foreach (self::FUNCTIONS as $function) {
            DB::statement("revoke all on function {$function} from public");
            DB::statement("grant execute on function {$function} to {$role}");
        }
    }

    public function down(): void
    {
        foreach (self::FUNCTIONS as $function) {
            DB::statement("drop function if exists {$function}");
        }

        foreach (['invitations', 'api_tokens', 'memberships', 'workspaces'] as $table) {
            RowSecurity::revoke($table);
            RowSecurity::forbidLookup($table);
            RowSecurity::disable($table);
        }
    }
};
