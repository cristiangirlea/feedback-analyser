<?php

use App\Support\RowSecurity;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/*
 * What the application role can reach, read from the catalogue as that role. Nothing is granted
 * by default, so everything it reaches was granted by a migration, and must be either a
 * workspace table under its forced policy or one of the few tables that sit above a workspace.
 * A table, view or sequence that reaches it any other way fails here without being named.
 */

// The tables above a workspace. A new one is added here on purpose, with its reason in the README.
const ABOVE_A_WORKSPACE = ['cache', 'cache_locks', 'failed_jobs', 'jobs', 'models', 'rate_limits', 'users'];

// The retrieval package's search records name their workspace by scope column and value, not by a
// workspace_id; each is under the same forced policy, keyed on those, and append-only.
const KEYED_BY_SCOPE = ['retrieval_searches'];

// The application reads both search views under the policies of the tables beneath them.
const INVOKER_VIEWS = ['comment_search', 'comment_vectors'];

/**
 * @return list<string> what is wrong with what the application role can reach, one line each
 */
function reachProblems(): array
{
    // Every schema the role can use, not only its own; a privilege on one column counts like one on the table.
    $relations = DB::select(<<<'SQL'
        select case when n.nspname = current_schema() then c.relname else n.nspname || '.' || c.relname end as name,
            n.nspname = current_schema() as at_home,
            c.relkind as kind,
            c.relrowsecurity and c.relforcerowsecurity and exists (
                select 1 from pg_policy p where p.polrelid = c.oid and p.polname = 'workspace_isolation'
            ) as forced,
            case when c.relkind = 'S' then false else
                has_any_column_privilege(c.oid, 'update') or has_table_privilege(c.oid, 'delete')
                or has_table_privilege(c.oid, 'truncate') end as changes,
            c.relname = 'workspaces' or exists (
                select 1 from pg_attribute a
                where a.attrelid = c.oid and a.attname = 'workspace_id' and not a.attisdropped
            ) as of_a_workspace,
            coalesce(c.reloptions::text, '') as options,
            case when c.relkind = 'S' then false else
                has_any_column_privilege(c.oid, 'select') or has_any_column_privilege(c.oid, 'insert')
                or has_any_column_privilege(c.oid, 'update') or has_table_privilege(c.oid, 'delete') end as rows,
            case when c.relkind = 'S' then false else
                has_table_privilege(c.oid, 'truncate') or has_any_column_privilege(c.oid, 'references')
                or has_table_privilege(c.oid, 'trigger') end as more,
            case when c.relkind = 'S' then has_sequence_privilege(c.oid, 'usage') else false end as takes_next,
            case when c.relkind = 'S' then has_sequence_privilege(c.oid, 'select') or has_sequence_privilege(c.oid, 'update') else false end as reads_sequence,
            (
                select t.relname from pg_depend d
                join pg_class t on t.oid = d.refobjid and t.relnamespace = c.relnamespace
                where d.classid = 'pg_class'::regclass and d.objid = c.oid and d.refobjsubid > 0 and d.deptype in ('a', 'i')
                limit 1
            ) as owned_by,
            exists (
                select 1 from pg_rewrite r
                join pg_depend d on d.objid = r.oid and d.classid = 'pg_rewrite'::regclass
                join pg_class t on t.oid = d.refobjid and t.oid <> c.oid
                where r.ev_class = c.oid and (t.relname = 'workspaces' or exists (
                    select 1 from pg_attribute a
                    where a.attrelid = t.oid and a.attname = 'workspace_id' and not a.attisdropped
                ))
            ) as over_a_workspace_table
        from pg_class c
        join pg_namespace n on n.oid = c.relnamespace
        where c.relkind in ('r', 'p', 'f', 'v', 'm', 'S')
            and n.nspname !~ '^pg_' and n.nspname <> 'information_schema'
            and has_schema_privilege(n.oid, 'usage')
        order by n.nspname <> current_schema(), n.nspname, c.relname
        SQL);

    $problems = [];
    $reachable = [];

    foreach ($relations as $relation) {
        $isView = in_array($relation->kind, ['v', 'm'], true);

        if ($isView && $relation->over_a_workspace_table && ! str_contains($relation->options, 'security_invoker=true')) {
            $problems[] = "{$relation->name}: a view over a workspace table that is not security_invoker";
        }

        if ($relation->kind === 'S' || ! ($relation->rows || $relation->more)) {
            continue;
        }

        $reachable[] = $relation->name;

        // Append-only: no change to a row that is there, not by the table and not by one column.
        if ($relation->name === 'audit_log' && $relation->changes) {
            $problems[] = "{$relation->name}: the audit log can be changed, on the table or on a column";
        }

        if (in_array($relation->name, KEYED_BY_SCOPE, true) && $relation->changes) {
            $problems[] = "{$relation->name}: a search record can be changed, on the table or on a column";
        }

        if ($relation->more) {
            $problems[] = "{$relation->name}: more than rows is granted (truncate, references or trigger)";
        }

        if (! $relation->at_home) {
            $problems[] = "{$relation->name}: outside the application's schema";

            continue;
        }

        if ($relation->kind === 'f') {
            $problems[] = "{$relation->name}: a foreign table the application can reach";
        } elseif ($isView && in_array($relation->name, INVOKER_VIEWS, true)) {
            if ($relation->kind !== 'v' || ! str_contains($relation->options, 'security_invoker=true') || $relation->changes || ! $relation->over_a_workspace_table) {
                $problems[] = "{$relation->name}: a listed view that is not a read-only view with the caller's rights";
            }
        } elseif ($isView) {
            $problems[] = "{$relation->name}: a view the application can reach";
        } elseif (in_array($relation->name, KEYED_BY_SCOPE, true)) {
            if (! $relation->forced) {
                $problems[] = "{$relation->name}: a table keyed by its scope without a forced policy";
            }
        } elseif ($relation->of_a_workspace && ! $relation->forced) {
            $problems[] = "{$relation->name}: a workspace table without a forced policy";
        } elseif (! $relation->of_a_workspace && ! in_array($relation->name, ABOVE_A_WORKSPACE, true)) {
            $problems[] = "{$relation->name}: neither a workspace table nor on the list of tables above one";
        }
    }

    foreach ($relations as $relation) {
        if ($relation->kind !== 'S' || ! ($relation->takes_next || $relation->reads_sequence)) {
            continue;
        }

        if ($relation->reads_sequence) {
            $problems[] = "{$relation->name}: the sequence can be read or set, not only used";
        }

        // Tied to its table by the catalogue, through the column that owns it, not by its name.
        if (! $relation->at_home || ! in_array($relation->owned_by, $reachable, true)) {
            $problems[] = "{$relation->name}: a sequence that no column of a reachable table owns";
        }
    }

    return $problems;
}

