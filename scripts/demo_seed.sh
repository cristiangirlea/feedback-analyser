#!/usr/bin/env bash
# Loads the demo workspace into the running Compose stack: fetches the pinned Bitext customer
# support file, copies it into a private file of its own, checks that copy's size and SHA-256
# against the pin, and streams that same copy into `php artisan demo:seed --file=- --wait` in the
# app container. Nothing is written into the container. It starts nothing and changes no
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

# A folder of this run's own, readable by nobody else, for the copy that is checked and streamed.
umask 077
private="$(mktemp -d "${TMPDIR:-/tmp}/demo-seed.XXXXXXXX")"

cleanup() {
  status=$?
  trap - EXIT HUP INT TERM
  set +e
  if ! rm -rf -- "$private" || [ -e "$private" ]; then
    echo "the local copy in $private could not be removed; remove that folder by hand" >&2
    if [ "$status" -eq 0 ]; then
      status=1
    fi
  fi
  exit "$status"
}
trap cleanup EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM

echo "== check a private copy against the pin"
mkdir -p "$private/data/$(dirname "$DATASET_FILE")"
snapshot="$private/data/$DATASET_FILE"
cp -- "$source_file" "$snapshot"
chmod 600 "$snapshot"
# The bytes checked here are the bytes streamed below: the shared cache is not read again.
if ! "$PY" scripts/fetch_data.py verify --only "$DATASET_ID" --require-all --data-dir "$private/data"; then
  echo "the private copy's size or SHA-256 did not match the pin; nothing was run in the stack" >&2
  exit 1
fi

echo "== find the app container"
if ! running="$(docker compose ps --status running --quiet app)" || [ -z "$running" ]; then
  echo "the app service of the stack is not running; start the stack first (docker compose up -d)" >&2
  exit 1
fi

echo "== run the seed, with the checked copy on its input"
seed=(php artisan demo:seed "--owner=$owner" --file=- --wait "--wait-seconds=$timeout")
if [ -n "$rows" ]; then
  seed+=("--rows=$rows")
fi
# The command prints ids, counts and codes only; kept here to tell its two kinds of pause apart.
said="$private/seed.out"
set +e
docker compose exec -T app "${seed[@]}" < "$snapshot" 2>&1 | tee "$said"
statuses=("${PIPESTATUS[@]}")
set -e
status="${statuses[0]}"
captured="${statuses[1]}"
# Without the whole output the result cannot be told, so nothing is read from it.
if [ "$captured" -ne 0 ]; then
  echo "the command's output could not be kept (tee exit $captured), so its result cannot be told; the command itself exited $status. Run this script again to follow the import; it adds nothing twice." >&2
  if [ "$status" -eq 0 ]; then
    status=1
  fi
  exit "$status"
fi

case "$status" in
  0) echo "demo seed done" ;;
  "$PAUSED")
    if grep -q " is held: " "$said"; then
      echo "a row is held for review: the import does not go on until a person skips or resumes that row through the import's skip or resume endpoint (see the app's README, \"Endpoints\"). Run this script again afterwards to follow it; it adds nothing twice." >&2
    elif grep -q " is paused: " "$said"; then
      echo "masking is paused for the bridge (is the bridge service running, with its models fetched?). The import goes on by itself once the bridge answers; run this script again to follow it, which adds nothing twice." >&2
    else
      echo "the import is paused or held; the command's lines above say which" >&2
    fi
    ;;
  "$TIMED_OUT")
    echo "the import did not end within $timeout seconds; it goes on in the queue. Run this script again, with a larger --timeout, to follow it." >&2
    ;;
  *) echo "the seed failed (exit $status)" >&2 ;;
esac
exit "$status"
