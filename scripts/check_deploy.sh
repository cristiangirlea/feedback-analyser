#!/usr/bin/env bash
# The Compose stack's checks, run in a project of their own so no stack a person runs is touched:
# the Compose files keep the stack's rules; the placeholder and token guards refuse; the stack
# starts and is healthy; the API's FastCGI listener is on no network; a first account registers and
# signs in through the proxy; forwarded headers a client writes are overwritten; the API counts
# requests by the browser's address; an upload is read by the worker from the volume app, worker
# and scheduler share, also after a restart; the proxy takes a 20 MiB upload and stops a larger
# body; a burst at one token gets exactly its limit through; the database logs no row; no log holds
# a searched word; and a backup restores into a new
# database volume (a truncated dump is refused and changes nothing), where the catalogue is the
# source's, every table has as many rows as in the dump, a paused investigation finishes from its restored
# checkpoints and the account signs in again. The bridge and its model fetch are not started: they
# download the model files, which is too much for every run. The `llm` profile's configuration is
# validated every run; its model server is started only with CHECK_LLM=1 (after the steps above) or
# CHECK_LLM=only (that step alone), because it downloads the model: it fetches and verifies the file,
# starts the server, shows the calling services pick it up, and sends one structured chat request
# from a container on the calling network (refused without the key, answered with it); it also
# shows that fetches leave nothing behind when they fail or are stopped and do not trip over each other.
# Called by scripts/check.sh. CHECK_REQUIRE_DOCKER=1 makes a missing docker a failure.
# CHECK_DEPLOY_DEADLINE_SECONDS bounds the whole script, and every call has a timeout of its own.
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

# The run's settings are its own: a model server named in the caller's environment would change what is proved.
unset LLM_BASE_URL LLM_API_KEY LLM_THREADS LLM_CONTEXT
# A profile named in the caller's environment would start the model server with the ordinary stack.
unset COMPOSE_PROFILES

if ! docker info >/dev/null 2>&1; then
  if [ "${CHECK_REQUIRE_DOCKER:-0}" = "1" ]; then
    echo "docker is not available and CHECK_REQUIRE_DOCKER=1" >&2
    exit 1
  fi
  echo "skipped: docker not found"
  exit 0
fi
if ! docker compose version >/dev/null 2>&1; then
  echo "docker compose is not available" >&2
  exit 1
fi
for tool in curl timeout; do
  if ! command -v "$tool" >/dev/null 2>&1; then
    echo "$tool is not available" >&2
    exit 1
  fi
done

PY=""
for candidate in python3 python; do
  if "$candidate" -c 'import sys; sys.exit(0 if sys.version_info >= (3, 10) else 1)' >/dev/null 2>&1; then
    PY="$candidate"
    break
  fi
done
if [ -z "$PY" ]; then
  echo "no working Python 3.10 or newer found as python3 or python" >&2
  exit 1
fi

# Git Bash would rewrite the container paths below into Windows paths.
export MSYS_NO_PATHCONV=1

case "${CHECK_LLM:-0}" in
  0 | 1 | only) ;;
  *)
    echo "CHECK_LLM must be 0, 1 or only" >&2
    exit 1
    ;;
esac
WAIT_SECONDS="${CHECK_DEPLOY_WAIT_SECONDS:-240}"
# The model step downloads the model, so it gets time of its own.
if [ "${CHECK_LLM:-0}" = "0" ]; then
  DEADLINE_SECONDS="${CHECK_DEPLOY_DEADLINE_SECONDS:-540}"
else
  DEADLINE_SECONDS="${CHECK_DEPLOY_DEADLINE_SECONDS:-1800}"
fi
started="$SECONDS"
end=$((started + DEADLINE_SECONDS))

# Seconds a call may take: its own cap, or what is left of the whole script's time.
budget() {
  local left=$((end - SECONDS))
  if [ "$left" -le 0 ]; then
    echo "the deploy check passed its deadline of ${DEADLINE_SECONDS}s" >&2
    exit 124
  fi
  if [ "$left" -lt "$1" ]; then
    echo "$left"
  else
    echo "$1"
  fi
}
# Runs a command for at most cap seconds, and kills it a few seconds later if it ignores that.
bounded() {
  local cap="$1"
  shift
  timeout --kill-after=5 "$(budget "$cap")" "$@"
}

# A random suffix per run, so two checks on one machine never share a name.
suffix="$(od -An -N6 -tx1 /dev/urandom 2>/dev/null | tr -d ' \n' || true)"
if [ "${#suffix}" -ne 12 ]; then
  suffix="$(printf '%04x%04x%04x' "$RANDOM" "$RANDOM" "$RANDOM")"
fi
project="fa-deploy-check-$suffix"
# Everything this run creates carries this label or Compose's own project label.
label="feedback-analyser.check=$project"
project_label="com.docker.compose.project=$project"
export IMAGE_PREFIX="$project"
client_a="$project-client-a"
client_b="$project-client-b"
header_network="$project-headers"
header_echo="$project-header-echo"
header_proxy="$project-header-proxy"
header_client="$project-header-client"
llm_client="$project-llm-client"

scratch="$(mktemp -d)"
settings="$scratch/stack.vars"
template_copy="$scratch/template.vars"
# The Docker client is a native program: on Windows it needs the paths as Windows writes them.
native() {
  if command -v cygpath >/dev/null 2>&1; then
    cygpath -m "$1"
  else
    echo "$1"
  fi
}
settings_native="$(native "$settings")"
template_native="$(native "$template_copy")"

