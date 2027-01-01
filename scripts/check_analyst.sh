#!/usr/bin/env bash
# Checks analyst/ inside containers: a check image holds that folder and packages/themes, which
# the service imports, and nothing else of the repository, and runs lint, types and tests with no external
# network; then the production image is built and started once with its hardening flags to run
# a test job and two grouping jobs.
# The script first tests its own clean-up against a stand-in for docker, so that runs everywhere.
# CHECK_REQUIRE_DOCKER=1 makes a missing docker a failure instead of a skip.
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

# Git Bash would rewrite the container paths given to docker.
export MSYS_NO_PATHCONV=1

# A name is looked at in clean-up only once this run has tried to create it.
tried_check_image=0
tried_run_image=0
tried_runner=0
tried_database=0
database=""
tried_service=0
check_image=""
run_image=""
runner=""
service=""
selftest_dir=""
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
    # Gone only when the daemon was reached and said this very object does not exist.
    "Error response from daemon: No such $1: $5" | "Error: No such $1: $5") ;;
    # Anything else (no daemon, no context, a timeout) says nothing about the object.
    *) left="$left $1:$5(could-not-be-inspected)" ;;
  esac
}

# cleanup STATUS: the exit status comes as an argument, so ignoring signals is its first line.
cleanup() {
  trap '' INT TERM
  local status="$1"
  if [ -n "$selftest_dir" ]; then
    rm -rf "$selftest_dir"
  fi
  drop container "$tried_runner" "container inspect" "rm -f -v" "$runner"
  drop container "$tried_database" "container inspect" "rm -f -v" "$database"
  drop container "$tried_service" "container inspect" "rm -f -v" "$service"
  drop image "$tried_run_image" "image inspect" "image rm" "$run_image"
  drop image "$tried_check_image" "image inspect" "image rm" "$check_image"
  if [ -n "$left" ]; then
    echo "clean-up failed, left behind or not verified:$left" >&2
    # A run whose checks passed still fails, so what was left is not overlooked.
    if [ "$status" -eq 0 ]; then
      status=1
    fi
  fi
  trap - EXIT
  exit "$status"
}

# wait_healthy NAME TRIES: 0 once healthy, 1 if it never is, 2 as soon as docker cannot say.
wait_healthy() {
  local state
  for _ in $(seq 1 "$2"); do
    if ! state="$(docker inspect --format '{{.State.Health.Status}}' "$1")"; then
      return 2
    fi
    if [ "$state" = "healthy" ]; then
      return 0
    fi
    sleep 1
  done
  return 1
}

# Set before anything exists that clean-up would have to remove.
trap 'cleanup $?' EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

# Self-test child: interrupted, then again during clean-up, it must still remove all five.
if [ "${ANALYST_CHECK_SELFTEST_MODE:-}" = "interrupt" ]; then
  runner=name-1 database=name-5 service=name-2 run_image=name-3 check_image=name-4
  tried_runner=1 tried_database=1 tried_service=1 tried_run_image=1 tried_check_image=1
  docker() {
    if [ "$2" = "inspect" ]; then
      return 0
    fi
    kill -INT $$
    kill -TERM $$
    echo "$*" >>"$ANALYST_CHECK_SELFTEST_DIR/removed"
  }
  kill -INT $$
  echo "not interrupted" >>"$ANALYST_CHECK_SELFTEST_DIR/removed"
  exit 0
fi

# Self-test child: ended by a signal while its own temporary directory exists.
if [ "${ANALYST_CHECK_SELFTEST_MODE:-}" = "directory" ]; then
  selftest_dir="$(mktemp -d)"
  echo "$selftest_dir" >"$ANALYST_CHECK_SELFTEST_DIR/child-directory"
  kill -TERM $$
  exit 0
fi

selftest_fail() {
  echo "check_analyst.sh self-test: $1" >&2
  exit 1
}

# expect_left WANT "INSPECT ERROR" REMOVE_STATUS: what one drop leaves, given docker's answers.
expect_left() {
  left=""
  fake_inspect="$2"
  fake_remove="$3"
  drop container 1 "container inspect" "rm -f -v" name-1
  if [ "$left" != "$1" ]; then
    selftest_fail "inspect answer '$2', removal status $3: left '$left', wanted '$1'"
  fi
}

