<?php

namespace App\Support;

use PDO;
use RuntimeException;

/**
 * The role the application connects as must be bound by row-level security: not a superuser,
 * not able to bypass it or to read the database as a replication stream, and neither the owner
 * of a workspace table nor able to become one.
 */
final class DatabaseRole
{
    private const string FACTS = <<<'SQL'
        select
            r.rolname as name,
            r.rolsuper as superuser,
            r.rolbypassrls as bypasses,
            r.rolreplication as replicates,
            exists (
                select 1 from pg_roles o
                where o.oid <> r.oid and (o.rolsuper or o.rolbypassrls) and pg_has_role(r.oid, o.oid, 'MEMBER')
            ) as reaches_privileged,
            exists (
                select 1 from pg_class c
                join pg_namespace n on n.oid = c.relnamespace
                where c.relkind in ('r', 'p')
                    and n.nspname = any (current_schemas(false))
                    and (c.relname = 'workspaces' or exists (
                        select 1 from pg_attribute a
                        where a.attrelid = c.oid and a.attname = 'workspace_id' and not a.attisdropped
                    ))
                    and pg_has_role(r.oid, c.relowner, 'MEMBER')
            ) as owns
        from pg_roles r
        where r.rolname = current_user
        SQL;

    public static function assertSafe(PDO $session): void
    {
        $facts = $session->query(self::FACTS)->fetch(PDO::FETCH_OBJ);

        $problem = ! is_object($facts)
            ? 'cannot be looked up'
            : self::problem((bool) $facts->superuser, (bool) $facts->bypasses, (bool) $facts->reaches_privileged, (bool) $facts->owns, (bool) $facts->replicates);

        if ($problem !== null) {
            $name = is_object($facts) ? (string) $facts->name : 'unknown';

            throw new RuntimeException("The database role [{$name}] {$problem}. Set DB_USERNAME to the application's own role and keep the owning role in DB_MIGRATION_USERNAME.");
        }
    }

    public static function problem(bool $superuser, bool $bypasses, bool $reachesPrivileged, bool $owns, bool $replicates = false): ?string
    {
        return match (true) {
            $superuser => 'is a superuser, so row-level security does not bind it',
            $bypasses => 'has BYPASSRLS, so row-level security does not bind it',
            $reachesPrivileged => 'is a member of a superuser or BYPASSRLS role',
            $owns => 'owns a workspace table, or is a member of the role that does',
            $replicates => 'may replicate, and a replication stream carries every row of every workspace',
            default => null,
        };
    }
}