watchdog=""
cleanup() {
  status=$?
  # A second signal, or one from the deadline, must not cut the removal short.
  trap '' HUP INT TERM
  trap - EXIT
  set +e
  if [ -n "$watchdog" ]; then
    kill "$watchdog" >/dev/null 2>&1
  fi

  timeout -k 5 60 docker rm -f -v "$client_a" "$client_b" "$header_echo" "$header_proxy" "$header_client" "$llm_client" >/dev/null 2>&1
  # The project's containers, networks and volumes, by Compose's own label, even if its client was killed.
  timeout -k 5 120 docker compose --project-name "$project" --env-file "$settings_native" -f compose.yaml --profile llm \
    down --volumes --remove-orphans --timeout 5 >/dev/null 2>&1
  for id in $(timeout -k 5 30 docker ps -aq --filter "label=$project_label" --filter "label=$label" 2>/dev/null) \
    $(timeout -k 5 30 docker ps -aq --filter "label=$project_label" 2>/dev/null) \
    $(timeout -k 5 30 docker ps -aq --filter "label=$label" 2>/dev/null); do
    timeout -k 5 60 docker rm -f -v "$id" >/dev/null 2>&1
  done
  for id in $(timeout -k 5 30 docker network ls -q --filter "label=$project_label" 2>/dev/null) \
    $(timeout -k 5 30 docker network ls -q --filter "name=$header_network" 2>/dev/null); do
    timeout -k 5 60 docker network rm "$id" >/dev/null 2>&1
  done
  for id in $(timeout -k 5 30 docker volume ls -q --filter "label=$project_label" 2>/dev/null); do
    timeout -k 5 60 docker volume rm -f "$id" >/dev/null 2>&1
  done
  for service in app web proxy analyst backup; do
    timeout -k 5 60 docker image rm -f "$IMAGE_PREFIX/$service:local" >/dev/null 2>&1
  done
  rm -rf "$scratch"

  # Removal is not trusted: what still carries the project's label or the check's own is looked up and reported.
  survivors() {
    timeout -k 5 30 docker "$@" --filter "label=$project_label" && timeout -k 5 30 docker "$@" --filter "label=$label"
  }
  left=""
  if ! containers="$(survivors ps -aq 2>&1)"; then
    left="$left containers (could not be listed)"
  elif [ -n "$containers" ]; then
    left="$left containers: $(echo "$containers" | tr '\n' ' ')"
  fi
  if ! networks="$(survivors network ls -q 2>&1)"; then
    left="$left networks (could not be listed)"
  elif [ -n "$networks" ]; then
    left="$left networks: $(echo "$networks" | tr '\n' ' ')"
  fi
  if ! volumes="$(survivors volume ls -q 2>&1)"; then
    left="$left volumes (could not be listed)"
  elif [ -n "$volumes" ]; then
    left="$left volumes: $(echo "$volumes" | tr '\n' ' ')"
  fi
  if ! images="$(timeout -k 5 30 docker images -q --filter "reference=$IMAGE_PREFIX/*" 2>&1)"; then
    left="$left images (could not be listed)"
  elif [ -n "$images" ]; then
    left="$left images: $(echo "$images" | tr '\n' ' ')"
  fi

  if [ -n "$left" ]; then
    echo "clean-up of $project left behind:$left" >&2
    echo "remove them with: docker rm -f -v, docker network rm, docker volume rm, docker image rm (label $project_label)" >&2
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

# The deadline: a backstop for anything a call's own timeout does not reach.
(
  while [ "$SECONDS" -lt "$end" ]; do
    sleep 1
  done
  kill -TERM "$$" >/dev/null 2>&1
) &
watchdog=$!

# Every compose call is bounded: cap (seconds) is set per call, 120 by default.
compose() {
  bounded "${cap:-120}" docker compose --project-name "$project" --env-file "$settings_native" -f compose.yaml "$@"
}

dump_logs() {
  cap=60 compose logs --no-color --tail 25 >&2 || true
}

fail() {
  echo "$1" >&2
  if [ -s "$scratch/compose.log" ]; then
    tail -n 25 "$scratch/compose.log" >&2
  fi
  dump_logs
  exit 1
}

echo "-- deploy: settings for this run"
# A subnet no Docker network uses and two free ports, so the run never meets a stack that is running.
used_subnets="$(bounded 30 docker network inspect $(bounded 30 docker network ls -q) --format '{{range .IPAM.Config}}{{.Subnet}} {{end}}' 2>/dev/null || true)"
subnet="$(printf '%s\n' "$used_subnets" | "$PY" deploy/stack_rules.py subnet)"
ports="$("$PY" deploy/stack_rules.py ports 2)"
http_port="$(printf '%s\n' "$ports" | sed -n 1p)"
https_port="$(printf '%s\n' "$ports" | sed -n 2p)"
origin="http://localhost:$http_port"
sh deploy/generate-secrets.sh "$settings" >/dev/null
# Later lines win. Registration is open so the check can make the first account.
{
  echo "REGISTRATION_OPEN=true"
  echo "HTTP_PORT=$http_port"
  echo "HTTPS_PORT=$https_port"
  echo "SITE_ORIGIN=$origin"
  echo "FRONT_SUBNET=$subnet"
  echo "IMAGE_PREFIX=$IMAGE_PREFIX"
} >> "$settings"
cp .env.example "$template_copy"

echo "-- deploy: the Compose files"
if [ -f .env.dev.example ]; then
  "$PY" deploy/stack_rules.py variables compose.yaml compose.dev.yaml -- .env.example .env.dev.example
else
  echo "note: .env.dev.example is not in the tree, so the development override's own settings are not checked"
  "$PY" deploy/stack_rules.py variables compose.yaml -- .env.example
fi
cap=30 compose config -q
cap=30 compose -f compose.dev.yaml config -q
cap=30 compose config --format json | "$PY" deploy/stack_rules.py rules --production
# The model server's profile is held to the same rules, and to its own: its services and network.
cap=30 compose --profile llm config -q
cap=30 compose --profile llm config --format json | "$PY" deploy/stack_rules.py rules --production
cap=30 compose -f compose.dev.yaml config --format json | "$PY" deploy/stack_rules.py rules
# The development stack has a project of its own, so it cannot replace or reuse a production one.
prod_name="$(bounded 30 docker compose --env-file "$settings_native" -f compose.yaml config --format json | "$PY" -c 'import json,sys; print(json.load(sys.stdin)["name"])')"
dev_name="$(bounded 30 docker compose --env-file "$settings_native" -f compose.yaml -f compose.dev.yaml config --format json | "$PY" -c 'import json,sys; print(json.load(sys.stdin)["name"])')"
if [ "$prod_name" = "$dev_name" ] || [ -z "$dev_name" ]; then
  fail "the development stack shares its project name with the production stack ($prod_name, $dev_name)"
fi

exec_in() {
  local service="$1"
  shift
  bounded 30 docker exec "$(compose --profile llm ps -q "$service")" "$@"
}

now() {
  "$PY" -c 'import time; print(f"{time.time():.3f}")'
}
seconds_since() {
  "$PY" -c 'import sys; print(f"{float(sys.argv[2]) - float(sys.argv[1]):{sys.argv[3]}}")' "$1" "$(now)" "$2"
}
# The model server a service's own start-up chooses, read by running its real command with the final
# exec swapped for an echo, on the networks the service is on. (php-fpm rewrites its own environment,
# so the running process cannot be read back.)
llm_url_of() {
  local script
  script="$(compose --profile llm config --format json | "$PY" -c 'import json, sys
words = json.load(sys.stdin)["services"][sys.argv[1]]
words = words.get("entrypoint") or words.get("command")
lines = words[-1].replace("$$", "$").splitlines()
text = "\n".join("echo \"LLM_BASE_URL=$LLM_BASE_URL\"" if line.startswith("exec ") else line for line in lines)
sys.stdout.buffer.write(text.encode())' "$1")"
  compose --profile llm run --rm --no-deps -T --entrypoint sh "$1" -c "$script" 2>/dev/null | tr -d '\r' | tail -n 1
}
# Waits until app and worker run on settings that hold this model server: the framework caches them
# as it starts, and a service that is still starting has an older cache or none.
await_cached_llm_url() {
  local service found deadline=$((SECONDS + WAIT_SECONDS))
  for service in app worker; do
    while :; do
      # shellcheck disable=SC2016 # for PHP
      found="$(exec_in "$service" php -r '$config = @include "bootstrap/cache/config.php"; echo $config["ai"]["providers"]["openai-compatible"]["url"] ?? "";' 2>/dev/null | tr -d '\r' || true)"
      if [ "$found" = "$1" ]; then break; fi
      if [ "$SECONDS" -ge "$deadline" ]; then fail "$service runs on settings with the model server '$found', not '$1'"; fi
      sleep 1
    done
  done
}
# The ids of the containers of the services given.
ids_of() {
  local service
  for service in "$@"; do
    compose --profile llm ps -q "$service"
  done | tr '\n' ' '
}
# What the model volume holds, on one line.
models_listing() {
  cap=60 compose --profile llm run --rm --no-deps -T --entrypoint ls llm-model -A /models | tr -d '\r' | LC_ALL=C sort | tr '\n' ' '
}
# Starts a fetch in the background, waits until its temporary file has bytes, then stops it the way given.
interrupted_fetch() {
  local how="$1" name size="" n=0
  name="$(cap=60 compose --profile llm run -d --no-deps llm-model | tail -n 1 | tr -d '\r')"
  while [ "$n" -lt 90 ]; do
    size="$(bounded 20 docker exec "$name" sh -c 'cat /models/.fetch.?????? 2>/dev/null | wc -c' | tr -d '\r ' || true)"
    [ "${size:-0}" -gt 1000000 ] && break
    n=$((n + 1))
    sleep 1
  done
  [ "${size:-0}" -gt 1000000 ] || fail "the model fetch wrote nothing to interrupt"
  if [ "$how" = "term" ]; then
    bounded 60 docker stop --time 30 "$name" >/dev/null
  else
    bounded 60 docker kill "$name" >/dev/null
  fi
  bounded 60 docker rm -f -v "$name" >/dev/null
}
# The status a caller gets for a path of the model server, using the key it holds.
status_from_analyst() {
  exec_in analyst python -c 'import os, sys, urllib.request as request, urllib.error as error
asked = request.Request("http://llm:8080" + sys.argv[1], headers={"Authorization": "Bearer " + os.environ["LLM_API_KEY"]})
try:
    print(request.urlopen(asked, timeout=10).status)
except error.HTTPError as refused:
    print(refused.code)' "$1" | tr -d '\r'
}
# One chat request from a container on the calling network, with the key or without it: the answer is
# written to the file given and its HTTP status is printed.
llm_chat() {
  local with_key="$1" out="$2" raw
  local -a mount=() header=()
  if [ "$with_key" = "key" ]; then
    mount=(--volume "$(native "$scratch")/llm-auth.hdr:/llm-auth.hdr:ro")
    header=(--header @/llm-auth.hdr)
  fi
  raw="$(bounded 200 docker run --rm -i --name "$llm_client" --label "$label" --network "${project}_llm_net" \
    --cap-drop ALL --security-opt no-new-privileges --read-only --memory 64m --pids-limit 16 ${mount[@]+"${mount[@]}"} \
    --entrypoint curl "$llm_image" --silent --show-error --max-time 180 --header 'Content-Type: application/json' \
    ${header[@]+"${header[@]}"} --data-binary @- --output - --write-out '\n%{http_code}' \
    http://llm:8080/v1/chat/completions <"$scratch/llm-request.json" 2>"$scratch/llm.log")" \
    || fail "the chat request failed: $(tail -n 3 "$scratch/llm.log")"
  printf '%s' "${raw%$'\n'*}" >"$out"
  printf '%s' "${raw##*$'\n'}"
}

# The model server's profile: fetch and verify the model, start the server, show who takes it, ask it one question.
llm_step() {
  echo "-- deploy: the model server profile"
  local log="$scratch/llm.log" callers="app worker analyst" before id began took answer peak anon limit llm_id llm_image key status service model_file
  key="$(sed -n 's/^LLM_API_KEY=//p' "$settings" | tail -n 1)"
  case "$key" in
    '' | change-me*) fail "the settings made for this run hold no LLM_API_KEY" ;;
  esac
  model_file="$(sed -n 's/^  LLM_MODEL_FILE: //p' compose.yaml | head -n 1 | tr -d '\r')"
  [ -n "$model_file" ] || fail "compose.yaml names no LLM_MODEL_FILE"

  # Without the profile, and with no value set, a calling service has no model server.
  # shellcheck disable=SC2086
  cap=$((WAIT_SECONDS + 600)) compose up --detach --build --no-deps $callers >"$log" 2>&1 || fail "the calling services did not start: $(tail -n 8 "$log")"
  for service in $callers; do
    [ "$(llm_url_of "$service")" = "LLM_BASE_URL=" ] || fail "$service has a model server before the profile runs: $(llm_url_of "$service")"
  done

  # The server refuses a key that is still a placeholder.
  if LLM_API_KEY=change-me cap=120 compose --profile llm run --rm --no-deps -T llm >"$log" 2>&1; then
    fail "the model server started with LLM_API_KEY still change-me"
  fi
  grep -q 'still change-me' "$log" || fail "the model server refused a placeholder key without saying so: $(tail -n 3 "$log")"

  # A fetch that is held to a smaller size than the file leaves nothing behind; neither does one that is stopped.
  if cap=300 compose --profile llm run --rm --no-deps -T -e LLM_MODEL_BYTES=1000000 llm-model >"$log" 2>&1; then
    fail "the model fetch ignored its size limit"
  fi
  [ "$(models_listing)" = ".fetch.lock " ] || fail "a fetch over its size limit left files: $(models_listing)"
  interrupted_fetch term
  [ "$(models_listing)" = ".fetch.lock " ] || fail "a stopped fetch left files: $(models_listing)"
  # A fetch that is killed cannot clean up after itself; the next one clears it, under the lock.
  interrupted_fetch kill
  models_listing | grep -Eq '\.fetch\.[A-Za-z0-9]{6} ' || fail "the killed fetch left no temporary file to clear, so the check proves nothing: $(models_listing)"

  # Two fetches against one volume: one downloads, the other waits and finds the verified file.
  began="$(now)"
  cap=1800 compose --profile llm run --rm --no-deps -T llm-model >"$scratch/fetch-a.log" 2>&1 &
  local fetch_a=$!
  cap=1800 compose --profile llm run --rm --no-deps -T llm-model >"$scratch/fetch-b.log" 2>&1 &
  local fetch_b=$!
  wait "$fetch_a" || fail "the first of two model fetches failed: $(tail -n 3 "$scratch/fetch-a.log")"
  wait "$fetch_b" || fail "the second of two model fetches failed: $(tail -n 3 "$scratch/fetch-b.log")"
  echo "deploy: model fetched and verified in $(seconds_since "$began" .0f)s by two fetches at once"
  [ "$(cat "$scratch/fetch-a.log" "$scratch/fetch-b.log" | grep -c 'fetched and verified')" = "1" ] || fail "two fetches both downloaded the model"
  [ "$(cat "$scratch/fetch-a.log" "$scratch/fetch-b.log" | grep -c 'is there and its checksum matches')" = "1" ] || fail "the second fetch did not wait for the first"
  [ "$(models_listing)" = ".fetch.lock $model_file " ] || fail "the volume holds more than the model: $(models_listing)"
  # A verified file is left as it is: another run must end at once and say so.
  cap=60 compose --profile llm run --rm --no-deps -T llm-model >"$log" 2>&1 || fail "the model fetch failed once the file was there"
  grep -q 'is there and its checksum matches' "$log" || fail "the model fetch did not find the verified file: $(tail -n 3 "$log")"

  began="$(now)"
  cap=$((WAIT_SECONDS + 60)) compose --profile llm up --detach --wait --wait-timeout "$WAIT_SECONDS" llm >"$log" 2>&1 \
    || fail "the model server did not become healthy: $(tail -n 5 "$log")"
  echo "deploy: model server healthy $(seconds_since "$began" .1f)s after the start"
  llm_id="$(compose --profile llm ps -q llm)"
  llm_image="$(bounded 30 docker inspect --format '{{.Config.Image}}' "$llm_id")"
  # The key is in the environment only: no process of the server has it on its command line.
  # The key is compared from a file, so it is on no command line of this host either.
  (umask 077; printf '%s\n' "$key" >"$scratch/llm-key.txt")
  if exec_in llm sh -c 'cat /proc/[0-9]*/cmdline' | tr '\0' ' ' | grep -q -F -f "$scratch/llm-key.txt"; then
    rm -f "$scratch/llm-key.txt"
    fail "the model server's key is on a command line"
  fi
  rm -f "$scratch/llm-key.txt"

  # The server's own port answers, and nothing outside the network does.
  exec_in llm curl --fail --silent --max-time 5 --output /dev/null http://127.0.0.1:8080/health \
    || fail "control: the model server does not answer on its own port"
  if exec_in llm curl --silent --max-time 5 --output /dev/null http://192.0.2.1/ >/dev/null 2>&1; then
    fail "the model server reached an address outside its network"
  fi
  # A caller with its key reaches the model list; the slots and metrics routes are switched off.
  [ "$(status_from_analyst /v1/models)" = "200" ] || fail "control: a caller with the key cannot read the model list"
  for path in /slots /metrics; do
    status="$(status_from_analyst "$path")"
    case "$status" in
      200) fail "the model server answers $path" ;;
    esac
  done

  # The calling services take the profile's server unless a value is set, and a value set wins.
  # The two commands are the documented ones.
  # shellcheck disable=SC2086
  before="$(ids_of $callers)"
  # shellcheck disable=SC2086
  cap=$((WAIT_SECONDS + 120)) compose --profile llm up -d --no-deps --force-recreate $callers >"$log" 2>&1 || fail "the calling services did not restart: $(tail -n 8 "$log")"
  # shellcheck disable=SC2086
  for id in $before; do
    case " $(ids_of $callers) " in *" $id "*) fail "the documented command left a caller on its old container" ;; esac
  done
  for service in $callers; do
    [ "$(llm_url_of "$service")" = "LLM_BASE_URL=http://llm:8080/v1" ] || fail "$service did not take the profile's server: $(llm_url_of "$service")"
  done
  await_cached_llm_url http://llm:8080/v1
  # shellcheck disable=SC2086
  LLM_BASE_URL=http://models.example.invalid/v1 cap=$((WAIT_SECONDS + 120)) compose --profile llm up -d --no-deps --force-recreate $callers >"$log" 2>&1 \
    || fail "the calling services did not restart with a value set"
  for service in $callers; do
    [ "$(LLM_BASE_URL=http://models.example.invalid/v1 llm_url_of "$service")" = "LLM_BASE_URL=http://models.example.invalid/v1" ] \
      || fail "a value set did not win in $service"
    # And the container Compose recreated holds that value.
    bounded 30 docker inspect --format '{{range .Config.Env}}{{println .}}{{end}}' "$(compose --profile llm ps -q "$service")" \
      | tr -d '\r' | grep -q -x 'LLM_BASE_URL=http://models.example.invalid/v1' || fail "the recreated $service does not hold the value set"
  done
  await_cached_llm_url http://models.example.invalid/v1

  # One chat request with a JSON Schema, thinking off, a token cap and a timeout, from a container on the
  # calling network: refused without the key, answered with it, and the answer must be what the schema asks.
  "$PY" deploy/llm_probe.py request >"$scratch/llm-request.json"
  status="$(llm_chat nokey "$scratch/llm-refused.json")"
  [ "$status" = "401" ] || fail "a chat request without the key answered HTTP $status, not 401"
  (umask 022; printf 'Authorization: Bearer %s\n' "$key" >"$scratch/llm-auth.hdr")
  began="$(now)"
  status="$(llm_chat key "$scratch/llm-answer.json")"
  took="$(seconds_since "$began" .1f)"
  rm -f "$scratch/llm-auth.hdr"
  answer="$("$PY" deploy/llm_probe.py validate "$status" <"$scratch/llm-answer.json" 2>&1)" || fail "the chat answer is not what the schema asks for: $answer"
  echo "deploy: model server answered in ${took}s: $answer"
  # Stored answers keep this name, so a path in the container must not come back.
  "$PY" -c 'import json, sys; sys.exit(json.load(sys.stdin).get("model") != sys.argv[1])' "$model_file" <"$scratch/llm-answer.json" \
    || fail "the model server does not report its model as $model_file"

  # The highest the server's memory has been, files it has cached included, against its limit.
  peak="$(exec_in llm sh -c 'cat /sys/fs/cgroup/memory.peak 2>/dev/null || cat /sys/fs/cgroup/memory/memory.max_usage_in_bytes' | tr -d '\r')"
  limit="$(bounded 30 docker inspect --format '{{.HostConfig.Memory}}' "$llm_id")"
  # What the process holds itself after the call, apart from the cached model file.
  anon="$(exec_in llm sh -c "sed -n 's/^\(anon\|total_rss\) //p' /sys/fs/cgroup/memory.stat /sys/fs/cgroup/memory/memory.stat 2>/dev/null | head -n 1" | tr -d '\r')"
  echo "deploy: model server peak memory $((peak / 1048576)) MiB of $((limit / 1048576)) MiB, $((${anon:-0} / 1048576)) MiB of it held by the process after the call"

  # The documented removal: the containers first, then the volume.
  cap=120 compose --profile llm rm -sf llm llm-model >"$log" 2>&1 || fail "the documented removal of the containers failed: $(tail -n 3 "$log")"
  bounded 60 docker volume rm "${project}_llm_models" >/dev/null || fail "the model volume could not be removed after the containers"
}

