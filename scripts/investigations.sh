# The experiment uses the profile's fetch and serve commands, including its checksum check.
model_command() {
  sed -n "/^  $1:$/,/^    environment:/p" compose.yaml |
    sed -n '/^      - |$/,/^    environment:/{s/^        //p;}' | sed 's/\$\$/\$/g'
}

model_image=
experiment_model() {
  if [ -n "$model_image" ]; then return; fi
  chat_key="$(od -An -N32 -tx1 /dev/urandom | tr -d ' \n')"
  local -x LLM_API_KEY="$chat_key"
  local pin file checksum url bytes models fetch serve
  local flags=(--label "$label" --network "$network" --read-only --cap-drop ALL --security-opt no-new-privileges:true)
  if [ "$mode" = demo ]; then
    model_image="$(docker image inspect "$tool" --format '{{.Id}}')"
    model_revision="$(printf '%040d' 0)"
    model_threads=1
    model_hash="$(sha256sum eval/fixtures/answers/chat.json | cut -d ' ' -f 1)"
    LLM_MODEL=scripted
    docker run --detach --name "$run-model" "${flags[@]}" --memory 128m --pids-limit 32 \
      "$tool" python scripted_model.py >/dev/null
    return
  fi
  pin="$(sed -n 's/^x-llm-image: &llm-image \([^ ]*@sha256:[0-9a-f]\{64\}\).*/\1/p' compose.yaml)"
  file="$(sed -n 's/^  LLM_MODEL_FILE: //p' compose.yaml)"
  checksum="$(sed -n 's/^  LLM_MODEL_SHA256: //p' compose.yaml)"
  url="$(sed -n 's/^  LLM_MODEL_URL: //p' compose.yaml)"
  bytes="$(sed -n 's/^  LLM_MODEL_BYTES: "\([0-9]*\)"/\1/p' compose.yaml)"
  fetch="$(model_command llm-model)"
  serve="$(model_command llm)"
  if [ -z "$pin" ] || [[ ! "$file" =~ ^[a-zA-Z0-9._-]+\.gguf$ || ! "$checksum" =~ ^[0-9a-f]{64}$ ]] ||
     [[ "$url" != https://* || ! "$bytes" =~ ^[0-9]+$ || "$fetch" != *sha256sum* || "$serve" != *llama-server* ]]; then
    echo "missing llm pin or command in compose.yaml" >&2
    return 1
  fi
  LLM_MODEL="$file"
  model_revision="$(printf '%s' "$url" | sed -n 's|.*/resolve/\([0-9a-f]\{40\}\)/.*|\1|p')"
  if [ -z "$model_revision" ]; then echo "missing llm revision" >&2; return 1; fi
  model_hash="$checksum"
  model_threads=4
  model_image="$pin"
  models="${CHECK_LLM_MODELS:-}"
  if [ -z "$models" ]; then
    models="$run-llm"
    owned_volume "$models"
  else
    models="$(cd "$models" && { pwd -W 2>/dev/null || pwd; })"
  fi
  echo "FROM $pin" | docker build --quiet --label "$label" --tag "$run:llm" - >/dev/null
  created_images+=("$run:llm")
  docker run --rm --name "$run-fetch-llm" "${flags[@]}" --memory 256m --pids-limit 32 \
    --user 0:0 -v "$models:/models" -e "LLM_MODEL_FILE=$file" -e "LLM_MODEL_SHA256=$checksum" \
    -e "LLM_MODEL_URL=$url" -e "LLM_MODEL_BYTES=$bytes" --entrypoint sh "$run:llm" -c "$fetch"
  docker run --detach --name "$run-model" "${flags[@]}" --memory 4g --pids-limit 128 \
    --user 65532:65532 --tmpfs /tmp:rw,noexec,nosuid,size=64m,uid=65532,gid=65532 \
    -v "$models:/models:ro" -e LLM_API_KEY -e "LLM_MODEL_FILE=$file" -e "LLM_THREADS=$model_threads" -e LLM_CONTEXT=4096 \
    --entrypoint sh "$run:llm" -c "$serve" >/dev/null
  local deadline=$((SECONDS + 300))
  until docker exec "$run-model" curl --fail --silent --max-time 4 --output /dev/null http://127.0.0.1:8080/health; do
    if [ "$SECONDS" -ge "$deadline" ]; then echo "model did not become ready" >&2; return 1; fi
    sleep 15
  done
}

# A run that ends loses its saved state, so its counters are copied first. Trigger order is by name.
keep_counters() {
  docker exec -i "$search_host" psql -q -v ON_ERROR_STOP=1 -U "$search_admin" -d "$search_name" --file=- <<'SQL'
-- Text, because a model answer may hold an escape that jsonb refuses.
create table run_counters (run_id bigint primary key, state text not null);
create function copy_counters() returns trigger
language plpgsql security definer set search_path = pg_catalog, pg_temp as $$
begin
    insert into public.run_counters
        select old.id, convert_from(blob, 'UTF8') from public_checkpoints.checkpoint_blobs
        where run_id = old.id and channel = 'run' and type = 'json' order by version desc limit 1
        on conflict (run_id) do update set state = excluded.state;
    return new;
end
$$;
create trigger copy_counters before update of status on agent_runs
    for each row when (new.status not in ('queued', 'running')) execute function copy_counters();
SQL
}

saved_counters() {
  docker exec "$search_host" psql -q -At -v ON_ERROR_STOP=1 -U "$search_admin" -d "$search_name" -c \
    "select json_build_object('run', run_id, 'state', state) from run_counters order by run_id"
}

investigations() {
  local root socket="$run-fpm" analyst="$run:analyst" proxy="$run:proxy"
  local -x ANALYST_TOKEN APP_KEY
  local flags=(--label "$label" --network "$network" --cap-drop ALL --security-opt no-new-privileges:true)
  local scripted=() result=/work/results
  root="$(pwd -W 2>/dev/null || pwd)"
  mounts=()
  if [ "$mode" = demo ]; then
    scripted=(--demo)
  else
    mkdir -p eval/results
    result=/results
  fi
  ANALYST_TOKEN="$(od -An -N32 -tx1 /dev/urandom | tr -d ' \n')"
  APP_KEY="base64:$(head -c 32 /dev/urandom | base64)"
  docker build --quiet --label "$label" --build-context themes=packages/themes --tag "$analyst" analyst >/dev/null
  created_images+=("$analyst")
  docker build --quiet --label "$label" --tag "$proxy" deploy/proxy >/dev/null
  created_images+=("$proxy")
  experiment_model
  local -x LLM_API_KEY="$chat_key" LLM_MODEL="$LLM_MODEL"
  start_database investigations
  keep_counters
  owned_volume "$socket"
  docker run --rm --name "$run-inputs" --label "$label" --network none \
    -v "$work:/work" -v "$socket:/socket" "$tool" sh -ec \
    'cp gold/investigations/tasks.jsonl gold/investigations/comments.jsonl /work/; chown 82:82 /socket'
  docker run --detach --name "$run-app" "${flags[@]}" --memory 512m --pids-limit 128 \
    "${search_db[@]}" -e APP_KEY -e APP_ENV=production -e FPM_LISTEN=/run/fpm/php-fpm.sock \
    -v "$socket:/run/fpm" -v "$work:/work" -v "$root/scripts/investigation_tools.php:/srv/app/public/index.php:ro" \
    --entrypoint php-fpm "$app" -y /srv/app/docker/php-fpm.socket.conf >/dev/null
  docker run --detach --name "$run-tools" "${flags[@]}" --read-only --memory 256m --pids-limit 128 \
    --group-add 82 -v "$socket:/run/fpm:nocopy" -v "$root/deploy/proxy/Caddyfile.tools:/etc/caddy/Caddyfile:ro" \
    --tmpfs /tmp:rw,noexec,nosuid,size=16m,uid=65532,gid=65532 \
    --tmpfs /data:rw,noexec,nosuid,size=1m,uid=65532,gid=65532 \
    --tmpfs /config:rw,noexec,nosuid,size=1m,uid=65532,gid=65532 "$proxy" >/dev/null
  docker run --detach --name "$run-analyst" "${flags[@]}" --read-only --ipc none --memory 512m --pids-limit 128 \
    --tmpfs /dev/mqueue:ro --tmpfs /tmp:rw,noexec,nosuid,nodev,size=16m \
    -e ANALYST_TOKEN -e "ANALYST_DB_HOST=$search_host" -e "ANALYST_DB_NAME=$search_name" -e "ANALYST_DB_USER=$search_name" \
    -e "ANALYST_TOOLS_URL=http://$run-tools:8080" -e "LLM_BASE_URL=http://$run-model:8080/v1" \
    -e LLM_MODEL -e LLM_API_KEY "$analyst" >/dev/null
  local deadline=$((SECONDS + 90))
  until docker exec "$run-analyst" python -m analyst.healthcheck >/dev/null 2>&1 &&
        docker exec "$run-app" sh docker/healthcheck.sh >/dev/null 2>&1 &&
        docker exec "$run-tools" sh -c 'wget -S -O /dev/null http://127.0.0.1:8080/ 2>&1 | grep -q "HTTP/1.1 404"'; do
    if [ "$SECONDS" -ge "$deadline" ]; then echo "investigation services did not become ready" >&2; return 1; fi
    sleep 15
  done
  docker run --rm --name "$run-investigate" "${flags[@]}" -v "$work:/work" "${search_db[@]}" \
    -e APP_ENV=production -e APP_KEY -e ANALYST_TOKEN -e "ANALYST_URL=http://$run-analyst:8080" \
    --entrypoint php "$app" artisan evaluation:investigate --scratch ${scripted[@]+"${scripted[@]}"} --model="$LLM_MODEL" \
    --tasks=/work/tasks.jsonl --comments=/work/comments.jsonl --output=/work/investigations.jsonl
  saved_counters | docker exec -i "$run-app" sh -c 'cat > /work/counters.jsonl'
  if [ "$mode" = real ]; then
    mounts=(-v "$root/eval/results:/results")
  fi
  offline python experiments.py score investigations --group investigations --results "$result" \
    ${fixture[@]+"${fixture[@]}"} --commit "$commit" ${modified[@]+"${modified[@]}"} --model "$model_image" \
    --app "$(docker image inspect "$app" --format '{{.Id}}')" --tool "$(docker image inspect "$tool" --format '{{.Id}}')" \
    --analyst "$(docker image inspect "$analyst" --format '{{.Id}}')"
  if [ "$mode" = real ]; then echo "wrote eval/results/investigations"; fi
}
