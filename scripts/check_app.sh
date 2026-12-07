#!/usr/bin/env bash
# The app's checks, run in containers so the host needs only bash and docker:
# composer validate and audit, Pint, static analysis, the Pest suite against PostgreSQL,
# and one boot of the production image against that PostgreSQL.
# Called by scripts/check.sh. CHECK_REQUIRE_DOCKER=1 makes a missing docker a failure.
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

if ! docker info >/dev/null 2>&1; then
  if [ "${CHECK_REQUIRE_DOCKER:-0}" = "1" ]; then
    echo "docker is not available and CHECK_REQUIRE_DOCKER=1" >&2
    exit 1
  fi
  echo "skipped: docker not found"
  exit 0
fi

# Git Bash would rewrite the container paths below into Windows paths.
export MSYS_NO_PATHCONV=1

POSTGRES_IMAGE="pgvector/pgvector:0.8.7-pg16"
WAIT_SECONDS="${CHECK_APP_WAIT_SECONDS:-60}"

# A random suffix per run, so two checks on one machine never share a name.
suffix="$(od -An -N6 -tx1 /dev/urandom 2>/dev/null | tr -d ' \n' || true)"
if [ "${#suffix}" -ne 12 ]; then
  suffix="$(printf '%04x%04x%04x' "$RANDOM" "$RANDOM" "$RANDOM")"
fi
run="fa-app-check-$suffix"
# Everything this run creates carries this label; clean-up removes by it and by the names below.
label="feedback-analyser.check=$run"
check_image="$run:check"
production_image="$run:production"
network="$run-net"
database="$run-db"
booted="$run-app"
# Only ever used by the throwaway database of this run. Both database names end in _test.
db_password="check-only-not-a-secret"
db_name="feedback_test"
boot_db_name="feedback_boot_test"

created_containers=()
created_networks=()
created_images=()

cleanup() {
  status=$?
  trap - EXIT INT TERM
  set +e

  # A step whose client was killed can still be running; it is found by this run's label.
  for id in $(docker ps -aq --filter "label=$label" 2>/dev/null); do
    docker rm -f -v "$id" >/dev/null 2>&1
  done
  # The database keeps its data in memory; -v also removes any anonymous volume.
  for name in ${created_containers[@]+"${created_containers[@]}"}; do
    docker rm -f -v "$name" >/dev/null 2>&1
  done
  for name in ${created_networks[@]+"${created_networks[@]}"}; do
    docker network rm "$name" >/dev/null 2>&1
  done
  for name in ${created_images[@]+"${created_images[@]}"}; do
    docker image rm -f "$name" >/dev/null 2>&1
  done

  # Removal is not trusted: what still carries the label is looked up and reported.
  left=""
  if ! containers="$(docker ps -aq --filter "label=$label" 2>&1)"; then
    left="$left containers (could not be listed)"
  elif [ -n "$containers" ]; then
    left="$left containers: $(echo "$containers" | tr '\n' ' ')"
  fi
  if ! networks="$(docker network ls -q --filter "label=$label" 2>&1)"; then
    left="$left networks (could not be listed)"
  elif [ -n "$networks" ]; then
    left="$left networks: $(echo "$networks" | tr '\n' ' ')"
  fi
  if ! images="$(docker images -q --filter "label=$label" 2>&1)"; then
    left="$left images (could not be listed)"
  elif [ -n "$images" ]; then
    left="$left images: $(echo "$images" | tr '\n' ' ')"
  fi

  if [ -n "$left" ]; then
    echo "clean-up of $run left behind:$left" >&2
    echo "remove them with: docker rm -f -v, docker network rm, docker image rm (filter label=$label)" >&2
    if [ "$status" -eq 0 ]; then
      status=1
    fi
  fi
  exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

step() {
  echo "-- app: $1"
  shift
  docker run --rm --label "$label" --network "$network" "$@"
}

# One FastCGI request to the booted production container; prints the raw answer.
probe() {
  docker exec "$booted" sh -c "SCRIPT_FILENAME=/srv/app/public/index.php REQUEST_URI=$1 REQUEST_METHOD=GET SERVER_PROTOCOL=HTTP/1.1 REMOTE_ADDR=127.0.0.1 cgi-fcgi -bind -connect 127.0.0.1:9000" 2>/dev/null
}

# php-fpm leaves the status line out for 200 and writes it for everything else.
answers_ok() {
  answer="$(probe "$1" || true)"
  case "$answer" in
    *Status:*) return 1 ;;
    *'{"status":"ok"}'*) return 0 ;;
    *) return 1 ;;
  esac
}

