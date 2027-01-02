# deploy

Run the commands below from the folder containing `compose.yaml`. A release bundle contains
the production stack with images pinned by digest. A checkout also has the build contexts,
the development override and the checks. References to source files, other guides and
`scripts/` are for a checkout only.

## Verify a release

Download the archive and its `.sigstore.json` attachment from the same GitHub release into
an empty directory. Use a recent GitHub CLI with access to GitHub and the container registry.
Set `version` to the release number without the leading `v`. For a fork, set `repo` to the
repository you trust. Check the archive before unpacking it, then check the app image named
by that verified copy. Stop on any failure.

```sh
set -e
repo=cristiangirlea/feedback-analyser
version=0.1.0
archive="feedback-analyser-$version.tar.gz"
workflow="$repo/.github/workflows/publish.yml"
ref="refs/tags/v$version"
gh attestation verify "$archive" --bundle "$archive.sigstore.json" --repo "$repo" \
  --signer-workflow "$workflow" --source-ref "$ref"
tar -xzf "$archive"
cd "feedback-analyser-$version"
app=$(docker compose config --images | grep '/app@sha256:' | sort -u)
test -n "$app"
gh attestation verify "oci://$app" --repo "$repo" --signer-workflow "$workflow" --source-ref "$ref"
```

Repeat the image check for `web`, `analyst`, `proxy` and `backup` using their references from
`docker compose config --images`. The attestation covers the archive as downloaded.
Keep the extracted Compose file and its mounts unchanged. Compose will accept a tag if
someone edits the file to use one. Recheck and extract a fresh copy if in doubt.

## Start

For a new installation, continue in the extracted folder. The same steps in a checkout
build the product images locally. For an existing installation, use the update steps below.

Needs Docker with Compose v2.24 or newer, and 6 GiB of memory available to Docker (the limits
below add up to that when everything runs).

```sh
cp .env.example .env
sh deploy/generate-secrets.sh
docker compose up -d
```

`generate-secrets.sh` replaces each `change-me` in `.env` with a random value (a 64-character hex
string for each password and token, `base64:` and 32 random bytes for `APP_KEY`). It replaces
only a value that is still `change-me`, so it is safe to run again. The stack does not start
while a database password is still `change-me`, and the app and worker do not start with the same
value for `BRIDGE_TOKEN` and `ANALYST_TOKEN`, or with an `IMPORT_DEDUP_KEY` that is empty, still
`change-me` or shorter than 32 characters.

With the example settings the site is at `http://localhost`, on this machine only. Register the
first account now, before anyone else can reach the site: with an empty database the first
registration is allowed even with registration closed, and whoever makes it owns the
installation. The site has no page for it. Write a file `first-account.json`, with a password of
at least 12 characters, and send it:

```json
{"name": "Ada", "email": "ada@example.invalid", "password": "", "workspace_name": "Feedback"}
```

```sh
chmod 600 first-account.json
curl --fail-with-body --output first-account.answer --header 'Accept: application/json' \
  --header 'Content-Type: application/json' --data @first-account.json \
  http://localhost/api/v1/register
```

If it is refused, `first-account.answer` says why. Once it is accepted, delete both files (the
answer holds a token, which the site does not need) and sign in at `http://localhost`. Keep
`REGISTRATION_OPEN` off unless anyone may register.

For a real host, set these in `.env` and run `docker compose up -d` again:

```
SITE_ADDRESS=feedback.example.invalid
SITE_ORIGIN=https://feedback.example.invalid
HTTP_BIND=0.0.0.0
```

The host name must point at the machine, and ports 80 and 443 (TCP) and 443 (UDP) must reach it:
the proxy gets its certificate by itself from the name and port 80.

### What the first start does

1. Pulls the pinned images. Only a checkout builds the app, web, analyst, proxy and backup.
2. Starts the database and makes the three roles of `app/database/roles.sql` (`db-init`).
3. Runs the migrations as the owning role (`migrate`), which then ends. Nothing that serves holds
   that role's credentials.
