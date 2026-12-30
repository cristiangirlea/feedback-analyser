#!/usr/bin/env bash
# The checks of packages/themes, run inside an image built from that folder alone, so no
# product code is present. check.sh calls this; it also runs alone, from anywhere.
# CHECK_REQUIRE_DOCKER=1 makes a missing docker a failure instead of a skip.
# CHECK_THEMES_EXTRA=1 also builds an image with the bertopic extra (several GB) and runs
# the tests marked for it.
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

# Git Bash would rewrite arguments that look like paths before docker sees them.
export MSYS_NO_PATHCONV=1

if ! docker info >/dev/null 2>&1; then
  if [ "${CHECK_REQUIRE_DOCKER:-0}" = "1" ]; then
    echo "docker not found or not running and CHECK_REQUIRE_DOCKER=1" >&2
    exit 1
  fi
  echo "skipped: docker not found or not running"
  exit 0
fi

run_id="$$-${RANDOM}"
core_image="fa-themes-check-core:${run_id}"
extra_image="fa-themes-check-extra:${run_id}"
container="fa-themes-check-${run_id}"
# Only what this run made is cleaned up, so nothing is reported for what never existed.
built_images=()
container_used=0
run_options=()

cleanup() {
  local status=$?
  local failed=0
  local left image
  trap - EXIT
  if [ "$container_used" = "1" ]; then
    # A finished container removed itself; one is left only after an interruption.
    if ! left="$(docker ps --all --quiet --filter "name=^${container}\$")"; then
      echo "themes: could not look for the container ${container}" >&2
      failed=1
    elif [ -n "$left" ] && ! docker rm --force "$container" >/dev/null; then
      echo "themes: could not remove the container ${container}" >&2
      failed=1
    fi
  fi
  for image in ${built_images[@]+"${built_images[@]}"}; do
    if ! docker rmi --force "$image" >/dev/null; then
      echo "themes: could not remove the image ${image}" >&2
      failed=1
    fi
  done
  # A clean-up that failed must not look like a pass.
  if [ "$status" -eq 0 ] && [ "$failed" -ne 0 ]; then
    echo "themes: the checks passed but the clean-up failed" >&2
    exit 1
  fi
  # Said last: a pass covers the clean-up as well.
  if [ "$status" -eq 0 ]; then
    echo "themes checks passed"
  fi
  exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

build() {
  local lock="$1"
  local image="$2"
  docker build --quiet --file packages/themes/check.Dockerfile --build-arg "LOCK=${lock}" \
    --tag "$image" packages/themes >/dev/null
  built_images+=("$image")
}

# No network and no mount: the code under test is the copy built into the image.
inside() {
  local image="$1"
  shift
  container_used=1
  docker run --rm --name "$container" --network none \
    ${run_options[@]+"${run_options[@]}"} "$image" "$@"
}

echo "-- themes: build the check image"
build core "$core_image"

echo "-- themes: ruff check"
inside "$core_image" ruff check .
echo "-- themes: ruff format --check"
inside "$core_image" ruff format --check .
echo "-- themes: mypy --strict"
inside "$core_image" mypy
echo "-- themes: pytest (without the extra)"
inside "$core_image" pytest -m "not bertopic"
# Two memory ceilings, on a fifth of the measured size, through the layer's run. Each is the
# peak measured for its case plus 40 MiB, so a runner that differs by that much still passes.
#
# The mixture (80 groups) peaks at 157 MiB. Its ceiling catches a copy of all the vectors
# as 64-bit floats, which measured 214 MiB. With so few groups it sees nothing kept per group.
echo "-- themes: 20,000 vectors through run, a mixture within 197 MiB"
run_options=(--memory 256m --memory-swap 256m)
inside "$core_image" python tests/measure_engine.py --items 20000 --max-rss-mib 197 --max-seconds 120
# The pairs (10,000 groups) peak at 167 MiB. Their ceiling catches a matrix of groups by
# groups, which measured 908 MiB and ends at the container's limit, and the 64-bit copy as
# well (223 MiB). Neither step catches one more array of group sums: 30 MiB here, which
# measured 174 MiB and is less than the headroom.
echo "-- themes: 20,000 vectors through run, 10,000 groups within 207 MiB"
run_options=(--memory 256m --memory-swap 256m)
inside "$core_image" python tests/measure_engine.py --items 20000 --pairs --max-rss-mib 207 \
  --max-seconds 240
run_options=()

if [ "${CHECK_THEMES_EXTRA:-0}" = "1" ]; then
  echo "-- themes: build the image with the bertopic extra"
  build bertopic "$extra_image"
  # On its own line, so a failed inspection stops the script instead of printing nothing.
  if ! extra_size="$(docker image inspect --format '{{.Size}}' "$extra_image")"; then
    echo "themes: could not inspect the image ${extra_image}" >&2
    exit 1
  fi
  echo "-- themes: extra image size: ${extra_size} bytes"
  echo "-- themes: pytest (tests marked bertopic)"
  # With this set the marked tests fail, not skip, when the extra is missing from the image.
  run_options=(--env THEMES_REQUIRE_EXTRA=1)
  inside "$extra_image" pytest -m bertopic
fi
