#!/bin/sh
# Fills the secrets of the settings file with random values.
#
#   sh deploy/generate-secrets.sh [file [template]]
#
# The file defaults to the settings file at the repository root and is made from the template (the
# root example by default) when it is missing. Only a value that still starts with change-me is replaced, so running it again,
# or on a file with some secrets already set, changes nothing that was chosen.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
root="$(dirname "$here")"
target="${1:-$root/.env}"
template="${2:-$root/.env.example}"

random_hex() {
  od -An -N32 -tx1 /dev/urandom | tr -d ' \n'
}
random_key() {
  printf 'base64:%s' "$(head -c 32 /dev/urandom | base64 | tr -d '\n')"
}

umask 077
if [ ! -f "$target" ]; then
  [ -f "$template" ] || { echo "generate-secrets: no template at $template" >&2; exit 1; }
  cp "$template" "$target"
fi

work="$target.new"
trap 'rm -f "$work"' EXIT HUP INT TERM
: > "$work"
changed=0
while IFS= read -r line || [ -n "$line" ]; do
  case "$line" in
    APP_KEY=change-me*)
      printf 'APP_KEY=%s\n' "$(random_key)" >> "$work"
      changed=$((changed + 1))
      ;;
    POSTGRES_PASSWORD=change-me* | DB_PASSWORD=change-me* | DB_MIGRATION_PASSWORD=change-me* | BRIDGE_TOKEN=change-me* | ANALYST_TOKEN=change-me*)
      printf '%s=%s\n' "${line%%=*}" "$(random_hex)" >> "$work"
      changed=$((changed + 1))
      ;;
    *) printf '%s\n' "$line" >> "$work" ;;
  esac
done < "$target"
mv "$work" "$target"
trap - EXIT HUP INT TERM
echo "generate-secrets: $changed secret(s) written to $target"
