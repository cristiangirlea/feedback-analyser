#!/usr/bin/env bash
# Loads the demo workspace into the running Compose stack: fetches the pinned Bitext customer
# support file (fetch_data.py checks its SHA-256), copies it into the app container, runs
# `php artisan demo:seed --wait` there and removes the copy. It starts nothing and changes no
# setting; the bridge must be running for masking.
#
#   bash scripts/demo_seed.sh --owner EMAIL [--rows N] [--timeout SECONDS]
#
# --rows defaults to the command's 10,000. --timeout (or DEMO_SEED_TIMEOUT) bounds how long the
# command follows the import, 1800 seconds unless given. It works from the repository root, where
# compose.yaml is, with the Compose settings (COMPOSE_FILE, COMPOSE_PROJECT_NAME) the stack was
# started with; a relative COMPOSE_FILE is read from the repository root.
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

# Git Bash would rewrite the container paths below into Windows paths.
export MSYS_NO_PATHCONV=1

DATASET_ID="bitext-customer-support"
DATASET_FILE="bitext-customer-support/Bitext_Sample_Customer_Support_Training_Dataset_27K_responses-v11.csv"
DEFAULT_TIMEOUT=1800
# The command's exit codes for an import that waits on the bridge or a person, and for the time limit.
PAUSED=3
TIMED_OUT=4

usage() {
  echo "usage: bash scripts/demo_seed.sh --owner EMAIL [--rows N] [--timeout SECONDS]" >&2
  exit 2
}

owner=""
rows=""
timeout="${DEMO_SEED_TIMEOUT:-$DEFAULT_TIMEOUT}"
while [ "$#" -gt 0 ]; do
  case "$1" in
    --owner) [ "$#" -ge 2 ] || usage; owner="$2"; shift 2 ;;
    --owner=*) owner="${1#*=}"; shift ;;
    --rows) [ "$#" -ge 2 ] || usage; rows="$2"; shift 2 ;;
    --rows=*) rows="${1#*=}"; shift ;;
    --timeout) [ "$#" -ge 2 ] || usage; timeout="$2"; shift 2 ;;
    --timeout=*) timeout="${1#*=}"; shift ;;
    -h | --help) usage ;;
    *) echo "unknown argument: $1" >&2; usage ;;
  esac
done

if [ -z "$owner" ]; then
  echo "give the email of an existing account with --owner" >&2
  usage
fi
case "$rows" in
  "") ;;
  0* | *[!0-9]*) echo "--rows must be a whole number of at least 1" >&2; exit 2 ;;
esac
case "$timeout" in
  "" | 0* | *[!0-9]*) echo "--timeout must be a whole number of seconds, at least 1" >&2; exit 2 ;;
esac

PY=""
for candidate in python3 python; do
  # A name can exist but not run (a store stub), so probe it and its version.
  if "$candidate" -c 'import sys; sys.exit(0 if sys.version_info >= (3, 10) else 1)' >/dev/null 2>&1; then
    PY="$candidate"
    break
  fi
done
if [ -z "$PY" ]; then
  echo "no working Python 3.10 or newer found as python3 or python" >&2
  exit 1
fi

echo "== fetch the pinned file"
if ! "$PY" scripts/fetch_data.py fetch --only "$DATASET_ID"; then
  echo "the pinned file could not be fetched, or its size or SHA-256 did not match the pin; nothing was run in the stack" >&2
  exit 1
fi
source_file="${FEEDBACK_DATA_DIR:-eval/data}/$DATASET_FILE"
if [ ! -f "$source_file" ]; then
  echo "the fetch reported success but $source_file is not there" >&2
  exit 1
fi

echo "== find the app container"
if ! running="$(docker compose ps --status running --quiet app)" || [ -z "$running" ]; then
  echo "the app service of the stack is not running; start the stack first (docker compose up -d)" >&2
  exit 1
fi

# A name of this run's own, in the container's memory-backed /tmp, which is outside the web root.
suffix="$(od -An -N6 -tx1 /dev/urandom 2>/dev/null | tr -d ' \n' || true)"
if [ "${#suffix}" -ne 12 ]; then
  suffix="$(printf '%04x%04x%04x' "$RANDOM" "$RANDOM" "$RANDOM")"
fi
copy="/tmp/demo-seed-source-$suffix.csv"
copied=0

cleanup() {
  status=$?
  trap - EXIT HUP INT TERM
  set +e
  if [ "$copied" -eq 1 ]; then
    if ! docker compose exec -T app rm -f "$copy"; then
      echo "the copy $copy could not be removed from the app container; remove it with: docker compose exec app rm -f $copy" >&2
      if [ "$status" -eq 0 ]; then
        status=1
      fi
    fi
  fi
  exit "$status"
}
trap cleanup EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM

echo "== copy the file into the app container"
# Marked first, so a copy that stops half-way is removed too.
copied=1
# Through the command's input: docker cp cannot write into the container's memory-backed /tmp.
docker compose exec -T app sh -c 'cat > "$1"' sh "$copy" < "$source_file"

echo "== run the seed"
seed=(php artisan demo:seed "--owner=$owner" "--file=$copy" --wait "--wait-seconds=$timeout")
if [ -n "$rows" ]; then
  seed+=("--rows=$rows")
fi
status=0
docker compose exec -T app "${seed[@]}" || status=$?

case "$status" in
  0) echo "demo seed done" ;;
  "$PAUSED")
    echo "the import is paused or held: masking waits for the bridge (is the bridge service running, with its models fetched?) or for a person to act on a row. It goes on by itself; run this script again to follow it, which adds nothing twice." >&2
    ;;
  "$TIMED_OUT")
    echo "the import did not end within $timeout seconds; it goes on in the queue. Run this script again, with a larger --timeout, to follow it." >&2
    ;;
  *) echo "the seed failed (exit $status)" >&2 ;;
esac
exit "$status"
