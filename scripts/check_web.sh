#!/usr/bin/env bash
# The web front end's checks, run in containers so the host needs only bash and docker:
# lint, type check, unit tests and the production build with no network; the production image
# built with environment files planted in its context, which must not reach it; the settings
# the server refuses to start with; then the end-to-end suite against the app's production image
# with its PostgreSQL and its queue worker, a stub bridge served from the app's check image, the
# web image, and a Playwright runner on the same private network, and once more with the API stopped.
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

POSTGRES_IMAGE="pgvector/pgvector@sha256:484e838076e04939d27d3e176e91c86eea96236126023be8d3059761122e579f" # 0.8.7-pg16
# The front proxy that turns the app's FastCGI into HTTP, pinned by digest.
NGINX_IMAGE="nginx@sha256:5616878291a2eed594aee8db4dade5878cf7edcb475e59193904b198d9b830de" # 1.29.8-alpine
WAIT_SECONDS="${CHECK_WEB_WAIT_SECONDS:-90}"
SEED_SECONDS="${CHECK_WEB_SEED_SECONDS:-120}"
started="$SECONDS"

suffix="$(od -An -N6 -tx1 /dev/urandom 2>/dev/null | tr -d ' \n' || true)"
if [ "${#suffix}" -ne 12 ]; then
  suffix="$(printf '%04x%04x%04x' "$RANDOM" "$RANDOM" "$RANDOM")"
fi
run="fa-web-check-$suffix"
label="feedback-analyser.check=$run"
check_image="$run:check"
web_image="$run:web"
e2e_image="$run:e2e"
app_image="$run:app"
bridge_image="$run:bridge"
network="$run-net"
database="$run-db"
app="$run-app"
app_bad="$run-app-bad"
worker="$run-worker"
bridge="$run-bridge"
manifests="$run-manifests"
front="$run-front"
web="$run-web"
web_down="$run-web-down"
refused="$run-refused"
runner="$run-e2e"
site_origin="http://localhost:3000"
# Set on the API to values other than its defaults, so a test can tell them from a fallback.
token_ttl_minutes=20160
# Not the default, so the tests see that a hold's deadline comes from this setting.
failed_upload_hours=30
list_page_size=2
# An address no part of the stack has; a test writes it into a forwarded header.
claimed_address="203.0.113.77"
scratch=""
db_password="check-only-not-a-secret"
db_name="feedback_web_test"
# The administrator only makes the two roles; the API migrates as the owner and serves as the other.
db_admin="check_admin"
db_owner="feedback_owner_test"
db_app="feedback_test"
db_owner_password="check-only-owner-not-a-secret"
# Visibly fake; the API and its worker make the dedup keys of the uploads with it.
dedup_key="check-only-not-a-secret-dedup-key-0123456789"
# The stub bridge's own fake token. It answers every job with a server error, so masking pauses,
# except one whose text holds the marker, which runs out of time; with no retries that holds the import.
# A text with the second marker runs out of time once and is masked after that, as after a resume;
# one with the third is masked at once, so a file's rows can be stored.
bridge_token="stub-bridge-token-not-a-secret-0123456789"
hold_marker="stub-hold-marker"
resume_marker="stub-resume-marker"
stored_marker="stub-stored-marker"
matched_question="$stored_marker private-ask-example Why did umbrella 53 leak?"
# Visibly fake; a browser test also keys its rate-limit fixture with it, as the API does.
app_key="base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA="
# The address's sign-in limit: the API is given it, and the fixture that sets the counter just below it.
auth_per_address=150

created_containers=()
created_networks=()
created_images=()
created_volumes=()

