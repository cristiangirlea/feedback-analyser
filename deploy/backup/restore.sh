#!/bin/sh
# Lists the dumps, or replaces the database with one of them.
#
#   restore.sh                                      list the dumps, newest first
#   restore.sh <dump> --replace=<database>          restore the dump into a new database, check it,
#                                                   and only then swap it for <database>
#
# <database> must be PGDATABASE: naming it is the acknowledgement that its content is replaced.
# The database it replaces is kept under a new name (RESTORE_DROP_OLD=1 drops it instead). A dump
# that fails to restore or to verify leaves the original database exactly as it was.
# It refuses while a backup runs or anything is connected to the database: stop app, worker, analyst and
# scheduler first. Run it inside the running backup service so it shares that service's lock.
# The connection comes from PGHOST, PGUSER (an administrator), PGPASSWORD and PGDATABASE;
# DB_OWNER is the owning role of roles.sql.
set -eu

umask 077

dir="${BACKUP_DIR:-/backups}"
lock="${BACKUP_LOCK:-/tmp/backup.lock}"

if [ "$#" -eq 0 ]; then
  ls -1t "$dir"/*.dump 2>/dev/null | while read -r name; do basename "$name"; done
  exit 0
fi
if [ "$#" -ne 2 ]; then
  echo "usage: restore.sh [<dump> --replace=<database>]" >&2
  exit 2
fi
if [ "$2" != "--replace=$PGDATABASE" ]; then
  echo "restore: this replaces the database $PGDATABASE; add --replace=$PGDATABASE to say so" >&2
  exit 2
fi

src="$1"
if [ ! -f "$src" ] && [ -f "$dir/$src" ]; then
  src="$dir/$src"
fi
if [ ! -f "$src" ]; then
  echo "restore: no such dump: $1" >&2
  exit 1
fi
: "${DB_OWNER:?DB_OWNER is not set}"
# Names go into statements between double quotes below, so they hold nothing else.
case "$PGDATABASE$DB_OWNER" in
  *[!A-Za-z0-9_]*) echo "restore: the database and owner names may hold letters, digits and underscores only" >&2; exit 2 ;;
esac
# PostgreSQL cuts a name at 63 bytes: a longer staging name would be the original's own.
if [ "${#PGDATABASE}" -gt 39 ]; then
  echo "restore: the database name is longer than 39 characters, too long for the names this makes beside it" >&2
  exit 2
fi
if ! pg_restore --list "$src" > "${TMPDIR:-/tmp}/restore.list" 2>/dev/null; then
  echo "restore: $src has no readable catalogue" >&2
  exit 1
fi

if ! mkdir "$lock" 2>/dev/null; then
  echo "restore: a backup or another restore is running" >&2
  exit 1
fi
epoch="$(date -u +%Y%m%d%H%M%S)"
fresh="${PGDATABASE}_restore_$epoch"
old="${PGDATABASE}_replaced_$epoch"
made=0
# A restore that does not reach the swap removes what it made, and the lock.
trap 'if [ "$made" = "1" ] && [ "$fresh" != "$PGDATABASE" ]; then psql --dbname=postgres --no-psqlrc --quiet -c "drop database if exists \"$fresh\" with (force)" >/dev/null 2>&1 || true; fi; rmdir "$lock" 2>/dev/null || true; rm -f "${TMPDIR:-/tmp}/restore.err" "${TMPDIR:-/tmp}/restore.list"' EXIT
trap 'exit 143' TERM
trap 'exit 130' INT HUP

# Variables are only read from a script on standard input, not from --command.
connected() {
  psql --dbname=postgres --no-psqlrc --tuples-only --no-align --set=ON_ERROR_STOP=1 \
    --set=db="$PGDATABASE" <<'SQL'
select count(*) from pg_stat_activity where datname = :'db' and pid <> pg_backend_pid();
SQL
}
others="$(connected)"
if [ "$others" != "0" ]; then
  echo "restore: $others other connection(s) to $PGDATABASE; stop app, worker, analyst and scheduler first" >&2
  exit 1
fi

echo "restore: $src into a new database, then it replaces $PGDATABASE"
psql --dbname=postgres --no-psqlrc --quiet --set=ON_ERROR_STOP=1 \
  --set=db="$fresh" --set=owner="$DB_OWNER" <<'SQL'
create database :"db" owner :"owner";
SQL
# Set only once the creation succeeded: a database this run did not make is never dropped by it.
made=1

# Only object names leave this script: an error from the server or the archive can quote a row.
names() {
  sed -n 's/^pg_restore: from TOC entry [0-9]*; [0-9]* [0-9]* \(.*\)$/restore: failed object: \1/p' "$1" | sort -u
  if grep -q '^pg_restore: error' "$1"; then
    echo "restore: pg_restore reported an error (details withheld)"
  fi
}

# One transaction: a dump that fails half-way leaves nothing in the new database.
if ! pg_restore --exit-on-error --single-transaction --dbname="$fresh" "$src" 2> "${TMPDIR:-/tmp}/restore.err"; then
  names "${TMPDIR:-/tmp}/restore.err" >&2
  echo "restore: failed; $PGDATABASE is unchanged" >&2
  exit 1
fi

# The new database has as many tables as the archive lists, and the migration record when it lists one.
expected="$(grep -c -E '^[0-9]+; [0-9]+ [0-9]+ TABLE (public|public_checkpoints) ' "${TMPDIR:-/tmp}/restore.list" || true)"
found="$(psql --dbname="$fresh" --no-psqlrc --tuples-only --no-align --set=ON_ERROR_STOP=1 \
  --command "select count(*) from pg_tables where schemaname in ('public', 'public_checkpoints')")"
if [ "$expected" = "0" ] || [ "$found" != "$expected" ]; then
  echo "restore: the new database has $found tables where the archive lists $expected; $PGDATABASE is unchanged" >&2
  exit 1
fi
if grep -q -E '^[0-9]+; [0-9]+ [0-9]+ TABLE public migrations ' "${TMPDIR:-/tmp}/restore.list"; then
  rows="$(psql --dbname="$fresh" --no-psqlrc --tuples-only --no-align --command 'select count(*) from migrations')"
  if [ "$rows" = "0" ]; then
    echo "restore: the migration record is empty; $PGDATABASE is unchanged" >&2
    exit 1
  fi
fi

# Every table has as many rows as in the archive, the vectors and the agent's checkpoints included.
if ! sh "$(dirname "$0")/verify.sh" "$src" "$fresh" >&2; then
  echo "restore: the row counts do not match the archive; $PGDATABASE is unchanged" >&2
  exit 1
fi

# Nothing may have connected since the first look, or the rename would fail half-way.
others="$(connected)"
if [ "$others" != "0" ]; then
  echo "restore: $others connection(s) to $PGDATABASE appeared; $PGDATABASE is unchanged" >&2
  exit 1
fi
psql --dbname=postgres --no-psqlrc --quiet --set=ON_ERROR_STOP=1 \
  --set=db="$PGDATABASE" --set=old="$old" --set=fresh="$fresh" <<'SQL'
begin;
alter database :"db" rename to :"old";
alter database :"fresh" rename to :"db";
commit;
SQL
made=0
if [ "${RESTORE_DROP_OLD:-0}" = "1" ]; then
  psql --dbname=postgres --no-psqlrc --quiet -c "drop database \"$old\" with (force)"
  echo "restore: done; the replaced database was dropped"
else
  echo "restore: done; the replaced database is kept as $old, drop it with: DROP DATABASE $old"
fi
