#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
export MSYS_NO_PATHCONV=1
mode=real
part=development
choice=both
language=
bounds=
sample=
private=
keep=
while [ "$#" -gt 0 ]; do
  case "$1" in
    masking|sentiment|aspects|themes|retrieval|answers|investigations|both|all) choice="$1" ;;
    --sample)
      shift
      sample="${1:?missing configuration}"
      if [[ ! "$sample" =~ ^((app|layer)-(own|plain|standard)|standard|kmeans-(app-)?(own|plain|standard)|kmeans-standard-alone)$ ]]; then
        echo "unknown sample configuration" >&2
        exit 2
      fi ;;
    --bounds)
      shift
      bounds="${1:?missing tuning file}" ;;
    --keep)
      if [ "$#" -lt 2 ] || [ -z "$2" ] || [[ "$2" == --* ]] || [ -n "$keep" ]; then
        echo "--keep requires one directory" >&2
        exit 2
      fi
      shift
      keep="$1" ;;
    --private)
      shift
      private="${1:?missing private folder}" ;;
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
    *) echo "usage: run_experiments.sh [masking|sentiment|aspects|themes|retrieval|answers|investigations|both|all] [--held-out] [--private DIR] [--keep DIR] [--language DIR] [--bounds FILE] [--sample NAME]" >&2; exit 2 ;;
  esac
  shift
done
if [ "$choice" = investigations ] && { [ "$part" != development ] || [ -n "$language$private$bounds$sample" ]; }; then
  echo "investigations takes only --fixture" >&2
  exit 2