if [ "${CHECK_LLM:-0}" = "only" ]; then
  llm_step
  echo "deploy: the whole step took $((SECONDS - started))s"
  echo "-- deploy: passed"
  exit 0
fi

echo "-- deploy: the placeholder guard refuses the unmodified template"
# The guard runs before anything connects, so no database is needed to see it refuse.
if guard="$(bounded 120 docker compose --project-name "$project" --env-file "$template_native" -f compose.yaml \
  run --rm --no-deps -T db-init 2>&1)"; then
  fail "db-init accepted the unmodified settings template"
fi
case "$guard" in
  *"still change-me"*) ;;
  *) fail "db-init stopped without naming the placeholder: $guard" ;;
esac

echo "-- deploy: start the stack"
# The bridge and its model fetch are left out; nothing in this stack calls them yet.
up_started="$SECONDS"
if ! cap=$((WAIT_SECONDS + 120)) compose up --detach --build --wait --wait-timeout "$WAIT_SECONDS" \
  proxy tools web app worker scheduler db backup analyst >"$scratch/compose.log" 2>&1; then
  fail "the stack did not start and become healthy"
fi
echo "deploy: built and healthy after $((SECONDS - up_started))s"

for service in proxy tools web app worker scheduler db backup analyst; do
  id="$(compose ps -q "$service")"
  state="$(bounded 30 docker inspect --format '{{.State.Health.Status}}' "$id" 2>/dev/null || true)"
  if [ "$state" != "healthy" ]; then
    fail "$service is $state, not healthy"
  fi
done

# Only the proxy has published ports, whatever the files say.
published="$(bounded 30 docker ps --filter "label=$project_label" --format '{{.Label "com.docker.compose.service"}} {{.Ports}}' | grep -- '->' | cut -d' ' -f1 | sort -u | tr '\n' ' ')"
if [ "$published" != "proxy " ]; then
  fail "services with published ports: ${published:-none}, expected the proxy alone"
fi

# A refused connection is the answer wanted; a control that connects shows the probe itself works.
echo "-- deploy: the API's FastCGI listener is on no network"
probe_python="import socket,sys; socket.create_connection((sys.argv[1], int(sys.argv[2])), 3)"
probe_php='exit(@fsockopen($argv[1], (int) $argv[2], $e, $s, 3) ? 0 : 1);'
exec_in analyst python -c "$probe_python" 127.0.0.1 8080 || fail "control: the analyst cannot reach its own port"
if exec_in analyst python -c "$probe_python" app 9000 >/dev/null 2>&1; then
  fail "the analyst reached the API's FastCGI port"
fi
exec_in worker php -r "$probe_php" db 5432 || fail "control: the worker cannot reach the database"
if exec_in worker php -r "$probe_php" app 9000 >/dev/null 2>&1; then
  fail "the worker, a peer of the API on the database network, reached the API's FastCGI port"
fi
exec_in db bash -c 'exec 3<>/dev/tcp/127.0.0.1/5432' || fail "control: the database cannot reach its own port"
if exec_in db bash -c 'exec 3<>/dev/tcp/app/9000' >/dev/null 2>&1; then
  fail "the database reached the API's FastCGI port"
fi
exec_in app sh -c 'test -S /run/fpm/php-fpm.sock' || fail "the API has no FastCGI socket"
echo "deploy: no network address of the API accepts a FastCGI connection"

base="$origin"
http() {
  curl --silent --show-error --max-time 20 --resolve "localhost:$http_port:127.0.0.1" "$@"
}
status_of() {
  http --output /dev/null --write-out '%{http_code}' "$@"
}

password="not-a-real-password-1"
email="first@example.invalid"
register_body="$(printf '{"name":"First","email":"%s","password":"%s","workspace_name":"First"}' "$email" "$password")"
login_body="$(printf '{"email":"%s","password":"%s"}' "$email" "$password")"

# Signs in through the web server and the proxy, then reads the API with the token it was given.
# The token goes to curl in a file, never on a command line.
sign_in() {
  headers="$(http --dump-header - --output /dev/null --request POST "$base/session/login" \
    --header "Origin: $origin" --header 'Content-Type: application/json' --data "$login_body")"
  case "$headers" in
    HTTP/*" 200"*) ;;
    *) fail "sign-in through the proxy failed: $(printf '%s\n' "$headers" | head -n 1)" ;;
  esac
  token="$(printf '%s\n' "$headers" | tr -d '\r' | sed -n 's/^[Ss]et-[Cc]ookie: fa_session=\([^;]*\).*/\1/p' | head -n 1)"
  if [ -z "$token" ]; then
    fail "sign-in set no session cookie"
  fi
  (umask 077; printf 'Authorization: Bearer %s\n' "$token" > "$scratch/auth.hdr")
  me="$(status_of "$base/api/v1/me" --header "@$(native "$scratch/auth.hdr")" --header 'Accept: application/json')"
  rm -f "$scratch/auth.hdr"
  if [ "$me" != "200" ]; then
    fail "the token from the sign-in was refused by the API ($me)"
  fi
}

register() {
  http --output /dev/null --write-out '%{http_code}' --request POST "$base/api/v1/register" \
    --header 'Content-Type: application/json' --header 'Accept: application/json' --data "$1"
}

echo "-- deploy: the sign-in page, two accounts, a sign-in"
page="$(http "$base/login")" || fail "the sign-in page did not load"
case "$page" in
  *assword*) ;;
  *) fail "the sign-in page has no password field" ;;
esac
registered="$(register "$register_body")"
if [ "$registered" != "201" ]; then
  fail "registering the first account answered $registered, not 201"
