#!/bin/sh
# Fills the secrets of the settings file with random values.
#
#   sh deploy/generate-secrets.sh [file [template]]
#
# The file defaults to the settings file at the repository root and is made from the template (the
# root example by default) when it is missing. Only a value that still starts with change-me is replaced, so running it again,
# or on a file with some secrets already set, changes nothing that was chosen. A secret the template
# has and the file lacks, as after an update that adds one, is added with its comment and a new value.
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
# The line of a secret with a new value, or nothing when the line holds no placeholder of a secret.
secret_line() {
  case "$1" in
    APP_KEY=change-me*) printf 'APP_KEY=%s\n' "$(random_key)" ;;
    POSTGRES_PASSWORD=change-me* | DB_PASSWORD=change-me* | DB_MIGRATION_PASSWORD=change-me* | BRIDGE_TOKEN=change-me* | ANALYST_TOKEN=change-me* | IMPORT_DEDUP_KEY=change-me* | LLM_API_KEY=change-me*)
      printf '%s=%s\n' "${1%%=*}" "$(random_hex)" ;;
  esac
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
  new="$(secret_line "$line")"
  if [ -n "$new" ]; then
    printf '%s\n' "$new" >> "$work"
    changed=$((changed + 1))
  else
    printf '%s\n' "$line" >> "$work"
  fi
done < "$target"

added=0
if [ -f "$template" ]; then
  # The comment lines just above a secret in the template go with it.
  comment=""
  while IFS= read -r line || [ -n "$line" ]; do
    case "$line" in
      '#'*) comment="$comment$line
" ;;
      *)
        new="$(secret_line "$line")"
        # Present however it is spaced, as Compose reads it: `KEY=`, `KEY =`, `  KEY= value`.
        if [ -n "$new" ] && ! grep -Eq "^[[:space:]]*${line%%=*}[[:space:]]*=" "$work"; then
          printf '\n%s%s\n' "$comment" "$new" >> "$work"
          added=$((added + 1))
        fi
        comment=""
        ;;
    esac
  done < "$template"
else
  echo "generate-secrets: no template at $template, so no missing secret could be added" >&2
fi
mv "$work" "$target"
trap - EXIT HUP INT TERM
echo "generate-secrets: $changed secret(s) written and $added added to $target"
