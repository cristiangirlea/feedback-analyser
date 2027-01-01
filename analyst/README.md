# analyst

The Python service of the product: theme grouping, theme naming and the agent. This folder holds
an HTTP service that speaks the job protocol, runs theme grouping, naming, investigations and test tasks in worker
processes, and is checked and packaged. Version 0.1.0.

Install the analyst through its image build. It builds `stable-themes` from this repository
because the package is on no index.

## What is built

- An HTTP service on the standard library only (sockets, threads and `multiprocessing`).
- The job protocol of `php-python-ai-bridge` v0.6.2, protocol v1, in the subset below. The
  bridge's own protocol document is the reference; this page says what the analyst does.
- `themes.group`: one run of the themes package's stable layer (`packages/themes`) on the ids,
  vectors and masked texts the app sends. See "Theme grouping" below.
- `themes.name` names one theme from masked segments. See "Theme naming" below.
- `agent.investigate` and `agent.resume` investigate one theme and finish a decision.
- `test.delay`, which sleeps for a bounded time and returns a small typed result. Three more tasks exist for the tests and are refused unless `ANALYST_TEST_TASKS=1`:
  `test.hold` runs until the test creates its release file, `test.die` waits the same way and
  then kills its worker, and `test.env` lists the worker's `ANALYST_` variables.
- A hardened container image and a check that builds it, starts it and runs jobs in it.

## What is not built yet

Persistence of protocol jobs (they live in memory and a restart loses them), several tokens, owners, an instance prefix on
job ids, the `models_loading` readiness reason and the warning for a non-loopback host are not
built yet.

## Endpoints

Every route needs `Authorization: Bearer <token>`. Every response closes the connection.

| Route | Answer |
|---|---|
| `GET /healthz` | 200 `{"status":"ok","protocol":"1","backend":"analyst"}`. Liveness only. |
| `GET /readyz` | 200 `{"status":"ready"}`, or 503 `{"status":"not_ready","reason":"draining"}` / `"no_idle_child"`. |
| `GET /metrics` | 200, Prometheus text format. |
| `POST /v1/jobs` | 202 with the job snapshot. Body: `task`, `input`, optional `timeout_ms` (100 to 300000, default 30000, counted from submission) and `idempotency_key` (1 to 128 printable ASCII characters). |
| `GET /v1/jobs/{id}` | 200 snapshot, or 404. |
| `POST /v1/jobs/{id}/cancel` | Body `{}`. 200 with the current or final snapshot, or 404. |

A snapshot has `id`, `task`, `status`, `timeout_ms`, `result`, `error` and `progress` (always null
for now). Status moves `queued`, `running`, then `succeeded`, `failed`, `timed_out` or
`cancelled`. A job is `running` once a worker process has said it took the job and the service
has recorded that, not when it was handed over. A job's `error` is `{"code","message"}` with one of `task_failed`, `worker_crashed`,
`deadline_exceeded` or `service_restarted`. Job ids are 32 lowercase hex characters.

Deadlines and retention hold at every call, not only when a timer passes: a result that arrives
after its job's deadline is dropped and the job is `timed_out`, a job past its deadline is never
handed to a worker, a poll never returns a result past its retention, and an idempotency key
whose job has expired starts a new job. A timed-out job counts as ended at its deadline.

Errors are fixed JSON, `{"error":{"code":...,"message":...}}`, never a traceback:

| Status | Code | When |
|---|---|---|
| 400 | `invalid_request` | Bad framing, headers, length, content type, JSON or task input; unknown task; a body on a `GET`; a request cut short by the client's half-close; a `Content-Length` of more than 64 digits. |
| 401 | `unauthorized` | Missing or wrong token. Checked before routing, so unknown routes answer 401 too. |
| 404 | `not_found` | Unknown route or job, a query string on a route, a job that expired. A `POST` to an unknown route is read as JSON first. |
| 405 | `method_not_allowed` | Any method but GET and POST. |
| 408 | `request_timeout` | The body did not arrive within five seconds. |
| 413 | `payload_too_large` | `Content-Length` over 262144, judged by its value (leading zeros count for nothing), answered without reading the body and before the method, the route and the token are looked at. |
| 429 | `capacity_exceeded` | Queued and running jobs, or retained results, are at their limit. Has `Retry-After`: at the job limit an estimate from recent run times, from 1 to 300 seconds; at the retained-result limit the whole seconds until the first result expires. |
| 431 | `headers_too_large` | Request line over 8192 bytes or header block over 16384, before authentication. |
| 500 | `internal_error` | Anything unexpected. |
| 503 | `draining`, `service_busy` | Stopping (after the body is read), or every connection slot is taken (written on accept). Both have `Retry-After: 1`. |

