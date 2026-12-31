#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
export MSYS_NO_PATHCONV=1
mode=real
part=development
choice=both
language=
while [ "$#" -gt 0 ]; do
  case "$1" in
    masking|sentiment|both) choice="$1" ;;
    --held-out) part=held-out ;;
    --fixture) mode=demo ;;
    --language)
      if [ "$#" -lt 2 ] || [ -z "$2" ] || [[ "$2" == --* ]]; then
        echo "--language requires DIR" >&2
        exit 2
      fi
      shift
      language="$1"
      ;;
    *) echo "usage: run_experiments.sh [masking|sentiment|both] [--held-out] [--language DIR]" >&2; exit 2 ;;
  esac
  shift
done
if [ "$mode" = demo ] && { [ "$part" != development ] || [ -n "$language" ]; }; then
  echo "--fixture cannot use --held-out or --language" >&2
  exit 2
fi
if [ "$choice" != sentiment ] && [ "$part" = held-out ]; then
  echo "--held-out requires sentiment because masking has no split" >&2
  exit 2
fi
if [ -n "$language" ]; then
  if [ "$choice" = masking ]; then
    echo "--language requires sentiment" >&2
    exit 2
  fi
  for file in "$language/sentences.jsonl" "$language/reviews.jsonl"; do
    if [ ! -f "$file" ] || [ -L "$file" ]; then
      echo "--language requires sentences.jsonl and reviews.jsonl as plain files" >&2
      exit 2
    fi
  done
