#!/usr/bin/env bash
# The app's checks, run in containers so the host needs only bash and docker:
# composer validate and audit, Pint, static analysis, the Pest suite against PostgreSQL,
# and one boot of the production image against that PostgreSQL, as the web process and
# as a queue worker. The database has the two roles of app/database/roles.sql: the tests
# and the booted containers connect as the application's role and migrate as the owning one.
# Called by scripts/check.sh. CHECK_REQUIRE_DOCKER=1 makes a missing docker a failure.
# CHECK_BRIDGE=1 adds masking and reranking against the real bridge worker, which downloads its models.
# CHECK_ANALYST=1 adds grouping against the analyst built from this checkout.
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

# Docker reads a bare name as a named volume, which it would make without this run's label.
if [ "${CHECK_BRIDGE:-0}" = "1" ] && [ -n "${CHECK_BRIDGE_MODELS:-}" ]; then
  case "$CHECK_BRIDGE_MODELS" in
    /* | [A-Za-z]:/* | [A-Za-z]:\\*) ;;
    *)
      echo "CHECK_BRIDGE_MODELS must be an absolute path to a folder" >&2
      exit 2
      ;;
  esac
fi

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
worker="$run-worker"
# Only ever used by the throwaway database of this run. Both database names end in _test.
db_password="check-only-not-a-secret"
db_name="feedback_test"
boot_db_name="feedback_boot_test"
# The administrator only makes the roles and the second database; nothing of the app connects as it.
db_admin="check_admin"
db_owner="feedback_owner_test"
db_app="feedback_test"
db_defaulted="feedback_defaulted_test"
# Its own, so the run can look for it where it must not be.
db_owner_password="check-only-owner-not-a-secret"

created_containers=()
created_networks=()
created_images=()
created_volumes=()

cleanup() {
  status=$?
  trap - EXIT HUP INT TERM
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
  for name in ${created_volumes[@]+"${created_volumes[@]}"}; do
    docker volume rm -f "$name" >/dev/null 2>&1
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
  if ! volumes="$(docker volume ls -q --filter "label=$label" 2>&1)"; then
    left="$left volumes (could not be listed)"
  elif [ -n "$volumes" ]; then
    left="$left volumes: $(echo "$volumes" | tr '\n' ' ')"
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
trap 'exit 129' HUP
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
docker build --quiet --label "$label" --target check --build-context retrieval=packages/retrieval --tag "$check_image" app >/dev/null

created_networks+=("$network")
docker network create --label "$label" "$network" >/dev/null
created_containers+=("$database")
docker run --detach --name "$database" --label "$label" --network "$network" \
  --tmpfs /var/lib/postgresql/data \
  --env POSTGRES_DB="$db_name" \
  --env POSTGRES_USER="$db_admin" \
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
  if docker exec "$database" pg_isready --quiet --host 127.0.0.1 --username "$db_admin" --dbname "$db_name"; then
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

echo "-- app: create the two database roles"
# The file a maintainer runs once on a real database, read here from the checkout.
# The file reads the two passwords from the environment, never from its arguments.
docker exec --interactive --env DB_MIGRATION_PASSWORD="$db_owner_password" --env DB_PASSWORD="$db_password" \
  "$database" psql --quiet --set=ON_ERROR_STOP=1 --username "$db_admin" --dbname "$db_name" \
  --set=owner="$db_owner" --set=app="$db_app" \
  --file=- < app/database/roles.sql >/dev/null
# For one test: a member of the application role whose own default names a workspace.
docker exec "$database" psql --quiet --set=ON_ERROR_STOP=1 --username "$db_admin" --dbname "$db_name" --command "
  create role $db_defaulted login password '$db_password' in role $db_app;
  alter role $db_defaulted set app.workspace_id = '1';" >/dev/null

# A skipped, incomplete or risky test, or a warning, fails the run.
step "tests" \
  --env DB_HOST="$database" \
  --env DB_PORT=5432 \
  --env DB_DATABASE="$db_name" \
  --env DB_USERNAME="$db_app" \
  --env DB_PASSWORD="$db_password" \
  --env DB_MIGRATION_USERNAME="$db_owner" \
  --env DB_MIGRATION_PASSWORD="$db_owner_password" \
  --env DB_DEFAULTED_USERNAME="$db_defaulted" \
  "$check_image" vendor/bin/pest --colors=never \
  --fail-on-skipped --fail-on-incomplete --fail-on-risky --fail-on-warning

echo "-- app: build the production image"
created_images+=("$production_image")
docker build --quiet --label "$label" --build-context retrieval=packages/retrieval --tag "$production_image" app >/dev/null

echo "-- app: boot the production image"
# Its own empty database, so the entrypoint really migrates and caches from nothing.
docker exec "$database" psql --quiet --set=ON_ERROR_STOP=1 --username "$db_admin" --dbname "$db_name" \
  --command "create database $boot_db_name owner $db_owner" >/dev/null
docker exec "$database" psql --quiet --set=ON_ERROR_STOP=1 --username "$db_admin" --dbname "$boot_db_name" \
  --command "create extension vector" >/dev/null
created_containers+=("$booted")
docker run --detach --name "$booted" --label "$label" --network "$network" \
  --env APP_ENV=production \
  --env APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= \
  --env DB_HOST="$database" \
  --env DB_DATABASE="$boot_db_name" \
  --env DB_USERNAME="$db_app" \
  --env DB_PASSWORD="$db_password" \
  --env DB_MIGRATION_USERNAME="$db_owner" \
  --env DB_MIGRATION_PASSWORD="$db_owner_password" \
  --env MIGRATE_ON_START=1 \
  "$production_image" >/dev/null

# Waits for the booted container to answer both probes, or fails the run.
wait_until_it_answers() {
  booted_ok=0
  for _ in $(seq 1 "$WAIT_SECONDS"); do
    if answers_ok /readyz; then
      booted_ok=1
      break
    fi
    sleep 1
  done
  if [ "$booted_ok" -ne 1 ] || ! answers_ok /healthz; then
    echo "the production image did not answer 200 on /healthz and /readyz ($1)" >&2
    docker logs --tail 40 "$booted" >&2 || true
    exit 1
  fi
}

# It migrated as the owning role, and then let go of it: neither the cached configuration nor
# the environment of the server holds that role's password or its settings. What cannot be
# read is not taken for clean: only a count of exactly 0 over both files passes.
owning_role_is_dropped() {
  # shellcheck disable=SC2016
  # Each file is read once, into a variable, and a read that fails is an answer of its own.
  look='config="$(cat bootstrap/cache/config.php)" || { echo "cannot read the configuration cache"; exit 0; }; environment="$(tr "\0" "\n" < /proc/1/environ)" || { echo "cannot read the environment of the server"; exit 0; }; printf "%s\n%s\n" "$config" "$environment" | grep -c -e "$1" -e DB_MIGRATION_ || true'
  kept="$(docker exec "$booted" sh -c "$look" sh "$db_owner_password")"
  if [ "$kept" != "0" ]; then
    echo "the production image kept the owning role's credentials, or they could not be looked for ($1): ${kept:-no answer}" >&2
    exit 1
  fi
}

wait_until_it_answers "first start"
# The entrypoint cached the configuration and the routes, and ran the migrations.
docker exec "$booted" sh -c 'test -s bootstrap/cache/config.php && test -s bootstrap/cache/routes-v7.php'
migrations="$(docker exec "$database" psql --username "$db_admin" --dbname "$boot_db_name" \
  --tuples-only --no-align --command 'select count(*) from migrations')"
if [ "${migrations:-0}" -lt 1 ]; then
  echo "the production image ran no migration" >&2
  exit 1
fi
owning_role_is_dropped "first start"

# The same container again: it finds the cache of its first start, built without the owning
# role, and must still migrate as that role and then serve without it.
docker restart "$booted" >/dev/null
wait_until_it_answers "after a restart"
owning_role_is_dropped "after a restart"
echo "production image: migrated ($migrations), caches built, /healthz and /readyz answer 200, owning role dropped, also after a restart"

echo "-- app: boot the production image as a queue worker"
# The same image with another command, as the application's role only: a worker never migrates.
created_containers+=("$worker")
# With the stop grace the README gives a worker: longer than a job may run.
docker run --detach --name "$worker" --label "$label" --network "$network" --stop-timeout 90 \
  --env APP_ENV=production \
  --env APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= \
  --env DB_HOST="$database" \
  --env DB_DATABASE="$boot_db_name" \
  --env DB_USERNAME="$db_app" \
  --env DB_PASSWORD="$db_password" \
  "$production_image" php artisan queue:work --tries=3 >/dev/null

# One workspace with one member, written by the administrator: the app has no account yet to make them with.
docker exec "$database" psql --quiet --set=ON_ERROR_STOP=1 --username "$db_admin" --dbname "$boot_db_name" --command "
  insert into users (id, name, email, password) values (1, 'Check', 'check@example.test', 'not-a-hash');
  insert into workspaces (id, name) values (1, 'Check');
  insert into memberships (workspace_id, user_id, role) values (1, 1, 'owner');" >/dev/null

# Two jobs: one that carries the workspace, and one that carries none and so must read nothing.
docker exec "$booted" php artisan workspace:probe --workspace=1
docker exec "$booted" php artisan workspace:probe --workspace=1 --without-context

with_workspace="workspace probe: workspace=1 members=1 rows=1"
without_workspace="workspace probe: workspace=none members=0 rows=0"
worked=0
for _ in $(seq 1 "$WAIT_SECONDS"); do
  worker_log="$(docker logs "$worker" 2>&1 || true)"
  case "$worker_log" in
    *"$with_workspace"*"$without_workspace"*)
      worked=1
      break
      ;;
  esac
  sleep 1
done
if [ "$worked" -ne 1 ]; then
  echo "the queue worker did not run both jobs: one in its workspace, one reading nothing" >&2
  docker logs --tail 40 "$worker" >&2 || true
  exit 1
fi
# A job writes its log line before the worker takes it off the queue, so the queue is given time to empty.
queued=1
for _ in $(seq 1 "$WAIT_SECONDS"); do
  queued="$(docker exec "$database" psql --username "$db_admin" --dbname "$boot_db_name" \
    --tuples-only --no-align --command 'select count(*) from jobs')"
  if [ "${queued:-1}" -eq 0 ]; then
    break
  fi
  sleep 1
done
if [ "${queued:-1}" -ne 0 ]; then
  echo "the queue worker left $queued job(s) in the queue" >&2
  exit 1
fi
# The loop of a running worker keeps its heartbeat fresh, which is what the image's health check reads.
if ! docker exec "$worker" sh docker/healthcheck.sh; then
  echo "the health check of a running queue worker failed" >&2
  exit 1
fi
echo "queue worker: ran a job in its workspace, a job without one read no rows, health check passes"

# Opt-in: masking and reranking against the real bridge worker, which needs its model files (about 742 MiB).
# CHECK_BRIDGE_MODELS names a host folder, by its absolute path, to keep them in between runs;
# without it they go into a volume of this run, removed with it, as is the image if it was pulled.
if [ "${CHECK_BRIDGE:-0}" = "1" ]; then
  echo "-- app: the real bridge (CHECK_BRIDGE=1)"
  # The one pin, read from the stack's definition.
  bridge_image="$(sed -n 's/^ *image: \(ghcr\.io\/cristiangirlea\/php-python-ai-bridge-worker-onnx@sha256:[0-9a-f]\{64\}\).*/\1/p' compose.yaml | head -n 1)"
  if [ -z "$bridge_image" ]; then
    echo "compose.yaml names no pinned bridge image" >&2
    exit 1
  fi
  if [ -n "${CHECK_BRIDGE_MODELS:-}" ]; then
    models="$CHECK_BRIDGE_MODELS"
  else
    models="$run-models"
    created_volumes+=("$models")
    docker volume create --label "$label" "$models" >/dev/null
  fi
  # An image this run had to pull is this run's to remove; one that was here already stays.
  if ! docker image inspect "$bridge_image" >/dev/null 2>&1; then
    created_images+=("$bridge_image")
    docker pull --quiet "$bridge_image" >/dev/null
  fi
  bridge="$run-bridge"
  # Only ever used by the bridge of this run.
  bridge_token="check-only-bridge-token-$suffix-0123456789abcdef"

  fetch_started="$(date +%s)"
  docker run --rm --label "$label" --volume "$models:/cache" --read-only \
    --cap-drop ALL --security-opt no-new-privileges:true \
    --tmpfs /tmp:rw,noexec,nosuid,size=512m,uid=65532,gid=65532 \
    "$bridge_image" fetch >/dev/null
  echo "bridge models fetched in $(( $(date +%s) - fetch_started )) s"

  created_containers+=("$bridge")
  # As the stack runs it: read-only, no capabilities, its memory limit, on the run's network.
  docker run --detach --name "$bridge" --label "$label" --network "$network" \
    --env BRIDGE_TOKEN="$bridge_token" --env BRIDGE_TRUST_NETWORK=1 \
    --volume "$models:/cache:ro" --read-only --cap-drop ALL --security-opt no-new-privileges:true \
    --memory 2048m --pids-limit 128 \
    --tmpfs /tmp:rw,noexec,nosuid,size=64m,uid=65532,gid=65532 \
    "$bridge_image" >/dev/null

  ready_started="$(date +%s)"
  bridge_ready=0
  for _ in $(seq 1 300); do
    if docker exec "$bridge" python -c "import os, urllib.request as u; u.urlopen(u.Request('http://127.0.0.1:8090/readyz', headers={'Authorization': 'Bearer ' + os.environ['BRIDGE_TOKEN']}), timeout=4)" >/dev/null 2>&1; then
      bridge_ready=1
      break
    fi
    sleep 1
  done
  if [ "$bridge_ready" -ne 1 ]; then
    echo "the bridge did not become ready" >&2
    docker logs --tail 20 "$bridge" >&2 || true
    exit 1
  fi
  echo "bridge ready in $(( $(date +%s) - ready_started )) s"

  step "masking and reranking against the real bridge" \
    --env DB_HOST="$database" \
    --env DB_PORT=5432 \
    --env DB_DATABASE="$db_name" \
    --env DB_USERNAME="$db_app" \
    --env DB_PASSWORD="$db_password" \
    --env DB_MIGRATION_USERNAME="$db_owner" \
    --env DB_MIGRATION_PASSWORD="$db_owner_password" \
    --env BRIDGE_URL="http://$bridge:8090" \
    --env BRIDGE_TOKEN="$bridge_token" \
    --env BRIDGE_REQUEST_TIMEOUT_MS=10000 \
    --env MASK_MODEL_MANIFEST_DIR=/bridge-models/models \
    --volume "$models:/bridge-models:ro" \
    "$check_image" vendor/bin/pest --colors=never tests/Bridge \
    --fail-on-skipped --fail-on-incomplete --fail-on-risky --fail-on-warning
