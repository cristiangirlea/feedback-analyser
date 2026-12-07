#!/bin/sh
# Puts an archive into the dumps folder, owned by the user that restores it and readable by it alone.
#
#   import.sh <name>.dump < archive
#
# A file copied into the volume from outside keeps the owner and mode it had, which the restore user
# may not be able to read; this writes the file itself.
set -eu

umask 077

dir="${BACKUP_DIR:-/backups}"
name="${1:-}"
case "$name" in
  '' | .* | *[!A-Za-z0-9_.-]*) echo "import: the name may hold letters, digits, dots, dashes and underscores only" >&2; exit 2 ;;
  *.dump) ;;
  *) echo "import: the name must end in .dump" >&2; exit 2 ;;
esac
if [ -e "$dir/$name" ]; then
  echo "import: $name already exists" >&2
  exit 1
fi

partial="$dir/$name.partial"
trap 'rm -f -- "$partial"' EXIT
cat > "$partial"
if [ ! -s "$partial" ]; then
  echo "import: nothing was read from standard input" >&2
  exit 1
fi
if ! pg_restore --list "$partial" >/dev/null 2>&1; then
  echo "import: the input is not a readable archive" >&2
  exit 1
fi
mv "$partial" "$dir/$name"
echo "import: wrote $dir/$name"
