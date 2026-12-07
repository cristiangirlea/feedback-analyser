-- The two database roles, made once by a database administrator before the first migration.
--
-- The passwords are read from the environment, so they are never part of a command line:
--
--   export DB_MIGRATION_PASSWORD DB_PASSWORD      (set them first, without echo: read -r -s)
--   psql --set=ON_ERROR_STOP=1 --dbname="$DATABASE" \
--     --set=owner="$OWNING_ROLE" --set=app="$APPLICATION_ROLE" \
--     --file=database/roles.sql
--
-- It can be run again: it then sets the two passwords, the roles' attributes and the owner of
-- the database once more, and makes nothing new.
--
-- The owning role runs the migrations and owns every table (DB_MIGRATION_USERNAME).
-- The application role is what the web process, the queue worker and the console commands
-- connect as (DB_USERNAME). The migrations give it its rights; it owns nothing, and row-level
-- security binds it. Neither is a superuser, neither can bypass row-level security and neither
-- may replicate.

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