fi

if [ "${CHECK_ANALYST:-0}" = "1" ]; then
  echo "-- app: grouping through the real analyst (CHECK_ANALYST=1)"
  analyst_image="$run:analyst"
  analyst="$run-analyst"
  analyst_token="check-only-analyst-$suffix-0123456789abcdef"
  created_images+=("$analyst_image")
  docker build --quiet --label "$label" --build-context themes=packages/themes --tag "$analyst_image" analyst >/dev/null
  created_containers+=("$analyst")
  docker run --detach --name "$analyst" --label "$label" --network "$network" \
    --env ANALYST_TOKEN="$analyst_token" --read-only --cap-drop ALL --security-opt no-new-privileges:true \
    --memory 512m --pids-limit 128 --tmpfs /tmp:rw,noexec,nosuid,nodev,size=16m \
    "$analyst_image" >/dev/null
  ready_deadline=$((SECONDS + WAIT_SECONDS))
  until docker exec "$analyst" python -m analyst.healthcheck >/dev/null 2>&1; do
    if [ "$SECONDS" -ge "$ready_deadline" ]; then
      echo "the analyst did not become ready" >&2
      exit 1
    fi
    sleep 15
  done
  step "grouping against the real analyst" \
    --env DB_HOST="$database" --env DB_PORT=5432 --env DB_DATABASE="$db_name" \
    --env DB_USERNAME="$db_app" --env DB_PASSWORD="$db_password" \
    --env DB_MIGRATION_USERNAME="$db_owner" --env DB_MIGRATION_PASSWORD="$db_owner_password" \
    --env ANALYST_URL="http://$analyst:8080" --env ANALYST_TOKEN="$analyst_token" \
    "$check_image" vendor/bin/pest --colors=never tests/Analyst/ThemeTransportTest.php \
    --fail-on-skipped --fail-on-incomplete --fail-on-risky --fail-on-warning
fi

echo "-- app: passed"