beforeEach(function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();
});

it('lets the application reach workspace tables under their policy, a short list above them, and nothing else', function () {
    $can = fn (string $table, string $privilege): bool => DB::scalar('select has_table_privilege(?, ?)', [$table, $privilege]);

    expect(reachProblems())->toBe([])
        // Read denied, not only unlisted: which migrations ran is the owning role's business.
        ->and($can('migrations', 'select'))->toBeFalse()
        ->and($can('audit_log', 'insert'))->toBeTrue()
        ->and($can('audit_log', 'update') || $can('audit_log', 'delete'))->toBeFalse()
        ->and($can('failed_jobs', 'update'))->toBeFalse()
        ->and($can('retrieval_searches', 'insert') && $can('retrieval_searches', 'select'))->toBeTrue()
        ->and($can('retrieval_searches', 'update') || $can('retrieval_searches', 'delete'))->toBeFalse()
        ->and($can('comment_vectors', 'select'))->toBeTrue()
        ->and($can('comment_vectors', 'insert') || $can('comment_vectors', 'update') || $can('comment_vectors', 'delete'))->toBeFalse()
        ->and($can('comment_search', 'select'))->toBeTrue()
        ->and($can('comment_search', 'insert') || $can('comment_search', 'update') || $can('comment_search', 'delete'))->toBeFalse()
        ->and(DB::scalar("select has_schema_privilege(current_schema(), 'create')"))->toBeFalse()
        ->and(DB::scalar('select count(*) from pg_default_acl where defaclnamespace = current_schema()::regnamespace'))->toBe(0);
});