fi
if [[ "$choice" =~ ^(investigations|answers|all)$ ]] && [ "$mode" = real ]; then
  case "${CHECK_LLM_MODELS:-}" in
    ""|/*|[A-Za-z]:/*|[A-Za-z]:\\*) ;;
    *) echo "CHECK_LLM_MODELS must be an absolute path" >&2; exit 2 ;;
  esac
  # Refused before the other experiments spend their hours.
  if [ "$choice" != answers ] && [ "$part" = development ] && { [ -L eval ] || [ -L eval/results ] || [ -L eval/results/investigations ] || [ -e eval/results/investigations ]; }; then
    echo "refused linked or existing investigation results" >&2
    exit 2
  fi
  if [ "$choice" != investigations ] && { [ -L eval ] || [ -L eval/results ] || [ -L eval/results/answers ] || [ -e eval/results/answers ]; }; then
    echo "refused linked or existing answer results" >&2
    exit 2
  fi
fi
if [ "$mode" = demo ] && { [ "$part" != development ] || [ -n "$language" ]; }; then
  echo "--fixture cannot use --held-out or --language" >&2
  exit 2
fi
if [[ "$choice" =~ ^(masking|answers|both|all)$ ]] && [ "$part" = held-out ]; then
  echo "--held-out requires sentiment, aspects, themes or retrieval" >&2
  exit 2
fi
check_private() {
  # The container cannot see what lies above the folder it is given.
  local parent="$1" given above
  while :; do
    if [ -e "$parent/.git" ] || [ -L "$parent/.git" ]; then echo "refused a private folder inside a checkout" >&2; exit 2; fi
    # Other containers of the run are given these whole.
    for given in "${CHECK_BRIDGE_MODELS:-}" "${FEEDBACK_DATA_DIR:-}" "${CHECK_LLM_MODELS:-}"; do
      if [ -n "$given" ] && [ "$parent" -ef "$given" ]; then
        echo "refused a private folder inside the model or data folder" >&2
        exit 2
      fi
    done
    above="$(dirname "$parent")"
    if [ "$above" = "$parent" ]; then break; fi
    parent="$above"
  done
}

if [[ "$choice" =~ ^(answers|all)$ ]] && [ "$mode" = real ]; then
  case "$keep" in
    /*|[A-Za-z]:/*|[A-Za-z]:\\*) ;;
    *) echo "answers requires --keep with an absolute path" >&2; exit 2 ;;
  esac
  if [ ! -d "$keep" ] || [ -L "$keep" ] || [ ! -w "$keep" ]; then
    echo "--keep requires an existing writable directory" >&2
    exit 2
  fi
  keep="$(cd "$keep" && pwd -P)"
  check_private "$keep"
  if ! contents="$(ls -A "$keep")" || [ -n "$contents" ]; then
    echo "--keep requires an empty directory" >&2
    exit 2
  fi
elif [ -n "$keep" ]; then
  echo "--keep requires answers or all without --fixture" >&2
  exit 2
fi
if [ "$choice" = answers ] && [ -n "$language$sample$bounds" ]; then
  echo "answers takes only --keep or --fixture" >&2
  exit 2
fi
if [ "$choice" = retrieval ] && [ "$part" = held-out ]; then
  if [ ! -d "$private" ] || [ -L "$private" ]; then
    echo "held-out retrieval requires --private with the folder of the held-out questions" >&2
    exit 2
  fi
  private="$(cd "$private" && pwd -P)"
  check_private "$private"
elif [ -n "$private" ]; then
  echo "--private requires held-out retrieval" >&2
  exit 2
fi
if [ -n "$language" ]; then
  if [[ "$choice" =~ ^(masking|themes|retrieval|all)$ ]]; then
    echo "--language requires sentiment or aspects" >&2
    exit 2
  fi
  files=(sentences.jsonl sentences.json reviews.jsonl reviews.json)
  if [ "$choice" = aspects ]; then files=(aspects.jsonl aspects.json); fi
  for name in "${files[@]}"; do
    file="$language/$name"
    if [ ! -f "$file" ] || [ -L "$file" ]; then
      echo "--language requires sentences and reviews, or aspects, each as plain .jsonl and .json files" >&2
      exit 2
    fi
  done
fi
case "${CHECK_BRIDGE_MODELS:-}" in
  ""|/*|[A-Za-z]:/*|[A-Za-z]:\\*) ;;
  *) echo "CHECK_BRIDGE_MODELS must be an absolute path" >&2; exit 2 ;;
esac
if [ -n "$bounds" ] && { [ "$choice" != themes ] || [ "$part" != development ] || [ "$mode" != real ]; }; then
  echo "--bounds requires development themes" >&2
  exit 2
fi
if [[ "$choice" =~ ^(themes|retrieval)$ ]] && [ "$part" = held-out ]; then
  bounds="eval/results/$choice/comparison/tuning.json"
  for parent in eval eval/results "eval/results/$choice" "eval/results/$choice/comparison" "$bounds"; do
    if [ -L "$parent" ]; then echo "refused linked tuning file" >&2; exit 2; fi
  done
  if [ ! -f "$bounds" ]; then echo "missing tuning file" >&2; exit 2; fi
  if [ -L "${bounds%/*}/record.json" ] || [ ! -f "${bounds%/*}/record.json" ]; then
    echo "missing published comparison record" >&2
    exit 2
  fi
fi
if [ -n "$bounds" ] && { [ ! -f "$bounds" ] || [ -L "$bounds" ]; }; then
  echo "missing tuning file or linked file" >&2
  exit 2
fi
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
source scripts/search.sh
source scripts/investigations.sh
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
if [ "$choice" = all ]; then experiments=(masking sentiment aspects themes retrieval answers investigations); fi
if [ -n "$sample" ] && { [ "$choice" != themes ] || [ "$part" != development ] || [ "$mode" != real ]; }; then
  echo "--sample requires themes comparison" >&2
  exit 2
fi
lock=core
extra=()
if [[ "$choice" =~ ^(themes|all)$ ]] && { [ "$mode" = real ] || [ "${CHECK_THEMES_EXTRA:-0}" = 1 ]; }; then
  lock=bertopic
  extra=(--extra)
fi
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
  data="${FEEDBACK_DATA_DIR:-$PWD/eval/data}"
  datasets=()
  for experiment in "${experiments[@]}"; do
    case "$experiment" in
      masking) datasets+=(--only bridge-ner-fixtures) ;;
      sentiment) datasets+=(--only uci-sentiment-sentences --only amazon-polarity) ;;
      answers) datasets+=(--only amazon-polarity) ;;
      retrieval) datasets+=(--only amazon-polarity --only scifact) ;;
      aspects|themes)
        dataset=mams-atsa
        ext=xml
        if [ "$experiment" = themes ]; then dataset=banking77; ext=csv; fi
        files=(train)
        if [ "$part" = held-out ]; then files+=(test); fi
        for split in "${files[@]}"; do
          "$PY" -B scripts/fetch_data.py fetch --data-dir "$data" --only "$dataset" --file "$split.$ext"
          "$PY" -B scripts/fetch_data.py verify --require-all --data-dir "$data" --only "$dataset" --file "$split.$ext"
        done ;;
    esac
  done
  if [ "${#datasets[@]}" -gt 0 ]; then
    "$PY" -B scripts/fetch_data.py fetch --data-dir "$data" "${datasets[@]}"
    "$PY" -B scripts/fetch_data.py verify --require-all --data-dir "$data" "${datasets[@]}"
  fi
  if [ "$choice" != investigations ]; then
    mounts+=(-v "$(cd "$data" && pwd -W 2>/dev/null || pwd):/data:ro")
  fi
fi

docker build --quiet --label "$label" --build-context retrieval=packages/retrieval --tag "$app" app >/dev/null
created_images+=("$app")
docker build --quiet --label "$label" --build-context evaluation=packages/evaluation --build-context themes=packages/themes --build-context analyst=analyst --build-arg "LOCK=$lock" --tag "$tool" eval >/dev/null
created_images+=("$tool")
docker network create --label "$label" "$network" >/dev/null
created_volumes+=("$work")
owned_volume "$work"

offline() {
  docker run --rm --name "$run-tool" --label "$label" --network none \
    -v "$work:/work" ${mounts[@]+"${mounts[@]}"} "$tool" "$@"
}
if [ "$mode" = demo ]; then
  offline python -m unittest -q test_experiments test_public test_review test_questions test_investigations test_answers
  # Verification passes when neither file exists, so an image without them has to fail here.
  offline test -f gold/questions/held-out.json
  offline python -m questions verify
fi
offline chown 82:82 /work
if [ "$choice" = investigations ]; then
  investigations
  exit 0
fi
limit="$(docker run --rm --name "$run-limit" --label "$label" --network none --entrypoint php "$app" -r 'require "vendor/autoload.php"; echo (require "config/sentiment.php")["text_chars"];')"
start_bridge "$mode"
hardware=()
if [[ "$choice" =~ ^(aspects|answers|all)$ ]]; then
  processors="$(docker exec "$bridge" python -c 'import os; print(len(os.sched_getaffinity(0)))')"
  memory="$(docker inspect --format '{{.HostConfig.Memory}}' "$bridge")"
  hardware=(--processors "$processors" --memory "$memory")
fi
app_mounts=()
if [ "$mode" = real ]; then app_mounts=(-v "$models:/bridge-models:ro"); fi
predict() {
  local stage="$1" system="$2" group="$3" number="$4"
  local output="/work/$group/$system-$number" input="/work/$group/input.jsonl"
  if [ "$experiment" = aspects ] && [ "$stage" = sentiment ]; then input="$output-input.jsonl"; fi
  shift 4
  docker run --rm --name "$run-predict" --label "$label" --network "$network" \
    -v "$work:/work" ${app_mounts[@]+"${app_mounts[@]}"} \
    -e "BRIDGE_URL=http://$bridge:8090" -e "BRIDGE_TOKEN=$bridge_token" \
    -e BRIDGE_REQUEST_TIMEOUT_MS=10000 -e MASK_MODEL_MANIFEST_DIR=/bridge-models/models \
    --entrypoint sh "$app" -c 'date -u +%FT%TZ > "$1.date" && shift && exec php artisan evaluation:predict "$@"' sh "$output" "$stage" \
    --input="$input" --output="$output.jsonl" ${demo[@]+"${demo[@]}"} "$@"

}

language_options() {
  local labels
  labels="$(cd "$language" && pwd -W 2>/dev/null || pwd)"
  mounts+=(-v "$labels/$group.jsonl:/language:ro" -v "$labels/$group.json:/language-record:ro")
  options+=(--language /language --language-record /language-record)
}

status=0
for experiment in "${experiments[@]}"; do
  if [ "$experiment" = answers ]; then
    answers
    continue
  fi
  if [ "$experiment" = investigations ]; then
    investigations
    continue
  fi
  split_options=()
  if [ "$part" = held-out ]; then split_options=(--held-out); fi
  base_mounts=(${mounts[@]+"${mounts[@]}"})
  published=()
  if [ "$experiment" = retrieval ] && [ "$part" = held-out ]; then
    directory="$(cd "$(dirname "$bounds")" && pwd -W 2>/dev/null || pwd)"
    folder="$(cd "$private" && pwd -W 2>/dev/null || pwd)"
    mounts+=(-v "$folder:/private:ro" -v "$directory/tuning.json:/bounds:ro" -v "$directory/record.json:/comparison-record:ro")
    published=(--private /private --bounds /bounds --comparison-record /comparison-record)
  fi
  groups="$(offline python experiments.py prepare "$experiment" --limit "$limit" --part "$part" ${split_options[@]+"${split_options[@]}"} ${published[@]+"${published[@]}"} ${fixture[@]+"${fixture[@]}"})"
  mounts=(${base_mounts[@]+"${base_mounts[@]}"})
  if [ "$experiment" = retrieval ]; then start_database; fi
  if [ -n "$language" ] && [ "$experiment" != masking ]; then
    for group in $groups; do
      if [ "$group" = robustness ]; then continue; fi
      base_mounts=(${mounts[@]+"${mounts[@]}"})
      options=()
      language_options
      offline python experiments.py check-language "$experiment" --group "$group" --part "$part" ${split_options[@]+"${split_options[@]}"} "${options[@]}"
      mounts=(${base_mounts[@]+"${base_mounts[@]}"})
    done
  fi
  for group in $groups; do
    offline chown 82:82 "/work/$group"
    for number in 1 2 3; do
      if [ "$experiment" = masking ]; then
        predict mask default "$group" "$number"
        predict mask lower "$group" "$number" --min-score=0.5
      elif [ "$experiment" = aspects ]; then
        for system in clauses sentences; do
          clauses=off
          if [ "$system" = clauses ]; then clauses=on; fi
          predict segment "$system-segment" "$group" "$number" --clauses="$clauses"
          offline python experiments.py segments aspects ${split_options[@]+"${split_options[@]}"} --group "$group" --system "$system" --number "$number"
          predict sentiment "$system" "$group" "$number"
        done
      elif [ "$experiment" = themes ]; then
        predict embed embed "$group" "$number"
      elif [ "$experiment" = retrieval ]; then
        search "$group" "$number"
      else
        predict sentiment classify "$group" "$number"
      fi
    done
  done
  # Both groups of retrieval share one page, since the default needs both.
  if [ "$experiment" = retrieval ]; then groups=comparison; fi
  for group in $groups; do
    if [ "$group" = tuning ]; then continue; fi
    base_mounts=(${mounts[@]+"${mounts[@]}"})
    options=(--results "/work/results/$experiment")
    if [ "$mode" = real ]; then
      result="eval/results/$experiment"
      if [ "$part" = development ] && [ -d "$result/$group" ] && [ ! -L "$result/$group" ]; then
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
    if [ -n "$language" ] && [ "$experiment" != masking ] && [ "$group" != robustness ]; then language_options; fi
    if [ "$experiment" = themes ]; then
      if [ -n "$bounds" ]; then
        directory="$(cd "$(dirname "$bounds")" && pwd -W 2>/dev/null || pwd)"
        mounts+=(-v "$directory/$(basename "$bounds"):/bounds:ro")
        options+=(--bounds /bounds)
        if [ "$part" = held-out ]; then
          mounts+=(-v "$directory/record.json:/comparison-record:ro")
          options+=(--comparison-record /comparison-record)
        else
          options+=(--reuse)
        fi
      else
        tuning=/work/tuning.json
        if [ "$mode" = real ]; then
          saved=tuning.json
          if [ -e "$result/$saved" ] || [ -L "$result/$saved" ]; then saved="tuning-$run.json"; fi
          tuning="/results/$saved"
        fi
        offline python experiments.py tune themes --bounds "$tuning" ${extra[@]+"${extra[@]}"} --commit "$commit" ${modified[@]+"${modified[@]}"} \
          --tool "$(docker image inspect "$tool" --format '{{.Id}}')"
        if [ "$mode" = real ]; then echo "saved $result/$saved"; fi
        options+=(--bounds "$tuning")
      fi
    elif [ "$experiment" = retrieval ]; then
      if [ "$part" = held-out ]; then
        directory="$(cd "$(dirname "$bounds")" && pwd -W 2>/dev/null || pwd)"
        mounts+=(-v "$directory/tuning.json:/bounds:ro" -v "$directory/record.json:/comparison-record:ro")
        options+=(--bounds /bounds --comparison-record /comparison-record)
      else
        offline python experiments.py tune retrieval ${fixture[@]+"${fixture[@]}"}
      fi
    fi
    code=0
    offline python experiments.py score "$experiment" --group "$group" --part "$part" ${split_options[@]+"${split_options[@]}"} \
      --limit "$limit" ${hardware[@]+"${hardware[@]}"} ${extra[@]+"${extra[@]}"} "${options[@]}" ${fixture[@]+"${fixture[@]}"} --commit "$commit" ${modified[@]+"${modified[@]}"} \
      --app "$(docker image inspect "$app" --format '{{.Id}}')" --bridge "$bridge_image" \
      --tool "$(docker image inspect "$tool" --format '{{.Id}}')" || code=$?
    if [ "$code" = 10 ] && [ "$mode" = real ] && [ "$group" = synthetic ]; then
      echo "masking threshold missed" >&2
      status=1
    elif [ "$code" != 0 ]; then
      exit "$code"
    fi
    if [ "$mode" = real ]; then
      if [ "$experiment" = themes ] && [ -z "$bounds" ]; then rm "$result/$saved"; fi
      echo "wrote $result/$group"
      if [ -n "$sample" ]; then
        offline python experiments.py sample themes --group comparison --system "$sample" --results /results/comparison --limit "$limit"
      fi
    fi
    mounts=(${base_mounts[@]+"${base_mounts[@]}"})
  done
done
exit "$status"
