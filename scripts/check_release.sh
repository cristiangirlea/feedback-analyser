#!/usr/bin/env bash
# Starts the stack from a release bundle and images alone, in a folder outside the checkout: the
# guide's own steps, every service healthy, a first account, a sign-in through the proxy, one import
# up to its stored comments, and the labels of the images; then a changed digest must not start.
#   bash scripts/check_release.sh
#     builds the images and pushes them to a registry of its own on 127.0.0.1. Nothing is published.
#   bash scripts/check_release.sh <registry name> <version> <name=digest>...
#     takes images that are pushed already; the publish workflow does this before it gives them a tag.
# The model files are downloaded (742 MiB), so scripts/check.sh runs it only with CHECK_RELEASE=1.
# CHECK_REQUIRE_DOCKER=1 makes a missing docker a failure.
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."
checkout="$PWD"

# A value from the caller's environment would change what is proved.
# shellcheck disable=SC2046 # names, split on purpose
unset $(compgen -v COMPOSE_ || true) $(grep -o '\${[A-Z_]*' compose.yaml | tr -d '${' | sort -u)
export MSYS_NO_PATHCONV=1

if ! docker info >/dev/null 2>&1; then
  if [ "${CHECK_REQUIRE_DOCKER:-0}" = "1" ]; then
    echo "docker is not available and CHECK_REQUIRE_DOCKER=1" >&2
    exit 1
  fi
  echo "skipped: docker not found"
  exit 0
fi
PY=""
for candidate in python3 python; do
  if "$candidate" -c 'import sys; sys.exit(0 if sys.version_info >= (3, 10) else 1)' >/dev/null 2>&1; then
    PY="$candidate"
    break
  fi
done
[ -n "$PY" ] || { echo "no working Python 3.10 or newer found as python3 or python" >&2; exit 1; }

REGISTRY_IMAGE="registry@sha256:b16f50434f3fc0f545c4b340b166b0d80f229c027859729bff1407396d006586" # 3
BUILDER_IMAGE="moby/buildkit@sha256:806a47f64ca083ba5729962932a9a5221cce2caf09948e20e671161835091f0c" # v0.35.2
SERVICES="proxy tools web app worker scheduler db bridge analyst backup"

suffix="$(od -An -N6 -tx1 /dev/urandom | tr -d ' \n')"
project="fa-release-check-$suffix"
project_label="com.docker.compose.project=$project"
registry_name="$project-registry"
builder="$project-builder"
export COMPOSE_PROJECT_NAME="$project"
images=""

