# app

The Laravel API of the feedback analyser. What exists: accounts, workspaces with memberships, a
role per person per workspace, invitations, API tokens bound to one workspace, rate limits, the
tables of the design's data model, row-level security in the database as the second layer of
workspace isolation, a queue worker that runs every job in its own workspace, and the first stage
of the pipeline: sources, uploads of CSV and JSON files, and the import job (see "Imports"), and
the comment browser: stored comments listed by a filter, counted by the same filter, and searched
through the retrieval package (see "Comments"). The other stages, their endpoints, the tool layer
and the MCP server come later.

Laravel 13 on PHP 8.4, PostgreSQL with the pgvector extension (also in tests; the check runs
PostgreSQL 16). JSON only; there are no pages.

## Endpoints

Health, outside the API prefix and never rate limited:

| Route | Answers |
| --- | --- |
| `GET /healthz` | 200 while the process runs |
| `GET /readyz` | 200 when the database answers, the rate limits' table is there and writable by a session that is not read-only, and `APP_KEY` is usable; 503 otherwise |

Under `/api/v1`. Every route except the first two needs `Authorization: Bearer <token>`;
`POST /invitations/accept` takes either that or an email and password.

| Route | Who | Does |
| --- | --- | --- |
| `POST /register` | see below | With `invitation`: an account for the invited address, joined to that workspace. Without: an account and its first workspace |
| `POST /login` | anyone | Email and password, and `workspace_id` when the person has several; returns a token for that workspace |
| `POST /logout` | member | Revokes the token used |
| `GET /me` | member | The person, the token's workspace, and their own workspaces with roles |
| `GET /workspaces` | member | The person's own workspaces with roles |
| `POST /workspaces` | member | Creates a workspace; the creator is its owner |
| `POST /invitations/accept` | member, or email and password | Joins the inviting workspace; works only for the invited address. With a token the answer is the workspace; with an email and password it is a token for it |
| `GET /workspaces/{workspace}` | viewer | Shows the workspace |
| `PATCH /workspaces/{workspace}` | owner | Renames it |
| `GET /workspaces/{workspace}/members` | viewer | Lists members |
| `POST /workspaces/{workspace}/members` | owner | Invites an address with a role; the only answer that shows the invitation's secret. The address of a current member is refused |
| `PATCH /workspaces/{workspace}/members/{user}` | owner | Changes a role |
| `DELETE /workspaces/{workspace}/members/{user}` | owner | Removes a member and revokes their tokens and pending invitations here |
| `GET /workspaces/{workspace}/invitations` | owner | Lists pending invitations: address, role, expiry, never the secret |
| `DELETE /workspaces/{workspace}/invitations/{invitation}` | owner | Revokes a pending invitation |
| `GET /workspaces/{workspace}/tokens` | viewer | Own tokens; an owner sees all |
| `POST /workspaces/{workspace}/tokens` | owner | Creates a token; the only answer that shows it |
| `DELETE /workspaces/{workspace}/tokens/{token}` | viewer | Revokes an own token, sign-in tokens included; an owner may revoke any |
| `GET /workspaces/{workspace}/sources` | viewer | Lists the sources |
| `POST /workspaces/{workspace}/sources` | editor | Creates a source: `name`, and optionally `column_mapping` |
| `GET /workspaces/{workspace}/sources/{source}` | viewer | Shows a source with its saved mapping |
| `PATCH /workspaces/{workspace}/sources/{source}` | editor | A new `name`, a new `column_mapping`, or both |
| `DELETE /workspaces/{workspace}/sources/{source}` | owner | Deletes the source with its imports, their rows, its comments and the uploads still kept |
| `GET /workspaces/{workspace}/sources/{source}/imports` | viewer | Lists the imports of a source |
| `POST /workspaces/{workspace}/sources/{source}/imports` | editor | Takes one file as multipart field `file`, and `has_header` (`0` when the first row of a CSV file is not column names). 201 with the import; 200 with the earlier import when this source had the same file before; 422 with a `reason` code for a file that cannot be read |
| `GET /workspaces/{workspace}/imports/{import}` | viewer | The report: when the file was uploaded, its format and size, status, a failure code if it failed, and the counts read, new, duplicate and rejected |
| `GET /workspaces/{workspace}/imports/{import}/preview` | editor | The columns, and for the first records the kind of each cell and a rough length of a text cell. Never a value, and never an exact length |
| `POST /workspaces/{workspace}/imports/{import}/start` | editor | Starts the import with `column_mapping`, or with the one saved on the source; 202. The mapping is saved on the source |
| `GET /workspaces/{workspace}/imports/{import}/rows` | viewer | The rows behind a count as line, status and reason code: `show` is `rejected` (the default), `read`, `new` or `duplicate`, and `reason` narrows it. `meta.total` comes from the same filter and the same statement as the list |
| `GET /workspaces/{workspace}/comments` | viewer | The comments of a filter, with `meta.total` from the same filter; with `q`, the best matches of a keyword search inside it (see "Comments") |
| `GET /workspaces/{workspace}/comments/{comment}` | viewer | One comment: masked text, its spans, source, import, date, rating, language and labels |

- A workspace always keeps one owner: removing or demoting the last one answers 409.
- Lists are paged: `per_page` (default 50, at most 200) and `cursor`; the answer carries
  `meta.next_cursor`. Rows come in the order of a stable key.
- Passwords, secrets and every other field are read from the request body, never the query string.
- An error is `{"message": ...}` and nothing more, whatever `APP_DEBUG` says.
- Two writes that collide in the database answer 503 with `Retry-After`; the client sends the
  request again.

## Comments

A comment is stored masked; its original text has no column, so no answer can hold it. Comments
are written by the masking stage, which is not built yet: until then the list is empty outside
tests.

**A comment** in an answer is `id`, `source_id`, `import_id` (the import whose row was stored as
this comment, or null), `masked_text`, `spans`, `commented_at` (UTC), `rating`, `language`,
`labels` (an object of label column to value, an object also when a column is named like a
number) and `created_at`. A span is `start`, `end` and
`label` only: its offsets count Unicode code points of `masked_text`, the end excluded, so a
client that counts UTF-16 units (JavaScript strings) must count code points instead. Which rule
or model found a part, and its score, are not shown, and neither is the search vector.

**The filter** is read from the raw query string, by `App\Comments\ListQuery` and not through PHP's
reading of it, and every part of it is optional:

| Parameter | Keeps |
| --- | --- |
| `source` | The comments of that source |
| `import` | The comments that import added: those whose row it stored first, the same import a comment, the search and its answer name |
| `from`, `to` | Dates (`YYYY-MM-DD`, UTC), both days included; a comment without a date is outside any period |
| `rating` | That rating |
| `language` | That language code |
| `label[<n>][name]=<column>&label[<n>][value]=<value>` | A label column with that value; up to five, one per column, all must hold. `<n>` is a whole number written plainly (`0`, `1`, `100`; never `00`, `01` or an empty `[]`), of at most 18 digits, and each pair gives its name and its value once. The column travels as a value, so any column name (`0`, `a]b`) reads back as itself; name and value are taken exactly as sent, neither trimmed nor emptied |
| `q` | Search words, at most 1,000 characters of UTF-8 without a NUL, checked as sent before a cursor or a search reads them (see below) |

Each of these keys, `per_page` and `cursor` included, may be given once: a repeated key, a key
written as a list (`q[]`) or a value that is no UTF-8 answers 422 on that parameter, and any other
spelling of a label key 422 on `label`. Keys that are none of these are left alone. Apart from `q`
and the label names and values, a value loses its surrounding white space, and an empty one is no
filter. A value that cannot be read answers 422 naming the parameter, never repeating a column or a value
that was sent. A label column must be a name an import would read, and a label value text the
import would take (valid UTF-8 without a NUL); anything else is that 422, never a server error. An id of another workspace's source or import matches nothing.