fi
# A second account has a workspace of its own: the restored database must keep them apart.
registered="$(register '{"name":"Second","email":"second@example.invalid","password":"not-a-real-password-2","workspace_name":"Second"}')"
if [ "$registered" != "201" ]; then
  fail "registering the second account answered $registered, not 201"
fi
sign_in
echo "deploy: accounts registered and one signed in through the proxy"

echo "-- deploy: the worker and the scheduler are healthy"
# up --wait proved it; this reads each state once more, from Docker, after the traffic above.
for service in worker scheduler; do
  state="$(bounded 30 docker inspect --format '{{.State.Health.Status}}' "$(compose ps -q "$service")")"
  if [ "$state" != "healthy" ]; then
    fail "$service is $state"
  fi
done

echo "-- deploy: the model tokens must differ"
if cap=60 compose run --rm --no-deps -T -e BRIDGE_TOKEN=x -e ANALYST_TOKEN=x app >"$scratch/compose.log" 2>&1; then
  fail "the app started with the same value for BRIDGE_TOKEN and ANALYST_TOKEN"
fi
grep -q 'must differ' "$scratch/compose.log" || fail "the app stopped for another reason than equal tokens"

# Statements come on standard input: psql reads variables and scripts there.
dbsql() {
  compose exec -T db sh -c 'exec psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "${DBNAME:-$POSTGRES_DB}" -tA -F"|" -q "$@"' sh "$@"
}
dbsql_as_app() {
  compose exec -T db sh -c 'exec psql -U "$1" -d "$POSTGRES_DB" -tA -q' sh "$@"
}

echo "-- deploy: the app and worker refuse a placeholder dedup key"
for pair in "app=change-me" "worker=" "worker=too-short-for-a-key"; do
  if cap=60 compose run --rm --no-deps -T -e "IMPORT_DEDUP_KEY=${pair#*=}" "${pair%%=*}" >"$scratch/compose.log" 2>&1; then
    fail "${pair%%=*} started with the dedup key '${pair#*=}'"
  fi
  grep -q 'IMPORT_DEDUP_KEY' "$scratch/compose.log" || fail "${pair%%=*} stopped for another reason than its dedup key"
done

echo "-- deploy: an upload is read by the worker from the shared volume, also after a restart"
# The token goes to curl in files, never on a command line: once for the API, once as the web's cookie.
(umask 077; printf 'Authorization: Bearer %s\n' "$token" > "$scratch/auth.hdr"; printf 'Cookie: fa_session=%s\n' "$token" > "$scratch/cookie.hdr")
# Writes the body to $scratch/answer.json and prints the status.
api() {
  http --output "$(native "$scratch/answer.json")" --write-out '%{http_code}' --header "@$(native "$scratch/auth.hdr")" \
    --header 'Accept: application/json' "$@" || true
}
field() {
  "$PY" -c 'import json,sys
value = json.load(open(sys.argv[1], encoding="utf-8"))
for key in sys.argv[2].split("."):
    value = value[key]
print(value)' "$(native "$scratch/answer.json")" "$1"
}
[ "$(api "$base/api/v1/me")" = "200" ] || fail "the API did not answer who is signed in"
workspace="$(field data.current_workspace_id)" || fail "the API's answer named no workspace"
echo "-- deploy: the investigation tools are internal"
for path in /internal/v1/tools/theme_stats /%69nternal/v1/tools/theme_stats /internal%2fv1%2ftools%2ftheme_stats /api/%2e%2e/internal/v1/tools/theme_stats; do
  [ "$(status_of --path-as-is --request POST "$base$path")" = 404 ] || fail "the public origin did not refuse $path"
done
exec_in web node -e '
Promise.all(["/internal/v1/tools/theme_stats", "/internal%2fv1%2ftools%2ftheme_stats"].map(async path => {
  const response = await fetch("http://proxy:8081" + path, { method: "POST" });
  if (response.status !== 404) process.exitCode = 1;
}))' || fail "the private listener admitted a tool path"
# Only a pipe carries the bearer secret between the two containers.
tool_peer="$(exec_in app php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$app->make(App\Support\WorkspaceContext::class)->set((int) $argv[1]);
$theme = App\Models\Theme::query()->create(["name" => "Parcel", "status" => "active", "named_by" => "person"]);
$run = App\Models\AgentRun::query()->create(["theme_id" => $theme->id, "started_by" => App\Models\Membership::query()->firstOrFail()->user_id, "status" => "running"]);
echo json_encode([$theme->id, $app->make(App\Services\RunTokens::class)->issue($run)->plainText]);
' "$workspace" | compose exec -T analyst python -c '
import json, sys, http.client
theme, token = json.load(sys.stdin)
def probe(path, auth=False, method="POST", size=0):
    conn = http.client.HTTPConnection("tools", 8080, timeout=5)
    headers = {"Content-Type": "application/json", "X-Forwarded-For": "192.0.2.111"}
    if auth:
        headers["Authorization"] = "Bearer " + token
    if not auth:
        conn.connect()
        print(conn.sock.getsockname()[0])
    conn.request(method, path, json.dumps({"theme_id": theme}).ljust(size), headers)
    response = conn.getresponse()
    return response.status, response.read()
tool = "/internal/v1/tools/theme_stats"
assert probe(tool)[0] == 401
assert probe(tool, True, method="GET")[0] == 404
assert probe(tool, True, size=65537)[0] == 413
for path in ("/api/v1/me", tool + "?x=1", "/internal/v1/tools/../../../api/v1/me", "/internal/v1/tools%2ftheme_stats", "/internal//v1/tools/theme_stats", "/internal/v1/tools/a/%2e%2e/theme_stats"):
    assert probe(path, True)[0] == 404
status, body = probe(tool, True, size=65536)
assert status == 200 and json.loads(body)["data"]["name"] == "Parcel"
')" || fail "the internal tool check failed"
exec_in app php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$limits = $app->make(App\Support\DatabaseRateLimiter::class);
exit($limits->attempts("failed-auth:".$argv[1]) === 1 && !$limits->attempts("failed-auth:192.0.2.111") ? 0 : 1);
' "$tool_peer" || fail "the tool refusal did not count against the analyst address alone"

echo "-- deploy: read the planted theme through MCP at the public proxy"
mcp="$base/api/v1/mcp"
hello='{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"check","version":"1"}}}'
[ "$(status_of "$mcp" --header 'Content-Type: application/json' --data "$hello")" = 401 ] || fail "MCP accepted a request without a token"
mcp_post() {
  [ "$(api "$mcp" --header 'Content-Type: application/json' --data "$1")" = 200 ] || fail "MCP request failed"
}
mcp_post "$hello"
[ "$(field result.protocolVersion)" = 2025-11-25 ] || fail "MCP handshake failed"
mcp_post '{"jsonrpc":"2.0","id":2,"method":"tools/list"}'
"$PY" -c 'import json, sys
assert sorted(t["name"] for t in json.load(sys.stdin)["result"]["tools"]) == ["list_themes", "search_feedback", "theme_stats"]' < "$scratch/answer.json" || fail "unexpected MCP tools"
mcp_post '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"list_themes","arguments":{"words":"Parcel"}}}'
"$PY" -c 'import json, sys
result = json.load(sys.stdin)["result"]
assert not result["isError"] and [t["name"] for t in result["structuredContent"]["themes"]] == ["Parcel"]' < "$scratch/answer.json" || fail "MCP did not find the planted theme"

echo "-- deploy: one investigation without a model server"
run_id="$(exec_in app php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$app->make(App\Support\WorkspaceContext::class)->set((int) $argv[1]);
$theme = App\Models\Theme::query()->create(["name" => "Delay", "status" => "active", "named_by" => "person"]);
$user = App\Models\User::query()->findOrFail(App\Models\Membership::query()->firstOrFail()->user_id);
echo $app->make(App\Investigations\Investigations::class)->start($theme, $user)->id;
' "$workspace")" || fail "could not start an investigation"
[[ "$run_id" =~ ^[0-9]+$ ]] || fail "missing investigation id"
# Watch in one connection so even a short pause between submission and polling is visible.
cap=60 dbsql <<SQL || fail "investigation did not read its figures, checkpoint and stop cleanly"
do \$\$
declare seen boolean := false;
begin
  for i in 1..400 loop
    seen := seen or exists (select from public_checkpoints.checkpoints where run_id = $run_id);
    if exists (select from agent_runs where id = $run_id and status = 'failed') then
      if seen and exists (select from agent_runs where id = $run_id and tool_calls = 2 and reason = 'model_not_configured')
        and not exists (select from public_checkpoints.checkpoints where run_id = $run_id)
        and not exists (select from public_checkpoints.checkpoint_writes where run_id = $run_id)
        and not exists (select from public_checkpoints.checkpoint_blobs where run_id = $run_id) then return; end if;
      exit;
    end if;
    perform pg_sleep(0.1);
  end loop;
  raise exception 'Investigation check failed';
end
\$\$;
SQL

v1="$base/api/v1/workspaces/$workspace"
[ "$(api --request POST "$v1/sources" --header 'Content-Type: application/json' --data '{"name":"Deploy check"}')" = "201" ] \
  || fail "the source was not created: $(cat "$scratch/answer.json")"
source_id="$(field data.id)" || fail "the new source has no id"
upload_file() {
  api --request POST "$v1/sources/$source_id/imports" --form "file=@$(native "$1");type=text/csv"
}
start_import() {
  api --request POST "$v1/imports/$1/start" --header 'Content-Type: application/json' --data '{"column_mapping":{"text":"comment"}}'
}
# Waits until the worker has read every row of the import, then checks its counts: read, new, duplicate, rejected.
read_by_worker() {
  local id="$1" expected="$2" status="" waited=0
  while [ "$waited" -lt 90 ]; do
    [ "$(api "$v1/imports/$id")" = "200" ] || fail "import $id could not be read"
    status="$(field data.status)"
    case "$status" in
      parsed | finished) break ;;
      failed) fail "import $id failed: $(field data.failure)" ;;
    esac
    sleep 2
    waited=$((waited + 2))
  done
  case "$status" in
    parsed | finished) ;;
    *) fail "import $id is still $status after ${waited}s" ;;
  esac
  counts="$(field data.rows.read) $(field data.rows.new) $(field data.rows.duplicate) $(field data.rows.rejected)"
  [ "$counts" = "$expected" ] || fail "import $id counted '$counts', not '$expected'"
  rows="$(printf 'select count(*) from import_rows where import_id = %s;\n' "$id" | dbsql | tr -d '[:space:]')"
  [ "$rows" = "${expected%% *}" ] || fail "import $id has $rows rows in the database, not ${expected%% *}"
}
stored_path() {
  printf "/srv/uploads/%s/%s" "$workspace" "$(printf 'select stored_name from imports where id = %s;\n' "$1" | dbsql | tr -d '[:space:]')"
}
printf 'comment\nThe parcel came late\nFriendly staff\nThe parcel came late\n' > "$scratch/first.csv"
printf 'comment\nThe app logs me out\nQuick refund\n' > "$scratch/second.csv"
[ "$(upload_file "$scratch/first.csv")" = "201" ] || fail "the first upload was refused: $(cat "$scratch/answer.json")"
first="$(field data.id)" || fail "the first upload has no id"
[ "$(start_import "$first")" = "202" ] || fail "the first import did not start: $(cat "$scratch/answer.json")"
# Two identical comments without an external id are two rows, not a duplicate.
read_by_worker "$first" "3 3 0 0"
first_report="$(field data.status) $(field data.rows.read) $(field data.rows.new)"
# The second waits, unstarted, across the restart.
[ "$(upload_file "$scratch/second.csv")" = "201" ] || fail "the second upload was refused: $(cat "$scratch/answer.json")"
second="$(field data.id)" || fail "the second upload has no id"
second_path="$(stored_path "$second")"
for service in app worker scheduler; do
  exec_in "$service" test -r "$second_path" || fail "$service cannot read the upload at $second_path"