cleanup() {
  status=$?
  trap - EXIT INT TERM
  set +e

  for id in $(docker ps -aq --filter "label=$label" 2>/dev/null); do
    docker rm -f -v "$id" >/dev/null 2>&1
  done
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
  if [ -n "$scratch" ]; then
    rm -rf "$scratch"
  fi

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
  if ! volumes="$(docker volume ls -q --filter "label=$label" 2>&1)"; then
    left="$left volumes (could not be listed)"
  elif [ -n "$volumes" ]; then
    left="$left volumes: $(echo "$volumes" | tr '\n' ' ')"
  fi
  if ! images="$(docker images -q --filter "label=$label" 2>&1)"; then
    left="$left images (could not be listed)"
  elif [ -n "$images" ]; then
    left="$left images: $(echo "$images" | tr '\n' ' ')"
  fi

  if [ -n "$left" ]; then
    echo "clean-up of $run left behind:$left" >&2
    echo "remove them with: docker rm -f -v, docker network rm, docker volume rm, docker image rm (filter label=$label)" >&2
    if [ "$status" -eq 0 ]; then
      status=1
    fi
  fi
  exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

dump_logs() {
  for name in "$front" "$app" "$worker" "$bridge" "$web"; do
    echo "--- last log lines of $name" >&2
    docker logs --tail 30 "$name" >&2 2>&1 || true
  done
}

# Waits until a command run inside a container succeeds.
wait_for() {
  description="$1"
  shift
  for _ in $(seq 1 "$WAIT_SECONDS"); do
    if "$@" >/dev/null 2>&1; then
      return 0
    fi
    sleep 1
  done
  echo "$description did not become ready" >&2
  dump_logs
  return 1
}

echo "-- web: build the check image"
created_images+=("$check_image")
docker build --quiet --label "$label" --target check --tag "$check_image" web >/dev/null

# The dependencies are installed in the image; lint, types, unit tests and the build need no network.
# After the build, `npm start` is started once and must answer as the production entry does.
echo "-- web: lint, type check, unit tests, production build and npm start (no network)"
docker run --rm --label "$label" --network none --env NEXT_TELEMETRY_DISABLED=1 "$check_image" \
  sh -c 'npm run lint && npm run typecheck && npm run unit && npm run build && node entry/smoke.mjs'

echo "-- web: build the images"
created_images+=("$app_image" "$bridge_image" "$web_image" "$e2e_image")
docker build --quiet --label "$label" --build-context retrieval=packages/retrieval --tag "$app_image" app >/dev/null
docker build --quiet --label "$label" --build-context retrieval=packages/retrieval --target check --tag "$bridge_image" app >/dev/null
docker build --quiet --label "$label" --target e2e --tag "$e2e_image" web >/dev/null

# The production image is built from a copy of the context with environment files planted in it,
# one at the top and one under public/, as a checkout with local settings would have. The copy
# lives outside the repository and leaves out any such file the checkout really has.
echo "-- web: environment files in the build context do not reach the image"
scratch="$(mktemp -d)"
mkdir "$scratch/web"
tar -C web --exclude=./node_modules --exclude=./.next --exclude='.env*' -cf - . | tar -C "$scratch/web" -xf -
sentinel="planted-$suffix"
mkdir -p "$scratch/web/public"
printf 'PLANTED_VALUE=%s\n' "$sentinel" > "$scratch/web/.env.production"
printf 'PLANTED_VALUE=%s\n' "$sentinel" > "$scratch/web/public/.env.check"
context="$scratch/web"
if command -v cygpath >/dev/null 2>&1; then
  # Docker on Windows wants a Windows path.
  context="$(cygpath -m "$context")"
fi
docker build --quiet --label "$label" --tag "$web_image" "$context" >/dev/null
rm -rf "$scratch"
scratch=""
# The whole image is searched, as root so nothing is unreadable: for a file with such a name, and
# for the planted value in any file. A search that fails counts as a finding.
image_scan="$(cat <<'SCAN'
find / -xdev -name '.env*' -print || echo 'the search for environment files failed'
find / -xdev -type f -exec sh -c 'grep -l -e "$0" "$@"; [ "$?" -le 1 ] || echo "the search for the planted value failed"' "$1" {} + \
  || echo 'the search for the planted value failed'
SCAN
)"
planted="$(docker run --rm --label "$label" --network none --user 0 --entrypoint sh "$web_image" -c "$image_scan" scan "$sentinel")"
if [ -n "$planted" ]; then
  echo "the web image holds an environment file or its content, or could not be searched:" >&2
  echo "$planted" >&2
  exit 1
fi