# expect_health WANT ANSWER...: what wait_healthy returns for docker's answers in turn.
expect_health() {
  local want="$1" got=0
  shift
  printf '%s\n' "$@" >"$selftest_dir/health-answers"
  wait_healthy name-1 2 || got=$?
  if [ "$got" -ne "$want" ]; then
    selftest_fail "health answers '$*': wait_healthy returned $got, wanted $want"
  fi
}

selftest() {
  local unverified status removed wanted child
  selftest_dir="$(mktemp -d)"
  # A stand-in for docker until the end of this function; nothing real is touched.
  docker() {
    local answer
    if [ "$1" = "inspect" ]; then
      # The health loop: the next scripted answer, where "fail" is a docker that cannot say.
      answer="$(head -n 1 "$selftest_dir/health-answers")"
      sed -i '1d' "$selftest_dir/health-answers"
      if [ "$answer" = "fail" ]; then
        return 1
      fi
      echo "$answer"
      return 0
    fi
    if [ "$2" = "inspect" ]; then
      if [ -n "$fake_inspect" ]; then
        echo "$fake_inspect" >&2
        return 1
      fi
      return 0
    fi
    return "$fake_remove"
  }
  unverified=" container:name-1(could-not-be-inspected)"
  expect_left "" "" 0
  expect_left " container:name-1" "" 1
  expect_left "" "Error response from daemon: No such container: name-1" 0
  expect_left "" "Error: No such container: name-1" 0
  # The daemon was not reached, or spoke of something else: nothing is known about the object.
  expect_left "$unverified" 'context "remote" not found' 0
  expect_left "$unverified" "Cannot connect to the Docker daemon at unix:///var/run/docker.sock." 0
  expect_left "$unverified" "error during connect: open //./pipe/docker_engine: file not found" 0
  expect_left "$unverified" "Error response from daemon: No such container: name-2" 0
  expect_left "$unverified" "Error response from daemon: No such image: name-1" 0
  expect_left "$unverified" "Error response from daemon: Not found" 0
  expect_left "$unverified" "request returned 500 Internal Server Error, no such host" 0
  left=""
  drop container 0 "container inspect" "rm -f -v" name-1
  [ -z "$left" ] || selftest_fail "a name this run never tried was looked at"

  expect_health 0 healthy
  expect_health 0 starting healthy
  expect_health 1 starting starting
  # One answer docker could not give fails the wait, even if the next would be healthy.
  expect_health 2 fail healthy
  expect_health 2 starting fail
  unset -f docker

  status=0
  ANALYST_CHECK_SELFTEST_MODE=interrupt ANALYST_CHECK_SELFTEST_DIR="$selftest_dir" \
    bash "${BASH_SOURCE[0]}" >/dev/null 2>&1 || status=$?
  removed="$(cat "$selftest_dir/removed" 2>/dev/null || true)"
  wanted="$(printf '%s\n' "rm -f -v name-1" "rm -f -v name-5" "rm -f -v name-2" "image rm name-3" "image rm name-4")"
  if [ "$status" -ne 130 ] || [ "$removed" != "$wanted" ]; then
    selftest_fail "an interrupt during clean-up cut it short (status $status, removed: $removed)"
  fi

  status=0
  ANALYST_CHECK_SELFTEST_MODE=directory ANALYST_CHECK_SELFTEST_DIR="$selftest_dir" \
    bash "${BASH_SOURCE[0]}" >/dev/null 2>&1 || status=$?
  child="$(cat "$selftest_dir/child-directory" 2>/dev/null || true)"
  if [ "$status" -ne 143 ] || [ -z "$child" ] || [ -e "$child" ]; then
    rm -rf "$child"
    selftest_fail "a signal left the temporary directory behind (status $status)"
  fi

  rm -rf "$selftest_dir"
  selftest_dir=""
  left=""
}

echo "-- self-test of the clean-up"
selftest

if ! docker info >/dev/null 2>&1; then
  if [ "${CHECK_REQUIRE_DOCKER:-0}" = "1" ]; then
    echo "docker not found or not running and CHECK_REQUIRE_DOCKER=1" >&2
    exit 1
  fi
  echo "skipped: docker not found or not running"
  exit 0
fi

if ! command -v curl >/dev/null 2>&1; then
  echo "curl is needed for the container smoke test" >&2
  exit 1
fi