done
# The volume, PHP's folder on it and the stored file, each the API user's alone; stat fails on a missing one.
owner="$(exec_in worker stat -c '%u:%g %a' /srv/uploads /srv/uploads/incoming "$second_path" | tr -d '\r' | tr '\n' ' ' || true)"
[ "$owner" = "82:82 700 82:82 700 82:82 600 " ] || fail "the uploads volume, its incoming folder or the upload is not the API user's alone: '$owner'"
# Every container of the project, the ended migrate step too: only these three mount the volume.
mounting="$(bounded 30 docker ps -a --no-trunc --filter "label=$project_label" --format '{{.Label "com.docker.compose.service"}} {{.Mounts}}' \
  | grep -F "${project}_uploads" | cut -d' ' -f1 | sort -u | tr '\n' ' ' || true)"
[ "$mounting" = "app scheduler worker " ] || fail "the uploads volume is mounted by: ${mounting:-nothing}, expected app, scheduler and worker"
# The scheduler runs the clean-up every ten minutes; run once now, it keeps an upload that is not
# due and deletes a file no import names that is past its hour.
orphan="/srv/uploads/$workspace/$(printf 'f%.0s' $(seq 1 40))"
exec_in worker sh -c 'printf x > "$1" && touch -d "@$(( $(date +%s) - 7200 ))" "$1"' sh "$orphan" || fail "the worker could not write to the uploads volume"
# What a PHP process that died mid-upload leaves in its folder: removed after its hour, a fresh one kept.
exec_in worker sh -c 'cd /srv/uploads/incoming && printf x > phpDead01 && touch -d "@$(( $(date +%s) - 7200 ))" phpDead01 && printf x > phpLive01' \
  || fail "the worker could not write to PHP's upload folder"
schedule="$(exec_in scheduler php artisan schedule:list --no-interaction)" || fail "the scheduler could not list its schedule"
printf '%s\n' "$schedule" | grep -q '\*/10 \* \* \* \*.*imports:clean-uploads' || fail "the clean-up is not scheduled every ten minutes: $schedule"
exec_in scheduler php artisan imports:clean-uploads --no-interaction >/dev/null || fail "the clean-up failed in the scheduler"
exec_in worker test -r "$second_path" || fail "the clean-up removed an upload that was not due"
if exec_in worker test -e "$orphan"; then
  fail "the clean-up in the scheduler left a file no import names, two hours old"
fi
if exec_in worker test -e /srv/uploads/incoming/phpDead01; then
  fail "the clean-up in the scheduler left a temporary upload file two hours old"
fi
exec_in worker test -e /srv/uploads/incoming/phpLive01 || fail "the clean-up removed a temporary upload file that may still be in use"
exec_in worker rm -f /srv/uploads/incoming/phpLive01
cap=120 compose restart app worker >"$scratch/compose.log" 2>&1 || fail "app and worker did not restart"
for service in app worker; do
  state=""
  for _ in $(seq 1 45); do
    state="$(bounded 30 docker inspect --format '{{.State.Health.Status}}' "$(compose ps -q "$service")" || true)"
    [ "$state" = "healthy" ] && break
    sleep 2
  done
  [ "$state" = "healthy" ] || fail "$service is $state after its restart"
done
exec_in worker test -r "$second_path" || fail "the upload did not survive the restart of app and worker"
[ "$(api "$v1/imports/$first")" = "200" ] || fail "the first import could not be read after the restart"
[ "$(field data.status) $(field data.rows.read) $(field data.rows.new)" = "$first_report" ] || fail "the first import's report changed across the restart"
[ "$(start_import "$second")" = "202" ] || fail "the second import did not start after the restart: $(cat "$scratch/answer.json")"
read_by_worker "$second" "2 2 0 0"
echo "deploy: uploads are shared by app, worker and scheduler, owned by the API's user, and outlive a restart"

echo "-- deploy: the proxy lets an upload of the advertised size through, and no more"
# 20 MiB is IMPORT_MAX_FILE_BYTES; the API and the web handler both take it, the proxy stops a 21 MiB body.
# Five different files of exactly 20 MiB, and one a MiB over.
"$PY" -c 'import sys
size = int(sys.argv[2])
line = b"a comment that is long enough to fill the file\n"
for n, path in enumerate(sys.argv[3:]):
    with open(path, "wb") as out:
        out.write(b"comment\n")
        while size - out.tell() > len(line):
            out.write(line)
        out.write(str(n).encode() * (size - out.tell() - 1) + b"\n")
with open(sys.argv[3], "rb") as first, open(sys.argv[1], "wb") as over:
    over.write(first.read() + b"y" * (1024 * 1024 + 1))' "$(native "$scratch/over-limit.csv")" 20971520 \
  "$(native "$scratch/at-limit-1.csv")" "$(native "$scratch/at-limit-2.csv")" "$(native "$scratch/at-limit-3.csv")" \
  "$(native "$scratch/at-limit-4.csv")" "$(native "$scratch/at-limit-5.csv")"
answer="$(upload_file "$scratch/at-limit-1.csv")"
[ "$answer" = "201" ] || fail "an upload of 20 MiB to the API answered $answer, not 201"
answer="$(upload_file "$scratch/over-limit.csv")"
# The API alone would answer 422 for this size (PHP takes up to 22M): 413 is the proxy's.
[ "$answer" = "413" ] || fail "an upload of 21 MiB to the API answered $answer, not the proxy's 413"
# One file through the web handler; more curl options may follow the file.
web_upload() {
  local file="$1"
  shift
  http --output /dev/null --write-out '%{http_code} %{redirect_url}' --header "@$(native "$scratch/cookie.hdr")" \
    --header "Origin: $origin" --request POST "$base/actions/upload/$source_id" --form "file=@$(native "$file");type=text/csv" "$@" || true
}
# Four at once through the web handler, the browser's path. The proxy passes each body on as it
# arrives, so while all four are in flight its memory stays near what it uses at rest. Each client
# sends at 2 MiB/s, so the four are open together for seconds; the window counts only while all
# four run and the proxy holds four connections on its public port, and compares memory.current
# there with the reading before.
proxy_memory() {
  exec_in proxy cat /sys/fs/cgroup/memory.current 2>/dev/null | tr -d '\r[:space:]' || true
}
# Established connections on the proxy's port 80 (0050 in /proc/net/tcp, state 01).
proxy_connections() {
  exec_in proxy cat /proc/net/tcp /proc/net/tcp6 2>/dev/null | awk '$2 ~ /:0050$/ && $4 == "01"' | wc -l | tr -d '[:space:]' || true
}
baseline="$(proxy_memory)"
measure=1
case "$baseline" in
  '' | *[!0-9]*)
    measure=0
    echo "skipped: the proxy's memory cannot be read here (cgroup v2 memory.current), so the uploads run unmeasured"
    ;;
esac
uploads=""
for n in 2 3 4 5; do
  web_upload "$scratch/at-limit-$n.csv" --limit-rate 2M >"$scratch/status-$n" 2>/dev/null &
  uploads="$uploads $!"
done
highest=0
overlapping=0
while :; do
  running=0
  for pid in $uploads; do
    if kill -0 "$pid" 2>/dev/null; then
      running=$((running + 1))
    fi
  done
  [ "$running" -eq 0 ] && break
  if [ "$measure" = "1" ] && [ "$running" -eq 4 ]; then
    open="$(proxy_connections)"
    now="$(proxy_memory)"
    case "$now" in
      '' | *[!0-9]*) ;;
      *)
        if [ "${open:-0}" -ge 4 ]; then
          overlapping=$((overlapping + 1))
          [ "$now" -gt "$highest" ] && highest="$now"
        fi
        ;;
    esac
  fi
  sleep 0.5
done
# Only these: the deadline's watchdog is a background job too.
wait $uploads || true
for n in 2 3 4 5; do
  case "$(cat "$scratch/status-$n")" in
    "303 "*/imports/[0-9]*/mapping) ;;
    *) fail "upload $n of four at once through the web handler, 20 MiB each, answered '$(cat "$scratch/status-$n")', not a mapping page" ;;
  esac
done
if [ "$measure" = "1" ]; then
  [ "$overlapping" -ge 3 ] || fail "the four uploads were seen in flight together only $overlapping time(s), too few to measure"
  rise=$(((highest - baseline) / 1048576))
  echo "deploy: the proxy used $((baseline / 1048576)) MiB before four 20 MiB uploads and at most $((highest / 1048576)) MiB while all four were open (a rise of ${rise} MiB, over $overlapping readings)"
  # Holding the four bodies whole would add 80 MiB.
  [ "$((highest - baseline))" -lt $((40 * 1048576)) ] || fail "the proxy's memory rose by ${rise} MiB while four uploads were open: it holds their bodies"
fi
left="$(exec_in app sh -c 'test -d /srv/uploads/incoming && find /srv/uploads/incoming -mindepth 1 | wc -l' | tr -d '[:space:]' || true)"
[ "$left" = "0" ] || fail "PHP's upload folder is missing or holds ${left:-an unknown number of} file(s) after the uploads"
answer="$(web_upload "$scratch/over-limit.csv")"
case "$answer" in
  "413 "* | "303 "*"too-large"*) ;;
  *) fail "an upload of 21 MiB through the web handler answered '$answer', not a refusal" ;;
esac
# Any other request is held to 1 MiB.
"$PY" -c 'import sys; open(sys.argv[1], "wb").write(b"{\"email\":\"" + b"a" * (2 * 1024 * 1024) + b"\"}")' "$(native "$scratch/large.json")"
answer="$(status_of --request POST "$base/api/v1/login" --header 'Content-Type: application/json' --header 'Accept: application/json' \
  --data-binary "@$(native "$scratch/large.json")" || true)"