# Starts the web image with the given settings and expects it to stop by itself, naming the setting.
expect_refused() {
  description="$1"
  setting="$2"
  shift 2
  created_containers+=("$refused")
  docker run --detach --name "$refused" --label "$label" --network none \
    --read-only --tmpfs /tmp --tmpfs /app/.next/cache:rw,uid=10001,gid=10001,mode=0700 \
    ${@+"$@"} "$web_image" >/dev/null
  state="true"
  for _ in $(seq 1 "$WAIT_SECONDS"); do
    state="$(docker inspect --format '{{.State.Running}}' "$refused")"
    if [ "$state" = "false" ]; then
      break
    fi
    sleep 1
  done
  code="$(docker inspect --format '{{.State.ExitCode}}' "$refused")"
  log="$(docker logs "$refused" 2>&1 || true)"
  docker rm -f -v "$refused" >/dev/null
  if [ "$state" != "false" ] || [ "$code" = "0" ] || ! printf '%s\n' "$log" | grep -q "$setting"; then
    echo "the web server did not refuse to start $description (running: $state, exit code: $code)" >&2
    printf '%s\n' "$log" | tail -n 20 >&2
    return 1
  fi
}

echo "-- web: the server refuses to start without its required settings"
expect_refused "without SITE_ORIGIN" "SITE_ORIGIN is not set"
expect_refused "with a SITE_ORIGIN that has no scheme" "SITE_ORIGIN" --env SITE_ORIGIN=feedback.example.invalid
expect_refused "with a SITE_ORIGIN that has a path" "SITE_ORIGIN must be written" --env "SITE_ORIGIN=$site_origin/"
expect_refused "with a TRUSTED_PROXY_HOPS that is no number" "TRUSTED_PROXY_HOPS" --env "SITE_ORIGIN=$site_origin" --env TRUSTED_PROXY_HOPS=one

echo "-- web: start the stack"
created_networks+=("$network")
docker network create --label "$label" "$network" >/dev/null

created_containers+=("$database")
docker run --detach --name "$database" --label "$label" --network "$network" \
  --tmpfs /var/lib/postgresql/data \
  --env POSTGRES_DB="$db_name" \
  --env POSTGRES_USER="$db_admin" \
  --env POSTGRES_PASSWORD="$db_password" \
  "$POSTGRES_IMAGE" >/dev/null
# Over TCP: the socket alone already answers during the image's set-up phase.
wait_for "the database" docker exec "$database" pg_isready --quiet --host 127.0.0.1 --username "$db_admin" --dbname "$db_name"
# The file a maintainer runs once on a real database; it reads the two passwords from the environment.
docker exec --interactive --env DB_MIGRATION_PASSWORD="$db_owner_password" --env DB_PASSWORD="$db_password" \
  "$database" psql --quiet --set=ON_ERROR_STOP=1 --username "$db_admin" --dbname "$db_name" \
  --set=owner="$db_owner" --set=app="$db_app" \
  --file=- < app/database/roles.sql >/dev/null

# Registration stays closed: the first account is the installation's first person, as in production.
# The sign-in limit for the address is raised, since every browser here comes from one address; the
# test of an address at its limit sets that counter one below it through the database. The
# limit for email and address is raised too, since invited registrations carry no email and share
# one count. The per-email limit stays at its default and one test runs into it. The life of a
# sign-in token and the size of a list page differ from the defaults: one test reads the first from
# the cookie, others need more memberships than one page holds.
# The API's container; the arguments before the image add to its settings.
run_app() {
  name="$1"
  shift
  created_containers+=("$name")
  docker run --detach --name "$name" --label "$label" --network "$network"   --env APP_ENV=production \
  --env APP_KEY="$app_key" \
  --env DB_HOST="$database" \
  --env DB_DATABASE="$db_name" \
  --env DB_USERNAME="$db_app" \
  --env DB_MIGRATION_USERNAME="$db_owner" \
  --env DB_MIGRATION_PASSWORD="$db_owner_password" \
  --env DB_PASSWORD="$db_password" \
  --env LIMIT_AUTH_PER_ADDRESS="$auth_per_address" --env LIMIT_AUTH_PER_EMAIL_AND_ADDRESS=60 \
  --env TOKEN_SIGN_IN_TTL_MINUTES="$token_ttl_minutes" \
  --env LIST_DEFAULT_PAGE_SIZE="$list_page_size" --env LIST_MAX_PAGE_SIZE=50 \
  --env LIMIT_API_FAILED_AUTH_PER_ADDRESS=10000 \
  --env IMPORT_DEDUP_KEY="$dedup_key" \
  --env IMPORT_FAILED_UPLOAD_HOURS="$failed_upload_hours" \
  --env BRIDGE_URL="http://$bridge:8090" \
  --env BRIDGE_TOKEN="$bridge_token" \
  --env MIGRATE_ON_START=1 \
  "$@" \
  "$app_image" >/dev/null
}
run_app "$app" --volume /srv/app/storage/app/uploads

