# Retrieval shares the experiment network, bridge and clean-up label.
start_database() {
  local database="$run-db" storage="$run-postgres" owner=feedback_owner_test
  local admin=check_admin owner_password="scratch-owner-$suffix" password="scratch-app-$suffix"
  local db=feedback_test
  local image="pgvector/pgvector@sha256:484e838076e04939d27d3e176e91c86eea96236126023be8d3059761122e579f" # 0.8.7-pg16
  local role=()
  if [ "${1:-}" = investigations ]; then
    database="$run-investigationdb"
    storage="$run-investigationdata"
    role=(-e ANALYST_TOKEN)
  fi
  search_host="$database"
  search_admin="$admin"
  search_name="$db"
  search_db=(-e "DB_HOST=$database" -e "DB_DATABASE=$db" -e "DB_USERNAME=$db" -e "DB_PASSWORD=$password")
  owned_volume "$storage"
  docker run --detach --name "$database" --label "$label" --network "$network" \
    -v "$storage:/var/lib/postgresql/data" -e "POSTGRES_DB=$db" -e "POSTGRES_USER=$admin" \
    -e "POSTGRES_PASSWORD=scratch-admin-$suffix" "$image" \
    -c log_error_verbosity=terse -c log_min_error_statement=panic -c log_parameter_max_length_on_error=0 \
    -c autovacuum=off >/dev/null
  local deadline=$((SECONDS + 90))
  until docker exec "$database" pg_isready -q -h 127.0.0.1 -U "$admin" -d "$db"; do
    if [ "$SECONDS" -ge "$deadline" ]; then
      echo "the scratch database did not become ready" >&2
      return 1
    fi
    sleep 1
  done
  docker exec -i ${role[@]+"${role[@]}"} -e "DB_MIGRATION_PASSWORD=$owner_password" -e "DB_PASSWORD=$password" \
    "$database" psql -q -v ON_ERROR_STOP=1 -U "$admin" -d "$db" -v "owner=$owner" -v "app=$db" \
    --file=- < app/database/roles.sql >/dev/null
  docker run --rm --name "$run-migrate" --label "$label" --network "$network" \
    "${search_db[@]}" -e "DB_MIGRATION_USERNAME=$owner" -e "DB_MIGRATION_PASSWORD=$owner_password" \
    --entrypoint php "$app" artisan migrate --database=migration --force --quiet
}

search() {
  local folder="/work/$1" output="/work/$1/search-$2" manifests=/bridge-models/models
  # A demo worker has no model files, so the fixture writes their records.
  if [ "$mode" = demo ]; then manifests=/work/models; fi
  # An undone repeat leaves dead rows and empty statistics, which would slow the next one.
  docker exec "$run-db" psql -q -v ON_ERROR_STOP=1 -U check_admin -d feedback_test -c \
    'set client_min_messages = warning; truncate users, workspaces, models, jobs restart identity cascade' >/dev/null
  docker run --rm --name "$run-search" --label "$label" --network "$network" \
    "${search_db[@]}" -v "$work:/work" ${app_mounts[@]+"${app_mounts[@]}"} \
    -e "BRIDGE_URL=http://$bridge:8090" -e "BRIDGE_TOKEN=$bridge_token" \
    -e BRIDGE_REQUEST_TIMEOUT_MS=10000 -e MASK_MODEL_MANIFEST_DIR=$manifests \
    -e RETRIEVAL_RERANK_TIMEOUT_MS=120000 \
    --entrypoint sh "$app" -c 'date -u +%FT%TZ > "$1.date" && shift && exec php artisan evaluation:search "$@"' sh \
    "$output" --texts="$folder/texts.jsonl" --questions="$folder/input.jsonl" --output="$output.jsonl" \
    --scratch --first-window ${demo[@]+"${demo[@]}"}
}