[ "$answer" = "413" ] || fail "a 2 MiB request to another route answered $answer, not 413"
# Without a token too: the bound comes before anyone is known.
answer="$(status_of --request POST "$v1/sources/$source_id/imports" --form "file=@$(native "$scratch/over-limit.csv");type=text/csv" || true)"
[ "$answer" = "413" ] || fail "an anonymous upload of 21 MiB answered $answer, not 413"
# The private listener holds the web server to the same bounds, with a declared length and with none.
probe_body='const [url, size, streamed] = process.argv.slice(-3);
const bytes = new Uint8Array(Number(size));
const body = streamed === "1" ? new ReadableStream({ start(c) { for (let i = 0; i < bytes.length; i += 65536) c.enqueue(bytes.subarray(i, i + 65536)); c.close(); } }) : bytes;
fetch(url, { method: "POST", headers: { "Content-Type": "application/octet-stream" }, body, duplex: "half" })
  .then((r) => console.log(r.status), (e) => console.log("error " + String(e.cause || e)));'
for probe in "imports 22020097 0" "imports 22020097 1" "login 2097153 0"; do
  set -- $probe
  url="http://proxy:8081/api/v1/workspaces/$workspace/sources/$source_id/imports"
  [ "$1" = "login" ] && url="http://proxy:8081/api/v1/login"
  answer="$(exec_in web node -e "$probe_body" "$url" "$2" "$3" | tr -d '\r' || true)"
  # A streamed body declares no length, so the FastCGI transport answers 411 past its first KiB; neither reaches PHP.
  case "$3:$answer" in
    *:413 | 1:411) ;;
    *) fail "the private listener answered '$answer' to $2 bytes for $1 (streamed: $3), not a refusal" ;;
  esac
done
echo "deploy: 20 MiB uploads pass to the API and the web handler; 21 MiB and large other bodies stop at the proxy"

echo "-- deploy: no log records a search's words"
# A word no other step writes, searched through the API and through the web page, also sent as a
# Referer, and once more while the web server is stopped, so the proxy logs an upstream error for
# the request. Then every container's log is read for it. The web page gets a word of its own, and
# the app keeps a keyed digest of each search for this step only, so the record shows which words
# the page sent; digests are off in the product's settings.
search_word="quokka$suffix"
# Mixed case, so a page that changed the words on their way (lowercased them, say) fails the digest check.
web_word="NumBat$suffix"
digest_key="$("$PY" -c 'import secrets; print(secrets.token_hex(32))')"
printf 'services:\n  app:\n    environment:\n      RETRIEVAL_QUERY_DIGEST: "true"\n      RETRIEVAL_QUERY_DIGEST_KEY: ${PROBE_DIGEST_KEY:?}\n' >"$scratch/digest.yaml"
PROBE_DIGEST_KEY="$digest_key" cap=$((WAIT_SECONDS + 120)) compose -f "$(native "$scratch/digest.yaml")" up -d --no-deps --force-recreate \
  --wait --wait-timeout "$WAIT_SECONDS" app >"$scratch/compose.log" 2>&1 || fail "the app did not restart with query digests on"
search_referer="Referer: $base/comments?workspace=$workspace&q=$search_word"
[ "$(api "$v1/comments?q=$search_word" --header "$search_referer")" = "200" ] || fail "the API search answered $(cat "$scratch/answer.json")"
[ "$(field meta.search.outcome)" = "no_match" ] || fail "the API search was not run: $(cat "$scratch/answer.json")"
search_records() {
  printf 'select count(*) from retrieval_searches;\n' | dbsql | tr -d '[:space:]'
}
# How many records of the probed workspace carry the digest of the given words.
records_with_digest() {
  local expected
  expected="$(PROBE_DIGEST_KEY="$digest_key" "$PY" -c 'import hashlib, hmac, os, sys
print(hmac.new(os.environ["PROBE_DIGEST_KEY"].encode(), sys.argv[1].encode(), hashlib.sha256).hexdigest())' "$1")"
  printf "select count(*) from retrieval_searches where corpus = 'comments' and scope_column = 'workspace_id' and scope_value = '%s' and query_digest = '%s';\n" \
    "$workspace" "$expected" | dbsql | tr -d '[:space:]'
}
[ "$(records_with_digest "$search_word")" = "1" ] || fail "the API search left no record with the digest of its words, so digests are not on"
[ "$(records_with_digest "$web_word")" = "0" ] || fail "a search record carries the digest of the page's word before the page was opened"
records_before="$(search_records)"
answer="$(status_of --header "@$(native "$scratch/cookie.hdr")" --header "$search_referer" "$base/comments?workspace=$workspace&q=$web_word")"
[ "$answer" = "200" ] || fail "the comments page with search words answered $answer"
# The page ran one search of its own, with the words it was given, through the path whose logs are read below.
records_after="$(search_records)"
[ "$records_after" = "$((records_before + 1))" ] || fail "the comments page with search words added $((records_after - records_before)) search records, not 1"
[ "$(records_with_digest "$web_word")" = "1" ] || fail "the comments page's search record does not carry the digest of the words the page was given"
cap=60 compose stop web >"$scratch/compose.log" 2>&1 || fail "the web server did not stop"
answer="$(status_of --header "@$(native "$scratch/cookie.hdr")" --header "$search_referer" "$base/comments?workspace=$workspace&q=$search_word")"
[ "$answer" = "502" ] || fail "the comments page answered $answer with the web server stopped, not 502"
cap=$((WAIT_SECONDS + 60)) compose up --detach --wait --wait-timeout "$WAIT_SECONDS" web >"$scratch/compose.log" 2>&1 \
  || fail "the web server did not come back"
stack_logs="$(cap=60 compose logs --no-color 2>&1)"
case "$stack_logs" in
  *"$search_word"* | *"$web_word"*) fail "a log holds the search words: $(printf '%s\n' "$stack_logs" | grep -F -e "$search_word" -e "$web_word" | head -n 3)" ;;
esac
# The logs that could have held them were written: the proxy's upstream error and PHP-FPM's access lines.
proxy_log="$(cap=60 compose logs --no-color proxy 2>&1)"
case "$proxy_log" in
  *'"status":502'*) ;;
  *) fail "the proxy logged no upstream error, so the check proves nothing" ;;
esac
case "$proxy_log" in
  *'"uri":"/comments?"'*) ;;
  *) fail "the proxy's error line has no address without its query string: $(printf '%s\n' "$proxy_log" | grep -F '"status":502' | head -n 1)" ;;
esac
app_log="$(cap=60 compose logs --no-color app 2>&1)"
case "$app_log" in
  *'"GET /index.php" 200'*) ;;
  *) fail "PHP-FPM logged no request, so the check proves nothing" ;;
esac
echo "deploy: a search's words reach no log, also through a Referer and an upstream error, and the page searched the words it was given"
# The app goes back to the product's settings, without digests, for the steps that follow.
cap=$((WAIT_SECONDS + 120)) compose up -d --no-deps --force-recreate --wait --wait-timeout "$WAIT_SECONDS" app >"$scratch/compose.log" 2>&1 \
  || fail "the app did not restart without query digests"