4. Fetches the model files into the `bridge_models` volume (`models`, a one-off that runs the
   bridge's own `fetch` command). It needs network access and is the only step that has it.
5. Starts everything else once its dependencies are healthy. The bridge loads its models before
   it reports ready.

Measured once, on one fast connection with a warm image cache: the fetch took 57 seconds, the
model volume was 742 MiB afterwards, and the bridge was ready about ten seconds after the files
were there, holding about 630 MiB at rest. These are single measurements, not promises; a slow
connection or a cold build takes longer. Dumps and the database grow with use.

## Stop, update, logs

```sh
docker compose stop                 # stops everything and keeps the data
docker compose down                 # removes the containers and networks, keeps the volumes
docker compose logs -f app worker   # follow some services; no argument follows all
docker compose ps                   # state and health of each service
```

`docker compose down --volumes` also deletes the database, the dumps, the model files and the
uploads waiting for their import. Do not
run it on a stack that matters.

### Update a bundle

Allow for a pause on a large installation when upgrading to comment retention.
The migration rewrites the `comments` table and the app waits for it to finish.
Stop the old `tools` container before starting the new one. The old version records
only some of the evidence an investigation reads.

The folder's name does not matter: `compose.yaml` names the project `feedback-analyser`, so the
new containers find the same volumes. If you chose another name with `-p` or
`COMPOSE_PROJECT_NAME`, use it in both folders. If you run the model server, add
`--profile llm` to each `docker compose down` and `up` here and under the next heading;
without it Compose leaves that container as it was.

1. Verify and extract the new release in a separate directory. Keep the old bundle and its
   settings.
2. Let imports finish, then pause incoming traffic with `docker compose stop proxy`. Stop the
   other clients with the first command
   under "To restore on a running stack" below. Run `docker compose exec backup backup.sh`
   and copy the dump off the host. Keep a separate copy of pending uploads if needed.
3. In the old folder, run `docker compose down` without the volumes option. Copy the old
   settings file to the new folder, preserving its name and restricting access to its owner.
   Compare it with the new template and add any new settings.
4. In the new folder, run `sh deploy/generate-secrets.sh` to fill missing secrets. Keep all
   existing keys. Start the stack for this machine alone, whatever the settings file says:
   `HTTP_BIND=127.0.0.1 docker compose up -d --no-build --wait`.
5. Check `docker compose ps` and open the sign-in page on this machine, for a real host with
   `curl --fail --resolve feedback.example.invalid:443:127.0.0.1 https://feedback.example.invalid/login`.
   Then `docker compose up -d --no-build --wait` opens the site to its visitors again.

For a checkout only, update the source revision, run `sh deploy/generate-secrets.sh` for any new
secret and use `docker compose up -d --build` instead. Both paths run the migrations before
serving requests.

### Roll back a bundle

Read-only API tokens need the version that introduced them. An older one would let them write
with their person's full role. Before going back to one, stop everything that can issue a
token, then revoke them. Do not go on if the second command fails. Tell the people who use them.

```sh
docker compose stop proxy web app
docker compose exec -T db sh -c 'psql -X -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' <<'SQL'
update api_tokens set revoked_at = now() at time zone 'utc' where not can_write and revoked_at is null;
SQL
```

Then take down the new stack with `docker compose down`. Keep the volumes.
Return to the old, verified folder with its original settings and project name. If the
database is still compatible, run `docker compose up -d --no-build --wait` there.

**Switching images does not undo a database migration.** If the old code cannot use the new
schema, restore the pre-update dump before starting any old app or worker. Use the new
machine restore steps below from the old folder. Skip the import step if the dump is still
in the backups volume. Restoring loses writes made since the dump. Reconcile uploads with
the restored database before reopening the site.

### Logs

Logs are JSON files kept by Docker, at most three of 10 MB per service. The database is set to log
neither statements nor the detail of an error, because both can quote a row; the check shows that
a failing insert of a sentinel value leaves no trace of it in the database log. That is the one
log this was shown for. The restore script prints object names only. Other services log through
the app's redacting channels (see `app/README.md`) and are not covered by that check.

No log records a search's words. The proxy keeps no access log, and every other line it writes
about a request (an upstream error, for one) has the query string cut from the address and no
`Referer`, which can carry a search address too. PHP-FPM's access line has no query string, and
neither the web server nor the app logs request addresses. The check searches a word of its own
through the API, a second word through the web page, with the first one's address as `Referer`,
and once more with the web server stopped so the proxy logs an error for it, then reads the log of
every container and fails if either word is there. For that step alone it restarts the app with
query digests on: the page's word is written in mixed case, no record carries its keyed digest
before the page is opened and exactly one does after, so the page searched the words it was given,
unchanged. Once the app is back on the product's settings, one more search must leave a record
without a digest. The development proxy filters its lines the same way. Of the development
servers, `next dev` is set in `next.config.ts` to log no request or fetch lines. Its trace, which
records each request's address, is not kept: `compose.dev.yaml` puts the folder it is written to
(`/app/.next/dev`, the development build) in a tmpfs capped at 1 GiB, so nothing of it reaches the
`web_next` volume, and the server can still rotate the file there; the folder is built again when
the server starts. The development web container has no swap (`memswap_limit` equals its
memory limit, whether that is `mem_limit` or `deploy.resources.limits.memory`), so no page of that tmpfs is written to the host's swap; the check holds the file to
both. A trace written before that change stays in the
volume until it is removed with `docker volume rm feedback-analyser-dev_web_next`. The output of
`php artisan serve`, which has no such setting, goes through `app/docker/strip-query.php`, which
cuts the query string from every address. The check reads these settings and runs the filter; it
does not start the development stack.

## Backup and restore

A nightly dump can still contain an erased workspace until `BACKUP_KEEP` nights of
successful backups have passed. Copies taken elsewhere have their own retention, and a
database that a restore replaced stays until you drop it.
After restoring an older dump, repeat each later erase before reopening access.
A dump can also contain comments deleted since the backup. Check each workspace’s
retention setting against later changes. Queue deletion with `php artisan retention:queue`
and let the worker finish before restoring access. The batch log records counts only.
The `workspace.erased` log line gives the workspace id, the person who erased it and
the time. Keep that log available separately from the dump.

The `backup` service starts once the migrations have finished. It writes a dump of the database
nightly, from `BACKUP_AT` (UTC, default 03:15), into the `backups` volume, and keeps the newest
`BACKUP_KEEP` (a whole number of at least 1, default 14). If the service was down at that time it
dumps as soon as it is up, once a day. A dump is made readable by its owner alone, written under
a temporary name, read back with `pg_restore --list` and only then given its name; a failed dump
leaves no partial file. The service is unhealthy while its last dump failed or it cannot connect
to the database.

```sh
docker compose exec backup backup.sh                 # a dump now
docker compose exec backup restore.sh                # list the dumps, newest first
printf 'Dump filename to copy: '
read -r dump
docker compose cp "backup:/backups/$dump" .          # copy it from the volume
```

**Uploads are not in the dumps.** A file waits in the `uploads` volume while its import is
unfinished, and holds unmasked comment text. The clean-up (`imports:clean-uploads`, every ten
minutes in `scheduler`) deletes the file of an import that failed or was never started after
`IMPORT_FAILED_UPLOAD_HOURS` (24), of one whose rows have all been masked, and a file no import names
after an hour. It also removes what a PHP process that died in the middle of an upload left in
`/srv/uploads/incoming`, once it is an hour old. A dump brings back the imports and their rows
without the files. Keep the volume when you restore on the same machine. Restored without its file, an import that was never
started cannot be started (409), a queued or running one fails when its job finds no file, and a
parsed one cannot finish its masking, which reads the rows from the file; upload the file again.

A dump includes `public_checkpoints` and may hold masked evidence for unfinished runs.
On a new machine run `db-init` first with the same role names and the new installation's
settings. It creates the analyst login as well. Restore the whole dump so the checkpoint
grants, foreign keys, migration record and clean-up trigger travel with the app.

The dumps are on the same machine as the database. Copy them elsewhere on a schedule of your own;
nothing here does it for you, and a dump holds comment text and personal data, so protect the
copy as you protect the database.

For either restore, set `dump` to the filename listed by `restore.sh` and use your database
name in place of `feedback` if you changed it. Stop at the first error.

To restore on a running stack, stop what uses the database, restore, and start again:

```sh
docker compose stop proxy tools web app worker scheduler analyst
docker compose exec backup restore.sh "$dump" --replace=feedback
```

`--replace=<database>` must name the database (`POSTGRES_DB`): the dump name alone does nothing.
The script refuses while a backup runs (it shares the backup service's lock, which is why it
runs inside that service) or while anything is connected to the database. It restores into a new
database, checks that it has the tables the archive lists, a migration record and, table by table,
as many rows as the archive, and only then renames it in place of the old one. A dump that fails
to restore or to verify leaves the original untouched and removes the new database. The replaced
database is kept under a new name and the script prints how to drop it (`RESTORE_DROP_OLD=1` drops it at once). The restore drill in
`scripts/check_deploy.sh` restores a truncated dump, whose catalogue still reads, and shows that
nothing changed.

The row count is a script of its own. It names each table that differs, and prints how many vectors
and agent checkpoints there are. Run it before the services start: from then on the counts move.
It compares counts, not contents.

```sh
docker compose run --rm --no-deps backup verify.sh "$dump" feedback
```

To restore on a new machine, with the same `.env`:

```sh
docker compose up -d --wait db                          # waits until the database accepts connections
docker compose run --rm --no-deps db-init
docker compose run --rm --no-deps -T backup import.sh "$dump" < "$dump"
docker compose run --rm --no-deps backup restore.sh "$dump" --replace=feedback
```

**After either restore, before starting the services**, repeat the erases logged after
the dump. Restoring resets the workspace id sequence, so an id can be used again.
Finish this step before anyone creates a workspace. If there are later `workspace.erased`
lines, replace the example numbers below with their `workspace_id` values and run this
once as the database administrator. Ids absent from the dump match nothing. The migrations
come first: a dump from an older version can lack the trigger that the deletion needs.

```sh
docker compose run --rm migrate
docker compose exec -T db sh -c 'psql -X -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' <<'SQL'
delete from workspaces where id in (17, 29);
SQL
```

Foreign keys and a trigger delete every row of the workspace except its waiting jobs. Once
the stack starts, the worker discards those and `workspaces:sweep` removes its uploads.

```sh
docker compose up -d
```

With no erase to repeat, the migrations run only at the last step, on the restored database. The
drill does these steps with a vector and a paused investigation in the dump. It compares roles,
extensions, row-level policies, grants and functions of the restored database with the source's
before that step, and shows that a row of a second workspace stays invisible to the first.

## What is exposed

Only the proxy publishes ports: 80, 443 (TCP and UDP). `HTTP_BIND=127.0.0.1` (the default) keeps
even those to the machine itself. The proxy sends `/api/*` to the API. It refuses internal tool paths on
both listeners and sends other public requests to the front end.

| Network | Members | Route out |
| --- | --- | --- |
| `public` | proxy | Yes: the published ports and certificate requests |
| `front` | proxy, web | No |
| `data` | db, db-init, migrate, app, worker, scheduler, backup, analyst | No |
| `bridge_net` | bridge, app, worker | No |
| `analyst_net` | analyst, app, worker, tools | No |
| `llm_net` | llm (profile `llm`), app, worker, analyst | No |
| `fetch` | models, llm-model (the one-off file fetches) | Yes |

- **The API listens on no network address.** PHP-FPM listens on a Unix socket in a memory-backed
  volume mounted only by `app`, `proxy` and `tools`, so no peer on any network can open a FastCGI
  connection to it. The check proves it: a connection from the analyst, from the worker and from
  the database to the API's port fails, while the same probe reaches ports that do listen.
- The database is reachable from `app`, `worker`, `analyst`, `scheduler`, `migrate` and `backup` (and the
  role set-up step). The bridge and the analyst are on separate networks, so they cannot reach each other.
- `web` has a route to the proxy only.

**Investigation tools.** The `tools` proxy shares the front proxy's image and publishes no port.
Only `analyst_net` reaches `tools:8080`. It matches the original request target against five exact
POST paths under `/internal/v1/tools/`, limits the body to 64 KiB, drops client forwarding
headers and passes the peer address to the API. Access logs are off. A run token lasts until
the deadline of its analyst job, never longer than an hour, and grants only these reads in its workspace while the run is running and its starter
is still a member. It cannot sign in, call the public API or approve anything. The app allows
40 calls per run, including bad arguments and missing ids. Only investigation jobs call these tools.

**Request bodies.** The proxy takes at most 21 MiB on the two upload routes (`POST` to
`/api/v1/workspaces/<id>/sources/<id>/imports` and to the web handler `/actions/upload/<id>`), on the
public site and on the private listener, and at most 1 MiB on every other request; a larger body is
answered 413. 21 MiB is a 20 MiB file (`IMPORT_MAX_FILE_BYTES`, the web's `UPLOAD_MAX_BYTES`) with
room for its form. The API image's PHP allows 21M per file and 22M per request, above the proxy, so
the proxy is the bound. The four are set in `compose.yaml`, `deploy/proxy/Caddyfile` and
`app/docker/php.ini`; raise them together, never one alone. PHP writes an upload in progress to
`/srv/uploads/incoming` on the volume (`PHP_UPLOAD_TMP_DIR`), not to its small memory-backed `/tmp`,
so uploads at once do not fill it.

The proxy passes a body on as it arrives, on both listeners. The API's FastCGI transport holds only
the first few KiB of a body (Caddy's default) and needs its length: a body for the API that declares
none is answered 411 once it is longer than that. Any ordinary client declares it, and the web
handler, which takes only an upload with a declared length within the limit, forwards it with that
same `Content-Length`. The private listener answers peers in the `front` network alone, which is
the web server; it forwards an upload once it has found a session. The check sends four 20 MiB
uploads at once through the web handler, each sent slowly enough that all four are open together,
and reads the proxy's memory while it holds four connections: it rises by less than 40 MiB over
the reading before, where holding the four bodies whole would add 80 MiB. Where the memory cannot
be read (no cgroup v2), that measurement is skipped and said so.

**Slow readers.** On both listeners the proxy ends the download of a whole workspace 11 minutes
after the request. Without that bound a reader that stalls in the middle would keep one of the
API's workers. The API itself gives an export ten minutes. No other route has such a limit.

**What Compose cannot close.** On a native Linux host the host's own processes can reach the
addresses of an internal bridge network, and so reach `web` and the bridge and analyst ports
from the host. An internal network keeps containers apart, not the host from them. Anyone with a
shell on the host already has the Docker socket or the volumes; treat the host as trusted.

### The browser's address

The API limits sign-in by the address a request came from, so it has to see the browser's address
and not the proxy's.

- A browser reaches the proxy, which writes every forwarding header itself (`X-Forwarded-For`,
  `-Host`, `-Proto`, and removes `-Port`, `-Prefix` and `Forwarded`): nothing the browser wrote
  there reaches `web` or the API. `TRUSTED_PROXY_HOPS` is 1 because one proxy stands in front of
  `web`, and `web` can be reached only through it.
- `web` calls the API through a second listener of the proxy, `proxy:8081`, never published. It
  answers a peer inside the `front` network only and drops the connection of any other without a
  reply. It passes on the address `web` read from its own connection and presents the proxy's own
  address as the peer.
- The API trusts one range, `FRONT_SUBNET` (the `front` network). A request from a browser straight
  to the API arrives with the browser's own address as its peer, which is not trusted, so a
  forwarded header it writes is ignored.

`scripts/check_deploy.sh` proves this: each spoofed forwarding header sent through the public
route is overwritten before it reaches the upstream; two client containers of different addresses
are limited separately, whatever forwarded address the first writes, through both the front end
and the API; the private listener gives no answer to a peer outside `front`; and the same limit
counts through the host's published port.

Put another proxy or a CDN in front and the count changes: raise `TRUSTED_PROXY_HOPS` in
`compose.yaml` to match, and make that proxy replace, not extend, the header it receives from
clients.

## Settings

Every setting the stack reads is in `.env.example`, with a comment. `compose.yaml` takes nothing
from the environment that is not there; the check fails if it does.

- `SITE_ADDRESS` and `SITE_ORIGIN` are the same address, one for the proxy and one as a browser
  writes it. `web` refuses to start with a `SITE_ORIGIN` that is missing or malformed.
- `FRONT_SUBNET` must be a range no other Docker network uses; change it if Docker says it
  overlaps one.
- `POSTGRES_USER` and `POSTGRES_PASSWORD` are the administrator. Only the database, the role
  set-up and the backup hold them. The API connects as `DB_USERNAME`.
- `DB_MIGRATION_PASSWORD` reaches `migrate` and `db-init` only: `roles.sql` sets the owning role's
  password. No serving process holds it.
- `BRIDGE_TOKEN` and `ANALYST_TOKEN` reach the service they belong to and `app` and `worker`,
  which call them. Only `db-init` also receives `ANALYST_TOKEN` to derive the checkpoint login.
  Run it again when rotating that token and restart its callers and the analyst together.
  The application database role has no checkpoint grants. Every holder of the service token
  can derive the analyst password, including the app and queue worker. Treat those processes
  as trusted for checkpoint access. A leaked database password does not reveal the token.
- `IMPORT_DEDUP_KEY` is the key of the dedup keys and file fingerprints of imports. It reaches
  `app`, which fingerprints an upload, and `worker`, which makes the dedup keys and checks the
  fingerprint before it reads a file; the scheduler's clean-up only deletes files and does not
  hold it. Uploads answer 503 without it. Changing it later makes every row and file look new, and
  fails every import still waiting for its file: the file no longer matches its fingerprint.
  The check fails if another service holds it.
- `LLM_BASE_URL` is the base URL of a model server (an OpenAI-compatible chat API, with its
  `/v1`). Empty, the calling services use the `llm` profile's server when that profile runs, and no
  model server otherwise; a value set here always wins. The analyst calls it to name themes and investigate them.
  `app`, `worker` and `analyst` map `host.docker.internal` to the host
  (`extra_hosts: ["host.docker.internal:host-gateway"]`), but reaching a server on the host needs a
  network with a route out, which the stack does not give by default.
- The Compose stack does not pass `LLM_MODEL` yet. The analyst sends `default` for theme naming.
  The bundled server loads a single model from the file named at startup and uses it for chat
  requests. Another server has to accept the name `default` until the stack passes this setting;
  one that refuses it leaves the themes with their keyword names. Outside the stack, `LLM_MODEL`
  takes up to 255 ASCII letters, digits or characters from `._:/+-`.
- The stack does not pass `THEMES_NAME_TASK_TIMEOUT_MS`, `THEMES_NAME_JOB_SECONDS` or
  `THEMES_NAME_JOB_TIMEOUT` yet. The app uses 60000 milliseconds for a naming request,
  5 seconds to start requests and 75 seconds to finish the job.
- `LLM_API_KEY` is the bearer key of the `llm` profile's server. `llm`, `app`, `worker` and
  `analyst` hold it and no other service does; the server refuses to start while it is empty,
  `change-me`, shorter than 32 characters or holds a comma, and `generate-secrets.sh` fills it (and
  adds it to a settings file that lacks it). `app` and `worker` refuse to start on such a key when
  they are to use the profile's server. It reaches the server by its environment, never on a
  command line.
- `LLM_THREADS` and `LLM_CONTEXT` are the profile's server only: CPU threads (default 4) and the
  context size in tokens (default 4096, from 1 to 8192; the server refuses a value outside that).
  See "Model server" below.

## Model server (profile `llm`)

For an installation with no other model server. It is off unless asked for. On a new installation (the generator in the Start steps has already made the key):

```sh
docker compose --profile llm up -d
```

On a stack that is already running, whose settings file may predate the key, first run the
generator, which adds `LLM_API_KEY` to a settings file that lacks it and leaves every value you
chose. Then start the server and recreate the three services that call a model server, because each
chooses its server only when it starts:

```sh
sh deploy/generate-secrets.sh
docker compose --profile llm up -d llm
docker compose --profile llm up -d --no-deps --force-recreate app worker analyst
```

Leave `LLM_BASE_URL` empty and `app`, `worker` and `analyst` use this server at
`http://llm:8080/v1`. To use another server instead, set `LLM_BASE_URL` in `.env` and leave the
profile off; a value set there wins even when the profile runs. With the profile off the three
services still join `llm_net`, a network with no server on it, so they get no model server (and an
empty `LLM_BASE_URL` stays empty). That network is internal and holds nothing else.

What it starts:

- `llm-model` fetches one file into the `llm_models` volume and ends. It is the only part of the
  profile with a route out (the `fetch` network). It downloads from a fixed commit of the model's
  repository, over HTTPS only (a redirect to anything else is refused), stops at a little over the
  file's size, gives up on a transfer that stays under 1 KiB/s for a minute and tries again (three
  times), and checks the size and the SHA-256 below. It works under a lock in the volume (a
  second fetch waits, then finds the verified file), writes to a temporary name of its own, removes
  that file on any failure or stop, and renames only the file it has checked into place. It does
  nothing when the verified file is already there. A fetch that is killed outright cannot clean up;
  the next one removes what it left.
- `llm` is llama.cpp's server (image `ghcr.io/ggml-org/llama.cpp`, tag `server-b13043`, pinned by
  digest in `compose.yaml`), CPU only, started once the fetch has succeeded. It mounts the volume
  read-only, runs as a user that is not root, and sits on `llm_net` alone. It publishes no port. It
  answers only a request that carries `LLM_API_KEY` as a bearer key, apart from `/health`. It reports
  the model by its file name, which is the name kept with each stored answer and theme run.

The model:

| | |
| --- | --- |
| Name | Qwen3-4B-Instruct-2507, 4-bit (`Q4_K_M`) GGUF |
| Revision | `a06e946bb6b655725eafa393f4a9745d460374c9` of `unsloth/Qwen3-4B-Instruct-2507-GGUF` |
| File | `Qwen3-4B-Instruct-2507-Q4_K_M.gguf`, 2,497,281,120 bytes (2.33 GiB) |
| SHA-256 | `3605803b982cb64aead44f6c1b2ae36e3acdb41d8e46c8a94c6533bc4c67e597` |
| Licence | Apache-2.0, which allows redistribution and commercial use: [the model's page](https://huggingface.co/Qwen/Qwen3-4B-Instruct-2507) and [its licence](https://huggingface.co/Qwen/Qwen3-4B-Instruct-2507/blob/main/LICENSE); the [GGUF file's page](https://huggingface.co/unsloth/Qwen3-4B-Instruct-2507-GGUF) states the same |

The model answers directly and has no thinking mode, so the `enable_thinking: false` that callers
send is accepted and changes nothing. Keep sending it: a model that thinks first would take many
times as long.

Needs about 2.3 GiB of disk for the model and 1.2 GiB for the image, and 4 GiB of memory for the
server, on top of the 6 GiB above. The first start downloads 2.5 GB.

What bounds the server's memory (all in `compose.yaml`; the container limit is 4 GiB and 128
processes):

- One slot (`--parallel 1`), no prompt cache (`--cache-ram 0`; the build's default is 8 GiB), two
  HTTP threads (`--threads-http 2`) and a 300 second timeout (`--timeout`).
- `LLM_CONTEXT` from 1 to 8192 tokens; the server refuses 0 and anything above. At 4096 (the
  default) the process held about 2.4 GiB after a request; at 8192 it held about 2.9 GiB, with a
  6,300 token prompt answered and nothing killed. The rest of the container's use is the model
  file's cache, which the kernel gives back.
- The build has no flag for the size of a request body (the library's own cap is 100 MiB), so the
  key and the internal network are what keep a stranger's request away.

Routes. With a key the server answers `GET /v1/models` and `/models`, `GET /props` (which names
the model file's path inside the container) and `GET /lora-adapters`, the chat, completion,
`/apply-template`, `/tokenize`, `/detokenize`, `/infill` and `/v1/responses` routes, and 501 for
the embedding routes. `/health` and `/v1/health` answer without a key. Switched off: `/slots` (and
`/slots/*`), `/metrics`, writing to `/props`, the browser interface, and every tool, media path and
saved-slot path (none is configured). The build offers no switch for `GET /props` or
`/lora-adapters`. The check shows from a caller that `/slots` and `/metrics` are refused.

Measured on a machine with 24 logical cores and no GPU, with the server held to 4 threads
(`LLM_THREADS=4`, context 4096), one request at a time: the fetch took about 140 to 170 seconds on
one fast connection; the server was healthy 9 to 15 seconds after its start; the check's request
(three short masked comments, a JSON Schema, about 40 tokens out) took 3 to 5 seconds. These are
single-machine figures. A long prompt takes far longer, because reading the prompt is the slow part
on a CPU: a prompt of about 6,300 tokens took 112 seconds.

`LLM_THREADS` (default 4) and `LLM_CONTEXT` (default 4096 tokens) are in `.env`. The defaults fit 4
CPUs and the 4 GiB limit; the largest context fits the limit as measured above.

Limits:

- It is slow and small. Expect seconds for a short answer and minutes for a long prompt; the
  model is not suited to long, open-ended answers.
- It serves one request at a time (`--parallel 1`); others wait. The structured output follows the
  JSON Schema of the request.
- `llm_net` is internal, which keeps containers apart but not the host from them: on a native Linux
  host a process on the host can reach the server's address on that network (see "What Compose
  cannot close"); the key is what stands in the way, so keep it secret and the host trusted.
- The analyst calls the server for naming and investigations. The deployment check exercises the server
  directly. The analyst tests exercise both with a stub server.
- A change of model changes the pins in `compose.yaml`; the old file stays in the volume until it
  is removed.

To remove the server and its model, remove the containers first (a stopped container still holds
the volume) and then the volume alone; `down --volumes` would take the database with it. With the
default project name:

```sh
docker compose --profile llm rm -sf llm llm-model
docker volume rm feedback-analyser_llm_models
```

## Hardening

Every service runs with a read-only root file system (writable `tmpfs` where the image needs one,
and named volumes for data), `no-new-privileges`, all capabilities dropped, a memory limit, a
process limit, a health check, `restart: unless-stopped` and a log size limit. The app, web,
analyst, backup and proxy images run as a user that is not root; the database runs as the
`postgres` user. The bridge image is pinned by digest and limited to 2048 MiB, the size its
measurements call for with the sentiment model loaded (one worker child). One-off steps
(`db-init`, `migrate`, `models`, `llm-model`) have no health check because they end, and are not
restarted. Images that are not built here are pinned by digest, and the check fails on one that is
not.

Uploads live in the named volume `uploads`, mounted at `/srv/uploads` (`UPLOAD_ROOT`) by `app`,
`worker` and `scheduler` only, and not in their memory-backed storage, which each container has to
itself and loses on a restart. A new volume takes the owner and mode of the `app` image's mount
point when the `app` container is created: the API's user (82), `0700`. Until then, with `worker` or
`scheduler` started alone, it is empty and belongs to root. One service fills each named volume in
this way and the others mount it with `nocopy`, because two containers created at once can collide
on an empty volume; the check fails on a volume that several services, or none, may fill. Compose
cannot mount an ordinary disk volume `noexec` or `nosuid`; the services that mount it run with all
capabilities dropped and `no-new-privileges`, and nothing runs a file from it.

Memory limits: proxy and tools 256 MiB each, web 512, app 512, worker 512, scheduler 256, migrate 256, db 1024,
bridge 2048, models 1024, analyst 512, backup 256, db-init 128; with the `llm` profile, llm 4096 and
llm-model 256.

## Development (checkout only)

The development stack has a project name, volumes and a settings file of its own, so starting it
cannot replace or reuse a production stack in the same checkout:

```sh
cp .env.dev.example .env.dev
sh deploy/generate-secrets.sh .env.dev
docker compose --env-file .env.dev -f compose.yaml -f compose.dev.yaml up -d
```

The source is mounted, the API runs under `php artisan serve` and the front end under
`next dev`, behind the same proxy on plain `http://localhost` at the port in `.env.dev`.
`vendor/` and `node_modules/` are named volumes, never on the bind mount. After a change to a
lock file, install inside the container (`run --rm app composer install` with the same options).
The app and worker refuse to start on the same settings as in production (`app/docker/settings-guard.sh`).
The API serves HTTP to the proxy on a network of its own in this stack, and trusts that
network's range (`DEV_API_SUBNET`). The tools proxy also uses the framework's HTTP server.
The app accepts tool calls only from the address of `tools` and trusts that proxy for the
forwarded peer address. Under `next dev` the front end does not read the browser's
address, so sign-in through the front end counts as one address there.

## Release image labels (checkout only)

Buildx Bake reads the production build contexts from Compose. Add `deploy/release.hcl` for
release builds and supply the repository URL, commit and version as environment variables.
To inspect the five targets without building them, set `repo` and `version` as above and run

```sh
SOURCE="https://github.com/$repo" REVISION="$(git rev-parse HEAD)" VERSION="$version" \
  docker buildx bake -f compose.yaml -f deploy/release.hcl --print app web analyst proxy backup
```

## The check (checkout only)

`bash scripts/check_deploy.sh` (part of `scripts/check.sh`) runs the stack in a project of its
own, on its own ports and subnet, and removes everything it made on every exit path, even if a
second signal arrives during clean-up. The whole script has a deadline
(`CHECK_DEPLOY_DEADLINE_SECONDS`) and every call has a timeout. It:

- validates both Compose files and fails on a service without a health check or a memory limit,
  one that publishes a port and is not the proxy, a secret held where it is not used, a network
  shared by the bridge and the analyst, a service other than the proxy and the two model fetches
  with a route out, an image not built here that is not pinned by digest, or trusted proxies that
  are not a network of the proxy; the `llm` profile's configuration is held to these rules and to
  its own (its services in that profile alone, its network internal and joined by the server and the
  three callers only) in every run;
- starts the unmodified settings template against the placeholder guard and expects a refusal;
- starts the stack, proves the API's port is on no network, registers two accounts and signs in
  through the proxy;
- probes the internal listener from the analyst with and without a run token, checks path refusals
  and proves the public origin refuses the same tool path;
- loads the two development proxy files, which nothing here starts;
- proves the forwarding and address rules above, that the model tokens must differ, and that
  the app and worker refuse a placeholder or short dedup key;
- through the published port, creates a source, uploads a CSV file, starts it and waits until the
  worker has written its rows with the expected counts; shows the waiting upload is readable by
  app, worker and scheduler, owned by the API's user, in a volume no other service mounts; shows
  the clean-up is scheduled every ten minutes, keeps a file that is not due and deletes a file no
  import names, and a temporary upload file of PHP's, once each is past its hour; restarts app and worker, and shows the first report
  unchanged and the waiting file read by the job;
- uploads 20 MiB through the API and four files of 20 MiB at once through the web handler, with the
  proxy's peak memory read before and after; shows PHP's upload folder empty afterwards, and a
  21 MiB upload (with a token and without), one without a length on the private listener and a
  2 MiB request elsewhere stopped by the proxy;
- shows the database log holds no row of a failed insert;
- searches a word through the API and the web page, also as a `Referer` and with the web server
  stopped, and shows no container's log holds it while the proxy's error line and PHP-FPM's
  access lines were written;
- takes a backup, tries restores that must refuse (a connected client, no acknowledgement, a
  truncated dump), destroys the database and dump volumes, restores on the new volume and signs
  in again; finds the same vector and the same checkpoints of an investigation that waited for
  approval, shows that the row count notices a missing vector, and lets the investigation finish.

**It does not start the bridge or its model fetch**: that is a download of 742 MiB on every run.
So the model fetch, the bridge's health check and the `bridge_models` volume are not covered by
it. An import needs the bridge before the app can store a masked comment.

**It starts the `llm` profile's server only when asked**, because that downloads 2.5 GB.
`CHECK_LLM=1 bash scripts/check_deploy.sh` does it after the steps above, and `CHECK_LLM=only`
does that step alone. It:

- starts `app`, `worker` and `analyst` without the profile and shows each has no model server;
  shows the server refuses a key that is still `change-me`;
- shows a fetch held to a smaller size, a fetch that is stopped and a fetch that is killed leave
  nothing but a temporary file the next fetch clears; runs two fetches against one volume and shows
  one downloads while the other waits and finds the verified file; leaves the volume with the model
  and the lock file only; shows a later fetch ends at once;
- starts the server, waits for its health check, shows no process of it has the key on its command
  line, that it answers on its own port and reaches nothing outside its network, and that a caller
  with the key reads the model list while `/slots` and `/metrics` are refused;
- runs the two documented commands that recreate the callers, and reads the model server each of
  the three has from its own process: the profile's, then the one a set `LLM_BASE_URL` names; reads
  the same from the cached settings `app` and `worker` run on;
- from a container on `llm_net`, sends one chat request with a JSON Schema
  (`deploy/llm_probe.py`: a name of at most six words and a one-sentence description for three
  masked comments about late deliveries, thinking off, at most 200 tokens, a 180 second timeout):
  without the key it must answer 401, with it 200 and an answer that parses, matches the schema and
  is not empty. It prints the seconds the call took, and the server's peak memory and what the
  process itself holds;
- runs the documented removal (the containers, then the volume).

**The release bundle has a check of its own**, which does start the bridge and fetch its model:
`CHECK_RELEASE=1 bash scripts/check.sh`, or `bash scripts/check_release.sh` alone. It pushes the
images to a registry on this machine, makes the bundle from their digests, starts it in an empty
folder and imports two comments. CI on a pull request skips it, so run it after a change to
`compose.yaml`, a file it mounts or a Dockerfile; the publishing workflow always runs it.

## Limits

- One machine, one database, one bridge worker child. There is no failover, and no second
  instance of any service.
- The dumps live beside the database; copying them off the machine is yours to arrange.
- The scheduler runs `schedule:run` once a minute; its one task is the upload clean-up
  (`imports:clean-uploads`, every ten minutes). Its health check proves the loop turns.
- The proxy answers only the hosts in `SITE_ADDRESS`. A request for another host name is not
  served.
- The check was run on Docker Desktop (Windows) and is written for the GitHub Ubuntu runners.
  Rootless Docker and Podman are not tested.
- A restore does not carry over database-level grants and settings (a custom `CONNECT` rule, for
  example): the new database has the defaults, and the replaced one keeps them under its new name.
- The backup and restore lock is a folder in the backup service's memory-backed `/tmp`. A job
  killed without cleaning up leaves it there, and restarting the backup service
  (`docker compose restart backup`) removes it. A restore run with `run --rm` has a lock of its
  own, so run it only while the backup service is stopped or use `exec`.
- A database name longer than 39 characters is refused by restore, which makes two more names
  beside it.
- The check's test of a second signal during clean-up runs on Linux only.