it('finds a table, a view or a sequence that reaches the application any other way', function () {
    $role = '"'.config('database.connections.pgsql.username').'"';
    $planted = [
        'drop schema if exists reach_side cascade',
        'drop view if exists reach_listed, reach_open',
        'drop table if exists reach_plain, reach_scoped, reach_columns, reach_flagged',
        'drop sequence if exists reach_loose_id_seq',
    ];

    try {
        foreach ($planted as $statement) {
            asOwner()->statement($statement);
        }

        asOwner()->statement('create table reach_plain (id bigserial primary key)');
        asOwner()->statement("grant select, truncate on reach_plain to {$role}");
        asOwner()->statement('create table reach_scoped (id bigserial primary key, workspace_id bigint not null)');
        asOwner()->statement("grant select on reach_scoped to {$role}");
        // Row-level security enabled and forced, and no policy at all.
        asOwner()->statement('create table reach_flagged (id bigserial primary key, workspace_id bigint not null)');
        asOwner()->statement('alter table reach_flagged enable row level security');
        asOwner()->statement('alter table reach_flagged force row level security');
        asOwner()->statement("grant select on reach_flagged to {$role}");
        // One column of the audit log, which the table-level rights do not show.
        asOwner()->statement("grant update (action) on audit_log to {$role}");
        // One column of the search records, which are append-only like the audit log.
        asOwner()->statement("grant update (query_text) on retrieval_searches to {$role}");
        // One column only: the table as a whole is not granted.
        asOwner()->statement('create table reach_columns (id bigserial primary key, note text)');
        asOwner()->statement("grant select (id) on reach_columns to {$role}");
        // An ordinary view runs as its owner, which the lookup switch would open.
        asOwner()->statement('create view reach_open as select * from memberships');
        asOwner()->statement('create view reach_listed with (security_invoker = true) as select id from memberships');
        asOwner()->statement("grant select on reach_listed to {$role}");
        // In a second schema the role can use.
        asOwner()->statement('create schema reach_side');
        asOwner()->statement('create materialized view reach_side.reach_mat as select 1 as one');
        asOwner()->statement("grant usage on schema reach_side to {$role}");
        asOwner()->statement("grant select on reach_side.reach_mat to {$role}");
        asOwner()->statement("grant select on sequence users_id_seq to {$role}");
        asOwner()->statement("grant usage on sequence reach_scoped_id_seq to {$role}");
        // Named like a table's sequence, owned by none.
        asOwner()->statement('create sequence reach_loose_id_seq');
        asOwner()->statement("grant usage on sequence reach_loose_id_seq to {$role}");

        expect(reachProblems())->toBe([
            'audit_log: the audit log can be changed, on the table or on a column',
            'reach_columns: neither a workspace table nor on the list of tables above one',
            'reach_flagged: a workspace table without a forced policy',
            'reach_listed: a view the application can reach',
            'reach_open: a view over a workspace table that is not security_invoker',
            'reach_plain: more than rows is granted (truncate, references or trigger)',
            'reach_plain: neither a workspace table nor on the list of tables above one',
            'reach_scoped: a workspace table without a forced policy',
            'retrieval_searches: a search record can be changed, on the table or on a column',
            "reach_side.reach_mat: outside the application's schema",
            'reach_loose_id_seq: a sequence that no column of a reachable table owns',
            'users_id_seq: the sequence can be read or set, not only used',
        ]);
    } finally {
        asOwner()->statement("revoke select on sequence users_id_seq from {$role}");
        asOwner()->statement("revoke update (action) on audit_log from {$role}");
        asOwner()->statement("revoke update (query_text) on retrieval_searches from {$role}");

        foreach ($planted as $statement) {
            asOwner()->statement($statement);
        }
    }
});

it('refuses to grant a workspace table that has no forced policy yet', function () {
    asOwner()->statement('drop table if exists reach_scoped');

    try {
        asOwner()->statement('create table reach_scoped (id bigserial primary key, workspace_id bigint not null)');

        // The helper runs on the default connection, which a migration run points at the owning role.
        DB::setDefaultConnection(TestCase::OWNER_CONNECTION);

        expect(fn () => RowSecurity::grant('reach_scoped'))->toThrow(RuntimeException::class, 'has no forced policy yet')
            ->and(asOwner()->statement('alter table reach_scoped enable row level security'))->toBeTrue()
            ->and(asOwner()->statement('alter table reach_scoped force row level security'))->toBeTrue()
            // Enabled and forced, and still no policy: the helper asks for the policy itself.
            ->and(fn () => RowSecurity::grant('reach_scoped'))->toThrow(RuntimeException::class, 'has no forced policy yet')
            ->and(asOwner()->scalar("select count(*) from information_schema.role_table_grants where table_name = 'reach_scoped' and grantee = ?", [config('database.connections.pgsql.username')]))->toBe(0);
    } finally {
        DB::setDefaultConnection('pgsql');
        asOwner()->statement('drop table if exists reach_scoped');
    }
});