# A healthy app is not proof the digests are off again: one fresh search must leave a record without one.
records_without_digest() {
  printf "select count(*) from retrieval_searches where corpus = 'comments' and scope_column = 'workspace_id' and scope_value = '%s' and query_digest is null;\n" \
    "$workspace" | dbsql | tr -d '[:space:]'
}
records_before="$(search_records)"
undigested_before="$(records_without_digest)"
[ "$(api "$v1/comments?q=$search_word")" = "200" ] || fail "the API search after the restart answered $(cat "$scratch/answer.json")"
[ "$(search_records)" = "$((records_before + 1))" ] || fail "the search after the restart added no single record"
[ "$(records_without_digest)" = "$((undigested_before + 1))" ] || fail "the search after the restart kept a digest, so digests are still on"
digest_key=""
rm -f "$scratch/digest.yaml" "$scratch/auth.hdr" "$scratch/cookie.hdr" "$scratch"/*.csv "$scratch"/status-* "$scratch/large.json" "$scratch/answer.json"

echo "-- deploy: a burst at one token gets exactly its limit through the PHP-FPM workers"
burst_started="$(now)"
# The limits the running app reads, from its cached configuration: per token, then per person.
limits="$(exec_in app php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo config("limits.api.per_token"), " ", config("limits.api.per_user");' | tr -d '\r')"
per_token="${limits%% *}"
per_user="${limits#* }"
case "$per_token:$per_user" in
  *[!0-9:]* | :* | *:) fail "the app's API limits could not be read: '$limits'" ;;
esac
burst=$((per_token + 40))
# Only the token limit may refuse: the person limit must leave room for the burst and the sign-in.
if [ "$per_user" -le "$burst" ]; then
  fail "the person limit ($per_user) does not leave room for a burst of $burst at one token"
fi
# A fresh token of the second account, whose person limit is far above the burst and holds nothing yet.
# The token goes to curl in a file, never on a command line.
answer="$(http --output "$(native "$scratch/answer.json")" --write-out '%{http_code}' --request POST "$base/api/v1/login" \
  --header 'Content-Type: application/json' --header 'Accept: application/json' \
  --data '{"email":"second@example.invalid","password":"not-a-real-password-2"}' || true)"
[ "$answer" = "200" ] || fail "the second account did not sign in for the burst ($answer)"
(umask 077; printf 'Authorization: Bearer %s\n' "$(field data.token)" > "$scratch/burst.hdr")
rm -f "$scratch/answer.json"
mkdir -p "$scratch/burst"
# Many at once, more than the workers, so the requests queue at the socket and meet in the limiter.
statuses="$(bounded 60 curl --silent --max-time 30 --resolve "localhost:$http_port:127.0.0.1" --parallel --parallel-immediate --parallel-max 50 \
  --header "@$(native "$scratch/burst.hdr")" --header 'Accept: application/json' --write-out '%{http_code}\n' \
  --output "$(native "$scratch/burst")/#1" "$base/api/v1/me?n=[1-$burst]" || true)"
rm -rf "$scratch/burst.hdr" "$scratch/burst"
passed="$(printf '%s\n' "$statuses" | grep -c '^200$' || true)"
refused="$(printf '%s\n' "$statuses" | grep -c '^429$' || true)"
if [ "$passed" != "$per_token" ] || [ "$refused" != "$((burst - per_token))" ]; then
  fail "a burst of $burst at a token with a limit of $per_token: $passed got 200 and $refused got 429 ($(printf '%s\n' "$statuses" | sort | uniq -c | tr -s ' \n' ' '))"
fi
echo "deploy: $passed of a burst of $burst got 200 and $refused got 429, in $(seconds_since "$burst_started" .1f)s"

proxy_image="$IMAGE_PREFIX/proxy:local"
echo "-- deploy: the development proxies' settings load"
# Nothing here starts the development stack, so a mistake in either file would show only there.
for file in Caddyfile.dev Caddyfile.tools; do
  bounded 60 docker run --rm --label "$label" --network none --cap-drop ALL --security-opt no-new-privileges --memory 128m --pids-limit 64 \
    --env FRONT_SUBNET="$subnet" --env TOOLS_TRANSPORT=development \
    --volume "$(native "$PWD")/deploy/proxy/$file:/etc/caddy/Caddyfile:ro" "$proxy_image" \
    caddy validate --config /etc/caddy/Caddyfile >"$scratch/caddy.log" 2>&1 || fail "$file does not load: $(tail -n 3 "$scratch/caddy.log")"
done

echo "-- deploy: forwarded headers a client writes are overwritten"
# The real Caddyfile in front of an upstream that echoes what it received, on a network of its own.
# A range of its own, so the network takes nothing from Docker's default address pools, which a busy machine can run out of.
header_subnet="$(printf '%s\n' "$used_subnets $subnet" | "$PY" deploy/stack_rules.py subnet)"
bounded 60 docker network create --internal --subnet "$header_subnet" --label "$label" "$header_network" >/dev/null
echo_config='{
	admin off
	auto_https off
}
:3000 {
	respond "xff={http.request.header.X-Forwarded-For};host={http.request.header.X-Forwarded-Host};proto={http.request.header.X-Forwarded-Proto};port={http.request.header.X-Forwarded-Port};prefix={http.request.header.X-Forwarded-Prefix};forwarded={http.request.header.Forwarded}"
}'
bounded 60 docker run --detach --name "$header_echo" --label "$label" --network "$header_network" --network-alias web \
  --cap-drop ALL --security-opt no-new-privileges --memory 128m --pids-limit 64 --env ECHO_CONFIG="$echo_config" \
  --entrypoint sh "$proxy_image" -c 'printf "%s\n" "$ECHO_CONFIG" > /tmp/Caddyfile && exec caddy run --config /tmp/Caddyfile --adapter caddyfile' >/dev/null
bounded 60 docker run --detach --name "$header_proxy" --label "$label" --network "$header_network" --network-alias hdrproxy \
  --cap-drop ALL --security-opt no-new-privileges --memory 128m --pids-limit 64 \
  --env SITE_ADDRESS=http://localhost --env FRONT_SUBNET="$subnet" \
  --volume "$(native "$PWD")/deploy/proxy/Caddyfile:/etc/caddy/Caddyfile:ro" "$proxy_image" >/dev/null
bounded 60 docker run --detach --name "$header_client" --label "$label" --network "$header_network" \
  --cap-drop ALL --security-opt no-new-privileges --memory 32m --pids-limit 16 --entrypoint sleep "$proxy_image" 600 >/dev/null
client_address="$(bounded 30 docker inspect --format '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$header_client")"
clean="xff=$client_address;host=localhost;proto=http;port=;prefix=;forwarded="
seen=""
for attempt in 1 2 3 4 5 6 7 8 9 10; do
  seen="$(bounded 20 docker exec "$header_client" wget -q -O- --header 'Host: localhost' http://hdrproxy/ 2>/dev/null || true)"
  [ -n "$seen" ] && break
  sleep 1
done
if [ "$seen" != "$clean" ]; then
  fail "a plain request through the public route reached its upstream as '$seen', not '$clean'"
fi
for spoof in 'X-Forwarded-For: 203.0.113.7' 'X-Forwarded-Host: evil.example.invalid' 'X-Forwarded-Proto: https' \
  'X-Forwarded-Port: 4444' 'X-Forwarded-Prefix: /evil' 'Forwarded: for=203.0.113.8;host=evil.example.invalid'; do
  seen="$(bounded 20 docker exec "$header_client" wget -q -O- --header 'Host: localhost' --header "$spoof" http://hdrproxy/)"
  if [ "$seen" != "$clean" ]; then
    fail "the header '$spoof' reached the upstream: '$seen'"
  fi
done
# The private listener answers a peer inside the front network only: from anywhere else, nothing at all.
answered="$(bounded 20 docker exec "$header_client" wget -S -q -O /dev/null --timeout 5 --tries 1 http://hdrproxy:8081/api/v1/me 2>&1 || true)"
case "$answered" in
  *HTTP/*) fail "the private listener answered a peer outside the front network: $answered" ;;
esac
bounded 60 docker rm -f -v "$header_echo" "$header_proxy" "$header_client" >/dev/null
bounded 60 docker network rm "$header_network" >/dev/null
echo "deploy: every forwarding header is written by the proxy"

echo "-- deploy: the API counts requests by the browser's address"
for client in "$client_a" "$client_b"; do
  bounded 60 docker run --detach --name "$client" --label "$label" --network "${project}_public" \
    --cap-drop ALL --security-opt no-new-privileges --memory 32m --pids-limit 16 \
    --entrypoint sleep "$proxy_image" 600 >/dev/null
done
# The status line of one request from a client container, with a forwarded address of its own choosing.
client_post() {
  bounded 30 docker exec "$1" wget -S -q -O /dev/null --timeout 10 --tries 1 --header 'Host: localhost' \
    --header 'Content-Type: application/json' --header "Origin: $origin" \
    --header "X-Forwarded-For: $4" --post-data "$3" "$2" 2>&1 | sed -n 's/^ *HTTP\/[0-9.]* \([0-9]*\).*/\1/p' | head -n 1 || true
}
# Sign-in allows 5 tries a minute per email and address. Client A spends them, each time naming a
# different address in its own header, which must change nothing; client B has an address of its own.
# Only the expected statuses pass: a wrong password is 401 and the limit is 429.
for step in web api; do
  case "$step" in
    web) url="http://proxy/session/login"; address_prefix="198.51.100" ;;
    api) url="http://proxy/api/v1/login"; address_prefix="203.0.113" ;;
  esac
  body="$(printf '{"email":"%s@example.invalid","password":"wrong-password-123"}' "$step")"
  for n in 1 2 3 4 5; do
    answer="$(client_post "$client_a" "$url" "$body" "$address_prefix.$n")"
    if [ "$answer" != "401" ]; then
      fail "client A's try $n through $step answered '${answer:-nothing}', not 401"
    fi
  done
  answer="$(client_post "$client_a" "$url" "$body" "$address_prefix.6")"
  if [ "$answer" != "429" ]; then
    fail "client A's sixth try through $step answered '${answer:-nothing}', not 429: a forwarded address chosen by the client is trusted"
  fi
  answer="$(client_post "$client_b" "$url" "$body" "$address_prefix.9")"
  if [ "$answer" != "401" ]; then
    fail "client B's first try through $step answered '${answer:-nothing}', not 401: the limit counts the proxy's address, not the browser's"
  fi
done
# The private listener is for the web server alone: from outside it gives no answer, which is no status.
answer="$(client_post "$client_b" "http://proxy:8081/api/v1/login" '{"email":"direct@example.invalid","password":"x"}' "192.0.2.1")"
if [ -n "$answer" ]; then
  fail "the private listener answered a client outside the front network with $answer"
fi
# The same count through the host's published port, where the address is the host's.
host_body='{"email":"host@example.invalid","password":"wrong-password-123"}'
for n in 1 2 3 4 5 6; do
  answer="$(status_of --request POST "$base/api/v1/login" --header 'Content-Type: application/json' \
    --header 'Accept: application/json' --header "X-Forwarded-For: 192.0.2.$n" --data "$host_body")"
  expected=401
  [ "$n" = "6" ] && expected=429
  if [ "$answer" != "$expected" ]; then
    fail "try $n through the published port answered $answer, not $expected"
  fi
done
echo "deploy: limits follow the browser's address; a forwarded address a client writes is ignored"
bounded 60 docker rm -f -v "$client_a" "$client_b" >/dev/null

echo "-- deploy: the database logs no row of a failed statement"
sentinel="sentinel-9f3a61c2"
dbsql <<SQL >/dev/null
insert into users (id, name, email, password) values (9001, 'x', '$sentinel@example.invalid', 'x');
SQL
if refused="$(dbsql 2>&1 <<SQL
insert into users (id, name, email, password) values (9002, 'x', '$sentinel@example.invalid', 'x');
SQL
)"; then
  fail "the failing insert did not fail"
fi
case "$refused" in
  *"duplicate key"* | *"violates unique"*) ;;
  *) fail "the insert failed for another reason: $refused" ;;
esac
dbsql >/dev/null <<SQL
delete from users where id = 9001;
SQL
db_log="$(cap=60 compose logs --no-color db 2>&1)"
case "$db_log" in
  *"$sentinel"*) fail "the database log holds the value of a failed insert" ;;
esac
case "$db_log" in
  *"duplicate key"*) ;;
  *) fail "the database log shows no error at all, so the check proves nothing" ;;
esac

# What the restore must reproduce: roles, extensions, row security, policies, grants and functions.
cat > "$scratch/catalogue.sql" <<'SQL'
select 'role', rolname, rolsuper, rolinherit, rolcreaterole, rolcreatedb, rolcanlogin, rolreplication, rolbypassrls
  from pg_roles where rolname in (current_setting('app.owner_role', true), current_setting('app.app_role', true)) order by 2;
select 'extension', extname from pg_extension order by 2;
select 'row security', relname, relrowsecurity, relforcerowsecurity from pg_class
  where relnamespace = 'public'::regnamespace and relkind = 'r' order by 2;
select 'policy', tablename, policyname, cmd, roles::text, qual, with_check from pg_policies order by 2, 3;
select 'grant', relname, coalesce(relacl::text, '') from pg_class
  where relnamespace = 'public'::regnamespace and relkind in ('r', 'S') order by 2;
select 'function', proname, prosecdef, coalesce(proacl::text, '') from pg_proc
  where pronamespace = 'public'::regnamespace order by 2;
SQL
catalogue() {
  # The two role names are set for the session, so the first query can name them.
  { printf "select set_config('app.owner_role', '%s', false), set_config('app.app_role', '%s', false);\n" feedback_owner feedback; cat "$scratch/catalogue.sql"; } \
    | dbsql | sed 1d
}
# The row of the second workspace is invisible with the first one's context, and visible with its own.
workspace_rows() {
  printf "begin;\nselect set_config('app.workspace_id', '%s', true);\nselect count(*) from memberships where workspace_id = %s;\ncommit;\n" "$1" "$2" \
    | dbsql_as_app feedback | tail -n 1
}
catalogue > "$scratch/catalogue.before"
if [ ! -s "$scratch/catalogue.before" ] || ! grep -q '^policy|' "$scratch/catalogue.before" || ! grep -q '^role|feedback_owner|' "$scratch/catalogue.before"; then
  fail "the catalogue listing of the source has no roles or policies"
fi
check_workspaces() {
  [ "$(workspace_rows 1 2)" = "0" ] || fail "$1: the first workspace sees a row of the second"
  [ "$(workspace_rows 2 2)" = "1" ] || fail "$1: the second workspace does not see its own row"
  [ "$(workspace_rows '' 2)" = "0" ] || fail "$1: a session without a workspace sees a row"
}
check_workspaces "source"

