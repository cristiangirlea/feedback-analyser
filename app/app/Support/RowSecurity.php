<?php

namespace App\Support;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * What the migrations use to put a table under row-level security. They run as the role that
 * owns the tables; every statement here is about the structure, never about rows.
 */
final class RowSecurity
{
    public const string POLICY = 'workspace_isolation';

    public const string LOOKUP_POLICY = 'lookup_by_function';

    // Switched on by a lookup function for its one query, and off again before it returns.
    public const string LOOKUP_SETTING = 'app.definer_lookup';

    /**
     * One policy for select, insert, update and delete: the row belongs to the workspace the
     * session names. With no setting, or an empty one, it matches no row and permits no write.
     * Forced, so the role that owns the table is bound as well.
     */
    public static function enable(string $table, string $column = 'workspace_id'): void
    {
        $match = "{$column} = nullif(current_setting('".WorkspaceSession::SETTING."', true), '')::bigint";

        DB::statement("alter table {$table} enable row level security");
        DB::statement("alter table {$table} force row level security");
        DB::statement('create policy '.self::POLICY." on {$table} for all using ({$match}) with check ({$match})");
    }

    /**
     * The same one policy for the retrieval package's search records, which carry no
     * `workspace_id`: a record names its corpus, the corpus's first scope column and that
     * column's value as text. A record of another corpus, or of another scope column, matches no
     * session. The setting is read as a number first, so a setting that is not one is an error.
     */
    public static function enableForSearchRecords(string $table, string $corpus, string $column): void
    {
        foreach ([$corpus, $column] as $name) {
            if (preg_match('/^[a-z_][a-z0-9_]*$/', $name) !== 1) {
                throw new RuntimeException('A corpus and a scope column are plain lower-case names.');
            }
        }

        $match = "corpus = '{$corpus}' and scope_column = '{$column}'"
            ." and scope_value = (nullif(current_setting('".WorkspaceSession::SETTING."', true), '')::bigint)::text";

        DB::statement("alter table {$table} enable row level security");
        DB::statement("alter table {$table} force row level security");
        DB::statement('create policy '.self::POLICY." on {$table} for all using ({$match}) with check ({$match})");
    }

    public static function disable(string $table): void
    {
        DB::statement('drop policy if exists '.self::POLICY." on {$table}");
        DB::statement("alter table {$table} no force row level security");
        DB::statement("alter table {$table} disable row level security");
    }

    /**
     * Lets the lookup functions read the table: they run as the owning role, which the forced
     * policy binds too. Select only, for that role only, and only while such a function runs.
     */
    public static function allowLookup(string $table): void
    {
        DB::statement('create policy '.self::LOOKUP_POLICY." on {$table} for select to current_user using (current_setting('".self::LOOKUP_SETTING."', true) = 'on')");
    }

    public static function forbidLookup(string $table): void
    {
        DB::statement('drop policy if exists '.self::LOOKUP_POLICY." on {$table}");
    }

    /**
     * Gives the application role its rights on one table and the use of its id sequence. There
     * is no default grant: a table reaches the application only through here, and a workspace
     * table only once its policy is in place and forced.
     *
     * @param  list<string>  $privileges
     */
    public static function grant(string $table, array $privileges = ['select', 'insert', 'update', 'delete']): void
    {
        $facts = DB::selectOne(<<<'SQL'
            select c.relrowsecurity and c.relforcerowsecurity and exists (
                    select 1 from pg_policy p where p.polrelid = c.oid and p.polname = 'workspace_isolation'
                ) as forced,
                c.relname = 'workspaces' or exists (
                    select 1 from pg_attribute a
                    where a.attrelid = c.oid and a.attname = 'workspace_id' and not a.attisdropped
                ) as of_a_workspace
            from pg_class c
            where c.oid = to_regclass(?)
            SQL, [$table]);

        if ($facts === null) {
            throw new RuntimeException("There is no table [{$table}] to grant.");
        }

        if ($facts->of_a_workspace && ! $facts->forced) {
            // Forced with no policy would only deny; the grant waits for the policy itself.
            throw new RuntimeException("The table [{$table}] belongs to a workspace and has no forced policy yet; call RowSecurity::enable() first.");
        }

        $role = self::applicationRole();

        DB::statement('grant '.implode(', ', $privileges)." on {$table} to {$role}");

        // Use only: enough to take the next id, not to read where the sequence stands.
        foreach (self::sequencesOf($table) as $sequence) {
            DB::statement("grant usage on sequence {$sequence} to {$role}");
        }
    }

    /**
     * Lets the application read a view, which must run with the caller's rights, so the policies
     * of the tables under it bind the application as they do on the tables themselves.
     */
    public static function grantInvokerView(string $view): void
    {
        $invoker = DB::scalar(
            "select c.relkind = 'v' and coalesce(c.reloptions, '{}') @> array['security_invoker=true'] from pg_class c where c.oid = to_regclass(?)",
            [$view],
        );

        if ($invoker !== true) {
            throw new RuntimeException("The view [{$view}] does not run with the caller's rights; create it with security_invoker = true.");
        }

        DB::statement("grant select on {$view} to ".self::applicationRole());
    }

    public static function revoke(string $table): void
    {
        $role = self::applicationRole();

        foreach (self::sequencesOf($table) as $sequence) {
            DB::statement("revoke all on sequence {$sequence} from {$role}");
        }

        DB::statement("revoke all on {$table} from {$role}");
    }

    /**
     * @return list<string> the sequences the table's columns own, qualified and quoted
     */
    private static function sequencesOf(string $table): array
    {
        $sequences = DB::select(<<<'SQL'
            select quote_ident(n.nspname) || '.' || quote_ident(s.relname) as name
            from pg_depend d
            join pg_class s on s.oid = d.objid and s.relkind = 'S'
            join pg_namespace n on n.oid = s.relnamespace
            where d.refobjid = to_regclass(?) and d.deptype in ('a', 'i')
            order by s.relname
            SQL, [$table]);

        return array_column($sequences, 'name');
    }

    // The schema the migration creates its tables in, quoted.
    public static function schema(): string
    {
        return self::quote((string) DB::scalar('select current_schema()'));
    }

    /**
     * The role the application connects as, quoted. It must exist already and must not be the
     * role that runs the migrations, which owns the tables.
     */
    public static function applicationRole(): string
    {
        $role = Config::string('database.connections.pgsql.username');

        if ($role === (string) DB::scalar('select current_user')) {
            throw new RuntimeException('DB_USERNAME names the role that runs the migrations. The application needs a role of its own, which owns no table.');
        }

        if (DB::scalar('select count(*) from pg_roles where rolname = ?', [$role]) !== 1) {
            throw new RuntimeException("The database role [{$role}] of DB_USERNAME does not exist. Create it before the first migration; database/roles.sql shows how.");
        }

        return self::quote($role);
    }

    private static function quote(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }
}