native() {
  if command -v cygpath >/dev/null 2>&1; then cygpath -m "$1"; else echo "$1"; fi
}
scratch="$(mktemp -d)"
case "$(native "$scratch")/" in
  "$(native "$checkout")"/*) echo "the scratch folder is inside the checkout" >&2; exit 1 ;;
esac

cleanup() {
  status=$?
  trap '' HUP INT TERM
  trap - EXIT
  set +e
  cd "$checkout"
  ids="$(docker ps -aq --filter "label=$project_label")"
  [ -z "$ids" ] || docker rm -f -v $ids >/dev/null 2>&1
  docker rm -f -v "$registry_name" >/dev/null 2>&1
  docker buildx rm "$builder" >/dev/null 2>&1
  ids="$(docker network ls -q --filter "label=$project_label")"
  [ -z "$ids" ] || docker network rm $ids >/dev/null 2>&1
  ids="$(docker volume ls -q --filter "label=$project_label")"
  [ -z "$ids" ] || docker volume rm -f $ids >/dev/null 2>&1
  for image in $images; do
    docker image rm -f "$image" >/dev/null 2>&1
  done
  rm -rf "$scratch"
  # Removal is not trusted: what is still there is reported.
  if ! left="$(docker ps -aq --filter "name=$project" && docker network ls -q --filter "label=$project_label" && docker volume ls -q --filter "name=$project")"; then
    left="what docker could not list"
  fi
  for image in $images; do
    if docker image inspect "$image" >/dev/null 2>&1; then left="$left $image"; fi
  done
  if docker buildx inspect "$builder" >/dev/null 2>&1; then left="$left $builder"; fi
  # It holds the generated settings.
  if [ -e "$scratch" ]; then left="$left $scratch"; fi
  if [ -n "$left" ]; then
    echo "clean-up of $project left behind: $(echo "$left" | tr '\n' ' ')" >&2
    [ "$status" -ne 0 ] || status=1
  fi
  exit "$status"
}
trap cleanup EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM

fail() {
  echo "$1" >&2
  if [ -d "$scratch/bundle" ]; then
    docker compose ps --all >&2 || true
    docker compose logs --no-color --tail 15 >&2 || true
  fi
  exit 1
}

if [ "$#" -eq 0 ]; then
  version="0.0.0-check.1"
  revision="$(git rev-parse HEAD)"
  port="$("$PY" deploy/stack_rules.py ports 1 | tr -d '\r')"
  registry="127.0.0.1:$port/feedback-analyser"
  echo "-- release: build the images and push them to a registry of this check"
  docker run --detach --name "$registry_name" --publish "127.0.0.1:$port:$port" --env "REGISTRY_HTTP_ADDR=:$port" "$REGISTRY_IMAGE" >/dev/null
  # In the registry's own network the builder knows it by the name the stack will pull from; the
  # engine that starts the stack never sees what this builder makes, so it can only pull it.
  docker buildx create --name "$builder" --driver docker-container --driver-opt "image=$BUILDER_IMAGE" \
    --driver-opt "network=container:$registry_name" >/dev/null
  digests="$(BUILDX_BUILDER="$builder" SOURCE="https://example.invalid/feedback-analyser" REVISION="$revision" VERSION="$version" \
    bash scripts/build_release.sh "$registry" "$(docker version --format '{{.Server.Os}}/{{.Server.Arch}}')" 2>"$scratch/build.log")" \
    || { tail -n 40 "$scratch/build.log" >&2; exit 1; }
else
  registry="$1"
  version="$2"
  shift 2
  revision="$(git rev-parse HEAD)"
  digests="$(printf '%s\n' "$@")"
fi
for pair in $digests; do
  reference="$registry/${pair%%=*}@${pair#*=}"
  if docker image inspect "$reference" >/dev/null 2>&1; then
    echo "$reference is already on this engine, so a pull would prove nothing" >&2
    exit 1
  fi
  images="$images $reference"
done

echo "-- release: make the bundle and unpack it outside the checkout"
# shellcheck disable=SC2086
archive="$("$PY" deploy/release_bundle.py --version "$version" --registry "$registry" --out "$(native "$scratch")" $digests | tr -d '\r')"
[ -n "$archive" ] || { echo "no bundle was made" >&2; exit 1; }
mkdir "$scratch/bundle"
tar -xzf "$scratch/feedback-analyser-$version.tar.gz" -C "$scratch/bundle" --strip-components 1

# Chosen with the checkout's helper; from here on only the bundle is used.
subnets="$(docker network inspect $(docker network ls -q) --format '{{range .IPAM.Config}}{{.Subnet}} {{end}}')"
free_range() { printf '%s\n' "$subnets" | "$PY" deploy/stack_rules.py subnet | tr -d '\r'; }
front="$(free_range)"
subnets="$subnets $front"
ports="$("$PY" deploy/stack_rules.py ports 2 | tr -d '\r')"
http_port="$(printf '%s\n' "$ports" | sed -n 1p)"
origin="http://localhost:$http_port"
# The other networks get ranges of their own too: a busy machine can run out of Docker's default ones.
{
  echo "networks:"
  for network in public data bridge_net analyst_net llm_net fetch; do
    range="$(free_range)"
    subnets="$subnets $range"
    echo "  $network: { ipam: { config: [ { subnet: $range } ] } }"
  done
} >"$scratch/ranges.yaml"
export COMPOSE_PATH_SEPARATOR="|" COMPOSE_FILE="compose.yaml|$(native "$scratch/ranges.yaml")"
cd "$scratch/bundle"

echo "-- release: start the stack with the guide's steps"
sh deploy/generate-secrets.sh >/dev/null
{
  echo "HTTP_PORT=$http_port"
  echo "HTTPS_PORT=$(printf '%s\n' "$ports" | sed -n 2p)"
  echo "SITE_ORIGIN=$origin"
  echo "FRONT_SUBNET=$front"
} >> .env
started="$SECONDS"
docker compose up -d --no-build --wait --wait-timeout 1200 >"$scratch/up.log" 2>&1 || { tail -n 25 "$scratch/up.log" >&2; fail "the stack did not start from the bundle"; }
echo "release: pulled, started and healthy after $((SECONDS - started))s"
for service in $SERVICES; do
  state="$(docker inspect --format '{{.State.Health.Status}}' "$(docker compose ps -q "$service")" 2>/dev/null || true)"
  [ "$state" = "healthy" ] || fail "$service is ${state:-not there}, not healthy"
done

echo "-- release: the images are the ones released, and nothing outside the bundle is mounted"
for image in $images; do
  labels="$(docker image inspect --format '{{index .Config.Labels "org.opencontainers.image.version"}} {{index .Config.Labels "org.opencontainers.image.revision"}}' "$image")" \
    || fail "$image was not pulled"
  [ "$labels" = "$version $revision" ] || fail "$image says it is '$labels', not '$version $revision'"
done
docker ps -aq --filter "label=$project_label" | xargs docker inspect --format '{{range .Mounts}}{{if eq .Type "bind"}}{{println .Source}}{{end}}{{end}}' \
  | tr -d '\r' | tr '\\' '/' | sort -u | sed '/^$/d' >"$scratch/mounts"
[ "$(wc -l <"$scratch/mounts" | tr -d ' ')" -ge 3 ] || fail "control: the stack mounts fewer files than it should"
# The engine can write the folder's path its own way, so its random last part is what counts.
if grep -v "/$(basename "$scratch")/bundle/" "$scratch/mounts" >&2; then
  fail "a container mounts a file from outside the bundle"
fi

http() {
  curl --silent --show-error --max-time 30 --resolve "localhost:$http_port:127.0.0.1" "$@"
}
# Writes the body to a file and prints the status; the token goes to curl in a file, never on a command line.
api() {
  http --output "$(native "$scratch/answer.json")" --write-out '%{http_code}' --header "@$(native "$scratch/auth.hdr")" --header 'Accept: application/json' "$@" || true
}
field() {
  "$PY" -c 'import json,sys
value = json.load(open(sys.argv[1], encoding="utf-8"))
for key in sys.argv[2].split("."):
    value = value[key]
print(value)' "$(native "$scratch/answer.json")" "$1" | tr -d '\r'
}
expect() {
  local wanted="$1" got
  shift
  got="$(api "$@")"
  [ "$got" = "$wanted" ] || fail "the API answered $got, not $wanted: $(head -c 300 "$scratch/answer.json")"
}

echo "-- release: a first account, a sign-in and an import"
: >"$scratch/auth.hdr"
json=(--header 'Content-Type: application/json')
expect 201 "$origin/api/v1/register" "${json[@]}" --data '{"name":"First","email":"first@example.invalid","password":"not-a-real-password-1","workspace_name":"First"}'
token="$(http --dump-header - --output /dev/null --request POST "$origin/session/login" --header "Origin: $origin" "${json[@]}" \
  --data '{"email":"first@example.invalid","password":"not-a-real-password-1"}' | tr -d '\r' | sed -n 's/^[Ss]et-[Cc]ookie: fa_session=\([^;]*\).*/\1/p' | head -n 1)"
