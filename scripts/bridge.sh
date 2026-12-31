# Shared by the app check and the experiments.
owned_volume() {
  docker volume create --label "$label" "$1" >/dev/null
  if [ "$(docker volume inspect "$1" --format '{{index .Labels "feedback-analyser.check"}}')" != "$run" ]; then
    echo "refused volume outside this run" >&2
    exit 1
  fi
}

start_bridge() {
  if [ "$1" = demo ]; then
    bridge_image="ghcr.io/cristiangirlea/php-python-ai-bridge-worker@sha256:21ff8e170c04c9036ef396d5e18d07127052f7b82ad1e6e9cb7b7806df0b302d" # 0.7.0
  else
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
      if [ "$run" = "${run#fa-experiments-}" ]; then
        docker volume create --label "$label" "$models" >/dev/null
      else
        owned_volume "$models"
      fi
    fi
  fi
  bridge_worker="$bridge_image"
  if [[ "$run" == fa-experiments-* ]]; then
    # A private tag and label keep a concurrent run's shared digest out of clean-up.
    bridge_worker="$run:bridge"
    echo "FROM $bridge_image" | docker build --quiet --label "$label" --tag "$bridge_worker" - >/dev/null
    created_images+=("$bridge_worker")
  elif ! docker image inspect "$bridge_image" >/dev/null 2>&1; then
    created_images+=("$bridge_image")
    docker pull --quiet "$bridge_image" >/dev/null
  fi
  bridge="$run-bridge"
  # Only ever used by the bridge of this run.
  bridge_token="check-only-bridge-token-$suffix-0123456789abcdef"

  bridge_mount=()
  if [ "$1" = real ]; then
    fetch_started="$(date +%s)"
    docker run --rm --name "$run-fetch" --label "$label" --volume "$models:/cache" --read-only \
      --cap-drop ALL --security-opt no-new-privileges:true \
      --tmpfs /tmp:rw,noexec,nosuid,size=512m,uid=65532,gid=65532 \
      "$bridge_worker" fetch >/dev/null
    echo "bridge models fetched in $(( $(date +%s) - fetch_started )) s"

    bridge_mount=(--volume "$models:/cache:ro")
  fi
  created_containers+=("$bridge")
  # As the stack runs it: read-only, no capabilities, its memory limit and kept results, on the run's network.
  docker run --detach --name "$bridge" --label "$label" --network "$network" \
    --env BRIDGE_TOKEN="$bridge_token" --env BRIDGE_TRUST_NETWORK=1 \
    --env BRIDGE_RETENTION_SECONDS=120 --env BRIDGE_RESULT_CAPACITY=1024 \
    ${bridge_mount[@]+"${bridge_mount[@]}"} --read-only --cap-drop ALL --security-opt no-new-privileges:true \
    --memory 2048m --pids-limit 128 \
    --tmpfs /tmp:rw,noexec,nosuid,size=64m,uid=65532,gid=65532 \
    "$bridge_worker" >/dev/null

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

}