# Time and process id repeat across machines that share a daemon; the random part does not.
suffix="$(od -An -N6 -tx1 /dev/urandom | tr -d ' \n')"
if [ "${#suffix}" -ne 12 ]; then
  echo "could not read a random suffix for the resource names" >&2
  exit 1
fi
project="fa-analyst-check-$(date +%s)-$$-${suffix}"
check_image="fa-analyst-check:${project}"
run_image="fa-analyst-run:${project}"
runner="${project}-run"
service="${project}-svc"
# Not a secret: it protects a throwaway container that lives for this run on loopback.
token="check-${suffix}-$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')"

echo "-- build the check image from analyst/ and packages/themes/"
tried_check_image=1
docker build --quiet --target check --build-context themes=packages/themes --tag "$check_image" analyst >/dev/null

step() {
  echo "-- $1"
  shift
  tried_runner=1
  # No network: nothing the checks run may need one. The tmpfs keeps tool caches off the layer.
  docker run --rm --name "$runner" --network none --tmpfs /tmp "$check_image" "$@"
}

step "ruff check" python -m ruff check .
step "ruff format" python -m ruff format --check .
step "mypy strict" python -m mypy
echo "-- pytest against a private PostgreSQL"
database="$project-db"
tried_database=1
postgres_image="pgvector/pgvector@sha256:484e838076e04939d27d3e176e91c86eea96236126023be8d3059761122e579f" # 0.8.7-pg16
docker run --detach --name "$database" --network none --tmpfs /var/lib/postgresql/data \
  -e POSTGRES_DB=analyst_test -e POSTGRES_USER=check_admin -e POSTGRES_PASSWORD=check-only-not-a-secret \
  "$postgres_image" >/dev/null
deadline=$((SECONDS + 60))
until docker exec "$database" pg_isready -q -h 127.0.0.1 -U check_admin -d analyst_test; do
  if [ "$SECONDS" -ge "$deadline" ]; then
    echo "the database did not become ready" >&2
    docker logs --tail 20 "$database" >&2 || true
    exit 1
  fi
  sleep 1
done
psql_args=(-q -v ON_ERROR_STOP=1 -U check_admin -d analyst_test)
provision() {
  docker exec -i -e DB_PASSWORD=check-only-app -e DB_MIGRATION_PASSWORD=check-only-owner \
    -e ANALYST_TOKEN="test-token-$(printf 'x%.0s' {1..30})" "$database" psql "${psql_args[@]}" \
    -v owner=analyst_owner -v app=analyst_app -f - < app/database/roles.sql
}
provision
{
  echo 'set role analyst_owner; create table agent_runs(id bigint primary key, status text);'
  sed 's/@app@/public/g;s/@store@/public_checkpoints/g;s/@analyst@/analyst_app_analyst/g' app/database/checkpoints.sql
} | docker exec -i "$database" psql "${psql_args[@]}"
docker exec "$database" psql "${psql_args[@]}" -c 'grant select on agent_runs to analyst_app_analyst'
if refusal="$(provision 2>&1)" || [[ "$refusal" != *"Unexpected analyst privileges"* ]]; then
  echo "an analyst with access to application rows was not refused" >&2
  exit 1
fi
docker exec "$database" psql "${psql_args[@]}" -c 'revoke select on agent_runs from analyst_app_analyst'
provision
docker run --rm --name "$runner" --network "container:$database" --tmpfs /tmp \
  -e PGHOST=127.0.0.1 -e PGDATABASE=analyst_test -e PGUSER=check_admin -e PGPASSWORD=check-only-not-a-secret \
  "$check_image" python -m pytest --maxfail=5
docker rm -f -v "$database" >/dev/null
tried_database=0

echo "-- build the production image"
tried_run_image=1
docker build --quiet --build-context themes=packages/themes --tag "$run_image" analyst >/dev/null

# The README's flags; --ipc none and the mqueue mount leave /tmp as the only writable place.
hardening=(
  --read-only --cap-drop ALL --security-opt no-new-privileges
  --ipc none --tmpfs /dev/mqueue:ro
  --tmpfs /tmp:rw,noexec,nosuid,nodev,size=16m
  --memory 512m --pids-limit 128
)