[ -n "$token" ] || fail "sign-in through the proxy set no session cookie"
(umask 077; printf 'Authorization: Bearer %s\n' "$token" >"$scratch/auth.hdr")
expect 200 "$origin/api/v1/me"
workspace="$origin/api/v1/workspaces/$(field data.current_workspace_id)"
expect 201 "$workspace/sources" "${json[@]}" --data '{"name":"Release check"}'
printf 'comment\n"The parcel came late, write to jo@example.invalid"\nFriendly staff\n' >"$scratch/comments.csv"
expect 201 "$workspace/sources/$(field data.id)/imports" --form "file=@$(native "$scratch/comments.csv");type=text/csv"
expect 202 "$workspace/imports/$(field data.id)/start" "${json[@]}" --data '{"column_mapping":{"text":"comment"}}'
stored=0
for _ in $(seq 90); do
  expect 200 "$workspace/comments"
  stored="$(field meta.total)"
  if [ "$stored" = "2" ]; then break; fi
  sleep 2
done
[ "$stored" = "2" ] || fail "$stored of 2 comments were stored"
# The masking model of the bridge ran: the address is gone from the stored text.
grep -q 'The parcel came late' "$scratch/answer.json" || fail "the stored comment is not the imported one"
if grep -q 'jo@example.invalid' "$scratch/answer.json"; then fail "a comment was stored unmasked"; fi
echo "release: an account, a sign-in and two masked comments through the proxy"

echo "-- release: a bundle with a changed digest does not start"
web="$(printf '%s\n' "$digests" | sed -n 's/^web=sha256://p')"
changed="$(printf '%s' "$web" | tr '0-9a-f' '1-9a-f0')"
cp compose.yaml "$scratch/compose.good"
sed "s|/web@sha256:$web|/web@sha256:$changed|" "$scratch/compose.good" >compose.yaml
grep -q -F "/web@sha256:$changed" compose.yaml || fail "control: the bundle was not changed"
if docker compose up -d --no-build --no-deps web >"$scratch/altered.log" 2>&1; then
  fail "the stack started with a digest that was never pushed"
fi
grep -Eqi 'not found|manifest unknown|failed to resolve' "$scratch/altered.log" || fail "the changed bundle stopped for another reason: $(tail -n 3 "$scratch/altered.log")"
cp "$scratch/compose.good" compose.yaml
docker compose up -d --no-build --no-deps web >/dev/null 2>&1 || fail "control: the unchanged bundle does not start"

echo "-- release: passed"