**A number and its list agree.** `App\Comments\CommentFilter::comments()` builds the one query, and
both the page and `meta.total` come from it, in the same statement (as for the rows of an
import); `tests/Feature/CommentTest.php` follows every page of each filter and compares.

**The answer says what it applied.** `meta.query` holds the filter as it was applied (`q`, the
words or null when there were none or only blanks, `source`, `import`, `from`, `to`, `rating`,
`language`, and `label` as a list of `name` and `value` in the order of their indices), `sort`
(`id`, or `best_match` for a search) and `cursor`, the next page's. The web page renders its form,
captions and links from it; it reads the query itself only to refill its form after a refusal.
A 422 for the list carries only `message` and `errors`, the fields it refused with their
messages, and echoes nothing of the query. A filter field is refused before any search setting is
read, so a bad setting never turns that refusal into an error of its own.

**Paging.** Without `q` the list is in the order of the id, paged by `per_page` and `cursor` like
every list. With `q` it is in the order of the search, best match first. The first page runs the
search; its cursor names that search's record and a place in its ordered hits, and is sealed with
the application's key together with the workspace and the filter, so it is refused (422 on
`cursor`) in another workspace, with another filter or other words, and a list cursor is not one.
A later page is the next slice of the same hits, read again through the filter: a hit that has
been deleted or no longer passes the filter is left out, and nothing moves into its place or
repeats. `meta.total` is then the number of that search's hits still in the filter.

**Search** goes through the retrieval package's keyword mode (`citable/retrieval`, required from
`../packages/retrieval` through a Composer path repository). `App\Search\CommentCorpus` describes
the view `comment_search` to it: the comments with the import each came from as a column
(`import_id`, the first import that stored its row). The view runs with the caller's rights
(`security_invoker`), so the policies of `comments` and `import_rows` bind it, and the application
may only read it. Key `id`, text `masked_text`, vector `search_vector`, the required scope column
`workspace_id`, `source_id` as an optional one, and `commented_at`, `rating`, `language`,
`import_id` and `id` as filter columns. A search:

- runs inside the whole filter, so the term statistics, the ranking and the limit of 100 matches
  are all of the filtered comments: the workspace, source, period, rating, language and import
  go to the package as its scope, and label filters as an `in` filter on the ids of the comments
  that carry the labels, read with the search in one repeatable-read transaction so both see one
  moment. The package takes at most 100 such ids; when the label filters leave
  more, the search answers 422 on `label` naming that limit, and when they leave none, no search
  runs and none is recorded (`outcome` `no_match`, `id` null). The ranking version is
  `keyword-en-v1`. The page and `meta.total` come from one statement. `meta.search` gives the
  record's `id`, the `outcome` (`hits`, `empty_query`
  for words that are all stop words or too common, `no_match`, `below_floor`), the
  `ranking_version`, the `limit` and `limited` (true when the package returned as many as its
  limit, so more may exist);
- writes the package's search record (`retrieval_searches`) in the same call, also when nothing
  is found. The record keeps the scope and the ids found, never the words: a person's words are
  stored only once masked, and queries are not masked yet, so `store_query_text` is off and not
  a setting;
- answers 422 for words that are not text (a NUL character inside them), and 503 when the
  search fails or runs out of its time budget (`RETRIEVAL_TIMEOUT_MS`).

The search words travel to PostgreSQL as bound values. The application logs no statement and
the stack's database logs none (`log_statement=none`); a server set to log statements would
record them. PHP-FPM's access log leaves out the query string (`docker/php-fpm.conf`), and the
deploy check shows that no container's log holds a searched word (see `deploy/README.md`).

**The search vector** is a plain `tsvector` column, filled by the trigger
`comments_search_vector` on every insert and update from `masked_text` alone, with the
expression the package gives for the ranking version (`SearchVector::expression`). The migration
that installs the trigger rewrites every stored comment once, inside its own workspace, so a
comment stored without the trigger is found by a search too. A write
that names the column is overruled, so the vector can only hold the masked text. A ranking
version with another text search configuration comes with a migration that replaces the
trigger's function and rewrites the column in batches, without the table rewrite a generated
column would need; for that reason the ranking version is not a setting.

## How people join

No mail is sent by this slice.

- An owner invites an address. The answer is the same whether or not an account has that address
  and names no account. It carries a one-time secret (`fbi_...`), stored only as a hash, valid for
  7 days; the owner hands it over. A new invitation for an address replaces the pending one.
- A signed-in person accepts with the secret, and it works only when their account's address is
  the invited one. A person without an account registers with the secret: the account gets the
  invitation's address, not one from the request, and no workspace of its own.
- A person whose account has no workspace left cannot sign in, so they accept with their email,
  password and the secret instead, under the same limits and with the same answers as sign-in,
  and get a token for the workspace they joined.
- An account is its email address, lower-cased as a whole and without surrounding white space
  (Unicode spaces and the invisible characters listed in `App\Support\EmailAddress` are dropped at
  either end, any other character is part of the address; the limit of 255 characters applies to
  what is left):
  `Ada@Example.test` and `ada@example.test` are one account. Nothing else is folded, so addresses
  that only look alike (an accented or non-Latin letter in place of a plain one) are different
  accounts. An address that is not valid UTF-8, or that holds a NUL byte or any other control
  character, is refused with a field error on every route that takes one, before it is counted
  against any limit or any password is checked. The rate limits and the account lookup use the
  same normalised value, so they always mean the same account.
- Whoever holds a secret can register the invited address if it has no account yet. The secret is
  the only proof of the address, so it must reach that person and nobody else.
- Registration without an invitation is closed by default. With no account in the database yet,
  the first registration is allowed (the installation's first person); after that it answers 403.
- `REGISTRATION_OPEN=true` lets anyone register an account with a workspace. **Addresses are then
  unverified:** an account proves nothing about who owns its address, and registration tells
  whether an address is taken.

## How isolation works

- A token is `fba_<prefix>_<secret>`. Only the prefix and a SHA-256 hash of the whole token are
  stored. A revoked or expired token, and a token whose person is no longer a member, answer 401.
- The token decides the workspace. `App\Support\WorkspaceContext` holds it for the request. It is
  the single place the query scope reads, and every change of it is written to the database
  session, where the row-level security policies read it (see "The database").
- Isolation is enforced twice, and neither layer steps aside for the other. The first is in the
  application: every model with a `workspace_id` uses `BelongsToWorkspace`, and with no workspace
  set its queries match no rows, in a request, a queue job and a console command alike. The
  second is in PostgreSQL: a policy on every workspace table shows and accepts only rows of the
  workspace the session names.
- Writes are guarded the same way: a row can only be created, changed, deleted or restored inside
  its own workspace, its `workspace_id` never changes, and inserting in bulk through the model is
  refused.
- Three lookups run before a workspace is known, each by name and each through a database
  function (see "What works before a workspace is known"). `ApiToken::findBySecret` and
  `Invitation::findBySecret` find a row by its secret, which is what names the workspace; the
  invitation is then read again inside that workspace, under a lock, by `Invitations::lockPending`.
  `Membership::acrossWorkspacesFor` reads one person's own memberships, which `/me` and
  `/workspaces` list so that a person can switch workspace. `ApiToken::lockBearer` re-reads the
  request's own token under a lock inside the token's own workspace, which can differ from the
  one the request acts in (accepting an invitation).
- A workspace row is visible and writable only inside that workspace. A new one takes its id from
  the sequence first and is inserted inside itself (`Workspace::performInsert`).
- Every protected write takes its locks in one order, in one transaction: the workspace row;
  then every membership row it needs (the workspace's owners, the caller, the person it is
  about) in a single query by id; then the bearer token; then any other token row; then any
  invitation row. The writes of one workspace therefore take turns. There is no exception:
  sign-in, which only issues a token, takes the workspace row and the membership rows in the same
  order through the same code, so no path locks a membership, or inserts a row that refers to a
  workspace, without holding that workspace's row. (A workspace being created needs no lock:
  nothing else can refer to it yet.)