# The app speaks FastCGI; this front proxy gives the web server the HTTP address it expects.
# It lets through the largest file the API takes, with the form around it, as a deployment's proxy must.
nginx_conf="server { listen 8080; client_max_body_size 21m; location / { include fastcgi_params; fastcgi_pass $app:9000; fastcgi_param SCRIPT_FILENAME /srv/app/public/index.php; fastcgi_param SCRIPT_NAME /index.php; } }"
created_containers+=("$front")
docker run --detach --name "$front" --label "$label" --network "$network" \
  --env NGINX_CONF="$nginx_conf" \
  --entrypoint sh "$NGINX_IMAGE" \
  -c 'printf "%s\n" "$NGINX_CONF" > /etc/nginx/conf.d/default.conf && exec nginx -g "daemon off;"' >/dev/null
wait_for "the API" sh -c "docker exec '$front' wget -qO- http://127.0.0.1:8080/readyz | grep -q '\"status\":\"ok\"'"

# The stub bridge, and the fake model manifests it writes into a volume the worker reads.
created_volumes+=("$manifests")
docker volume create --label "$label" "$manifests" >/dev/null
created_containers+=("$bridge")
docker run --detach --name "$bridge" --label "$label" --network "$network" \
  --volume "$manifests:/srv/manifests" \
  --env STUB_BRIDGE_STATE=/tmp/stub-bridge-state \
  --env HOLD_MARKER="$hold_marker" \
  --env RESUME_MARKER="$resume_marker" \
  --env STORED_MARKER="$stored_marker" \
  "$bridge_image" \
  sh -c 'php tests/Support/stub_bridge_stack.php /tmp/stub-bridge-state /srv/manifests error "$HOLD_MARKER" timed_out "$RESUME_MARKER" timed_out_once "$STORED_MARKER" ok && exec php -S 0.0.0.0:8090 tests/Support/stub_bridge_server.php' >/dev/null
wait_for "the stub bridge" docker exec "$bridge" php -r 'exit(@fsockopen("127.0.0.1", 8090) === false ? 1 : 0);'

# The queue worker reads the uploads: the same image, started once the API has migrated, as the
# application role only, with the API's upload volume, so both see the same private disk. It masks
# through the stub bridge with no retries, so the one row that runs out of time holds its import.
created_containers+=("$worker")
docker run --detach --name "$worker" --label "$label" --network "$network" --stop-timeout 90 \
  --env APP_ENV=production \
  --env APP_KEY="$app_key" \
  --env DB_HOST="$database" \
  --env DB_DATABASE="$db_name" \
  --env DB_USERNAME="$db_app" \
  --env DB_PASSWORD="$db_password" \
  --env IMPORT_DEDUP_KEY="$dedup_key" \
  --env IMPORT_FAILED_UPLOAD_HOURS="$failed_upload_hours" \
  --env BRIDGE_URL="http://$bridge:8090" \
  --env BRIDGE_TOKEN="$bridge_token" \
  --env MASK_MODEL_MANIFEST_DIR=/srv/manifests \
  --env MASK_RETRIES=0 \
  --volumes-from "$app" \
  --volume "$manifests:/srv/manifests:ro" \
  "$app_image" php artisan queue:work --tries=3 --sleep=1 >/dev/null