echo "-- start it hardened"
tried_service=1
docker run --detach --name "$service" "${hardening[@]}" \
  --health-interval 1s --health-timeout 3s \
  --publish 127.0.0.1::8080 --env "ANALYST_TOKEN=$token" \
  "$run_image" >/dev/null

address="$(docker port "$service" 8080/tcp | head -n 1)"
base="http://${address}"
auth="Authorization: Bearer ${token}"

# The dead proxy set here proves each call bypasses whatever proxy the environment names.
fetch() {
  http_proxy=http://127.0.0.1:9 HTTP_PROXY=http://127.0.0.1:9 \
    all_proxy=http://127.0.0.1:9 ALL_PROXY=http://127.0.0.1:9 no_proxy="" NO_PROXY="" \
    curl --noproxy '*' --silent --fail "$@"
}

alive=0
for _ in $(seq 1 60); do
  if fetch --max-time 2 --header "$auth" "$base/healthz" >/dev/null 2>&1; then
    alive=1
    break
  fi
  sleep 0.5
done
if [ "$alive" -ne 1 ]; then
  echo "the analyst did not answer /healthz" >&2
  docker logs "$service" >&2 || true
  exit 1
fi

health=0
wait_healthy "$service" 30 || health=$?
if [ "$health" -eq 2 ]; then
  echo "docker inspect failed while waiting for the health check" >&2
  exit 1
fi
if [ "$health" -ne 0 ]; then
  echo "the container health check did not report healthy" >&2
  docker logs "$service" >&2 || true
  exit 1
fi

ready=0
for _ in $(seq 1 60); do
  if fetch --max-time 2 --header "$auth" "$base/readyz" >/dev/null 2>&1; then
    ready=1
    break
  fi
  sleep 0.5
done
if [ "$ready" -ne 1 ]; then
  echo "the analyst did not become ready" >&2
  docker logs "$service" >&2 || true
  exit 1
fi

echo "-- look at the hardening from inside"
limits="$(docker inspect --format \
  '{{.HostConfig.Memory}} {{.HostConfig.PidsLimit}} {{.HostConfig.ReadonlyRootfs}}' "$service")"
if [ "$limits" != "536870912 128 true" ]; then
  echo "the container runs without its memory, process or read-only settings: $limits" >&2
  exit 1
fi
# Run as the service's own user, next to the service: what this cannot do, the service cannot.
docker exec -i "$service" python - <<'PROBE'
import os
import sys

problems = []


def status(pid):
    with open(f"/proc/{pid}/status") as handle:
        return dict(line.rstrip("\n").split(":\t", 1) for line in handle if ":\t" in line)


for pid in ("1", "self"):
    fields = status(pid)
    if fields["Uid"].split() != ["10001"] * 4 or fields["Gid"].split() != ["10001"] * 4:
        problems.append(f"process {pid} does not run as 10001:10001")
    if fields["Groups"].split() not in ([], ["10001"]):
        problems.append(f"process {pid} has other groups")
    for name in ("CapInh", "CapPrm", "CapEff", "CapBnd", "CapAmb"):
        if int(fields[name], 16) != 0:
            problems.append(f"process {pid} holds capabilities in {name}")
    if fields["NoNewPrivs"].strip() != "1":
        problems.append(f"process {pid} may gain privileges")

with open("/proc/self/mounts") as handle:
    mounted = [line.split()[1] for line in handle]
places = {"/", "/app", "/dev", "/dev/shm", "/dev/mqueue", "/run", "/var/tmp", "/home", "/etc"}
places.update(place for place in mounted if os.path.isdir(place))
writable = []
for place in sorted(places):
    path = os.path.join(place, "analyst-write-probe")
    try:
        os.close(os.open(path, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600))
    except OSError:
        continue
    os.unlink(path)
    writable.append(place)
if writable != ["/tmp"]:
    problems.append(f"writable places are {writable}, wanted only /tmp")

for problem in problems:
    print(problem, file=sys.stderr)
sys.exit(1 if problems else 0)
PROBE

echo "-- submit one job"
submitted="$(fetch --max-time 5 --header "$auth" \
  --header 'Content-Type: application/json' \
  --data '{"task":"test.delay","input":{"delay_ms":50}}' "$base/v1/jobs")"
job_id="$(printf '%s' "$submitted" | sed -n 's/.*"id":"\([0-9a-f]\{32\}\)".*/\1/p')"
if [ -z "$job_id" ]; then
  echo "the submit answer held no job id" >&2
  exit 1