Framing is strict: CRLF line ends only, no folded headers, one `Content-Length`, no
`Transfer-Encoding` in any form, JSON objects with unique keys. The answer depends on the bytes
alone, never on how they were split into packets. Three cases close without a reply: an empty
request line, an end of stream before any byte, and a timeout while the head is read. A bare line
feed or a lone carriage return is a 400 like any other bad framing. The request line is a
method, a target and a version with one space between them: a tab, another control character or
a second space is a 400 (a tab is allowed in header values only), and so is a method that is not
an HTTP token of letters, digits and the token punctuation.

A connection has five seconds for its request line and headers and, where a body is read, five
more for the body. The reply and the close come out of the same time: after the reply the service
stops sending and discards what the client still sends, never more than 327680 bytes, for up to
two seconds of what is left of that phase and never after it, so the close does not reset a
client that is still sending. Bytes after the first request are never handled: a second request
on the same connection gets no answer. A connection therefore holds its slot for ten seconds at
most, plus up to one second to write a reply when that time is used up. If no thread can be
started for a connection, it is closed, counted and the service goes on accepting.

A job is offered to an idle worker and stays `queued`. The worker answers that it took it and
waits; the service records the job as `running` and only then tells the worker to go. If the job
was cancelled, expired or failed by a drain in between, the worker is told to drop it and goes
back to waiting; just before the worker is told to go the job is looked at once more, and a
worker whose job has ended by then is ended without being told. A worker that hears neither
answer within thirty seconds exits. If a worker dies before the service has heard that
it took the job, the job is queued again for another worker, once; a second such death fails it
as `worker_crashed`. A worker that dies after that fails its job as `worker_crashed`. Whatever a
worker wrote before it died is read first, so a result or an acknowledgement already sent is
never lost. A job past its deadline, queued or running, ends as `timed_out`. Once a job is
`running`, a cancel or a deadline that ends it always costs its worker: the worker is ended,
replaced and counted, even when its answer was already on the way. A task may have started when
a cancel arrives and is then stopped with its worker. No job is run twice.

A worker that ends, or cannot be started, before it was told to go on any job delays the next
start in its place: one second, then two, four and so on up to thirty, counted from the moment it
was ended, until a worker is told to go. A worker that had run a job is replaced at once.
`/readyz` and `/metrics` answer from what the thread that watches the workers last published, so
they never wait for it; `/readyz` counts a worker as idle only when it has said it is ready and
its process is alive, and says not ready when nothing was published for five seconds. What is
published can be one pass of that thread old, about ten milliseconds as a rule: a worker that
took a job or died since then is still reported as it was. A worker seen dead is not counted in
the pool size. A stop waits two seconds for that thread and then ends the workers regardless; a
worker that thread is starting at that moment is ended by the thread itself as soon as the start
returns, and none is started after a stop began. An unexpected error in it is logged as one
`monitor_error` line and the thread goes on. A service whose start fails part of the way closes
its port and stops its workers.

## Theme grouping

`themes.group` places segments in themes with the themes package. The input is strict JSON with
exactly these keys:

| Key | Holds |
|---|---|
| `mode` | `assign`: new segments join the nearest existing theme within the bound, or stay unassigned; no engine runs. `group`: the same, then the engine groups what is left and new themes are proposed. |
| `engine` | `plain`, `standard` or `own`: the package's engine for `group`. |
| `bound`, `min_group_size`, `groups` | The layer's settings: the cosine distance bound (between 0 and 2), the smallest new theme (1 to 1000), and the most new themes the plain engine can make (1 to 1000). |
| `dimensions` | The width of every vector, 1 to 4096. |
| `segments` | 1 to 2000 of `{"id", "vector"}`, plus `"text"` (masked, at most 8192 characters) in `group` mode. |
| `themes` | Up to 2000 of `{"id", "status", "centre", "member_count"}`: status `proposed`, `active` or `archived`; centre a vector or null. |
| `assignments` | `[segment id, theme id]` of segments already in a theme that a rule names; none of them is in `segments`. |
| `rules` | Up to 1000 of a person's edits: `must_link` (`items`), `cannot_link` (`groups`) and `items_in_theme` (`theme`, `items`), each with an `id`. |

