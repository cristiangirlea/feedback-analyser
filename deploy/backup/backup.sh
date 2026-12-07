#!/bin/sh
# One dump of the database into BACKUP_DIR, then the oldest beyond BACKUP_KEEP are removed.
# The connection comes from PGHOST, PGUSER, PGPASSWORD and PGDATABASE.
# Exits 75 without dumping when another backup or a restore holds the lock.
set -eu

# A dump holds everything in the database: readable by its owner only.
umask 077

dir="${BACKUP_DIR:-/backups}"
keep="${BACKUP_KEEP:-14}"
lock="${BACKUP_LOCK:-/tmp/backup.lock}"
case "$keep" in
  '' | *[!0-9]* | 0*) echo "backup: BACKUP_KEEP must be a whole number of at least 1, without a leading zero" >&2; exit 1 ;;
esac

if ! mkdir "$lock" 2>/dev/null; then
  echo "backup: another backup or a restore is running" >&2
  exit 75
fi

stamp="$(date -u +%Y%m%dT%H%M%SZ)"
file="$dir/${PGDATABASE}-${stamp}.dump"
# Whatever way this ends, no half-written dump stays behind and the lock is released.
trap 'rm -f -- "$file.partial"; rmdir "$lock" 2>/dev/null || true' EXIT
trap 'exit 143' TERM
trap 'exit 130' INT HUP

# Partials of a run that was killed before it could clean up.
rm -f -- "$dir"/*.partial

# Custom format is compressed and restored by pg_restore; the partial name is never listed or kept.
pg_dump --format=custom --file="$file.partial"
# A dump that cannot be read back is no backup.
pg_restore --list "$file.partial" >/dev/null
mv "$file.partial" "$file"
echo "backup: wrote $file ($(wc -c < "$file") bytes)"

# Names hold no spaces: the database name and a UTC stamp.
ls -1t "$dir"/*.dump | tail -n +"$((keep + 1))" | while read -r old; do
  rm -f -- "$old"
  echo "backup: removed $old"
done