fi
finished=0
for _ in $(seq 1 40); do
  snapshot="$(fetch --max-time 2 --header "$auth" "$base/v1/jobs/$job_id")"
  case "$snapshot" in
    *'"status":"succeeded"'*'"result":{"slept_ms":50}'*)
      finished=1
      break
      ;;
    *'"status":"failed"'* | *'"status":"timed_out"'* | *'"status":"cancelled"'*)
      break
      ;;
  esac
  sleep 0.25
done
if [ "$finished" -ne 1 ]; then
  echo "the job did not succeed with its result" >&2
  docker logs "$service" >&2 || true
  exit 1
fi

echo "-- overlap two grouping workers and retain large results under the memory limit"
docker exec -i "$service" python - <<'GROUPING'
import base64
import json
import os
import struct
import time
import urllib.request

base = "http://127.0.0.1:8080"
headers = {"Authorization": "Bearer " + os.environ["ANALYST_TOKEN"], "Content-Type": "application/json"}


def call(path, body=None):
    request = urllib.request.Request(base + path, data=body, headers=headers)
    with urllib.request.urlopen(request, timeout=5) as response:
        return response.read()


# Distinct directions, with ten 64-letter terms apiece. JSON escapes each letter to six bytes.
segments = []
for n in range(52):
    vector = [0.0] * 384
    vector[n] = 1.0
    text = " ".join(chr(0x4e00 + n * 10 + k) * 64 for k in range(10))
    segments.append({"id": str(n + 1), "vector": base64.b64encode(struct.pack("<384f", *vector)).decode(), "text": text})
payload = json.dumps({"task": "themes.group", "timeout_ms": 60000, "input": {
    "mode": "group", "engine": "plain", "bound": 0.2, "min_group_size": 1, "groups": 52,
    "dimensions": 384, "segments": segments, "themes": [], "assignments": [], "rules": [],
}}, ensure_ascii=False).encode()


def submit():
    return json.loads(call("/v1/jobs", payload))["id"]


def check(job):
    deadline = time.monotonic() + 60
    while time.monotonic() < deadline:
        body = call("/v1/jobs/" + job)
        snapshot = json.loads(body)
        if snapshot["status"] in ("running", "queued"):
            time.sleep(0.05)
            continue
        assert snapshot["status"] == "succeeded", snapshot["status"]
        assert 200000 <= len(body) <= 262144, len(body)
        result = snapshot["result"]
        assert result["outcome"] == "grouped"
        assert sorted(int(item) for theme in result["new_themes"] for item in theme["members"]) == list(range(1, 53))
        assert all(len(theme["members"]) == 1 and "centre" not in theme for theme in result["new_themes"])
        return len(body)
    raise AssertionError("grouping did not finish")


jobs = [submit(), submit()]
deadline = time.monotonic() + 10
while time.monotonic() < deadline:
    # Each worker holds at most one running job. No other tasks are in flight.
    if b"analyst_jobs_running 2\n" in call("/metrics"):
        break
    if len(jobs) < 16:
        jobs.append(submit())
    else:
        time.sleep(0.02)
else:
    raise AssertionError("two grouping workers did not overlap")

while len(jobs) < 16:
    jobs.append(submit())
sizes = [check(job) for job in jobs]
for job in jobs:
    assert json.loads(call("/v1/jobs/" + job))["status"] == "succeeded"
print(f"   two workers overlapped, {len(jobs)} retained groupings, {min(sizes)} to {max(sizes)} bytes each")
GROUPING
peak="$(docker exec "$service" cat /sys/fs/cgroup/memory.peak)"
if [[ ! "$peak" =~ ^[1-9][0-9]*$ ]] || [ "$peak" -gt 536870912 ]; then
  echo "missing or excessive memory peak" >&2
  exit 1
fi
echo "   peak memory of the container: ${peak} bytes (limit 536870912)"

echo "-- stop it"
docker stop --time 15 "$service" >/dev/null
exit_code="$(docker inspect --format '{{.State.ExitCode}}' "$service")"
if [ "$exit_code" != "0" ]; then
  echo "the analyst exited with $exit_code after SIGTERM" >&2
  docker logs "$service" >&2 || true
  exit 1
fi

echo "analyst checks passed"
