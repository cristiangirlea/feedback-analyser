# deploy

How the stack is run. `compose.yaml` at the repository root is the one definition of it;
`compose.dev.yaml` is an override for development. This folder holds what they need: the proxy
and backup images, the scripts that make the settings, and the rules the check holds the files to.
The OpenTofu module (`deploy/tofu/`), alert rules and the dashboard come later.

## Start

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
value for `BRIDGE_TOKEN` and `ANALYST_TOKEN`.

With the example settings the site is at `http://localhost`, on this machine only. For a real
host, set these in `.env` and start again:

```
SITE_ADDRESS=feedback.example.invalid
SITE_ORIGIN=https://feedback.example.invalid
HTTP_BIND=0.0.0.0
```

The host name must point at the machine, and ports 80 and 443 (TCP) and 443 (UDP) must reach it:
the proxy gets its certificate by itself from the name and port 80.

### What the first start does

1. Builds the images of the app, web, analyst, proxy and backup services and pulls the database
   and bridge images.
2. Starts the database and makes the two roles of `app/database/roles.sql` (`db-init`).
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

The first account is made through the API while `REGISTRATION_OPEN=true` (see `app/README.md`,
"How people join"); close registration again afterwards.

## Stop, update, logs

```sh
docker compose stop                 # stops everything and keeps the data
docker compose down                 # removes the containers and networks, keeps the volumes
docker compose logs -f app worker   # follow some services; no argument follows all
docker compose ps                   # state and health of each service
```

`docker compose down --volumes` also deletes the database, the dumps and the model files. Do not
run it on a stack that matters.

To update, pull the new revision and run `docker compose up -d --build`. The images are rebuilt,
`migrate` runs again, and the app, worker and scheduler are recreated on the new image, so no
worker keeps old code. A worker finishes the job it is running first: it is given 90 seconds,
longer than a job may run. Take a dump before an update that adds migrations:
`docker compose exec backup backup.sh`.

Logs are JSON files kept by Docker, at most three of 10 MB per service. The database is set to log
neither statements nor the detail of an error, because both can quote a row; the check shows that
a failing insert of a sentinel value leaves no trace of it in the database log. That is the one
log this was shown for. The restore script prints object names only. Other services log through
the app's redacting channels (see `app/README.md`) and are not covered by that check.