echo "-- app: build the check image"
# The code and its dependencies are built into the image; nothing is mounted from the host.
created_images+=("$check_image")
docker build --quiet --label "$label" --target check --tag "$check_image" app >/dev/null

created_networks+=("$network")
docker network create --label "$label" "$network" >/dev/null
created_containers+=("$database")
docker run --detach --name "$database" --label "$label" --network "$network" \
  --tmpfs /var/lib/postgresql/data \
  --env POSTGRES_DB="$db_name" \
  --env POSTGRES_USER=feedback_test \
  --env POSTGRES_PASSWORD="$db_password" \
  "$POSTGRES_IMAGE" >/dev/null

step "composer validate" "$check_image" composer validate --strict --no-interaction
step "composer audit" "$check_image" composer audit --locked --no-interaction
step "pint" "$check_image" vendor/bin/pint --test
step "static analysis" "$check_image" vendor/bin/phpstan analyse --no-progress --memory-limit=1G

echo "-- app: wait for the database"
ready=0
for _ in $(seq 1 "$WAIT_SECONDS"); do
  # Over TCP: the socket alone already answers during the image's set-up phase, before the real start.
  if docker exec "$database" pg_isready --quiet --host 127.0.0.1 --username feedback_test --dbname "$db_name"; then
    ready=1
    break
  fi
  sleep 1
done
if [ "$ready" -ne 1 ]; then
  echo "the database did not become ready" >&2
  docker logs --tail 20 "$database" >&2 || true
  exit 1
fi

# A skipped, incomplete or risky test, or a warning, fails the run.
step "tests" \
  --env DB_HOST="$database" \
  --env DB_PORT=5432 \
  --env DB_DATABASE="$db_name" \
  --env DB_USERNAME=feedback_test \
  --env DB_PASSWORD="$db_password" \
  "$check_image" vendor/bin/pest --colors=never \
  --fail-on-skipped --fail-on-incomplete --fail-on-risky --fail-on-warning

echo "-- app: build the production image"
created_images+=("$production_image")
docker build --quiet --label "$label" --tag "$production_image" app >/dev/null

echo "-- app: boot the production image"
# Its own empty database, so the entrypoint really migrates and caches from nothing.
docker exec "$database" psql --quiet --username feedback_test --dbname "$db_name" \
  --command "create database $boot_db_name" >/dev/null
created_containers+=("$booted")
docker run --detach --name "$booted" --label "$label" --network "$network" \
  --env APP_ENV=production \
  --env APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= \
  --env DB_HOST="$database" \
  --env DB_DATABASE="$boot_db_name" \
  --env DB_USERNAME=feedback_test \
  --env DB_PASSWORD="$db_password" \
  --env MIGRATE_ON_START=1 \
  "$production_image" >/dev/null

booted_ok=0
for _ in $(seq 1 "$WAIT_SECONDS"); do
  if answers_ok /readyz; then
    booted_ok=1
    break
  fi
  sleep 1
done
if [ "$booted_ok" -ne 1 ] || ! answers_ok /healthz; then
  echo "the production image did not answer 200 on /healthz and /readyz" >&2
  docker logs --tail 40 "$booted" >&2 || true
  exit 1
fi
# The entrypoint cached the configuration and the routes, and ran the migrations.
docker exec "$booted" sh -c 'test -s bootstrap/cache/config.php && test -s bootstrap/cache/routes-v7.php'
migrations="$(docker exec "$database" psql --username feedback_test --dbname "$boot_db_name" \
  --tuples-only --no-align --command 'select count(*) from migrations')"
if [ "${migrations:-0}" -lt 1 ]; then
  echo "the production image ran no migration" >&2
  exit 1
fi
echo "production image: migrated ($migrations), caches built, /healthz and /readyz answer 200"

echo "-- app: passed"
