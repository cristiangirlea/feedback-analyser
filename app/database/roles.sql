-- The three database roles, made once by a database administrator before the first migration.
--
-- The passwords are read from the environment, so they are never part of a command line:
--
--   export DB_MIGRATION_PASSWORD DB_PASSWORD      (set them first, without echo: read -r -s)
--   psql --set=ON_ERROR_STOP=1 --dbname="$DATABASE" \
--     --set=owner="$OWNING_ROLE" --set=app="$APPLICATION_ROLE" \
--     --file=database/roles.sql
--
-- It can be run again: it then sets the passwords, the roles' attributes and the owner of
-- the database once more, and makes nothing new.
--
-- The analyst's role is named after the application's, with _analyst behind it. It can sign in only
-- when ANALYST_TOKEN is in the environment, which its password is made from.
--
-- The owning role runs the migrations and owns every table (DB_MIGRATION_USERNAME).
-- The application role is what the web process, the queue worker and the console commands
-- connect as (DB_USERNAME). The migrations give it its rights; it owns nothing, and row-level
-- security binds it. No role is a superuser, can bypass row-level security or may replicate.

\getenv owner_password DB_MIGRATION_PASSWORD
\getenv app_password DB_PASSWORD

-- Stops here, with an error, when either is missing.
\if :{?owner_password}
\else
    do $$ begin raise exception 'DB_MIGRATION_PASSWORD is not set in the environment'; end $$;
\endif
\if :{?app_password}
\else
    do $$ begin raise exception 'DB_PASSWORD is not set in the environment'; end $$;
\endif

-- A statement that holds a password must not fail for an ordinary reason, because a server
-- logs the statements that fail. So each role is made without one, and only if it is missing;
-- its attributes are set; and the password is given last, in a statement of its own.
select format('create role %I', :'owner') where not exists (select 1 from pg_roles where rolname = :'owner') \gexec
select format('create role %I', :'app') where not exists (select 1 from pg_roles where rolname = :'app') \gexec

-- Set on every run, so a role that was given more in the meantime loses it again.
alter role :"owner" login nosuperuser nocreatedb nocreaterole noreplication nobypassrls;
alter role :"app" login nosuperuser nocreatedb nocreaterole noreplication nobypassrls;

alter role :"owner" password :'owner_password';
alter role :"app" password :'app_password';

-- The owner of a database owns its public schema, where the migrations create the tables.
select format('alter database %I owner to %I', current_database(), :'owner') \gexec

-- The vector type of pgvector. The migrations look for it and stop without it.
create extension if not exists vector;

-- Do not let PostgreSQL truncate a role name into another role's name.
select octet_length(:'app' || '_analyst') <= 63 and :'app' || '_analyst' <> :'owner' as valid_analyst \gset
\if :valid_analyst
\else
    do $$ begin raise exception 'Invalid analyst role name'; end $$;
\endif
\set analyst :app '_analyst'
select format('create role %I', :'analyst') where not exists (select 1 from pg_roles where rolname = :'analyst') \gexec
alter role :"analyst" nologin nosuperuser nocreatedb nocreaterole noreplication nobypassrls password null;
select format('revoke %I from %I', parent.rolname, :'analyst')
from pg_auth_members m join pg_roles parent on parent.oid = m.roleid
where m.member = (select oid from pg_roles where rolname = :'analyst') \gexec
-- Keep a reused login disabled if it already has rights outside its checkpoint store.
select has_schema_privilege(:'analyst', 'public', 'create')
    or exists (
        select from pg_class where relnamespace = 'public'::regnamespace and relkind in ('r','p','v','m','f')
        and (has_table_privilege(:'analyst', oid, 'select,insert,update,delete,truncate,references,trigger')
             or has_any_column_privilege(:'analyst', oid, 'select,insert,update,references'))
    ) or exists (
        select from pg_proc where pronamespace = 'public'::regnamespace and prosecdef
        and has_function_privilege(:'analyst', oid, 'execute')
    ) or exists (
        select from pg_namespace where nspname = 'public_checkpoints'
        and has_schema_privilege(:'analyst', oid, 'create')
    ) as unsafe_analyst \gset
\if :unsafe_analyst
    do $$ begin raise exception 'Unexpected analyst privileges'; end $$;
\endif
\set service_token ''
\getenv service_token ANALYST_TOKEN
select length(:'service_token') > 0 as enabled \gset
\if :enabled
    select encode(sha256(convert_to('feedback-analyst-db:' || :'service_token', 'UTF8')), 'hex') as analyst_password \gset
    alter role :"analyst" login password :'analyst_password';
\endif
