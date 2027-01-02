#!/usr/bin/env bash
# Checks packages/retrieval inside containers: the image holds that folder and nothing else of
# the repository, and a PostgreSQL container on a private network serves the tests.
# CHECK_REQUIRE_DOCKER=1 makes a missing docker a failure instead of a skip.
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

# Git Bash would rewrite the container paths given to docker.
export MSYS_NO_PATHCONV=1

if ! docker info >/dev/null 2>&1; then
  if [ "${CHECK_REQUIRE_DOCKER:-0}" = "1" ]; then
    echo "docker not found or not running and CHECK_REQUIRE_DOCKER=1" >&2
    exit 1
  fi
  echo "skipped: docker not found or not running"
  exit 0
fi

POSTGRES_IMAGE="pgvector/pgvector@sha256:484e838076e04939d27d3e176e91c86eea96236126023be8d3059761122e579f" # 0.8.7-pg16
# Time and process id repeat across machines that share a daemon; the random part does not.
suffix="$(od -An -N6 -tx1 /dev/urandom | tr -d ' \n')"
if [ "${#suffix}" -ne 12 ]; then
  echo "could not read a random suffix for the resource names" >&2
  exit 1
fi
project="retrieval-check-$(date +%s)-$$-${suffix}"
# A tag of its own, so two runs at once never test each other's code.
image="retrieval-check:${project}"
network="${project}-net"
database="${project}-db"
runner="${project}-run"
# Not a secret: it protects a throwaway database that lives for this run on a private network.
password="check-${suffix}"

# A name is looked at in clean-up only once this run has tried to create it.
tried_image=0
tried_network=0
tried_database=0
tried_runner=0
left=""

# drop KIND TRIED "INSPECT WORDS" "REMOVE WORDS" NAME: removes what exists and notes what may remain.
drop() {
  local report
  if [ "$2" -eq 0 ]; then
    return 0
  fi
  # shellcheck disable=SC2086
  if report="$(docker $3 "$5" 2>&1 >/dev/null)"; then
    # shellcheck disable=SC2086
    docker $4 "$5" >/dev/null 2>&1 || left="$left $1:$5"
    return 0
  fi
  case "$report" in
    # Docker's own words for "it is not there": nothing was made, or it is already gone.
    *"No such"* | *"no such"* | *"not found"*) ;;
    # Any other failure says nothing about the resource, so it may still be there.
    *) left="$left $1:$5(could-not-be-inspected)" ;;
  esac
}

cleanup() {
  status=$?
  trap - EXIT INT TERM
  drop container "$tried_runner" "container inspect" "rm -f -v" "$runner"
  drop container "$tried_database" "container inspect" "rm -f -v" "$database"
  drop network "$tried_network" "network inspect" "network rm" "$network"
  drop image "$tried_image" "image inspect" "image rm" "$image"
  if [ -n "$left" ]; then
    echo "clean-up incomplete, left behind or not verified:$left" >&2
    # A run whose checks passed still fails, so what was left is not overlooked.
    if [ "$status" -eq 0 ]; then
      status=1
    fi
  fi
  exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

echo "-- build the check image from packages/retrieval"
tried_image=1
docker build --quiet --tag "$image" --file packages/retrieval/check.Dockerfile packages/retrieval >/dev/null

echo "-- start PostgreSQL"
tried_network=1
docker network create "$network" >/dev/null
tried_database=1
docker run --detach --name "$database" --network "$network" --network-alias db \
  --env "POSTGRES_PASSWORD=$password" --env POSTGRES_DB=retrieval \
  --tmpfs /var/lib/postgresql/data \
  "$POSTGRES_IMAGE" >/dev/null

ready=0
for _ in $(seq 1 60); do
  # Over TCP, because the server also listens on its socket while it is still initialising.
  if docker exec "$database" pg_isready --quiet --host 127.0.0.1 --username postgres --dbname retrieval; then
    ready=1
    break
  fi
  sleep 1
done
if [ "$ready" -ne 1 ]; then
  echo "PostgreSQL did not become ready" >&2
  docker logs "$database" >&2 || true
  exit 1
fi

step() {
  echo "-- $1"
  shift
  tried_runner=1
  docker run --rm --name "$runner" --network "$network" \
    --env DB_HOST=db --env DB_PORT=5432 --env DB_DATABASE=retrieval \
    --env DB_USERNAME=postgres --env "DB_PASSWORD=$password" \
    "$image" "$@"
}

step "composer validate" composer validate --strict --no-check-version
step "composer audit" composer audit
step "code style" vendor/bin/pint --test
step "static analysis" vendor/bin/phpstan analyse --no-progress --memory-limit=1G
step "tests" vendor/bin/phpunit

echo "retrieval checks passed"
