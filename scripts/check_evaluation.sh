#!/usr/bin/env bash
# Checks the evaluation package inside an image built from its folder alone,
# so its lint, types and tests run with no product code present.
# CHECK_REQUIRE_DOCKER=1 makes a missing docker a failure instead of a skip.
# CHECK_EVALUATION_EXTRA=1 also builds an image with the baseline extra and runs the tests
# marked for it.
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
run_id="$$-${RANDOM}"
image="evaluation-check:run-${run_id}"
extra_image="evaluation-check-baseline:run-${run_id}"
container="evaluation-check-${run_id}"
images=("$image" "$extra_image")
run_options=()

# Removes only what exists, and says what it could not remove.
cleanup() {
  local status=$? left="" built
  trap - EXIT
  if docker container inspect "$container" >/dev/null 2>&1; then
    docker rm -f "$container" >/dev/null 2>&1 || true
    if docker container inspect "$container" >/dev/null 2>&1; then
      left="$left container $container"
    fi
  fi
  for built in "${images[@]}"; do
    if docker image inspect "$built" >/dev/null 2>&1; then
      docker image rm -f "$built" >/dev/null 2>&1 || true
      if docker image inspect "$built" >/dev/null 2>&1; then
        left="$left image $built"
      fi
    fi
  done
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

# The dependencies are installed in the image from a hashed list; nothing is mounted.
build() {
  docker build --quiet --build-arg "LOCK=$1" --tag "$2" --file "$package/check.Dockerfile" \
    "$package" >/dev/null
}

in_image() {
  local target="$1"
  shift
  echo "-- $*"
  docker run --rm --name "$container" --network none \
    ${run_options[@]+"${run_options[@]}"} "$target" "$@"
}

build requirements-check.txt "$image"
in_image "$image" ruff check .
in_image "$image" ruff format --check .
in_image "$image" mypy
in_image "$image" pytest -q

if [ "${CHECK_EVALUATION_EXTRA:-0}" = "1" ]; then
  echo "-- build the image with the baseline extra"
  build requirements-baseline.txt "$extra_image"
  # With this set the marked tests fail, not skip, when the extra is missing from the image.
  run_options=(--env EVALUATION_REQUIRE_EXTRA=1)
  in_image "$extra_image" pytest -q -m baseline
fi
