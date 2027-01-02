#!/usr/bin/env bash
# This is the one command CI runs; run it from anywhere before every push.
# Each part adds its own steps here as it is built, never beside this script.
# CHECK_REQUIRE_DOCKER=1 makes a missing docker a failure instead of a skip.
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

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

echo "== shell syntax"
shopt -s nullglob
for script in scripts/*.sh; do
  bash -n "$script"
done

echo "== repository checks"
"$PY" scripts/check_repo.py

echo "== script tests"
# unittest prints its summary on stderr, so merge it; the status is kept so output prints first.
status=0
test_output="$("$PY" -m unittest discover -s scripts/tests -p 'test_*.py' 2>&1)" || status=$?
printf '%s\n' "$test_output"
if [ "$status" -ne 0 ]; then
  exit "$status"
fi
if ! printf '%s\n' "$test_output" | grep -Eq '^Ran [1-9][0-9]* tests?'; then
  echo "script tests: no test ran" >&2
  exit 1
fi

echo "== dataset pins"
# Offline: checks the manifest, any files already in the cache, and the table in docs/data.md.
"$PY" scripts/fetch_data.py verify
"$PY" scripts/fetch_data.py table --check docs/data.md

echo "== compose file"
if docker compose version >/dev/null 2>&1; then
  docker compose -f compose.yaml config -q
elif [ "${CHECK_REQUIRE_DOCKER:-0}" = "1" ]; then
  echo "docker compose not found and CHECK_REQUIRE_DOCKER=1" >&2
  exit 1
else
  echo "skipped: docker not found"
fi

echo "== app"
# Builds the app's check image and runs its linters and tests against a throwaway PostgreSQL.
PY="$PY" bash scripts/check_app.sh

echo "== retrieval package"
bash scripts/check_retrieval.sh

echo "== themes package"
bash scripts/check_themes.sh

echo "== evaluation package"
bash scripts/check_evaluation.sh

echo "== experiments"
bash scripts/check_experiments.sh

echo "== analyst"
bash scripts/check_analyst.sh

echo "== web"
bash scripts/check_web.sh

echo "== deploy"
bash scripts/check_deploy.sh

echo "== release bundle"
# It builds every image again and downloads the bridge's models; the publish workflow always runs it.
if [ "${CHECK_RELEASE:-0}" = "1" ]; then
  bash scripts/check_release.sh
else
  echo "skipped: set CHECK_RELEASE=1 to run it"
fi

echo "check passed"
