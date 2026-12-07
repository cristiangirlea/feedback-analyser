#!/usr/bin/env bash
# Checks the evaluation package inside an image built from its folder alone,
# so its lint, types and tests run with no product code present.
# CHECK_REQUIRE_DOCKER=1 makes a missing docker a failure instead of a skip.
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

if ! docker version >/dev/null 2>&1; then
  if [ "${CHECK_REQUIRE_DOCKER:-0}" = "1" ]; then
    echo "docker not available and CHECK_REQUIRE_DOCKER=1" >&2
    exit 1
  fi
  echo "skipped: docker not available"
  exit 0
fi

# Git Bash rewrites arguments that look like paths before docker sees them.
export MSYS_NO_PATHCONV=1

package="packages/evaluation"
image="evaluation-check:run-$$-${RANDOM}"
container="evaluation-check-$$-${RANDOM}"

# Removes only what exists, and says what it could not remove.
cleanup() {
  local status=$? left=""
  trap - EXIT
  if docker container inspect "$container" >/dev/null 2>&1; then
    docker rm -f "$container" >/dev/null 2>&1 || true
    if docker container inspect "$container" >/dev/null 2>&1; then
      left="$left container $container"
    fi
  fi
  if docker image inspect "$image" >/dev/null 2>&1; then
    docker image rm -f "$image" >/dev/null 2>&1 || true
    if docker image inspect "$image" >/dev/null 2>&1; then
      left="$left image $image"
    fi
  fi
  if [ -n "$left" ]; then
    echo "clean-up failed, left behind:$left" >&2
    # A check that passed still fails when it leaves something behind.
    if [ "$status" -eq 0 ]; then
      status=1
    fi
  fi
  exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

# The dependencies are installed in the image from the hashed list; nothing is mounted.
docker build --quiet --tag "$image" --file "$package/check.Dockerfile" "$package" >/dev/null

in_image() {
  echo "-- $*"
  docker run --rm --name "$container" --network none "$image" "$@"
}

in_image ruff check .
in_image ruff format --check .
in_image mypy
in_image pytest -q