wait_for "the queue worker" docker exec "$worker" test -f /tmp/feedback-worker-heartbeat

# Read-only root, a tmpfs for the cache the server writes, no capabilities.
run_web() {
  name="$1"
  api_url="$2"
  origin="$3"
  created_containers+=("$name")
  docker run --detach --name "$name" --label "$label" --network "$network" \
    --read-only --tmpfs /tmp --tmpfs /app/.next/cache:rw,uid=10001,gid=10001,mode=0700 \
    --cap-drop ALL --security-opt no-new-privileges \
    --env API_INTERNAL_URL="$api_url" \
    --env SITE_ORIGIN="$origin" \
    "$web_image" >/dev/null
  wait_for "the web server $name" docker exec "$name" wget -qO /dev/null http://127.0.0.1:3000/login
}
run_web "$web" "http://$front:8080" "$site_origin"
# No proxy is trusted, so the API counts the site's requests under the site's own address.
web_address="$(docker inspect --format "{{(index .NetworkSettings.Networks \"$network\").IPAddress}}" "$web")"
# A second server whose API address refuses connections, for the unreachable states; to the
# browser it is also another origin.
run_web "$web_down" "http://127.0.0.1:9" "http://$web_down:3000"

# The runner shares the web server's network stack: the browser then reaches the site as
# localhost, which browsers treat as secure, so the Secure cookie behaves as it does in production.
# It stays up between the two runs, so the second finds the browser the first left signed in.
created_containers+=("$runner")
docker run --detach --name "$runner" --label "$label" --network "container:$web" --ipc=host --init \
  --env WEB_ORIGIN="$site_origin" \
  --env THEME_FIXTURE_ORIGIN="http://$app:8091" \
  --env API_ORIGIN="http://$front:8080" \
  --env UNREACHABLE_WEB_ORIGIN="http://$web_down:3000" \
  --env TOKEN_TTL_MINUTES="$token_ttl_minutes" \
  --env FAILED_UPLOAD_HOURS="$failed_upload_hours" \
  --env LIST_PAGE_SIZE="$list_page_size" \
  --env CLAIMED_ADDRESS="$claimed_address" \
  --env HOLD_MARKER="$hold_marker" \
  --env RESUME_MARKER="$resume_marker" \
  --env STORED_MARKER="$stored_marker" \
  --env MATCHED_QUESTION="$matched_question" \
  --env ADDRESS_SIGN_IN_LIMIT="$auth_per_address" \
  --env SITE_ADDRESS_AT_API="$web_address" \
  --env RATE_LIMIT_SECRET="$app_key" \
  --env FIXTURE_DB_HOST="$database" --env FIXTURE_DB_NAME="$db_name" \
  --env FIXTURE_DB_USER="$db_app" --env FIXTURE_DB_PASSWORD="$db_password" \
  "$e2e_image" sleep infinity >/dev/null

e2e_started="$SECONDS"
# The comment tests seed exact text and spans, so their assertions are fixed.
# A set-up run makes a workspace with two sources; the app's own models then store synthetic,
# already-masked comments there, run inside the app's production image as the application's role.
echo "-- web: a workspace with stored comments"
docker exec "$runner" npx playwright test --project=comments-setup || {
  echo "the set-up for the comment pages failed" >&2
  dump_logs
  exit 1
}
seed_args="$(docker exec "$runner" node -e 'const s = require("/tmp/fa-e2e-comments.json"); process.stdout.write([s.person.own.id, ...s.sources].join(" "))')"
bulk_args="$(docker exec "$runner" node -e 'const s = require("/tmp/fa-e2e-comments.json"); process.stdout.write([s.bulk.workspace, s.bulk.source].join(" "))')"
for ids in "$seed_args" "$bulk_args"; do
  case "$ids" in
    *[!0-9\ ]* | "") echo "the set-up for the comment pages wrote no usable ids" >&2; exit 1 ;;
  esac
done
# Each seed run has a wall-clock bound: a database that stops answering mid-insert would otherwise hang it.
seed() {
  status=0
  timeout --kill-after=5 "$SEED_SECONDS" docker exec --interactive "$app" php -- "$@" < app/tests/E2e/seed_comments.php || status=$?
  if [ "$status" -eq 124 ] || [ "$status" -eq 137 ]; then
    echo "storing the comments for the comment pages took more than ${SEED_SECONDS}s" >&2
  fi
  return "$status"
}
# shellcheck disable=SC2086 # the ids, split on purpose
{ seed $seed_args && seed bulk $bulk_args; } || {
  echo "the comments for the comment pages could not be stored" >&2
  dump_logs
  exit 1
}

echo "-- web: themes for the stored comments"
# One comment gets the vector the stub bridge gives this question, so the search finds it.
# shellcheck disable=SC2016 # for PHP
matched_vector="$(docker exec "$bridge" php -r 'require "vendor/autoload.php"; echo "[", implode(",", Tests\Support\StubBridge::vectorOf($argv[1])), "]";' "$matched_question")"
for ids in "$seed_args" "$bulk_args"; do
  timeout --kill-after=5 "$SEED_SECONDS" docker exec --interactive "$app" php -- "${ids%% *}" "$matched_vector" < web/e2e/seed_themes.php || {
    echo "the themes for workspace ${ids%% *} could not be stored" >&2
    dump_logs
    exit 1
  }
done

# The app adds members between a browser's read and its post, only in the seeded workspace.
docker exec -i "$app" sh -c 'cat > /tmp/fa-join-theme.php' < app/tests/E2e/join_theme.php
docker exec --detach --env FIXTURE_WORKSPACE="${seed_args%% *}" "$app" php -S 0.0.0.0:8091 -t public /tmp/fa-join-theme.php
wait_for "the theme fixture" docker exec "$app" php -r 'exit(@fsockopen("127.0.0.1", 8091) === false ? 1 : 0);'

echo "-- web: end-to-end tests"
docker exec "$runner" npx playwright test --project=chromium || {
  echo "the end-to-end tests failed" >&2
  dump_logs
  exit 1
}

# The front proxy logs the X-Forwarded-For of each request as its last field. This server's calls
# (their user agent is "node") must all carry the address the browser connected from, which is
# the loopback address here, and never the one a test wrote into its own header.
echo "-- web: the API is told the address of the connection"
api_log="$(docker logs "$front" 2>&1)"
from_web="$(printf '%s\n' "$api_log" | grep '"node" "[^"]*"$' || true)"
if [ -z "$from_web" ]; then
  echo "the front proxy logged no request from the web server" >&2
  exit 1
fi
if unexpected="$(printf '%s\n' "$from_web" | grep -Ev '"node" "(127\.0\.0\.1|::1)"$')"; then
  echo "requests from the web server without the connection's address in X-Forwarded-For:" >&2
  printf '%s\n' "$unexpected" | head -n 5 >&2
  exit 1
fi
if printf '%s\n' "$api_log" | grep -q "$claimed_address"; then
  echo "an address written by the client reached the API" >&2
  exit 1
fi

# The same API with a search setting it cannot run with; the front proxy reaches it under the first one's name.
echo "-- web: end-to-end tests with an invalid search setting"
docker network disconnect "$network" "$app"
run_app "$app_bad" --volumes-from "$app" --network-alias "$app" --env RETRIEVAL_TIMEOUT_MS=0
docker exec "$front" nginx -s reload >/dev/null
wait_for "the API with an invalid search setting" sh -c "docker exec '$front' wget -qO- http://127.0.0.1:8080/readyz | grep -q '\"status\":\"ok\"'"
docker exec "$runner" npx playwright test --project=search-setting || {
  echo "the end-to-end tests with an invalid search setting failed" >&2
  docker logs --tail 30 "$app_bad" >&2 2>&1 || true
  dump_logs
  exit 1
}

echo "-- web: end-to-end tests with the API stopped"
docker stop "$front" >/dev/null
docker exec "$runner" npx playwright test --project=api-stopped || {
  echo "the end-to-end tests with the API stopped failed" >&2
  dump_logs
  exit 1
}

echo "web: end-to-end tests took $((SECONDS - e2e_started))s, the whole web step $((SECONDS - started))s"
echo "-- web: passed"
