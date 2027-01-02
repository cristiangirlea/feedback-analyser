#!/bin/sh
# Compares how many rows each table has in a dump and in a database, and names every table that differs.
#
#   verify.sh <dump> <database>
#
# For a restored database that nothing has written to since. Only table names and counts are printed.
# The connection comes from PGHOST, PGUSER (an administrator, whom row security does not bind) and PGPASSWORD.
set -eu

umask 077

if [ "$#" -ne 2 ]; then
  echo "usage: verify.sh <dump> <database>" >&2
  exit 2
fi
src="$1"
dir="${BACKUP_DIR:-/backups}"
if [ ! -f "$src" ] && [ -f "$dir/$src" ]; then
  src="$dir/$src"
fi
if [ ! -f "$src" ]; then
  echo "verify: no such dump: $1" >&2
  exit 1
fi

work="$(mktemp -d)"
trap 'rm -rf -- "$work"' EXIT
trap 'exit 143' TERM
trap 'exit 130' INT HUP

# The rows go through a pipe and are only counted. A pipe hides a failure of its first command, so a mark stands until it ends well.
: > "$work/unread"
{ pg_restore --data-only --file=- "$src" 2>/dev/null && rm -f "$work/unread"; } | awk '
  inside && $0 == "\\." { print table "|" rows; inside = 0; next }
  inside { rows++; next }
  # A quoted name could hold the signs the counts are split at; this schema has none.
  /^COPY / { if ($2 ~ /"/) exit 1; table = $2; rows = 0; inside = 1 }
  END { if (inside) exit 1 }
' > "$work/listed" || : > "$work/unread"
if [ -e "$work/unread" ] || [ ! -s "$work/listed" ]; then
  echo "verify: the rows of $src cannot be read" >&2
  exit 1
fi

if ! psql --dbname="$2" --no-psqlrc --quiet --tuples-only --no-align --set=ON_ERROR_STOP=1 > "$work/found" 2>/dev/null <<'SQL'
select format('select %L || ''|'' || count(*) from %I.%I', format('%I.%I', schemaname, tablename), schemaname, tablename)
from pg_tables where schemaname not in ('pg_catalog', 'information_schema') order by 1 \gexec
SQL
then
  echo "verify: the tables of $2 cannot be counted" >&2
  exit 1
fi

awk -F '|' '
  FNR == NR { want[$1] = $2; next }
  { have[$1] = $2 }
  END {
    for (table in want) {
      if (!(table in have)) { print "verify: " table " is missing, the dump has " want[table] " rows"; bad = 1 }
      else if (have[table] != want[table]) { print "verify: " table " has " have[table] " rows, the dump has " want[table]; bad = 1 }
      tables++
    }
    for (table in have) if (!(table in want)) { print "verify: " table " is not in the dump"; bad = 1 }
    if (bad) exit 1
    print "verify: " tables " tables have as many rows as in the dump, with " \
      want["public.embeddings"] + 0 " vectors and " want["public_checkpoints.checkpoints"] + 0 " checkpoints"
  }
' "$work/listed" "$work/found"
