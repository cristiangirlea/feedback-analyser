# app

The Laravel API of the feedback analyser. This slice is its base: accounts, workspaces with
memberships, a role per person per workspace, invitations, API tokens bound to one workspace, and
rate limits. The queue jobs, the tool layer and the MCP server come later.

Laravel 13 on PHP 8.4, PostgreSQL only (also in tests). JSON only; there are no pages.

## Endpoints

Health, outside the API prefix and never rate limited:

| Route | Answers |
| --- | --- |
| `GET /healthz` | 200 while the process runs |
| `GET /readyz` | 200 when the database answers, 503 otherwise |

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

- A workspace always keeps one owner: removing or demoting the last one answers 409.
- Lists are paged: `per_page` (default 50, at most 200) and `cursor`; the answer carries
  `meta.next_cursor`. Rows come in the order of a stable key.
- Passwords, secrets and every other field are read from the request body, never the query string.
- An error is `{"message": ...}` and nothing more, whatever `APP_DEBUG` says.
- Two writes that collide in the database answer 503 with `Retry-After`; the client sends the
  request again.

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
- The token decides the workspace. `App\Support\WorkspaceContext` holds it for the request; it is
  the single place the query scope reads and the place a database session setting will hook into.
- Every model with a `workspace_id` uses `BelongsToWorkspace`. With no workspace set its queries
  match no rows, in a request, a queue job and a console command alike. A job or command sets one
  with `WorkspaceContext::run($workspaceId, ...)`.
- Writes are guarded the same way: a row can only be created, changed, deleted or restored inside
  its own workspace, its `workspace_id` never changes, and inserting in bulk through the model is
  refused.
- Four lookups run outside the scope, each by name. `ApiToken::findByPrefix` and
  `Invitation::findByPrefix` find a row by its secret, which is what names the workspace; the
  invitation is then read again inside that workspace, under a lock, by `Invitations::lockPending`.
  `ApiToken::lockBearer` re-reads the request's own token by id. `Membership::acrossWorkspacesFor`
  reads one person's own memberships, which `/me` and `/workspaces` list so that a person can
  switch workspace.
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
  exceptions. The reason: until the database enforces isolation itself (row-level security, the
  next piece of work), the model layer is the only guard, and those paths go round it.
- Another workspace's id answers 404, never 403.
- `tests/Feature/IsolationSweepTest.php` takes the route list from the router. A new route needs an
  entry there and in `tests/Feature/RoleMatrixTest.php`, or both tests fail.

## Configuration

Everything comes from the environment. No value below is a real one.

| Variable | Default | Meaning |
| --- | --- | --- |
| `APP_KEY` | none | Required; `php artisan key:generate --show` prints one |
| `APP_ENV`, `APP_DEBUG`, `APP_URL` | `production`, `false`, `http://localhost` | The application refuses to start with `APP_DEBUG=true` in production |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `DB_SSLMODE` | `127.0.0.1`, `5432`, `feedback`, `feedback`, empty, `prefer` | PostgreSQL |
| `LOG_CHANNEL`, `LOG_LEVEL` | `stderr`, `info` | Every channel redacts passwords, tokens and invitation secrets; an unknown channel stops the start |
| `CACHE_STORE` | `database` | Where rate limits are counted |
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
| `MIGRATE_ON_START` | `0` | `1` on one container or a one-off run: it runs the migrations at start |

A request over a limit answers 429 with `Retry-After`. Passwords are 12 characters or more and at
most 72 bytes, the length bcrypt reads.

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

## Checks

`bash scripts/check.sh` from the repository root runs them all. The host needs bash, git, Python
3.10 or newer and docker; PHP and Composer are not needed, they run in containers.

The app's part is `scripts/check_app.sh`. It builds the `check` target of the `Dockerfile` and
runs `composer validate`, `composer audit`, Pint, PHPStan with Larastan, and the Pest suite against
a throwaway PostgreSQL. It then builds the production image and boots it once against that
PostgreSQL: the migrations run, the configuration and routes are cached, and `/healthz` and
`/readyz` must answer 200. Everything it created is removed; anything left is reported and fails
the run.

The tests drop every table, so they refuse to run unless the database name ends in `_test`. A
skipped, incomplete or risky test, or a warning, fails the run.

The default target of the `Dockerfile` is the production image: php-fpm on port 9000 for a front
proxy that speaks FastCGI. Its entrypoint builds the framework caches and runs the migrations
only where `MIGRATE_ON_START=1`; set it on one container or a one-off run, never on every replica.