- Every read a decision rests on (is this address a member, does it have an account, which
  membership is meant, how many owners are there, is this invitation still pending) comes after
  the workspace row is locked, and nothing looked up earlier is reused. A request that names an
  invitation by its secret reads it once without a lock, only to learn which workspace to lock,
  and reads it again under the lock. The role and the bearer token are re-read the same way, so a
  caller demoted, or a token revoked, since the request began stops the write.
- Code under `app/app` writes to workspace tables through the models only.
  `tests/Unit/ArchitectureTest.php` fails on `DB::table`, a raw statement, the bare query behind
  a model or relation, or a query with the scope taken off, outside a short list of named
  exceptions. The reason: those paths go round the first of the two layers, and one layer is
  never skipped because the other exists.
- Another workspace's id answers 404, never 403.
- `tests/Feature/IsolationSweepTest.php` takes the route list from the router. A new route needs an
  entry there and in `tests/Feature/RoleMatrixTest.php`, or both tests fail.

## The database

### Two roles

A database administrator makes two roles once, before the first migration, and adds the pgvector
extension; `database/roles.sql` is the script. It reads the two passwords from the environment
(`DB_MIGRATION_PASSWORD`, `DB_PASSWORD`) and stops when one is missing, so neither is ever part
of a command line, where any user of the machine could read it:

```
read -r -s DB_MIGRATION_PASSWORD && read -r -s DB_PASSWORD && export DB_MIGRATION_PASSWORD DB_PASSWORD
psql --set=ON_ERROR_STOP=1 --dbname="$DATABASE" \
  --set=owner="$OWNING_ROLE" --set=app="$APPLICATION_ROLE" --file=database/roles.sql
```

Neither role is a superuser, neither has `BYPASSRLS` and neither may replicate. The script can be
run again: it then sets the two passwords, the roles' attributes and the owner of the database
once more, so a role that was given more in the meantime loses it, and makes nothing new. A
server logs the statements that fail, so the script makes
each role without a password, and only if it is missing, and gives the password in a statement of
its own that has no ordinary reason to fail. A server set to log every statement
(`log_statement = 'all'` or `'ddl'`) records that statement too: switch that off for the session
or the role that runs the script.

| Role | Setting | Used by | Rights |
| --- | --- | --- | --- |
| Owning role | `DB_MIGRATION_USERNAME`, `DB_MIGRATION_PASSWORD` | `php artisan migrate --database=migration` and nothing else | Owns the database, so its schema, and every table, sequence and function the migrations make |
| Application role | `DB_USERNAME`, `DB_PASSWORD` | The web process, the queue worker and every other console command | What the migrations grant, below. It owns nothing and cannot change the structure |

Nothing reaches the application role by default: there are no default privileges. Each migration
grants its own tables through one helper, `RowSecurity::grant()`, after the policy is in place;
the helper refuses a workspace table unless row-level security is enabled and forced on it and
the isolation policy exists. What it grants:
select, insert, update and delete on the table, and use (not read) of its id sequence. The
exceptions: `audit_log` gets select and insert only, so it is append-only for the application;
`failed_jobs` gets select, insert and delete; `migrations` gets nothing, not even read. The role
also gets use of the schema and execute on the three lookup functions, which nobody else may
call. It has no truncate, no references and no trigger right anywhere.

`tests/Database/ReachTest.php` reads from the catalogue everything the application role can
reach, in every schema it can use, counting a privilege on a single column like one on the table.
A table, view, materialised view or sequence fails it unless it is a workspace table under its
forced policy or one of the tables above a workspace listed there (`users`, `models`, `jobs`,
`failed_jobs`, `cache`, `cache_locks`, `rate_limits`). A sequence must belong, by the catalogue and not by its
name, to a column of such a table. A view over a workspace table fails it unless it is
`security_invoker`: an ordinary view runs as its owner.

The migrations read the application role's name from `DB_USERNAME` and stop with a message when
the role does not exist, when it is the role that migrates, or when the extension is missing. The
name is written into the grants, and a rollback revokes from the role `DB_USERNAME` names at that
time. **To rename the application role, move its grants by hand first** (grant the new role what
the old one has, then revoke from the old one), and only then change `DB_USERNAME`; otherwise the
old role keeps its rights.

**No process that serves holds the owning role.**

- **Preferred: migrate in a container of its own.** A one-off run of the image with
  `MIGRATE_ON_START=1` and `DB_MIGRATION_*`, which ends when the migrations are done, and web and
  worker containers that are never given `DB_MIGRATION_*` at all.
- **`MIGRATE_ON_START=1` on a container that then serves** is supported, with one thing to know.
  The entrypoint removes any configuration cache (at `APP_CONFIG_CACHE` when that is set), runs the migrations in a step of their own,
  removes `DB_MIGRATION_*` from the environment, and only then builds the cache and starts the
  server or the worker. The server, the worker and the cached configuration do not hold the
  owning role; the check looks for its password in both, on a first start and after a restart of
  the same container. But the variables remain in the container's configured environment, so a
  new process started in it (`docker exec`) sees them. Whoever may start such a process may
  already do anything in the container.
- **A mounted `.env` file must not hold `DB_MIGRATION_*`.** The entrypoint clears the process
  environment, not a file: the cache built afterwards would read them back from it.
- The `migration` connection answers to the migrate commands of the `artisan` binary only. A
  request, a job or any other command that asks for it gets an exception, under its own name or
  with a suffix (`migration::read`, `::write`, `::direct`), and the connection is forgotten when a
  migration ends.
- The application refuses to start when a setting points the default connection, the cache (and
  so the rate limiter), the session or the queue at that connection, with or without a suffix.

**The application refuses to serve on a privileged connection.** Whenever a session of its
connection opens (the first statement of a request or a worker, and again after a reconnect; the
session that writes, one that only reads, a direct one, and the same connection asked for as
`pgsql::read`, `::write` or `::direct`), the role is checked before anything else runs: not a superuser, no `BYPASSRLS`, no right to
replicate, not a member of a role that is a superuser or has `BYPASSRLS`, and neither the owner
of a workspace table nor a member of its owner. A failure is an error for that request, `/readyz`
answers 503, a worker stops, and the connection is not kept under any name, so the next attempt
is checked again. `/healthz` asks the database nothing and still answers.

### Row-level security

Every table with a `workspace_id` column, and `workspaces` itself by its `id`, has row-level
security enabled and forced, and exactly one policy, `workspace_isolation`, for select, insert,
update and delete alike:

```sql
workspace_id = nullif(current_setting('app.workspace_id', true), '')::bigint
```

as both the `USING` and the `WITH CHECK` expression. A session with no setting, or an empty one,
sees no row and can write none. A row cannot be inserted for, or moved to, another workspace. A
setting that is not a number is an error, never a guess. Forced means the owning role is bound as
well: connected as it with no setting, a query on a workspace table returns nothing.

`users`, `models`, `cache`, `cache_locks`, `rate_limits`, `jobs` and `failed_jobs` sit above a
workspace and have no policy. `rate_limits` holds hashed keys and counts, nothing of a workspace.

`retrieval_searches`, the retrieval package's table of search records, has no `workspace_id`:
a record names its corpus, the corpus's first scope column and that column's value. It has the
same one policy, forced, keyed on those three:

```sql
corpus = 'comments' and scope_column = 'workspace_id'
  and scope_value = (nullif(current_setting('app.workspace_id', true), '')::bigint)::text
```

The application may read and add records, never change or delete them, and `ReachTest` holds it
to that. Records are not removed with their workspace: that comes with erasing a workspace.

A row can also only point at rows of its own workspace: every reference between workspace tables
is a foreign key on `(workspace_id, id)`, which the database checks whatever the session says.