## Backup and restore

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
docker compose cp backup:/backups/<dump> .           # copy one off this machine
```

The dumps are on the same machine as the database. Copy them elsewhere on a schedule of your own;
nothing here does it for you, and a dump holds comment text and personal data, so protect the
copy as you protect the database.

To restore on a running stack, stop what uses the database, restore, and start again:

```sh
docker compose stop proxy web app worker scheduler
docker compose exec backup restore.sh <dump> --replace=feedback
docker compose up -d
```

`--replace=<database>` must name the database (`POSTGRES_DB`): the dump name alone does nothing.
The script refuses while a backup runs (it shares the backup service's lock, which is why it
runs inside that service) or while anything is connected to the database. It restores into a new
database, checks that it has the tables the archive lists and a migration record, and only then
renames it in place of the old one. A dump that fails to restore or to verify leaves the original
untouched and removes the new database. The replaced database is kept under a new name and the
script prints how to drop it (`RESTORE_DROP_OLD=1` drops it at once). The restore drill in
`scripts/check_deploy.sh` restores a truncated dump, whose catalogue still reads, and shows that
nothing changed.

To restore on a new machine, with the same `.env`:

```sh
docker compose up -d --wait db                          # waits until the database accepts connections
docker compose run --rm --no-deps db-init
docker compose run --rm --no-deps -T backup import.sh <dump> < <dump>   # into the new volume, readable by the restore user
docker compose run --rm --no-deps backup restore.sh <dump> --replace=feedback
docker compose up -d
```

The migrations run only at the last step, on the restored database. The drill does these steps
and compares roles, extensions, row-level policies, grants and functions of the restored database
with the source's before that step, and shows that a row of a second workspace stays invisible to
the first.

## What is exposed

Only the proxy publishes ports: 80, 443 (TCP and UDP). `HTTP_BIND=127.0.0.1` (the default) keeps
even those to the machine itself. The proxy sends `/api/*` to the API and everything else to the
front end, so one origin serves both.

| Network | Members | Route out |
| --- | --- | --- |
| `public` | proxy | Yes: the published ports and certificate requests |
| `front` | proxy, web | No |
| `data` | db, db-init, migrate, app, worker, scheduler, backup | No |
| `bridge_net` | bridge, app, worker | No |
| `analyst_net` | analyst, app, worker | No |
| `fetch` | models (the one-off file fetch) | Yes |

- **The API listens on no network address.** PHP-FPM listens on a Unix socket in a memory-backed
  volume that only `app` and `proxy` mount, so no peer on any network can open a FastCGI
  connection to it. The check proves it: a connection from the analyst, from the worker and from
  the database to the API's port fails, while the same probe reaches ports that do listen.
- The database is reachable from `app`, `worker`, `scheduler`, `migrate` and `backup` (and the
  role set-up step). The bridge and the analyst are on separate networks, each shared only with
  `app` and `worker`, so they cannot reach each other.
- `web` has a route to the proxy only.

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
  which call them, and no other service. The check fails if the rendered configuration says
  otherwise.
- `LLM_BASE_URL` is empty and nothing calls a model server yet. `app`, `worker` and `analyst`
  map `host.docker.internal` to the host (`extra_hosts: ["host.docker.internal:host-gateway"]`).
  Reaching a model server on the host needs a network with a route out, which the stack does not
  give by default.

## Hardening

Every service runs with a read-only root file system (writable `tmpfs` where the image needs one,
and named volumes for data), `no-new-privileges`, all capabilities dropped, a memory limit, a
process limit, a health check, `restart: unless-stopped` and a log size limit. The app, web,
analyst, backup and proxy images run as a user that is not root; the database runs as the
`postgres` user. The bridge image is pinned by digest and limited to 2048 MiB, the size its
measurements call for with the sentiment model loaded (one worker child). One-off steps
(`db-init`, `migrate`, `models`) have no health check because they end, and are not restarted.

Memory limits: proxy 256 MiB, web 512, app 512, worker 512, scheduler 256, migrate 256, db 1024,
bridge 2048, models 1024, analyst 512, backup 256, db-init 128.

## Development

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
The API serves HTTP to the proxy on a network of its own in this stack, and trusts that
network's range (`DEV_API_SUBNET`). Under `next dev` the front end does not read the browser's
address, so sign-in through the front end counts as one address there.

## The check

`bash scripts/check_deploy.sh` (part of `scripts/check.sh`) runs the stack in a project of its
own, on its own ports and subnet, and removes everything it made on every exit path, even if a
second signal arrives during clean-up. The whole script has a deadline
(`CHECK_DEPLOY_DEADLINE_SECONDS`) and every call has a timeout. It:

- validates both Compose files and fails on a service without a health check or a memory limit,
  one that publishes a port and is not the proxy, a secret held where it is not used, a network
  shared by the bridge and the analyst, or trusted proxies that are not a network of the proxy;
- starts the unmodified settings template against the placeholder guard and expects a refusal;
- starts the stack, proves the API's port is on no network, registers two accounts and signs in
  through the proxy;
- proves the forwarding and address rules above and that the model tokens must differ;
- shows the database log holds no row of a failed insert;
- takes a backup, tries restores that must refuse (a connected client, no acknowledgement, a
  truncated dump), destroys the database and dump volumes, restores on the new volume and signs
  in again.

**It does not start the bridge or its model fetch**: that is a download of 742 MiB on every run.
So the model fetch, the bridge's health check and the `bridge_models` volume are not covered by
it. They were run by hand once, and no automated run repeats that. Nothing in the stack calls the
bridge yet.

## Limits

- One machine, one database, one bridge worker child. There is no failover, and no second
  instance of any service.
- The dumps live beside the database; copying them off the machine is yours to arrange.
- The scheduler runs `schedule:run` once a minute and has no tasks to run until the app defines
  some. Its health check proves the loop turns.
- The analyst has no database access in this stack yet; it is reachable from the app and worker
  and holds no data.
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