Ids are decimal strings; a rule id is lower case letters, digits, `_`, `/` and `-`. A vector is
base64 of little-endian 32-bit floats, finite and not all zero; a segment's vector is also of
length one within 0.001, as the package takes it (a theme's centre may have any length).
Anything else, an unknown engine or a value past a bound, is refused at submission with the
fixed 400 `invalid_request`, which names nothing of the input. The protocol's body limit of 262144 bytes holds as for every task,
so one request carries about a hundred vectors; the app sends its work in requests of that size.

The centre is the mean of the current vectors. The layer uses the member count to recover
their sum before adding new members. Older callers may omit the count and supply only a
direction. The plain engine uses the package's bounded option, joining nearby groups and leaving
out blocks beyond the bound of their centre.
Terms longer than 64 letters after case folding are left out before ranking. The stable layer owns theme
ids: an existing theme keeps the app's id, and a new one gets the package's id, derived from its
members. The answer is one of:

| `outcome` | With |
|---|---|
| `grouped` | `assigned` (pairs of segment and existing theme), `unassigned`, `new_themes` (`id`, `members`, `keywords` of `term` and `weight`), `merge_suggestions` and `split_suggestions`, as the package returns them. A suggestion is never applied. |
| `rule_conflict` | `rule` and `conflicts_with`: the rule the run could not keep. Nothing is grouped. |
| `search_budget` | `rule`: the plain engine found no grouping within its budget. |
| `engine_unavailable` | `extra`: the standard engine needs the `bertopic` extra, which the image does not install. |

The full job response must fit 262,144 bytes. For grouping, the analyst drops the lowest-weight
keywords first until the response fits. A result still too large ends the job with `task_failed`.
The service retains compact JSON bytes. The worker ends at the job's `timeout_ms` deadline.
numpy and the package are imported in a worker when it first runs the task,
never in the service process.

## Theme naming

`themes.name` takes exactly `keywords` (up to ten terms of 2 to 64 letters) and `segments`
(one to eight distinct string ids, each with masked `text` of at most 500 characters).
The worker sends a fixed system instruction and delimited JSON data in the user message to
`/chat/completions` under the configured base. It uses a JSON schema, temperature zero,
thinking off and a cap of 512 tokens. It uses a direct connection, follows no redirects
and reads at most 65,537 bytes to detect replies over 64 KiB. The data keeps its Unicode
characters and escapes angle brackets to protect the markers. The request uses the time
left before the job deadline, allowing a quarter of a second for the answer.

A result has `name` (1 to 80 characters), `description` (up to 300), and `exemplars` (one
or more distinct ids from the request). Control, bidirectional and zero-width characters
are refused. A short model identifier may be included as `model`. A failure gives just
`error` with `model_not_configured`, `model_busy` (429 or 503), `model_unreachable`
(transport, connection timeout, 502 or 504), `model_slow` (timeout after connecting or 408),
`model_failed` (other server failure, including 500),
`model_unavailable` (redirect, 401, 403 or 404), `model_refused` (a refusal in the message,
400, 413 or 422) or `model_invalid_answer` (including empty, incomplete and oversized
replies). The worker checks for the bearer key in answers when it has at least 16 characters.

## Investigations

`agent.investigate` takes `run_id`, `theme_id`, `alert_week` (an ISO Monday or null), the run
`token` and `limits` for `steps`, `tool_calls` and `tokens`. The worker caps these at 64, 40 and
32,768. A session lock on the run id excludes another worker. A busy run answers `busy`.
At most `max(1, workers - 1)` investigation and resume jobs together can run or queue. Further
submissions receive the protocol's busy response. With one worker a single investigation can
occupy it and grouping and naming have to wait.

Only a worker handling its first agent task loads LangGraph. It uses the run id as its thread id
and the migrated PostgreSQL tables. State contains JSON values. The one framework interrupt
has a separate checked tag. No pickle loader, tracing or database setup runs in the worker.
The run credential lives on the direct tools client, outside the graph and its configuration.
It follows no redirects and reads at most 256 KiB within 15 seconds and the remaining deadline.
A 429 with `call_limit` stops immediately. When the tools (no connection, 502, 503 or 504), the model
server (unreachable or busy) or the database cannot be reached, the job ends with `unfinished` and a
`reason`, so the app sends it again after a wait.

The first model call sees figures and theme details only. It fixes a list of one to five of
`recent`, `negative`, `mixed`, `earlier_period`, `later_period`, `related_themes` and `words`.
Only `words` accepts search text, within the theme. A repeated look or unusable search text
costs that look only. The model can ask for up to two extra unused looks, one at a time,
excluding `words`. Each draft prompt shares the available bytes among at most six comments,
one from each look in turn. Only when at most three comments share the prompt can the
worker fetch the full text.

Code describes the change in shares of all comments and sets `doubt` when negative and other
mentions each make up at least a quarter of the later period's mentions. With none there it
uses all eight weeks. The model quotes the comments shown, guesses a cause and writes an action.
An action that just copies comments fails. One repair names only failed fields. Bad quotes
can then be dropped if the rest passes and exact quotes from two distinct comments remain.

System and marked data together take at most 2,944 UTF-8 bytes. The 4,096-token context leaves
256 tokens for framing and up to 256 for a plan or 768 for a draft. The worker reserves this
byte estimate plus framing and answer allowance before the call and settles against valid usage.
A cut answer is discarded. Every call starts with a saved debit, including a repeated call
after a crash. A job of at most 300 seconds can return `unfinished` and continue from the last
saved step. The app supplies a fresh token each time. The saved limits stay in force.

A result has an `outcome`. A checked brief returns with `awaiting_approval`. Other outcomes
are `not_enough_evidence`, `stopped` with the exhausted limit, or `failed` with a code.
`agent.resume` takes only `run_id`, `decision` and, for `approved`, the final masked `text`.
It returns the approved brief or `rejected` without any model or tool call.

## Settings

Read once at start. A missing token or an invalid value refuses the start with a message naming
the variable, never its value. An empty variable counts as unset.

| Variable | Default | Range | Meaning |
|---|---|---|---|
| `ANALYST_TOKEN` | none | 32 to 4096 printable ASCII characters, no spaces | The bearer token. Removed from the environment before any worker starts. The maximum is a quarter of the header block limit, so the `Authorization` header always fits a request. |
| `ANALYST_TOKEN_FILE` | none | A regular file of at most 65536 bytes, mode 0600 or stricter | The token, read from a file instead; the same 32 to 4096 characters. Set exactly one of the two. The file is opened without blocking and without following a link, and judged by what was opened: a symbolic link, directory, FIFO or device is refused by its kind, and so is a file that holds more than the limit when it is read. |
| `LLM_BASE_URL` | none | HTTP(S) base URL, at most 2048 characters | Model server for names. Without it grouping still runs |
| `LLM_API_KEY` | none | Up to 4096 printable ASCII characters without spaces | Optional bearer credential for that server |
| `LLM_MODEL` | `default` | Up to 255 letters, digits or `._:/+-` in ASCII | Model identifier sent in the request. The Compose stack does not pass this setting yet |
| `ANALYST_TOOLS_URL` | none | HTTP(S) origin | The app's internal tools listener |
| `ANALYST_DB_HOST`, `ANALYST_DB_NAME`, `ANALYST_DB_USER` | none | PostgreSQL host, database and app role name | The worker adds `_analyst` to the role and derives its password from the service token as in `app/database/roles.sql` |
| `ANALYST_HOST` | `127.0.0.1` | An IPv4 or IPv6 address | Bind address; the socket takes the address's family, and `::` listens on IPv6 only. An IPv4-mapped IPv6 address is refused: give the IPv4 address. The image sets `0.0.0.0`. |
| `ANALYST_PORT` | `8080` | 1 to 65535 | Port. |
| `ANALYST_CONCURRENCY` | `2` | 1 to 32 | Worker processes. |
| `ANALYST_CAPACITY` | `128` | 1 to 1024 | Queued and running jobs. |
| `ANALYST_RESULT_CAPACITY` | `384` | 1 to 65536 | Finished jobs kept. |
| `ANALYST_RETENTION_SECONDS` | `300` | 1 to 86400 | How long a finished job is kept, in memory. |
| `ANALYST_DRAIN_SECONDS` | `30` | 0 to 300 | How long running jobs may finish after SIGTERM. |
| `ANALYST_MAX_CONNECTIONS` | `32` | 1 to 256 | Open connections; the next one gets `service_busy`. |
| `ANALYST_TEST_TASKS` | `0` | `0` or `1` | Enables the fault-test tasks. |
| `ANALYST_LOG` | `json` | `json` or `off` | One JSON line per event on stderr. Log lines and warnings of libraries in a worker are dropped. |

Workers hold the model server address, optional key and model identifier. The service's
own bearer token is removed from the environment before workers start and is never passed
to them.

## Logs and metrics

Logs are one JSON object per line: `start`, `request` (method, route template, status, duration),
`job` (id, task, status, queue and run time), `drain`, `stop` and `monitor_error` (no keys). Keys
outside each event's fixed list are dropped. No body, header, token, query string, idempotency key
or exception text is ever written.

Metrics are `analyst_`-prefixed: job counters by task and status, submissions, rejections, worker
replacements by reason, connections closed because no thread could be started
(`analyst_thread_start_failures_total`), queue and running gauges, pool size and readiness as
last published, the three limits, the retained count, and two histograms (submission to terminal status, submission to running). Labels
come from fixed sets; there is no job id, key or input in them.

## Running

SIGTERM or SIGINT starts a drain: new submissions get 503 `draining`, queued jobs fail as
`service_restarted`, running jobs may finish for `ANALYST_DRAIN_SECONDS`, reads keep working and
`/readyz` says not ready. A second signal, or the end of the time, stops the workers; a job still
running is reported `cancelled`. Give the container a stop timeout longer than the drain time.

```
docker build --build-context themes=packages/themes --tag analyst analyst
docker run --detach --name analyst \
  --read-only --cap-drop ALL --security-opt no-new-privileges \
  --ipc none --tmpfs /dev/mqueue:ro \
  --tmpfs /tmp:rw,noexec,nosuid,nodev,size=16m \
  --memory 512m --pids-limit 128 \
  --publish 127.0.0.1:8080:8080 \
  --env ANALYST_TOKEN_FILE=/run/secrets/analyst_token \
  --volume ./analyst_token:/run/secrets/analyst_token:ro \
  analyst
```

`--read-only` covers the root file system only. `--ipc none` leaves out the shared-memory mount
and the read-only mount hides the message-queue directory, so `/tmp` is the one place that takes
writes. The default two workers share the 512 MiB limit.

The image runs as user 10001, has an exec-form entrypoint (no shell), precompiled bytecode, and a
`HEALTHCHECK` that calls `/healthz` with the service's own token at the configured host and port
(loopback of the same family when the host is a wildcard address). The token file must be a
regular file, not a link, readable by that user and by nobody else.

## Checks

`bash scripts/check_analyst.sh` (also run by `scripts/check.sh`) first tests its own clean-up
against a stand-in for docker, then builds a check image from this folder and the themes package, runs `ruff check`,
`ruff format --check`, `mypy` (strict) and `pytest` beside a temporary PostgreSQL on isolated loopback, then builds the
production image, starts it with the flags above, waits for health, checks from inside the
container that it runs as 10001 with no capabilities and that only `/tmp` takes a write, runs one
`test.delay` job, then two `themes.group` jobs at once with the plain engine (so both workers load
numpy and scikit-learn within the memory limit). It checks both results, retains sixteen large
groupings, verifies the container's peak memory and stops it. Its `curl` calls bypass any proxy. A resource the script cannot
show to be gone fails the run, and so does a `docker inspect` that fails while it waits for
health. Its clean-up is set before anything exists and ignores signals from its first line.

The tests include the fault tests: `test_fault_busy`, `test_fault_busy_connections`,
`test_fault_timeout`, `test_fault_malformed_frame`, `test_fault_oversized_payload` and
`test_fault_worker_death`. `test_parser.py` gives every request of the corpus to the connection
handler at once, one byte at a time and in two-way splits (every split of a request up to 2048
bytes, the ends and a spread of a longer one) and expects the same answer each time.
`test_jobs.py` drives the job table with a clock the test moves. `test_pool.py` runs the worker
monitor one pass at a time, with the test playing the workers on real pipes and owning the clock.
`test_connection.py` serves one connection from a scripted peer on such a clock, so budgets,
drains and deadlines are checked to the second without waiting.

`requirements.txt` (the themes package and investigation dependencies),
`requirements-build.txt` (the build backend that turns the package into a wheel, in a build stage
only) and `requirements-dev.txt` are locked with hashes and installed with `--require-hashes` and
`--only-binary=:all:`. The themes package is built from `packages/themes`, given to the image
build as the context `themes`: `docker build --build-context themes=packages/themes analyst`. The
base image is pinned by digest. To update the investigation pins resolve the graph, PostgreSQL
checkpointer and binary psycopg requirements in `pyproject.toml` with `uv pip compile` using
`--python-version 3.12 --python-platform x86_64-manylinux_2_36 --only-binary=:all: --generate-hashes`.
Keep the themes package pins and compare the migrated schema with the new library before use.

## Licence

MIT, see `LICENSE`.