Each layer is tested alone. `tests/Feature/RowSecurityTest.php` reads the list of tables from the
catalogue and tests each one with bare SQL as the application role, with no model and so no
query scope; a table added later fails it until it has the forced policy and a row planted in the
test. `WriteGuardTest` and `WorkspaceScopeTest` test the application's layer with the database's
taken away: for the length of each test a policy lets the application role see and write every
row, so a scope or a guard that stopped working lets the foreign row through and the test fails.

### The setting

`app.workspace_id` is **session-level**, written with `set_config(..., false)` by
`App\Support\WorkspaceSession`, the one place that touches it. Transaction-local was not chosen:
reads run outside transactions, and the workspace changes inside them (a registration creates a
workspace and its first membership in one transaction). The reset is guaranteed instead:

- Every change of the `WorkspaceContext` writes the setting: set, clear, and both ends of
  `run()`. "None" is written as the empty string. It is written to every open session of the
  application's connection: the one that writes, one that only reads, a direct one, and the same
  connection asked for under a suffixed name.
- A change that cannot be written does not happen: if entering a workspace fails at the session,
  the context is what it was before and the failure goes to the caller. Leaving a workspace
  always takes effect in the application, where "none" matches no row.
- Per HTTP request: the token middleware clears it first, sets it once the token is known, and
  clears it in a `finally`. A request without a valid token never has one.
- Per queue job: set from the payload before the job is rebuilt, cleared after it, also when it
  fails. A job without a workspace id starts by writing "none".
- Per console command: `WorkspaceCommand` sets it for the length of the command.
- A rollback undoes a session setting made inside the transaction, so after every rollback, of a
  transaction or a savepoint, the setting is written again from the context.
- A new session (the first statement, a reconnect) never inherits a workspace. Before its first
  statement the setting is written: the context's workspace if there is one, and otherwise the
  empty string, whatever default the role, the database or the client carries.
- If the write fails because the transaction has already failed, the first error is the one that
  is reported, and the setting is written again when that transaction ends.

`tests/Feature/WorkspaceSessionTest.php` runs requests, jobs and commands one after another on one
connection and reads the setting with bare SQL after each. A read replica is not supported: the
setting is written on the write connection only, so a replica would show no rows.

**Connect directly or through a pooler in session mode, never in transaction mode.** A pooler in
transaction mode hands each transaction to whichever server session is free, so a setting written
for one request would be met by another, and a request would read without the one it wrote. The
application cannot detect this from inside: it sees one connection, the role check passes on
every server session alike, and the setting it reads back is the one of whichever session answers
that statement.

### What works before a workspace is known

Five paths start without a workspace. Three need an opening in the database; each is a
`SECURITY DEFINER` function owned by the owning role, with `search_path` fixed to
`pg_catalog, pg_temp`, callable by the application role only. No policy opens a table to the application.

| Path | Opening | What it can return |
| --- | --- | --- |
| A request with a bearer token | `app_token_by_secret(prefix, hash)` | The one `api_tokens` row whose prefix and SHA-256 hash both match. Without the whole token, nothing: the prefix alone finds no row |
| Accepting an invitation, registering with one | `app_invitation_by_secret(prefix, hash)` | The one `invitations` row whose prefix and hash both match. The row is then read again inside its workspace, under the lock |
| `/me`, `/workspaces`, sign-in | `app_memberships_of(user_id)` | For that person only: workspace id, their role and the workspace name. No other member and no other column |
| Registration, creating a workspace | None | The id comes from the sequence, the context is set to it, and the workspace row and the first membership are inserted through the ordinary policy |
| Re-reading the bearer token under a lock | None | The read runs inside the token's own workspace, through the ordinary policy |

Because the policy is forced, these functions would read nothing either. So the four tables they
read (`workspaces`, `memberships`, `api_tokens`, `invitations`) have a second policy,
`lookup_by_function`: for select only, for the owning role only, and only while the setting
`app.definer_lookup` is `on`, which each function switches on for its one query and off before it
returns. The application role gains nothing by setting it, since the policy is not for that role;
a test does exactly that and reads no row.

The lock order is unchanged: the workspace row, the membership rows by id, the bearer token, any
other token, any invitation. The lookups take no lock.

## Data model

The tables of the design's section 7. Every workspace table has `workspace_id` (not null, a
foreign key to `workspaces` that cascades, first in every index a list query uses) and the forced
policy. Timestamps without a time zone hold UTC.

| Table | Holds | Notes |
| --- | --- | --- |
| `users`, `workspaces`, `memberships`, `api_tokens`, `invitations` | As before | The last four now have the policy |
| `sources` | Name, column mapping (JSON) | |
| `imports` | Source, file hash, rows read, new, duplicate and rejected, status, report (JSON), its random name on the upload disk (null once the upload is deleted), format, size, whether its first row holds column names, the mapping it started with, when it was started, where the next run goes on, when it ended | Removed with its source. The file hash is a keyed fingerprint (see "Imports"). One import per source and fingerprint, unless the earlier one failed. The name a client gave the file has no column |
| `import_rows` | Import, line number, dedup key, status (pending, stored, duplicate, quarantined), reason | No content, by constraint and not only by length: the dedup key is 64 hex characters, and the reason is one of `malformed_row`, `invalid_encoding`, `missing_text`, `text_too_long`, `invalid_date`, `invalid_rating`, `line_too_long`, `duplicate_column` |
| `comments` | Source, masked text, external id, dedup key, date at source, rating, language, labels (JSON), search vector | The dedup key is unique in a workspace. The search vector is a `tsvector` with a GIN index |
| `mask_spans` | Comment, offsets, label, the rule or the model that found it (one of the two), score | |
| `segments` | Comment, ordinal, offsets, masked text | |
| `embeddings` | A segment or a comment (one of the two), window ordinal, model, `vector(384)` | One per segment and model; one per comment, window and model |
| `sentiments` | A segment or a comment (one of the two), label (positive, neutral, negative), score, model | One per target and model |
| `analysis_runs` | Kind, settings and model versions (JSON), status, started and finished | |
| `themes` | Name, keywords (JSON), description, status (proposed, active, merged, archived), centre `vector(384)` with its model, named by (model, person) | |
| `theme_assignments` | Segment, theme, distance, analysis run | |
| `alerts` | Theme, week, the figures behind it (JSON) | |
| `questions` | Masked question, filters, retrieval mode, ranking version, scores, retrieved ids, answer, citations, check results, model, feedback (up, down) | |
| `agent_runs` | Theme, alert if started from one, who started it, status | |
| `drafts` | Agent run, type, text, evidence ids (JSON), status, revision, reviewer | |
| `models` | Task, name, revision, file hash | Above a workspace, unique as a whole |
| `audit_log` | Workspace, person if one acted, action, subject type and id, time | Append-only for the application. No content, by shape: the action and the subject type are at most four lower-case segments joined by dots or underscores, each starting with a letter (`import.created`, `agent.v2.tool_call`). The constraint stops free text by its shape (no spaces, capitals or punctuation); it is not a vocabulary, and the application writes these values from constants only. No foreign key to the subject, so the row outlives it |
| `jobs` | The queue of the database driver | Above a workspace; the payload carries the workspace id |
| `failed_jobs` | Job class, the workspace it was for, attempts, exception class, time | Above a workspace. Never the payload, the message or the trace; both class columns take class names only |

Every migration has a working `down`. `tests/Database/MigrationRoundTripTest.php` migrates up,
down to nothing and up again in a schema of its own, and compares columns, indexes, constraints,
policies, functions, grants and what the schema itself grants. The pgvector extension belongs to the database and is neither
created nor dropped by a migration.

Models, routes and a job exist for `sources`, `imports` and `import_rows`, a model for `audit_log`,
and models and read routes for `comments` and `mask_spans`. The other tables have none yet.

### Left out, and why

Each of these is decided by the work that first uses it.

- **Workspace settings and secrets**: the trend rule's factor and minimum, retention, the opt-in
  encrypted copy of original text and its column (decision D6). The dedup key of a workspace is
  derived from one installation setting for now (see "Imports"); a stored key per workspace, which
  erasing the workspace destroys, comes with workspace settings.