fi
case "${CHECK_BRIDGE_MODELS:-}" in
  ""|/*|[A-Za-z]:/*|[A-Za-z]:\\*) ;;
  *) echo "CHECK_BRIDGE_MODELS must be an absolute path" >&2; exit 2 ;;
esac
if ! docker info >/dev/null 2>&1; then
  if [ "$mode" = demo ] && [ "${CHECK_REQUIRE_DOCKER:-0}" != 1 ]; then
    echo "skipped: docker not found"
    exit 0
  fi
  echo "docker is unavailable" >&2
  exit 1
fi

suffix="$(printf '%04x%04x%04x' "$RANDOM" "$RANDOM" "$RANDOM")"
run="fa-experiments-$suffix"
label="feedback-analyser.check=$run"
network="$run-net"
work="$run-work"
app="$run:app"
tool="$run:tool"
created_images=()
created_volumes=()
created_containers=()
source scripts/bridge.sh
cleanup() {
  local status=$? left="" resource
  trap - EXIT INT TERM HUP
  set +e
  for resource in $(docker ps -aq --filter "label=$label"); do
    docker rm -fv "$resource" >/dev/null || left="$left $resource"
  done
  for resource in $(docker network ls -q --filter "label=$label"); do
    docker network rm "$resource" >/dev/null || left="$left $resource"
  done
  for resource in ${created_images[@]+"${created_images[@]}"}; do
    if [ "$(docker image inspect "$resource" --format '{{index .Config.Labels "feedback-analyser.check"}}')" != "$run" ]; then
      continue
    fi
    docker image rm "$resource" >/dev/null || left="$left $resource"
  done
  for resource in $(docker volume ls -q --filter "label=$label"); do
    docker volume rm "$resource" >/dev/null || left="$left $resource"
  done
  for resource in "ps -aq" "network ls -q" "images -q" "volume ls -q"; do
    if ! found="$(docker $resource --filter "label=$label")" || [ -n "$found" ]; then
      left="$left $resource $found"
    fi
  done
  if [ -n "$left" ]; then
    echo "clean-up of $run left behind:$left" >&2
    if [ "$status" = 0 ]; then status=1; fi
  fi
  exit "$status"
}
trap cleanup EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM

experiments=("$choice")
if [ "$choice" = both ]; then experiments=(masking sentiment); fi
fixture=()
demo=()
mounts=()
commit=fixture
modified=()
if [ "$mode" = demo ]; then
  fixture=(--fixture)
  demo=(--demo)
  echo "fixture only"
else
  PY=""
  for candidate in python3 python; do
    # A name can exist but not run (a store stub), so probe it and its version.
    if "$candidate" -c 'import sys; sys.exit(0 if sys.version_info >= (3, 10) else 1)' >/dev/null 2>&1; then
      PY="$candidate"
      break
    fi
  done
  if [ -z "$PY" ]; then
    echo "no working Python 3.10 or newer found as python3 or python" >&2
    exit 1
  fi
  commit="$(git rev-parse HEAD)"
  changes="$(git status --porcelain --untracked-files=all -- . ':(exclude)eval/results/')"
  if [ -n "$changes" ]; then
    modified=(--modified)
    echo "commit $commit modified=true"
  else
    echo "commit $commit modified=false"
  fi
  datasets=()
  if [ "$choice" != sentiment ]; then datasets+=(--only bridge-ner-fixtures); fi
  if [ "$choice" != masking ]; then datasets+=(--only uci-sentiment-sentences --only amazon-polarity); fi
  data="${FEEDBACK_DATA_DIR:-$PWD/eval/data}"
  "$PY" -B scripts/fetch_data.py fetch --data-dir "$data" "${datasets[@]}"
  "$PY" -B scripts/fetch_data.py verify --require-all --data-dir "$data" "${datasets[@]}"
  mounts+=(-v "$(cd "$data" && pwd -W 2>/dev/null || pwd):/data:ro")
fi

docker build --quiet --label "$label" --build-context retrieval=packages/retrieval --tag "$app" app >/dev/null
created_images+=("$app")
docker build --quiet --label "$label" --build-context evaluation=packages/evaluation --tag "$tool" eval >/dev/null
created_images+=("$tool")
docker network create --label "$label" "$network" >/dev/null
created_volumes+=("$work")
owned_volume "$work"

offline() {
  docker run --rm --name "$run-tool" --label "$label" --network none \
    -v "$work:/work" ${mounts[@]+"${mounts[@]}"} "$tool" "$@"
}
if [ "$mode" = demo ]; then
  offline python -m unittest -q test_experiments test_questions
  offline python -m questions verify
fi
limit="$(docker run --rm --name "$run-limit" --label "$label" --network none --entrypoint php "$app" -r 'require "vendor/autoload.php"; echo (require "config/sentiment.php")["text_chars"];')"
offline chown 82:82 /work
start_bridge "$mode"
app_mounts=()
if [ "$mode" = real ]; then app_mounts=(-v "$models:/bridge-models:ro"); fi
predict() {
  local stage="$1" system="$2" group="$3" number="$4"
  local output="/work/$group/$system-$number"
  shift 4
  docker run --rm --name "$run-predict" --label "$label" --network "$network" \
    -v "$work:/work" ${app_mounts[@]+"${app_mounts[@]}"} \
    -e "BRIDGE_URL=http://$bridge:8090" -e "BRIDGE_TOKEN=$bridge_token" \
    -e BRIDGE_REQUEST_TIMEOUT_MS=10000 -e MASK_MODEL_MANIFEST_DIR=/bridge-models/models \
    --entrypoint sh "$app" -c 'date -u +%FT%TZ > "$1.date" && shift && exec php artisan evaluation:predict "$@"' sh "$output" "$stage" \
    --input="/work/$group/input.jsonl" --output="$output.jsonl" ${demo[@]+"${demo[@]}"} "$@"

}

status=0
for experiment in "${experiments[@]}"; do
  groups="$(offline python experiments.py prepare "$experiment" --limit "$limit" --part "$part" ${fixture[@]+"${fixture[@]}"})"
  for group in $groups; do
    offline chown 82:82 "/work/$group"
    for number in 1 2 3; do
      if [ "$experiment" = masking ]; then
        predict mask default "$group" "$number"
        predict mask lower "$group" "$number" --min-score=0.5
      else
        predict sentiment classify "$group" "$number"
      fi
    done
    base_mounts=(${mounts[@]+"${mounts[@]}"})
    options=(--results /work/results)
    if [ "$mode" = real ]; then
      result="eval/results/$experiment"
      if [ -d "$result/$group" ] && [ ! -L "$result/$group" ] && [ "$part" = development ]; then
        result="$result/$run"
      fi
      if [ "$part" = held-out ]; then result="$result/held-out"; fi
      for parent in eval eval/results "eval/results/$experiment" "$result"; do
        if [ -L "$parent" ]; then echo "refused linked results directory" >&2; exit 2; fi
      done
      mkdir -p "$result"
      if [ -e "$result/$group" ] || [ -L "$result/$group" ]; then
        echo "results already exist for $group" >&2
        exit 2
      fi
      options=(--results /results)
      mounts+=(-v "$(cd "$result" && pwd -W 2>/dev/null || pwd):/results")
    fi
    if [ -n "$language" ] && [ "$experiment" = sentiment ] && [ "$group" != robustness ]; then
      mounts+=(-v "$(cd "$language" && pwd -W 2>/dev/null || pwd)/$group.jsonl:/language:ro")
      options+=(--language /language)
    fi
    code=0
    offline python experiments.py score "$experiment" --group "$group" --part "$part" \
      --limit "$limit" "${options[@]}" ${fixture[@]+"${fixture[@]}"} --commit "$commit" ${modified[@]+"${modified[@]}"} \
      --app "$(docker image inspect "$app" --format '{{.Id}}')" --bridge "$bridge_image" \
      --tool "$(docker image inspect "$tool" --format '{{.Id}}')" || code=$?
    if [ "$code" = 10 ] && [ "$mode" = real ] && [ "$group" = synthetic ]; then
      echo "masking threshold missed" >&2
      status=1
    elif [ "$code" != 0 ]; then
      exit "$code"
    fi
    if [ "$mode" = real ]; then
      echo "wrote $result/$group"
    fi
    mounts=(${base_mounts[@]+"${base_mounts[@]}"})
  done
done
exit "$status"