echo "-- deploy: a vector and an investigation waiting for approval, to find again after the restore"
# The bridge is not started, so the vector is written here; its width is the column's own.
dbsql >/dev/null <<SQL || fail "the vector could not be stored"
with model as (insert into models (task, name, revision, file_hash) values ('embed', 'deploy-check', '1', repeat('0', 64)) returning id),
  source as (insert into sources (workspace_id, name, column_mapping) values ($workspace, 'Restore check', '{}') returning id),
  comment as (insert into comments (workspace_id, source_id, masked_text, dedup_key)
    select $workspace, id, 'The parcel was late.', repeat('1', 64) from source returning id)
insert into embeddings (workspace_id, comment_id, model_id, embedding)
  select $workspace, comment.id, model.id, (select array_agg(n::real / 384) from generate_series(1, 384) n)::vector from comment, model;
SQL
paused="$(exec_in app php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$app->make(App\Support\WorkspaceContext::class)->set((int) $argv[1]);
$theme = App\Models\Theme::query()->create(["name" => "Restore", "status" => "active", "named_by" => "person"]);
$run = App\Models\AgentRun::query()->create(["theme_id" => $theme->id, "started_by" => App\Models\Membership::query()->firstOrFail()->user_id, "status" => "running"]);
echo "$run->id $theme->id";
' "$workspace")" || fail "the investigation to pause was not made"
[[ "$paused" =~ ^([0-9]+)\ ([0-9]+)$ ]] || fail "missing ids of the investigation to pause and its theme"
paused="${BASH_REMATCH[1]}"
about="${BASH_REMATCH[2]}"
# The analyst's own graph writes the checkpoints; only the steps that need a model server are stood in for.
bounded 60 docker exec -i "$(compose ps -q analyst)" python - "$paused" "$about" <<'PY' || fail "the investigation did not pause"
import os
import sys
import time

from analyst import graph
from analyst.investigation import CEILINGS
from analyst.settings import load_settings


def gather(state, tools):
    state.update(next="verify", pending=[])


def verify(state):
    state.update(next="approval", brief={"text": "Check the depot."})


graph.gather, graph.verify = gather, verify
settings = load_settings(os.environ)
data = {"run_id": int(sys.argv[1]), "theme_id": int(sys.argv[2]), "token": "", "limits": CEILINGS, "alert_week": None}
answer = graph.run("agent.investigate", data, settings.investigation, settings.model_server, time.monotonic() + 30)
assert answer == {"outcome": "awaiting_approval", "brief": {"text": "Check the depot."}}, answer.get("outcome")
PY
dbsql >/dev/null <<SQL || fail "the draft to decide was not stored"
update agent_runs set status = 'awaiting_approval' where id = $paused;
insert into drafts (workspace_id, agent_run_id, type, text, brief, status) values ($workspace, $paused, 'internal_ticket', 'Check the depot.', '{"evidence": []}', 'pending');
SQL
# The vectors and everything the paused run keeps, as counts and one digest of whole rows.
kept() {
  dbsql <<SQL
select 'vectors', count(*), md5(string_agg(md5(t::text), ',' order by md5(t::text))) from embeddings t;
select 'checkpoints', count(*), md5(string_agg(md5(t::text), ',' order by md5(t::text))) from public_checkpoints.checkpoints t where run_id = $paused;
select 'values', count(*), md5(string_agg(md5(t::text), ',' order by md5(t::text))) from public_checkpoints.checkpoint_blobs t where run_id = $paused;
select 'writes', count(*), md5(string_agg(md5(t::text), ',' order by md5(t::text))) from public_checkpoints.checkpoint_writes t where run_id = $paused;
SQL
}
kept > "$scratch/kept.before"
if [ "$(grep -c -E '^(vectors|checkpoints|values|writes)\|[1-9][0-9]*\|[0-9a-f]{32}$' "$scratch/kept.before")" != "4" ]; then
  fail "the dump would hold no vector or no checkpoint: $(cut -d '|' -f 1,2 "$scratch/kept.before" | tr '\n' ' ')"
fi

echo "-- deploy: backup"
count_users() {
  dbsql <<'SQL' | tr -d '[:space:]'
select count(*) from users;
SQL
}
before="$(count_users)"
if [ "$before" != "2" ]; then
  fail "expected two accounts before the backup, found ${before:-none}"
fi
dump_mode="$(compose exec -T backup sh -c 'rm -f /backups/*; backup.sh >/dev/null && ls -l /backups | tail -n 1 | cut -c1-10')"
if [ "$(printf '%s' "$dump_mode" | tr -d '\r')" != "-rw-------" ]; then
  fail "the dump is not readable by its owner alone: $dump_mode"
fi
dump="$(compose exec -T backup restore.sh | tr -d '\r' | sed -n 1p)"
case "$dump" in
  *.dump) ;;
  *) fail "no dump listed after the backup" ;;
esac
echo "deploy: dump $dump"

echo "-- deploy: restore refusals"
# Anything connected to the database stops a restore.
refusal="$(compose exec -T backup restore.sh "$dump" "--replace=feedback" 2>&1)" && fail "restore ran while the API was connected"
case "$refusal" in
  *"other connection"*) ;;
  *) fail "restore refused for another reason than a connected client: $refusal" ;;
esac
# A filename alone is not consent.
if compose exec -T backup restore.sh "$dump" >/dev/null 2>&1; then
  fail "restore ran without --replace"
fi
if compose exec -T backup restore.sh "$dump" "--replace=other" >/dev/null 2>&1; then
  fail "restore ran with another database named"
fi
# With the API stopped: a truncated dump, whose catalogue still reads, is refused and changes nothing.
cap=120 compose stop proxy tools web app worker scheduler analyst >"$scratch/compose.log" 2>&1 || fail "the services did not stop"
compose exec -T backup sh -c 'size=$(wc -c < "/backups/$1"); head -c $((size - 1024)) "/backups/$1" > /backups/truncated.dump' sh "$dump"
refusal="$(compose exec -T backup restore.sh truncated.dump "--replace=feedback" 2>&1)" && fail "a truncated dump was restored"
case "$refusal" in
  *"feedback is unchanged"*) ;;
  *) fail "the truncated dump was not refused at the restore: $refusal" ;;
esac
[ "$(count_users)" = "2" ] || fail "a refused restore changed the database"
leftover="$(dbsql <<'SQL' | tr -d '[:space:]'
select count(*) from pg_database where datname like 'feedback\_restore\_%';
SQL
)"
[ "$leftover" = "0" ] || fail "a refused restore left $leftover half-made database(s)"
compose exec -T backup rm -f /backups/truncated.dump

echo "-- deploy: restore drill"
# A new machine: the dump is copied out, then the database volume and the dumps volume are destroyed.
bounded 60 docker compose --project-name "$project" --env-file "$settings_native" -f compose.yaml cp "backup:/backups/$dump" "$(native "$scratch")/$dump"
compose down --timeout 10 >"$scratch/compose.log" 2>&1
bounded 60 docker volume rm "${project}_db_data" "${project}_backups" >/dev/null
cap=$((WAIT_SECONDS + 60)) compose up --detach --wait --wait-timeout "$WAIT_SECONDS" db >"$scratch/compose.log" 2>&1 || fail "the new database did not start"
cap=60 compose run --rm --no-deps -T db-init >"$scratch/compose.log" 2>&1 || fail "the roles were not made in the new database"
# The documented import: the archive goes in on standard input and comes out owned by the restore user.
cap=60 compose run --rm --no-deps -T backup import.sh "$dump" < "$scratch/$dump" >"$scratch/compose.log" 2>&1 || fail "the dump could not be imported into the new volume"
listed="$(cap=60 compose run --rm --no-deps -T backup restore.sh | tr -d '\r' | sed -n 1p)"
[ "$listed" = "$dump" ] || fail "the imported dump is not listed: '$listed'"
cap=120 compose run --rm --no-deps -T backup restore.sh "$dump" "--replace=feedback" 2>&1 || fail "the restore failed"
# Before anything migrates: what the restore made is what was dumped.
[ "$(echo 'select count(*) from public_checkpoints.checkpoint_migrations' | dbsql)" = 10 ] || fail "checkpoint schema was not restored"
kept > "$scratch/kept.after"
cmp -s "$scratch/kept.before" "$scratch/kept.after" || fail "the restored vectors or checkpoints differ from the source's"
# The documented count, by hand.
counted="$(cap=60 compose run --rm --no-deps -T backup verify.sh "$dump" feedback 2>&1)" || fail "the restored rows differ from the dump's: $counted"
[[ "$counted" =~ with\ [1-9][0-9]*\ vectors\ and\ [1-9][0-9]*\ checkpoints ]] || fail "the count found no vector or no checkpoint: $counted"
# One vector short: the count says which table, and no row. Nothing after this reads the vector.
vectors="$(dbsql <<< 'select count(*) from embeddings')"
dbsql >/dev/null <<< 'delete from embeddings where id = (select min(id) from embeddings)'
short="$(cap=60 compose run --rm --no-deps -T backup verify.sh "$dump" feedback 2>&1)" && fail "the count passed with a vector missing"
case "$short" in
  *"verify: public.embeddings has $((vectors - 1)) rows, the dump has $vectors"*) ;;
  *) fail "the count failed for another reason than the missing vector: $short" ;;
esac
catalogue > "$scratch/catalogue.after"
if ! cmp -s "$scratch/catalogue.before" "$scratch/catalogue.after"; then
  diff "$scratch/catalogue.before" "$scratch/catalogue.after" >&2 || true
  fail "the restored catalogue differs from the source's"
fi
check_workspaces "restored"
[ "$(count_users)" = "2" ] || fail "expected two accounts after the restore"
if ! cap=$((WAIT_SECONDS + 120)) compose up --detach --wait --wait-timeout "$WAIT_SECONDS" \
  proxy tools web app worker scheduler db backup analyst >"$scratch/compose.log" 2>&1; then
  fail "the stack did not become healthy on the restored database"
fi
sign_in
# The restored checkpoints carry the investigation to its end: a decision is taken, and they are gone.
(umask 077; printf 'Authorization: Bearer %s\n' "$token" > "$scratch/auth.hdr")
[ "$(api --request POST "$v1/investigations/$paused/reject" --header 'Content-Type: application/json' --data '{"revision":1}')" = "200" ] \
  || fail "the restored investigation took no decision: $(cat "$scratch/answer.json")"
rm -f "$scratch/auth.hdr"
cap=60 dbsql <<SQL || fail "the restored investigation did not finish from its checkpoints"
do \$\$
begin
  for i in 1..400 loop
    if exists (select from agent_runs where id = $paused and status = 'rejected')
      and not exists (select from public_checkpoints.checkpoints where run_id = $paused) then return; end if;
    perform pg_sleep(0.1);
  end loop;
  raise exception 'The restored investigation is still open';
end
\$\$;
SQL
echo "deploy: restored on a new machine; the catalogue, the vectors and the checkpoints match, a paused investigation finishes, workspaces stay apart, the account signs in again"

if [ "${CHECK_LLM:-0}" = "1" ]; then
  llm_step
fi

echo "deploy: the whole step took $((SECONDS - started))s"
echo "-- deploy: passed"