- **Value lists** of `analysis_runs.kind` and `status`, `agent_runs.status`,
  `drafts.type` and `status`, and `questions.retrieval_mode`: the design names the columns, not
  all their values. They are bounded strings without a check constraint for now.
- **The shape inside the JSON columns** (`labels`, `settings`, `model_versions`, `figures`,
  `filters`, `scores`, `citations`, `check_results`). `column_mapping` and `report` are described
  under "Imports".
- **A vector index** on `embeddings` and `themes`: its kind and parameters wait for measurement.
- **How a merge, split or move of a theme is stored** (the rules of the themes package), and
  whether a segment has one assignment or one per analysis run. `theme_assignments` therefore
  has no uniqueness yet.
- **Who asked a question, and when a draft was decided**: the audit log records both; a column
  is added if a screen needs one.
- **Limits and counters of an agent run**, and the text of a brief beyond the draft.
- **Roles and abilities of an API token** (the design's `read`, `import`, `ask`, `mcp`).
- **The agent framework's checkpoint tables**: the analyst owns them in a schema of its own.
- **Retrying a failed job from its record**: the record keeps no payload, so the code that owns
  the work dispatches it again.
- **The masking stage.** Reading a row back from its upload is provided (see "Imports"); the
  stage that calls it is not.

## Imports

A source holds a saved column mapping: which column (a CSV header, or a JSON key path such as
`review.text`) is the comment `text`, and optionally the `external_id`, the `date`, the `rating`,
the `language` and up to five `labels` (a list of columns). Every other column is dropped while
the file is read. A column is refused as the external id or a label when its first values look
like an email address, a phone number or free text: those two are stored unmasked.

**Column names are structure: they are kept and shown.** A name is stored in the mapping of a
source and of an import, returned by the preview and listed on the mapping page. So text must not
become a name by accident:

- An upload says whether the first row of a CSV file holds the column names (`has_header`, yes
  unless it says no). When it does not, the columns are called `column_1`, `column_2` and so on,
  the first row is a row like any other, and nothing from the file is stored or shown as a name.
  **A file whose first row is a comment must be uploaded as "no column names".**
- A name is at most 64 characters of valid text without control characters. A first row with a
  longer cell, and a JSON property whose key path is longer, refuse the file with the reason code
  `column_name_invalid`; the name is not repeated in the answer. A first row whose cells are all
  short is taken for names: the application cannot tell a short comment from a heading.
- A mapping sent by a client is held to the same test before it reaches the database, and an
  error about it names one of the fixed fields (`column_mapping`, `column_mapping.text`, ...
  `column_mapping.labels`), never a key or a value that was sent.

**The upload.** One CSV file (comma, semicolon, tab or bar) or one JSON file (an array of objects,
or one object per line).

- What a file is, is read from its first bytes. The name and the content type a client sends are
  not trusted; an archive or a compressed file is refused and never opened.
- **The name a client gave the file is not read, stored, logged or shown.** A report tells a
  file by when it was uploaded, its format and its size.
- The file is copied as a stream to the disk `uploads` (`UPLOAD_ROOT`, by default
  `storage/app/uploads`: outside the web root, private, served by no route), under
  `<workspace id>/<40 random hex characters>`.
- The import keeps a fingerprint of the file, in the column `file_hash`:
  `HMAC-SHA-256(workspace key, "file:<source id>:<names or row>:" + SHA-256 of the file)`, with
  the workspace key of the dedup keys below. The third part says whether the first row was said
  to hold column names (always `names` for JSON, which has no such row): the same bytes read the
  other way are another file. The same file in two sources, or two workspaces, gives
  fingerprints that share nothing.
- The same file sent to the same source again, with the same word about its first row, is
  answered with the earlier import and adds nothing, unless that import failed. Sent with the
  other word, it is a new import. If the earlier one was never started it was a mistake being
  corrected: it is deleted in the same transaction, with its file, so nothing of the column
  names its preview showed is kept (`import.replaced` in the audit log). One that was started
  stays beside the new one.
- A file is looked at before it is kept: its columns and its first `IMPORT_PREVIEW_ROWS`
  records. A refusal is a 422 with `errors.file` and a `reason` code: `not_text`, `no_columns`,
  `too_many_columns`, `column_name_invalid`, `delimiter_unclear`, `invalid_json`.
- The delimiter of a CSV file is taken from its first ten records, not from the first alone,
  whose comment may hold a comma. A candidate must split the first record into more than one
  cell; the one that splits the most of those records into that same number wins, and between
  two that do equally well, the one that gives more cells. Two that cannot be told apart refuse
  the file (`delimiter_unclear`). A file of one column is read with a comma.
- The web process and the queue worker must see the same upload disk: mount one volume into both.

**What the application's limits do not reach.** A proxy in front may write a request body to
disk before it hands it on, and PHP writes an upload to its temporary folder before the
application runs: both happen before the token is checked and before the upload limit counts.
The deployment bounds them: the proxy's body limit, and PHP's `upload_max_filesize` (21M) and
`post_max_size` (22M) in `docker/php.ini`, which sit just above the default of
`IMPORT_MAX_FILE_BYTES` and must be raised with it. The application applies its own limit to the
upload, and again every time it opens the private file. Those temporary copies are the proxy's
and PHP's to remove; the clean-up below does not see them.

**The preview** (`GET .../imports/{import}/preview`) gives the columns, and for the first records
the kind of each cell (`empty`, `text`, `number`, `boolean`, `date`). A text cell also has a rough
length (`up_to_10`, `up_to_100`, `up_to_1000`, `longer`); a kind with few possible values has
none, since an exact length could give the value away. It reads at most `IMPORT_PREVIEW_ROWS`
records, usable or not, and says how many (`records_read`).

**The job** (`App\Jobs\ImportFileJob`, a workspace job; its payload is the workspace id and the
import id) reads the file as a stream and writes one `import_rows` row per row of the file:

- A line is read within `IMPORT_MAX_LINE_BYTES`; a longer one is read past and is a bad row
  (`line_too_long`). Text must be strict UTF-8 without NUL bytes (`invalid_encoding`). A quoted
  CSV field may hold delimiters, doubled quotes and newlines; a leading byte-order mark is
  ignored; a cell is plain text whatever it starts with, so nothing is ever evaluated.
- A CSV record whose quoted field crosses a line that is too long, or grows past the limit, is
  one bad row. The quotes of a line that is read past are still counted, so the reader knows
  where the record ends and none of its pieces is taken for a row.
- A JSON object is bounded in depth (`IMPORT_JSON_MAX_DEPTH`) and in keys, counted at every level
  (`IMPORT_MAX_KEYS`). Two properties that come to one column name (`"a.b"` beside `"a": {"b"}`)
  make the row a bad row (`duplicate_column`).
- A JSON array is read element by element and never decoded whole, and it is read strictly. An
  element ends where its value ends, and only a comma or the closing bracket may follow it: a
  comma missing between two elements, an element left out, a comma before the closing bracket,
  anything after it, or an end before it fails the import with `invalid_json`. Two elements are
  never read as one. An empty array is an import with no rows, like a CSV file
  that has only its header.
- The line number is the line a CSV record starts on (the header, when there is one, is line
  1), the line of a JSON object, or the place of an element in a JSON array, from 1.
- A row is `pending` (new, waiting for masking), `duplicate` or `quarantined` with a reason code.
- Rows are written in batches of `IMPORT_BATCH_ROWS`, one transaction each, together with the
  import's counts, which are counted from the rows, and the place in the file to go on from.
- **Resuming.** With each batch the import stores the byte offset after its last record
  (`resume_offset`, with the lines or records read by then in `resume_line`). A later run seeks
  there and reads on: nothing before it is read again, so the time a run needs does not grow
  with what earlier runs did. A run reads that place and the highest line written together, in
  the transaction that claims the import, under its lock. Each batch first takes the locks and
  checks that both are still what this run started the batch from; if not, another attempt has
  moved the import on, and this one ends quietly, without writing and without a failed attempt. So a crashed run is taken up where it stopped, and a second worker
  on the same import stops at its first batch. The unique key on import and line stands behind that.
- One run works for `IMPORT_JOB_SECONDS` and then queues the next; the worker ends a run after
  `IMPORT_JOB_TIMEOUT`. The job is tried three times; then the import is `failed` with
  `job_failed`.
- **The imports of one source are read one at a time, in the order they were started**
  (`queued_at`, then id). A job whose import is not the next of its source leaves it queued and
  ends, whichever job reaches a worker first. When an import leaves the queue, well or badly,
  it wakes the one that was started next, in the same transaction: a job is queued for it, and
  its hours begin.
- **A row is a duplicate only of a row that can still become a comment**: its key is on a stored
  comment, or on a pending or stored row of an import that did not fail. Because imports of a
  source take turns, no import that could still fail holds such a row, so a row is never called
  a copy of one that is then lost. The rows of a failed import count for nothing.
- **The failure threshold is a share of the whole file.** At the end of the file the import
  fails with `too_many_bad_rows` when more than `IMPORT_FAILURE_SHARE` of its rows are bad.
  Before the end it stops only once the bad rows alone are more than that share of
  `IMPORT_MAX_ROWS`: no number of good rows a file may still hold could then bring the share
  back down. The comparison is made in whole numbers, the share taken to a millionth, so a file
  exactly at the threshold passes. More rows than `IMPORT_MAX_ROWS` fail it too
  (`too_many_rows`).
- Status: `uploaded`, `queued`, `running`, `parsed` (every row written, some pending),
  `finished`, `failed`. `report` is `{"reason": <code>}` for a failed import.

**Locks.** The worker, the clean-up and the deletion of a source take their locks in the order
the requests do: the workspace row, then the source, then the import (`ImportLifecycle::lock`).
A worker that locked the source first would hold a row a deletion needs while its own insert
waits for the workspace row the deletion holds. `tests/Concurrency/ImportLockOrderTest.php`
holds the workspace row on a second connection and shows the worker waiting with nothing in hand.

**The dedup key** is `HMAC-SHA-256(key, message)` in hex. The key is the workspace key,
`HMAC-SHA-256(IMPORT_DEDUP_KEY, "workspace:<workspace id>")`. The message is the JSON of a list:

- with an external id: `["v1", workspace id, source id, "id", external id]`;
- without one:
  `["v1", workspace id, source id, "row", text, date, rating, language, labels, place]`, where
  the date is UTC as `2026-03-01T00:00:00Z` or null, the labels are an object of label column to
  value, sorted by column (an empty list when there is none), and the place says how many rows
  exactly like this one the file has had so far, counting this one. It is part of the key of
  every row without an external id, dated or not: three identical answers get three keys, and
  the same rows in a later file get the same three.

Values are trimmed. A label or external id that looks personal, or is free text, is dropped
before the key is made. A run that goes on in the middle of a file finds the place of a row by
asking the rows already written which of its possible keys exist, doubling and then halving, a
few questions for a whole batch. Changing `IMPORT_DEDUP_KEY` makes every row and every file look
new.

**No comment text is stored by this stage**: not in a table, a queue payload, a log, an exception,
the audit log, a cache or the failure record. The text is in the uploaded file only, and rows stay
`pending` for the masking stage. That stage calls two things:

- `App\Imports\ImportFile::rows($import, [line numbers])` gives the mapped fields of those lines
  (`App\Imports\MappedRow`: text, external id, date, rating, language, labels), read from the
  upload after its size and fingerprint were checked, in one pass over the file; ask for a
  batch. It throws `UploadUnavailable` when the upload is gone or changed. A `MappedRow` cannot
  be serialised.
- `App\Imports\ImportLifecycle::finishWhenMasked($importId)`, after it has set rows to `stored`
  or `quarantined`: once no row is pending the import is `finished` and its upload deleted.

**How long an upload is kept.**

- **Until the masking stage exists, a parsed import keeps its upload.** Its pending rows are read
  from the file by line number, and nothing in this change takes them out of `pending`. That is
  the design: the upload goes when the import is finished. An import with no new row is finished,
  and its upload deleted, as soon as it is read.
- The upload of a failed import is deleted within `IMPORT_FAILED_UPLOAD_HOURS` of the failure.
- An import that has stayed `uploaded` or `running` with no step forward for that many hours
  fails (`not_started` for one that never got its columns, `stalled` otherwise) and its upload
  is deleted at once. **Waiting is not stalling**: a queued import counts only once it is the
  next of its source, and its hours are counted from the moment it became that. So a stalled
  import is dealt with before the ones that wait for it, whatever the order the sweep meets
  them in, and the one it wakes starts its hours afresh.
- A file on the disk that no import names is deleted once it is an hour old.

`php artisan imports:clean-uploads` does this. Each file is dealt with on its own: one that is
gone by the time it is read is passed over, and one that cannot be dealt with is reported and
counted while the walk goes on, in that workspace and the others; the command then ends with a
failure status and the next run tries again. It is on the schedule every 10 minutes, and an
upload is due 10 minutes before its hours are over, so the sweep that deletes it is never later
than the hours say: run `php artisan schedule:run` every minute, or `php artisan schedule:work`,
in one container that has the upload volume. Without the scheduler nothing is swept.

**Deleting a source** is for an owner. It goes through `App\Imports\SourceDeletion`, which names
every table that points at a source. `tests/Feature/SourceTest.php` reads the catalogue, so a
table added later with such a reference fails until it is named there, and what hangs from those
tables must go with them by a cascading foreign key.

**The audit log** gets `source.created`, `source.updated`, `source.deleted`, `import.created`,
`import.replaced`, `import.started`, `import.parsed`, `import.finished` and `import.failed`, with the id of the
source or import and of the person, if one acted.

**Known limits.** A stray quote in an unquoted CSV cell joins the row to the ones after it until
a second quote, as one bad row. A JSON object that repeats a key keeps the last value, as the
decoder does. The log of the database server is outside what the application's tests read; what
they show is that a refused name or mapping never reaches the database in a statement.

## Queue and console

- The queue is the database driver on the application's own connection, so a job dispatched
  inside a transaction is queued only if that transaction commits.
- A job that touches workspace rows extends `App\Jobs\WorkspaceJob` and is given the workspace id
  (or null). The id is copied to the top of the payload as `workspaceId`: an id, never text. The
  worker sets the context and the session setting from it before the job is rebuilt or runs any
  query, and clears both after the job, also when it fails. A workspace job carries ids, not
  serialised models: a model is restored before the job's workspace is set, and would not be found.
- A job without a workspace id, and any job that does not extend that class, runs with no
  workspace and reads no rows. A job never inherits the workspace of the code that dispatched
  it, nor of the job before.
- A job can only be dispatched for the workspace that is set, or for none. The question is asked
  at the moment `dispatch` is called, on every queue: dispatching for another workspace, or for
  one while none is set, throws there, before anything is queued. A job that waits for its
  transaction to commit (`afterCommit`) was judged when it was dispatched, and is sent at the
  commit whatever workspace is set by then. Enter the workspace with `WorkspaceContext::run()`
  and dispatch inside it, as a statement (a pending dispatch that is returned out of `run()` is
  sent after the workspace was left, and refused). The question is asked on every call, also for
  a job object that was dispatched before.
- A chain is judged whole when it is dispatched: every member is for the workspace that is set,
  or every member is for none. Otherwise nothing is queued, so a head never runs before a tail
  that would be refused.
- A workspace job that is run at once (`dispatchNow`, `dispatchSync`) goes through the
  synchronous queue: it runs in its own workspace, or in none, and the caller's comes back after.
- A job cleans up after a final failure in `whenFailed()`. The framework's `failed()` hook is
  final in `WorkspaceJob`: it sets the job's own workspace (or none) itself, so the hook is in
  the right workspace on a worker, on the synchronous queue, and when the job is failed before
  it ever started; the caller's workspace comes back after it.
- A transaction that a job, or its failure hook, left open is rolled back before the workspace
  is cleared, before the failure is recorded and before the queue writes to its own table. The
  database queue does this itself whenever it takes a job off its table or puts one back, so it
  also holds where no job code runs again: a job on its last attempt that times out inside a
  transaction is taken off the queue and recorded, not left for its reservation to expire. A job
  that deletes or releases itself inside its own `handle()` is left alone: the queue's statement
  joins the job's transaction, as the framework has it.
- A job that fails for good leaves a row in `failed_jobs`: its class, its workspace id, the
  attempt count, the class of the exception and the time. The row is written in a transaction of
  its own, so a row that cannot be written does not cost the caller its transaction. A record
  written inside a transaction of the caller goes with that transaction: rolled back, it is gone.
- An exception that comes out of a job, or out of its failure hook, is logged as two class names, the job's and the
  exception's, and nothing else: not its message, not a statement, not a statement's values.
  Any of them can hold what a customer wrote. A job's name is its class name; a job cannot
  give itself another.
- A console command that touches workspace rows extends `App\Console\WorkspaceCommand`, which
  adds `--workspace=<id>`, refuses anything but an existing workspace id and runs the command
  inside it. Any other command runs with no workspace and reads no rows.
- `php artisan workspace:probe --workspace=<id>` counts the members the command can read and
  queues a job that logs what the worker can read, through the model and with bare SQL. With
  `--without-context` the job carries no workspace and must log zero for both. The check uses it.

The worker is the production image with another command:

```
docker run --env-file <settings> --stop-timeout 90 <image> php artisan queue:work --tries=3
```

- It needs the same settings as the web process (`APP_KEY`, `DB_*`, `LOG_*`, `QUEUE_*`,
  `IMPORT_*`), the same upload volume, and never `MIGRATE_ON_START` or `DB_MIGRATION_*`.
- **Stop grace period.** A worker that is told to stop finishes its job first, and a job may run
  for 60 seconds (the worker's `--timeout`). Docker waits 10 seconds by default before it kills
  the container, which would cut a job off; `--stop-timeout 90` (`stop_grace_period` in Compose)
  gives the job its time. Keep it above the timeout if you raise that.
- **Health.** It listens on no port; `/healthz` and `/readyz` belong to the web process. Every
  turn of the worker's loop touches `QUEUE_HEARTBEAT_FILE`, and the image's health check fails
  once that file is older than `QUEUE_HEARTBEAT_MAX_AGE` seconds, so a worker that hangs or is
  stopped turns unhealthy. The loop does not turn during a job: keep the age above the timeout.
  A file dated in the future (the clock was set back) counts as stale, and the entrypoint
  removes a file left by an earlier worker before a new one starts.
- **Output.** The worker prints one fixed line per job: time, class, duration, outcome. It
  refuses to start with `--json`, the one form of its output that carries exception text.
- Restart it after a deploy: it keeps the code it started with.

## Configuration

Everything comes from the environment. No value below is a real one.

| Variable | Default | Meaning |
| --- | --- | --- |
| `APP_KEY` | none | Required; `php artisan key:generate --show` prints one |
| `APP_ENV`, `APP_DEBUG`, `APP_URL` | `production`, `false`, `http://localhost` | The application refuses to start with `APP_DEBUG=true` in production |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_SSLMODE` | `127.0.0.1`, `5432`, `feedback`, `prefer` | PostgreSQL |
| `DB_USERNAME`, `DB_PASSWORD` | `feedback`, empty | The application role: the web process, the worker and the console commands. It must not own the tables |
| `DB_MIGRATION_USERNAME`, `DB_MIGRATION_PASSWORD` | `feedback_owner`, empty | The owning role, for `php artisan migrate --database=migration` only |
| `QUEUE_CONNECTION` | `database` | `sync` runs a job at once, in the process that dispatched it |
| `QUEUE_NAME`, `QUEUE_RETRY_AFTER` | `default`, `90` | The queue a job goes to, and the seconds after which a job that was taken but not finished is offered again |
| `QUEUE_HEARTBEAT_FILE`, `QUEUE_HEARTBEAT_MAX_AGE` | `/tmp/feedback-worker-heartbeat`, `120` | The file the worker's loop touches, and the age in seconds past which the health check calls the worker unhealthy |
| `LOG_CHANNEL`, `LOG_LEVEL` | `stderr`, `info` | Every channel redacts passwords, tokens and invitation secrets; an unknown channel stops the start |
| `CACHE_STORE` | `database` | The framework's cache. Rate limits are not counted there: see below the table |
| `TRUSTED_PROXIES` | empty | Addresses of the front proxy, comma separated; with none, forwarded headers are ignored |
| `CORS_ALLOWED_ORIGINS` | empty | Origins a browser may call the API from; with none, same origin only |
| `REGISTRATION_OPEN` | `false` | See "How people join" |
| `LIMIT_AUTH_PER_EMAIL_AND_ADDRESS` | `5` | Sign-in and register, per minute, per email and client address |
| `LIMIT_AUTH_PER_ADDRESS` | `30` | The same routes, per minute, per client address |
| `LIMIT_AUTH_PER_EMAIL` | `20` | The same routes, per minute, per email from any address; someone who keeps it full keeps that person from signing in |
| `LIMIT_API_FAILED_AUTH_PER_ADDRESS` | `60` | Requests per minute with a missing or bad token from one address; a valid token is never counted or blocked |
| `LIMIT_API_PER_TOKEN` | `120` | API requests per minute for one token |
| `LIMIT_API_PER_USER` | `300` | API requests per minute for one person |
| `TOKEN_SIGN_IN_TTL_MINUTES` | `43200` | Life of a token from sign-in or register (30 days) |
| `INVITATION_TTL_MINUTES` | `10080` | Life of an invitation (7 days) |
| `LIST_DEFAULT_PAGE_SIZE`, `LIST_MAX_PAGE_SIZE` | `50`, `200` | Rows per page of a list |
| `IMPORT_DEDUP_KEY` | none | Required for uploads: at least 32 bytes of random text, kept secret and never changed. The dedup keys of rows and the fingerprints of files are made with it. Without it an upload answers 503 |
| `UPLOAD_ROOT` | `storage/app/uploads` | The folder of the private upload disk; one volume for the web process and the worker |
| `IMPORT_MAX_FILE_BYTES` | `20971520` | Largest file of one upload (20 MiB). PHP's ceilings in `docker/php.ini` sit just above it and are raised with it |
| `IMPORT_MAX_ROWS` | `100000` | Most rows of one file |
| `IMPORT_MAX_LINE_BYTES` | `1048576` | Longest line, CSV record or JSON object |
| `IMPORT_MAX_TEXT_CHARS` | `20000` | Longest comment text, in characters |
| `IMPORT_MAX_KEYS` | `200` | Most columns of a CSV file, or keys of one JSON object |
| `IMPORT_JSON_MAX_DEPTH` | `8` | Deepest nesting of one JSON object |
| `IMPORT_BATCH_ROWS` | `500` | Rows written in one transaction |
| `IMPORT_FAILURE_SHARE` | `0.5` | The share of bad rows above which an import fails |
| `IMPORT_JOB_SECONDS`, `IMPORT_JOB_TIMEOUT` | `40`, `55` | How long one run of the import job works before it queues the next, and when the worker ends it. Keep the second below `QUEUE_RETRY_AFTER` |
| `IMPORT_PREVIEW_ROWS` | `20` | Records the preview reads, and an upload is looked at before it is kept |
| `IMPORT_FAILED_UPLOAD_HOURS` | `24` | The upload of a failed import is deleted within this many hours of the failure; an import never started, or with no step forward for as long, fails and loses its upload |
| `LIMIT_UPLOADS_PER_USER` | `10` | File uploads per minute for one person, on top of the API's limits |
| `RETRIEVAL_TIMEOUT_MS` | `5000` | The time budget of one search; a search over it answers 503 and writes no record |
| `RETRIEVAL_QUERY_DIGEST`, `RETRIEVAL_QUERY_DIGEST_KEY` | `false`, none | With the digest on, each search record keeps an HMAC-SHA-256 of the words, keyed with the secret (at least 32 bytes), so equal searches can be told apart without reading them; with it on and no key, every search is refused |
| `MIGRATE_ON_START` | `0` | `1` on one container or a one-off run: it runs the migrations at start, as the owning role |

A request over a limit answers 429, with `Retry-After` except where a hidden sign-in limit refused it
(see below). Passwords are 12 characters or more and at
most 72 bytes, the length bcrypt reads.

**How limits are counted.** Every limit (sign-in, per token, per person, uploads, bad tokens per
address) is counted in the `rate_limits` table of the application's database, one row per key,
whatever `CACHE_STORE` says, always on the write connection. A request reserves a slot of its
limits before its handler runs: in one short transaction the counters are locked in a fixed
order, the database's clock is read once, and the request is added to every counter only if
every one has room; otherwise nothing is added and the answer is 429. So requests that arrive
together, in any number of PHP processes, let exactly the limit through, and a refused
reservation charges none of its counters. A database error part-way rolls back the reservation in
progress, so that reservation charges nothing either. The
API's token and person limits are reserved together (an upload refused by them never reaches the upload limit).
Sign-in and register first take a slot of the address limit on its own (an address at its limit
is refused before any counter of an email is made or touched), then the email-and-address and
email limits together; every credential check let through counts, a wrong password too. The
address's slot is committed on its own before the email stage, so a sign-in that passed the
address limit keeps that charge when an email limit then refuses it or the email reservation fails
with a database error; refusals for one email still use up the address's budget for everyone
behind it. So one
address adds at most its own budget to an email's count, while guesses spread over many
addresses still share the email's limit. A window starts with a key's first admitted request and
lasts a minute by the database's clock, to the microsecond; the first request after it starts
the next one. On a 429, `X-RateLimit-Reset` is the latest end of the counters that stay full,
and `Retry-After` the seconds from the moment the answer is written to that end, both by the
database's clock; `X-RateLimit-Remaining` on a served request is what it left of the tightest
limit. A refused bad token gets both headers too. Sign-in answers show the address limit's
numbers only, never those of an email's counters. A refusal by the email limits is still a 429
with the address limit's `X-RateLimit-Limit` and `X-RateLimit-Remaining`, but without
`Retry-After` and `X-RateLimit-Reset`: the only true time is the email counter's, which stays
hidden, and the address's would invite a retry that is refused again. So such a 429 tells a
client that the email has had many attempts lately, from anywhere, and not when that ends;
changing that would change the public answer. Keys are stored as an HMAC
under `APP_KEY`, not in clear (a new key starts every count again); the app does not serve, and
`/readyz` answers 503, while `APP_KEY` is empty or not a valid key. The table holds nothing of a
workspace and has no policy. The scheduler deletes the rows of windows that have ended every ten
minutes (`rate-limits:prune`), leaving a row a request holds at that moment for the next sweep.

## Security notes

- Sign-in does the same work for an unknown address and a wrong password: one hash check, against
  a placeholder hash when there is no account. When the hashing cost is changed, each stored hash
  is brought to the new cost the next time its person signs in. Until then a wrong password for
  that account is checked at the old cost and an unknown address at the new one, so their timing
  can differ for accounts that have not signed in since the change.
- The application refuses to start with `APP_DEBUG=true` in production, or with a log channel
  that is unknown, cannot be built (a bad `LOG_LEVEL`, say) or stacks itself. If a cached
  configuration holds such a setting, `php artisan` stops the same way, so it cannot clear the
  cache: delete `bootstrap/cache/config.php` by hand, correct the setting, and start again. A new
  container builds its caches at start, so there the fix is the setting alone.
- An exception is reduced to its class, a message without statement values or secrets, and file
  and line numbers before any logger receives it.
- **What row-level security is for here, and what it is not.** It is the second layer against a
  mistake in the application's own scoping: a query that forgets its workspace, a job that runs
  without one. It is not a boundary against someone who can run SQL as the application role.
  That role can write the session setting and so choose the workspace, and it reads every row of
  `users`. It can call the lookup functions, and `app_memberships_of` answers for any person id
  it is given. It can read and write the queue table, and a worker runs what a payload names, in
  the workspace the payload names. Keeping SQL out of that role's hands (no injection, no shared
  credentials) is the first layer's job and the deployment's.
- Some things about another workspace show through even with the policies in place. A unique
  constraint or a foreign key can reveal that a value exists elsewhere: a token prefix already in
  use, a person who is still a member somewhere. Table statistics are counted over the whole
  table.
- The lookup functions compare the hash of a token or an invitation secret in the database, and
  the application compares it once more in constant time. What the database compares is a
  SHA-256 of a random secret, not the secret.

## Checks

`bash scripts/check.sh` from the repository root runs them all. The host needs bash, git, Python
3.10 or newer and docker; PHP and Composer are not needed, they run in containers.

The image needs the retrieval package beside the app: the `Dockerfile` takes it from a second,
named build context, `retrieval`. Build from the repository root with
`docker build --build-context retrieval=packages/retrieval app`; `compose.yaml` and
`compose.dev.yaml` give it as `additional_contexts`. Composer copies the package into `vendor`,
so the production image holds nothing outside `/srv/app`. The development stack also mounts
`packages/retrieval` read-only where the path repository looks for it, so `composer install` in
its container picks up a change to the package.

The app's part is `scripts/check_app.sh`. It builds the `check` target of the `Dockerfile` and
runs `composer validate`, `composer audit`, Pint, PHPStan with Larastan, and the Pest suite against
a throwaway PostgreSQL, in which it first makes the two roles from `database/roles.sql`: the tests
migrate as the owning role and run as the application role. It then builds the production image
and boots it against that PostgreSQL. As the web process: the migrations run as the owning role,
the configuration and routes are cached, `/healthz` and `/readyz` must answer 200 as the
application role, and the owning role's password must be in neither the cached configuration nor
the server's environment. As a queue worker: two `workspace:probe` jobs are queued, and the
worker must run the one with a workspace inside it and the one without reading no rows, empty the
queue, and pass the image's health check. Everything it created is removed; anything left is
reported and fails the run.

The tests drop every table, so they refuse to run unless the database is named `*_test`.
`migrate:fresh` drops tables but not functions, and the retrieval package refuses to take over a
function of its name, so the tests drop its `retrieval_searches_refuse_update()` first; do the
same before running `migrate:fresh` by hand on a development database. They
write through the default connection, through `migration` (which drops and rebuilds the tables)
and through their own copy of it, and each can be pointed elsewhere by its own settings; so the
server behind each is asked, and the suite refuses to start unless all name the one database. In
a test database only, a policy on `workspaces` lets the tests list the workspace ids while a
test-only setting is on, so a test can look for rows in every workspace. A
skipped, incomplete or risky test, or a warning, fails the run. To run them outside the check,
the database needs the two roles and the extension, and the environment `DB_USERNAME`,
`DB_PASSWORD`, `DB_MIGRATION_USERNAME` and `DB_MIGRATION_PASSWORD`; `phpunit.xml` has the names
the check uses. One test also needs a third role, named by `DB_DEFAULTED_USERNAME`: a member of
the application role, with the same password, whose own default sets `app.workspace_id` (only a
superuser can give a role that default; `scripts/check_app.sh` shows the two statements).

The default target of the `Dockerfile` is the production image: php-fpm on port 9000 for a front
proxy that speaks FastCGI, or the queue worker when started with `php artisan queue:work`. Its
entrypoint builds the framework caches and runs the migrations only where `MIGRATE_ON_START=1`;
set it on one container or a one-off run, never on every replica and never on a worker.
