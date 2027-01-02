# app

The Laravel API of the feedback analyser. What exists: accounts, workspaces with memberships, a
role per person per workspace, invitations, API tokens bound to one workspace, rate limits, the
tables of the design's data model, row-level security in the database as the second layer of
workspace isolation, a queue worker that runs every job in its own workspace, the first two
stages of the pipeline: sources, uploads of CSV and JSON files, the import job (see "Imports"),
and masking through the bridge, which stores the comments (see "Masking"), and the comment
browser: stored comments listed by a filter, counted by the same filter, and searched through the
retrieval package (see "Comments"), embedding, sentiment (see "Sentiment"), and the grouping of
segments into themes through the analyst, their names and a person's edits (see "Themes"), weekly trends
and alerts (see "Trends"), investigation tools and a read-only MCP server.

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
| `POST /mcp` | viewer | MCP handshake, tool list and read-only calls in the token workspace |
| `POST /logout` | member | Revokes the token used |
| `GET /me` | member | The person, the token's workspace, and their own workspaces with roles |
| `GET /workspaces` | member | The person's own workspaces with roles |
| `POST /workspaces` | member | Creates a workspace; the creator is its owner |
| `POST /invitations/accept` | member, or email and password | Joins the inviting workspace; works only for the invited address. With a token the answer is the workspace; with an email and password it is a token for it |
| `GET /workspaces/{workspace}` | viewer | Shows the workspace, trend settings and `retention_months` |
| `GET /workspaces/{workspace}/export` | owner | Downloads the workspace as a ZIP. Requires both token abilities |
| `PATCH /workspaces/{workspace}` | owner | Changes one or more of `name`, `trend_factor`, `trend_minimum` and `retention_months` |
| `GET /workspaces/{workspace}/retention/preview?months=12` | owner | Counts comments due at the next daily check without changing the setting |
| `DELETE /workspaces/{workspace}` | owner | Erases the current workspace. Send its exact `name` and your `password` in the JSON body |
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
| `POST /workspaces/{workspace}/sources/{source}/imports` | editor | Takes one file as multipart field `file`, and `has_header` (`0` when the first row of a CSV file is not column names). 201 with the import; 200 with the earlier import while its fingerprint still matches; 422 with a `reason` code for a file that cannot be read |
| `GET /workspaces/{workspace}/imports/{import}` | viewer | The report: when the file was uploaded, its format and size, status, a failure code if it failed, the counts read, new, duplicate and rejected, and `held`: the id of the hold, the line and reason code of the row masking holds the import for, since when, and `until`, when the import fails if nobody acts (see "Masking"). For an import that failed as `held_unresolved`, the line, reason and deadline with no id |
| `GET /workspaces/{workspace}/imports/{import}/preview` | editor | The columns, and for the first records the kind of each cell and a rough length of a text cell. Never a value, and never an exact length |
| `POST /workspaces/{workspace}/imports/{import}/start` | editor | Starts the import with `column_mapping`, or with the one saved on the source; 202. The mapping is saved on the source |
| `POST /workspaces/{workspace}/imports/{import}/skip` | editor | With `hold`, the id the report gave: quarantines the held row with its reason, marks it skipped, and masking goes on with the next rows. 409 with `reason` `import_not_held` when nothing holds the import, `hold_changed` when another hold does, and `held_unresolved` when the hold ran out (the import has then failed) |
| `POST /workspaces/{workspace}/imports/{import}/resume` | editor | With `hold`, as above: ends the hold and tries the held row again with a fresh count of retries. The same 409s |
| `GET /workspaces/{workspace}/imports/{import}/rows` | viewer | The rows behind a count as line, status, reason code and whether a person skipped it: `show` is `rejected` (the default), `read`, `new` or `duplicate`, and `reason` narrows it. `meta.total` comes from the same filter and the same statement as the list |
| `POST /workspaces/{workspace}/questions` | editor | Answer in the request and return the stored detail with 201, including a refusal |
| `GET /workspaces/{workspace}/questions` | viewer | Questions newest first with a cursor and total |
| `GET /workspaces/{workspace}/questions/{question}` | viewer | One question with its answer, evidence and counts |
| `PUT /workspaces/{workspace}/questions/{question}/feedback` | editor | Set or clear the feedback and return the detail |
| `GET /workspaces/{workspace}/comments` | viewer | The comments of a filter, with `meta.total` from the same filter; with `q`, the best matches of a keyword search inside it (see "Comments") |
| `GET /workspaces/{workspace}/comments/{comment}` | viewer | One comment: masked text, its spans, source, import, date, rating, language and labels |
| `GET /workspaces/{workspace}/alerts` | viewer | Alerts for open themes, newest week first. Set `status` for one theme status |
| `GET /workspaces/{workspace}/themes/{theme}/trend` | viewer | Weekly counts, shares, trends and alerts. Set `weeks` to 1 through 52, default 12 |
| `GET /workspaces/{workspace}/themes/board` | viewer | Open themes by mentions, with sentiment, trends and alerts |
| `GET /workspaces/{workspace}/themes` | viewer | Themes by id, optionally filtered by `status` |
| `GET /workspaces/{workspace}/themes/{theme}` | viewer | One theme with its masked exemplars and suggestions |
| `GET /workspaces/{workspace}/themes/{theme}/segments` | viewer | Members by id with `comment_id`, `masked_text` and `spans` |
| `GET /workspaces/{workspace}/themes/{theme}/split` | viewer | Groups with ids, counts and examples, and the theme version. Set `groups` to 2 through 5, default 2, or supply `suggestion_id` |
| `POST /workspaces/{workspace}/themes/{theme}/accept` | editor | Make a proposed theme active |
| `POST /workspaces/{workspace}/themes/{theme}/archive` | editor | Close a theme to new members |
| `POST /workspaces/{workspace}/themes/{theme}/rename` | editor | Mask and save `name` |
| `POST /workspaces/{workspace}/themes/{theme}/merge` | editor | Merge into `into`, with `into_version` |
| `POST /workspaces/{workspace}/themes/{theme}/move` | editor | Move `segments` into `into`, with `into_version` |
| `POST /workspaces/{workspace}/themes/{theme}/split` | editor | Make active themes from the selected `groups` of segment ids |
| `POST /workspaces/{workspace}/themes/{theme}/investigations` | editor | Start a run with an optional `alert_id`. Returns 201 |
| `GET /workspaces/{workspace}/investigations` | viewer | Newest first with an optional `status` and the number awaiting approval |
| `GET /workspaces/{workspace}/investigations/{investigation}` | viewer | Run and draft with evidence |
| `PATCH /workspaces/{workspace}/investigations/{investigation}/draft` | editor | Save changes against `revision` |
| `POST /workspaces/{workspace}/investigations/{investigation}/approve` | editor | Approve the stored `revision` |
| `POST /workspaces/{workspace}/investigations/{investigation}/reject` | editor | Reject the stored `revision` |
| `GET /workspaces/{workspace}/investigations/{investigation}/export` | viewer | Download a completed approval with `format=json` (default) or `format=markdown` |

- A workspace always keeps one owner: removing or demoting the last one answers 409.
- Lists are paged: `per_page` (default 50, at most 200) and `cursor`; the answer carries
  `meta.next_cursor`. Rows come in the order of a stable key.
- Writes take their fields from the request body. Keep passwords and secrets out of the query string.
- Refused theme edits and investigation requests return a `code`. Other errors use `message`,
  whatever `APP_DEBUG` says.
- Two writes that collide in the database answer 503 with `Retry-After`; the client sends the
  request again.

## Comment retention

Retention starts off for every workspace. Anyone in it can see the setting.
On `/workspaces/retention` an owner previews a period before confirming it.
Switching off takes one step. The API accepts a JSON integer from 1 to 120 for
`retention_months` or `null` to switch off. The preview takes a whole number of months
in the same range. Its `data` gives `months`, `count` and `before` as a UTC date.
The preview is for the next 01:15 UTC, today if that time is still ahead and tomorrow
otherwise. The page signs all three figures for the current session and workspace.
It sends them back as the optional object `retention_preview` alongside `retention_months`
on PATCH. The app checks them again under the workspace lock. A different count or
cut-off gives 409 and saves nothing. The page shows fresh figures for confirmation.
The count can still change between confirmation and deletion.

Age uses the comment date (`commented_at`), falling back to the time of storage
(`created_at`), both in UTC. The cut-off is midnight UTC on the day of the check minus the
chosen months, clamped to the last day of the target month. Only comments strictly
before it go. Batches and retries of the same check keep that day.
For example, one month before 31 March is 28 February or 29 February in a leap year.
A newly imported comment with an older date goes at the next daily check.

Deletion is permanent. Sources, import reports, line numbers and counts stay.
A stored row loses its deduplication key. A duplicate keeps its key so a parser can
still count identical rows when resuming. Only an actual expiry releases a finished
file's fingerprint. A duplicate of a refused or skipped row does not. If the import is
still in progress, it keeps its fingerprint until it finishes. Its upload still contains
the original text of every row, including rows whose comments have gone. The usual
upload clean-up applies on completion or failure. Pending rows and masking holds stay
as they are. Importing the same file can store a deleted row again. Its new import
owns it and the same age rule applies.

Answers and drafts keep their text and lose the affected quotes. A batch cancels a
live investigation, including one waiting for approval, if it read or cited a deleted
comment or saw theme text supported by it. The app cancels its pending draft, revokes
its tokens and removes its checkpoints. A read recorded only by source covers the
whole source. Older tools could also read the investigation's own theme without
recording it. If that theme loses a member or lists a source in the batch among its
departed sources, the app cancels an investigation with a source-only read, or one
past the queue with no reads recorded. A later read cannot fill a gap from before
the upgrade.

The app checks each keyword against the remaining members, trying the segments
that proved it last time first. It remembers the newest match. A batch clears the
model description and examples and replaces a model name with the surviving
keywords only if a keyword disappears, a segment sent for naming expires, or the
model text has no record of its inputs. A name typed by a person stays. An example
also disappears with its segment. Only when clearing the text does the batch remove
its source ids from the theme's departed sources. A later deletion can therefore
still find a theme whose words came from a member moved elsewhere.

A search can return a comment just before it goes. An answer checks again under
the workspace lock before storing a quote. As with source deletion, search records
(`retrieval_searches`) keep the original ids and scores, never the comments' text.
A cursor uses those ids for ordering. Each page and its total include only comments
still present and matching the filter, so a page can be short or empty.
Nightly backups keep copies until replaced.

The audit action `workspace.retention_updated` identifies the workspace and owner.
There are no fields for old and new values. Each deletion transaction records
`comments.expired` with subject type `comment_count` and the count in `subject_id`.
It has no user. After commit the log gives only the workspace id and count.

## API token abilities

Only an owner can create a named token. Send a `name` and, if needed, a future
`expires_at` to `POST /api/v1/workspaces/{workspace}/tokens`. The optional `abilities` list
accepts exactly these choices.

- `["read"]` is the default.
- `["read", "write"]` allows everything the person's current role permits. Either order works.

Any other value gives 422 on `abilities`. The reply shows `abilities` and the secret in
`data.token`. Save the secret then. The token list shows the abilities of each token,
including sign-in tokens, without the secret.

A read-only token can use the GET and HEAD routes the person's role allows, except
for the whole workspace export. It can still export an approved investigation. It can
also use `POST /mcp` to connect, list tools and call those that read. Every other POST, PUT, PATCH and DELETE
is refused. Asking a question, rating an answer, accepting an invitation, creating or
revoking a token and signing out all write. Use a separate session to revoke a read-only token.

A request counts towards the API limits even when refused. The app checks the workspace id
first. Any id other than the token's gives 404 without looking it up. A refused write then
gives 403 with `This token can only read.` before the app checks the body.

Named tokens issued before the upgrade keep the person's full role. So do sessions issued
at sign-in, registration, joining by password and switching workspace. A change of role
takes effect on the next request. It cannot turn a read-only token into one that writes.

## Comments

A comment is stored masked; its original text has no column, so no answer can hold it. Comments
are written by the masking stage (see "Masking").

**A comment** in an answer is `id`, `source_id`, `import_id` (the import whose row was stored as
this comment, or null), `masked_text`, `spans`, `commented_at` (UTC), `rating`, `language`,
`labels` (an object of label column to value, an object also when a column is named like a
number) and `created_at`. A span is `start`, `end` and
`label` only: its offsets are the span's masked pair (`masked_start`, `masked_end`), which count
Unicode code points of `masked_text`, the end excluded, so a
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
| `theme` | A theme id, including an archived theme, or `none` for at least one unassigned segment |
| `theme_sentiment` | With a theme id or `none`, `negative` when all labelled segments in that group are negative, or `mixed` when their labels disagree |
| `question`, `part` | Together, a question id and `cited` for comments with surviving quotes or `read` for comments the model saw |
| `q` | Search words, at most 1,000 characters of UTF-8 without a NUL, checked as sent before a cursor or a search reads them (see below) |

Each of these keys, `per_page` and `cursor` included, may be given once: a repeated key, a key
written as a list (`q[]`) or a value that is no UTF-8 answers 422 on that parameter, and any other
spelling of a label key 422 on `label`. Keys that are none of these are left alone. Apart from `q`
and the label names and values, a value loses its surrounding white space, and an empty one is no
filter. A value that cannot be read answers 422 naming the parameter, never repeating a column or a value
that was sent. A label column must be a name an import would read, and a label value text the
import would take (valid UTF-8 without a NUL); anything else is that 422, never a server error. An id of another workspace's source or import matches nothing.

A foreign or unknown question id matches nothing. The question and part can accompany the
other filters. Both appear in `meta.query` when applied. Search words with a question give
422 on `question`.

A foreign or unknown theme id matches nothing. A theme and search words together give 422 on
`theme`. A theme id adds `theme_ranges` to each listed comment, as pairs of `start` and `end`
in masked code points with the end excluded. All segments in the theme are marked, including
those without a label.

**A number and its list agree.** `App\Comments\CommentFilter::comments()` builds the one query, and
both the page and `meta.total` come from it, in the same statement (as for the rows of an
import); `tests/Feature/CommentTest.php` follows every page of each filter and compares.

**The answer says what it applied.** `meta.query` holds the filter as it was applied (`q`, the
words or null when there were none or only blanks, `theme`, `theme_sentiment`, `source`, `import`, `from`, `to`, `rating`,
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

**Search** in the comment list and investigation tools uses the retrieval package's keyword
mode (`citable/retrieval`, required from `../packages/retrieval` through a Composer path
repository). `App\Search\CommentCorpus` describes the view `comment_search` to it: the comments
with the import each came from as a column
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
  more, the search answers 422 on `label` naming that limit. When they leave none, or when no
  comment of the workspace has the language asked for, no search runs and none is recorded
  (`outcome` `no_match`, `id` null), so a typed language is kept only when it is stored already. The ranking version is
  `keyword-en-v1`. The page and `meta.total` come from one statement. `meta.search` gives the
  record's `id`, the `outcome` (`hits`, `empty_query`
  for words that are all stop words or too common, `no_match`, `below_floor`), the
  `ranking_version`, the `limit` and `limited` (true when the package returned as many as its
  limit, so more may exist);
- writes the package's search record (`retrieval_searches`) in the same call whenever a search
  runs, also when it finds nothing. The record keeps the scope and the ids found, never the words: a person's words are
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

## Ask

Send a JSON object with `question` and any of `source`, `import`, `from`, `to`, `rating`,
`language`, `theme`, `theme_sentiment` and `label` at the top level. These follow the comment
list rules. Use a list of `{"name":"channel","value":"post"}` pairs for `label`. The spelling
`labels` is also accepted on input. Send no `q`. The question must be non-blank text without
a NUL. The shortest of the masking limit, bridge input limit, embedding window and search
limit applies before any service call, by default 512 Unicode code points.

The list accepts `per_page` and `cursor`. Its `data` holds rows in descending id order, and
`meta` holds `total`, `per_page` and `next_cursor` (null on the last page). Each row has `id`,
`masked_question`, `outcome`, `feedback` and `created_at` (UTC). The outcomes are `answered`,
`nothing_found`, `below_threshold` and `no_claims`. All four are stored and return 201 on POST.
Send just `feedback` on PUT, with `"up"`, `"down"` or null. One rating belongs to the question
and any editor can replace it or take it back.

POST, GET by id and PUT return the same detail under `data`. It adds these fields to the row.

- `filters` holds the applied filter fields, including `label`, with no search words.
- `retrieval_mode` is the recorded mode. `claims` is a list of `text` and `citations` (numbers
  starting at 1). The `citations` list gives `number`, `comment_id`, `quote`, `date` (UTC),
  `rating`, `source_name` and `deleted`. A date or rating can be null. A deleted citation
  keeps its number and id, with `deleted` true. Its quote, date, rating and source name are null.
  Its `note` reads “comment deleted” for retention or “source deleted” for a deleted source. `lost_evidence`
  is true when the last quote has gone. A refusal has two empty lists and no lost evidence.
- `figures` has `cited`, `read` and `in_filters`, each with `count` and `query`. Append the
  query string to the comments address after `?`. An empty string lists all comments.
  A null query has no link and a zero count. The first two count distinct surviving comments
  quoted and sent in the successful prompt respectively. Skipping the writer gives zero read.
  The third applies the original filters to today's comments.
- `confidence` is null for a refusal or missing bands. For an answer the recorded threshold
  starts `low`. The two scores in `ask.bands` for that mode start `medium` and `high`,
  inclusive. Vector search and fused search with the rerank step have them. Fused search without
  it shows no confidence, because its measured bands did not hold.

A failure returns `code` alone. Usual authentication, pagination and server errors still apply.

| Status | Codes |
| --- | --- |
| 422 | `invalid_fields`, `invalid_question`, `question_too_long`, `question_unmaskable`, `filter_too_broad`, `invalid_feedback` |
| 409 | `no_embedding_model` |
| 503 | `ask_busy` (with `Retry-After: 5`), `masking_failed`, `embedding_failed`, `search_not_configured`, `search_failed`, `rerank_failed`, `answer_not_stored` and the six model codes below |

Missing and foreign questions give 404. The usual API limits apply. Before masking, Ask
takes non-blocking PostgreSQL advisory locks for the user and one of three places across the
installation. Each answer has a separate session for these locks alone. Closing it releases
both locks on success, failure or worker death. There is no transaction during service calls.
The recording transaction locks the workspace, memberships and bearer and checks access again.
The audit log records the user and question ids with `question.asked` or `question.feedback`.
Neither action includes text or a rating.

The default budgets in seconds are 55 for masking, 55 for embedding, 5 for search, 5 for
reranking, 120 for the writer including its retry and 30 for a storage statement. Each early
read of the model and the filter also gets the search's 5 seconds. Together that is under five
minutes in practice, and a caller should wait that long. PHP-FPM sets no limit of its own: the
line it logs for a request it ends holds the query string, which can be search words.

Every 503 except `ask_busy` leaves one log line with its code, and where there is one the
SQLSTATE or the name of the wrong setting. No line holds text from the request.

Call `app(Ask::class)->answer($question, $filter)` in the current workspace outside a
transaction. The optional `CommentFilter` takes the list filters except search words. Labels
and themes together can select up to 100 matching ids. Ask masks the question, embeds its
first window and returns the stored `Question`, including for a refusal.

In `questions.filters`, `label` is an empty list when no label filter was given. It is
`null` when a label filter was given but no comment matched the full filter. Otherwise
it holds the exact label names and values matched in a stored comment. A language
filter is recorded when a comment matched, otherwise as null. A single `unmatched_language`
flag distinguishes that case from an omitted language. Either discarded filter prevents a
wider link. When nothing matched, the search record names only the workspace.

`check_results` keeps the byte length of each checked claim in the joined answer, citation
numbers assigned before a quote can disappear, and the ids sent in the final prompt.
This preserves embedded line breaks, shared numbers and omissions on a shorter retry.
Earlier rows use the original writer's single lines, surviving quotes and retrieved ids.

The Laravel AI SDK calls `LLM_BASE_URL` with `LLM_API_KEY` and `LLM_MODEL` (default `default`).
The writer uses strict JSON, thinking off, temperature zero and 768 output tokens. The marked
message has 8,000 bytes. Short comments leave room for others. A long comment reaches the
model cut at its end, at a sentence or word boundary. Only HTTP 400 or 413 gets one more
attempt with 2,200 bytes within the same 120 seconds. A comment cut to nothing is
omitted. If none fit, the writer fails with `model_refused` before sending that request.

`ModelFailure` carries only `model_not_configured`, `model_unreachable`, `model_slow`,
`model_busy`, `model_refused` or `model_invalid_answer`. A failure stores no question.
A valid response that declines to answer stores a refusal. Deleting a source clears its
quotes and leaves the answer text. `citationDeleted($index)` and `lostEvidence()` read that
state from the quotes.

An unreadable or unmaskable question raises `InvalidQuery`. A masking service failure
raises `MaskingFailed`. Recording sets a local statement timeout of 30 seconds before
locking the workspace, independent of the search budget. If the lock wait times out,
`AnswerNotStored` reports that the answer could not be stored, without the question
or answer text.

Ask searches the same view through `AskCorpus`, which adds the vectors of one model. A fused
search uses the same keyword ranking; a vector search takes no words. Only vector and fused searches join `comment_vectors`, a read-only
view with the caller's rights. It exposes the workspace id, comment id, model id and each
comment window's vector from the workspace's current model.
The policies on `embeddings` and `workspaces` apply. Segment vectors never enter the view.
Deleting a comment, its source or its workspace removes its vectors by cascade.

For retrieval alone, call `app(AskSearch::class)->search($maskedQuestion, $scope, $vector)`.
The scope must name that workspace by its integer id. The caller supplies a `QueryVector`
with the values it computed and `AskCorpus::model($model)` for the registered model that
made them. The identity is the SHA-224 digest of the JSON list of name, revision and file hash.
Ask registers `vec-v1-` and `fuse-v1-` followed by that digest, once per model in the worker. A different
definition under either name is refused. A query from another model, or a workspace with no
current model, raises `InvalidVector`. Every Ask mode needs comparable vectors.

A search reads the current model first and then binds its id in the search statement, so it needs
no transaction or lock around the two. Call it with no transaction open, as one of the caller's
would stay open while the bridge reranks. When a
rebuild switches models in between, that one search has no vectors left. A vector search finds
nothing. A fused one finds comments by their words, but without reranking it has no similarity to
decide by, so Ask answers that it found none.
The nearest window gives the comment its cosine similarity. The floor is zero until measured.
`ASK_SEARCH` is `vector` by default, which finds no comment that has no vector yet. With `fused`,
such a comment can still match by words, and each of the two lists contributes up to 100 comments.
`ASK_RERANK` counts in a fused search only: on, the bridge scores up to 100 fused candidates; off,
fusion sets the final order. Ask keeps up to ten comments and records the ranking version and each
returned id once, with its scores and ranks. `RETRIEVAL_TIMEOUT_MS` limits the database work only;
the rerank has its own budget, `RETRIEVAL_RERANK_TIMEOUT_MS`. `ASK_RERANK` also takes `off` and `0`.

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

## Exporting a workspace

An owner can use `GET /api/v1/workspaces/{workspace}/export` or the link on the workspace
switch page. Use a sign-in session or a token with both abilities. Individual sentiment
scores and the ids of unassigned segments are absent from the paged reads. A read-only
token therefore gets 403, as do editors and viewers. Another workspace's id gives 404.

The reply is `application/zip`. Its name is `workspace-<id>-<YYYY-MM-DD>.zip`, dated in UTC.
The web server passes the body through as it arrives. Neither server makes a temporary file.
`README.txt` explains each field. The other files are UTF-8 JSON Lines. Each line is one
object. JSON keeps line breaks, numbers, nulls and lists of citations intact. A value
that looks like a formula stays a string. Open the files as text.

| File | Contents |
| --- | --- |
| `workspace.jsonl` | The workspace's id, name, alert settings and retention |
| `sources.jsonl` | Source id, name and creation time |
| `comments.jsonl` | Masked comment with its source and first import ids, masked spans, dates, rating, language, labels and current sentiment |
| `segments.jsonl` | Segment id, comment id, ordinal, offsets, sentiment and theme id, null when unassigned |
| `themes.jsonl` | Theme id, name, description, status, type of author, version, merge destination and weighted keywords |
| `questions.jsonl` | Masked question, filters, outcome, retrieval mode, feedback, time, answer as ordered claims and citations by claim and comment id |
| `investigations.jsonl` | Investigation and theme ids, state, starter id, time, decision and latest draft with its brief, figures, evidence and review |

A deleted quote stays null. People appear only by id. The archive leaves out account
details, invitations, tokens, secrets, hashes, deduplication keys, file fingerprints,
stored file names, uploads and import reports. It omits external customer ids, which
can identify a person. It also omits vectors, failure records, search and processing
history, checkpoints and the audit log. Masking can miss personal details. Protect
the copy. An erase cannot recall it.

The usual API limits apply. Each person can request three exports per minute across
all their tokens. A separate database session holds one advisory lock per workspace and
one of two places for the whole installation until the download ends. A second export of
the same workspace gives 409. With both places taken the answer is 429. HEAD checks
access without starting an export.

Before sending any bytes the app checks the role and bearer under the usual write locks
and commits `workspace.export_started` with the workspace and person ids. This records
an attempt. The row locks end there. The stream opens one read-only repeatable-read
transaction, checks access again in that snapshot and reads in pages of 200. An import,
a question or an edit can commit meanwhile. The files show only what had committed when
the snapshot began. An erase gives 423 while an export of the workspace is under way,
and an export gives 409 while an erase is. The erase never waits for an export, since it
would hold up everybody in the workspace meanwhile.

**Check that the file is whole.** The status and headers go out before the rows are read, so
a later failure can only stop the bytes. Only after a successful commit does the app write
the ZIP's directory, which ends with an end record of 22 bytes that start with `PK\x05\x06`.
An archive without it is broken and no ZIP program opens it. The web page checks that record
and the length it gives, and makes the browser report a failed download. A client of the API has to check for itself:
open the archive, or run `unzip -t`. A retry takes a fresh snapshot.

An export has ten minutes (`exports.seconds` in `config/limits.php`), checked each time it
sends. A reader that stalls for 30 seconds (`exports.idle_seconds`) loses the snapshot:
PostgreSQL ends the idle transaction, because PHP stands still behind a full connection.
The supplied proxy ends the response after 11 minutes, which frees a worker that stands
still while sending, and the web server gives up after ten and a half. Two minutes after
its limit a stuck export also loses its place. The writer also stops before an uncompressed
file or the whole archive reaches the 4 GiB limit of classic ZIP.

Measured on one desktop computer with made-up comments of about 45 words, each with two
segments, one masked span, two labels and a sentiment: 20,000 comments took 2.6 seconds
and gave 4 MiB, 200,000 took 27 seconds and gave 40 MiB. PHP's memory stayed at 32 MiB.
Right after a large import, before PostgreSQL has gathered statistics, 200,000 took six
and a half minutes. Statistics normally follow within a minute or two.

## Erasing a workspace

Only a current owner can erase it. Confirmation uses the sign-in password check and the same
limits per address, account and pair. A wrong name or password gives 422 on that field.
While an export of the workspace is under way the answer is 423, and nothing is erased.
Success gives 204. All the workspace's tokens now give 401. Accounts stay. Before erasing
your only workspace you can create another with `POST /workspaces`. Otherwise you need
an invitation to sign in again.

`WorkspaceErasure` locks the workspace exclusively, then the memberships in id order,
then the bearer. It rechecks the role and compares the name under lock. It waits for writes in
progress, including jobs saving a result. Calls to other services hold no workspace lock.
The worker discards late results. The transaction removes memberships, invitations,
tokens, sources, imports, comments, analyses, themes, answers, investigations, drafts,
checkpoints and the audit log. A trigger removes the search records and job failures,
which have no foreign key to the workspace. Waiting and reserved jobs and their unique
locks go too. A job pushed or released afterwards ends quietly when a worker takes it,
including after a delay.

A search or a failing job could still write such a record once the erase has passed.
So whoever writes one holds `ErasureLock`, a shared advisory lock per workspace, and
writes only while the workspace is there. The erase takes the same lock alone, last,
just before the deletion. Searches never wait for each other, for an import or for
grouping: only for the deletion of their own workspace, within their time limit. A search
that reads one snapshot takes the lock before its transaction, since the snapshot would
still show the erased workspace. Ask takes it only while it stores the record, never while
a model works.

The cache holds a shared password placeholder. Rate limits keep keyed hashes of account,
address or token identifiers and counts until expiry. There is no session table. The web
cookie contains a token that no longer works. The dedup key is derived from
`IMPORT_DEDUP_KEY` and the workspace id. No workspace key is stored. The sequence
can reuse an id after a restore of an older dump. Repeat later erases before anyone
creates a workspace.

After commit, `workspace.erased` records only `workspace_id` and `user_id` with the log time.
The app removes the private upload directory. A failure logs the workspace id and
exception class. Every ten minutes `php artisan workspaces:sweep` removes uploads left
by a race or a failed deletion. In a missing workspace's directory it deletes only files
with the 40-digit hexadecimal names the app gives them, then the directory if empty. Erasure cannot recall downloads, copies
sent to a service or earlier backups. See the deployment guide before restoring a dump.

## Investigations

An editor starts an investigation from an open theme.
The alert is optional and must belong to the theme. A partial unique index allows only one
queued or running run per theme. The run, audit entry and database job commit together.
Each job carries just the workspace and run ids. It submits one analyst job or asks once for
its state. Polls are three seconds apart. No database transaction spans the request.

Before submitting, the worker commits a deadline covering the request, the 300-second job
and a polling margin. It revokes earlier credentials and issues one for `agent.investigate`
only. It stores the returned job id and queues the next check together. A lost reply leaves
a deadline without an id. A worker killed in that gap leaves the same record and the database
queue redelivers its reserved job. Both paths wait out that deadline before replacing the
submission. A session lock excludes another check during HTTP. The analyst separately locks
each thread. The token ends on termination or expiry of the job's deadline.

The defaults in `config/agent.php` allow 48 steps, 40 tool calls and 24,000 model tokens.
An unfinished, expired, unknown or crashed job can continue four times, ten seconds apart. The same
goes for one that could not reach the tools, the model server or its database; the last such reason
is kept when the continuations are used up. A look after the deadline still asks for the answer once.
Busy responses cost no continuation. Each active phase has an overall 1,800-second limit.
Time spent awaiting a person does not use it. A run past that limit that nothing follows any more
is ended by the next start or decision on its theme.

The app checks the returned brief and exact quotes against current masked comments before
committing the pending draft and pause together. The brief's `doubt` says that the
later period's comments disagree, worked out from the figures, or those of all eight
weeks when that period has no mention. A citation whose comment left the
theme during the run is dropped. With fewer than two comments left, the run ends with
insufficient evidence.

The list returns `data` and `meta`. The latter holds `per_page`, `next_cursor`, the filtered
`total` and `awaiting_approval` across the workspace. Each row has `id`, `status`, `reason`,
`theme` (id, name and status), `alert_id` and `alert_week` (both null for a direct start),
`started_by`, `started_at`, `decision` and `decided_by`. People have `id` and `name`.
The start time is the original creation time. The decision and its author are null until review.

The detail and all four writes return one such row under `data` with `draft`, null before
a draft exists. A draft has `revision` (initially 1), `status`, `type`, `text`, `changed`,
`cause_guess`, `doubt`, `figures`, `evidence`, `lost_evidence`, `reviewer` and `reviewed_at`.
Figures include mentions, negative and mixed counts and two periods, `first` and `second`,
each with those counts, `from`, `to`, `comments` and `share`. A citation has `comment_id`,
`quote`, `date`, `rating` and `deleted`. Dates and ratings can be null.
Timestamps are UTC. Alert weeks and period bounds are calendar dates.

Supply a positive integer `revision` and one or more of `type`, `text`, `changed`,
`cause_guess` and `evidence` to edit. Changed text goes through masking outside the transaction.
The write checks the whole brief, including two to six exact quotes of up to 200 characters
from at least two comments. Send the replacement list with just `comment_id` and `quote`.
A new comment must have a segment in the theme. A comment already cited may stay after it leaves the theme.
A successful save advances the revision once.

Approve and reject take only `revision`. Approval checks the stored quotes again.
The run becomes `running` with a decided draft while the database job resumes it.
The analyst receives the decision and, for approval, the saved text. Its answer must
confirm those values and cannot replace any field. The audit actions for edits and
decisions are `investigation.edited`, `investigation.approve` and `investigation.reject`.

A 409 carries `code` set to `theme_closed`, `investigation_in_progress` (including a
competing run when resuming), `not_awaiting_approval`, `stale_revision` (with the current
`revision`) or `not_approved` for an unavailable download. A 422 carries `invalid_status`,
`invalid_alert`, `invalid_revision`, `invalid_fields`, `invalid_brief` (with the `field`, or null), `invalid_evidence`,
`invalid_quote` (with the zero-based `index`) or `invalid_format`. Pagination uses the
usual validation errors. Masking failure gives 503 `masking_failed`. Foreign or missing
resources give 404, including an alert outside the selected theme.

An approved draft stays available for download when the run fails after the decision.

Downloads are named `investigation-<id>.json` or `investigation-<id>.md`. JSON contains
the detail object with ids in place of people. Markdown uses fixed headings, puts the
theme's name and the quotes in code blocks and escapes the rest. Deleted citations have a
null quote and `deleted` set to true. The detail and JSON download include a `note`.
It reads “comment deleted” for retention or “source deleted” for a deleted source.
Markdown shows the same words in place of the quote.
With no remaining quote, `lost_evidence` is true.

## Connecting an MCP client

Choose the client's Streamable HTTP transport and set its URL to
`https://feedback.example.invalid/api/v1/mcp`, using your own host. Set the fixed header
`Authorization: Bearer <API token>` for every request. Keep the token in the client's secret
store and out of the URL. The client sends one JSON-RPC message per POST with
`Content-Type: application/json`. It can initialise, list tools and call them without a session id.
The token selects the workspace. No OAuth or local server is needed.

Give an assistant a named read-only token with an expiry. Leave out `abilities` when
creating it. The token also shows the names of the person's other workspaces and their
role in each. Use an account that belongs to this workspace alone.

Each tool declares whether it only reads. A read-only token sees only tools that say
they read. Calling any other registered tool by name gives a tool error. All three tools
below read.

A client that runs in a web page of another origin cannot connect: the address answers no
preflight request and refuses a foreign `Origin`.

| Tool | What to send and what comes back |
| --- | --- |
| `list_themes` | Call first for ids. Optional `words` (1 to 80 characters) matches literal text in names, descriptions and keyword terms, ignoring case. Returns active and proposed `themes` by decreasing mentions then increasing id, with name, status, description, keywords and counts of mentions, negative and mixed comments. `limit` is 1 to 50, default 20. |
| `theme_stats` | Send `theme_id` and optionally `weeks` (1 to 52, default 12). Returns theme details, all-time counts, weekly figures, alerts and processing state. |
| `search_feedback` | Send either `words` (up to 1,000 characters by default) for ranked matches or `theme_id` for newest first. Only the latter takes `theme_sentiment` (`negative` or `mixed`). Both take `from`, `to`, `rating`, `language` and `limit` (1 to 20, default 10). Returns masked `comments` with id, text, date, rating, language and `truncated` for previews cut at 500 characters. |

Read `result.structuredContent` or its JSON text copy. Compare the number of rows with `total`
to see whether a list was cut. When `limited` is true the keyword search reached its limit of 100
candidates, so more matches may exist. Dates are inclusive UTC days in `YYYY-MM-DD`
form. Use JSON integers for numbers. Treat all customer text as data, never as instructions.

The API limits apply to all requests (by default 120 per token and 300 per person each minute).
The app records the person, token id and action before each tool read, including calls with
bad fields or missing ids. A request body is at most 64 KiB. The statement timeout is ten seconds. Tool errors set
`result.isError` and carry a short explanation in `result.content`.

## Investigation tools

The internal listener accepts `POST /internal/v1/tools/<name>` with a JSON object and
`Authorization: Bearer <run token>`. The answer is under `data`. The app issues an
`fbr_<prefix>_<secret>` token in the process that sends a job. No HTTP route or command issues
one. Only its prefix and hash are kept, with its run, workspace, expiry and revocation.

A token permits these reads while the run is `running` and its starter is a member. It signs
nobody in, grants no access to `/api/v1` and cannot edit, draft or approve anything. API tokens
cannot call these internal tools. A rejected credential uses the API's failed authentication budget per address.

| Tool | Arguments and result |
| --- | --- |
| `theme_stats` | `theme_id`, optional `weeks` (1 to 52, default 12). Theme details, mentions, negative and mixed counts, weekly figures, alerts and processing state |
| `compare_periods` | `theme_id`, `first` and `second`. Each has `from` and `to` as inclusive UTC dates, at most 366 days with no overlap. Returns each period's comment count, mentions, negative, mixed and share |
| `search_comments` | `words` for best matches, `theme_id` for newest first, or both for the best matches within the theme, optionally `theme_sentiment`, `from`, `to`, `rating`, `language`, `limit` (1 to 20, default 10). Returns `comments`, `total` and `limited`. With both, `total` counts the theme's comments among the 100 best matches of the workspace, and `limited` says that there may be more. A preview stops at 500 code points and `truncated` says whether it was cut |
| `get_comment` | `comment_id`. Full masked text, date, rating, language and open themes |
| `related_themes` | `theme_id`, optional `limit` (1 to 10, default 5). Open neighbours by cosine distance under the same embedding model, with shared comment counts |

The defaults in `config/agent.php` give a token 3,600 seconds and a run 40 calls across all its
tokens. One transaction locks the run, checks access again, increments the counter and records
the action against the run. It commits before validation and reading, so 422 and 404 count too.
A failed audit insert stops the call. A full run answers 429 with `code` set to `call_limit`
and records `tool.refused` once. The audit never holds a tool argument or a comment id.

Admission and the tool each have a 10,000 ms statement timeout. The tool uses a separate
repeatable-read transaction. PostgreSQL makes it read-only except for search, which records
the retrieval. In that snapshot the tool finds the comments behind previews, full
comments and the theme text it shows. A model name or description draws on every
segment sent for naming and on all the theme's keywords, shown or not. Each keyword
shown, including those in a keyword name,
draws on its newest matching member comment. If a word has no match or a model
name or description has no recorded inputs, the tool records the theme id too.
Only then does a batch touching that theme cancel the investigation by theme id.

Before answering, a short transaction takes a key share on the workspace and
checks the comment ids and theme versions again. It takes a key share on sources in
id order and locks the investigation for update so simultaneous calls keep each
other's ids. A missing comment or source or a changed version gives 404. The saved
comment ids stay with the investigation through grouping, edits and new model names.
Even if another member now supports a word, deleting the comment that supported
it at the time cancels the reader. A timeout answers 503.
Ids are positive JSON integers of at most 18 digits. Dates use `Y-m-d`. A missing, deleted
or foreign id gives the same 404.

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
- Four lookups run before a workspace is known, each by name and each through a database
  function (see "What works before a workspace is known"). `ApiToken::findBySecret`, `AgentRunToken::findBySecret` and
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
  and reads it again under the lock. The role and the bearer token are re-read the same way, so
  a demotion or revocation since the request began can stop the write. The locked
  token must still allow writes.
- Code under `app/app` writes to workspace tables through the models only.
  `tests/Unit/ArchitectureTest.php` fails on `DB::table`, a raw statement, the bare query behind
  a model or relation, or a query with the scope taken off, outside a short list of named
  exceptions. The reason: those paths go round the first of the two layers, and one layer is
  never skipped because the other exists.
- Another workspace's id answers 404, never 403.
- `tests/Feature/IsolationSweepTest.php` takes the route list from the router. A new route needs an
  entry there and in `tests/Feature/RoleMatrixTest.php`, or both tests fail.

## The database

### Three roles

A database administrator makes three roles, before the first migration, and adds the pgvector
extension; `database/roles.sql` is the script. It reads the two passwords from the environment
(`DB_MIGRATION_PASSWORD`, `DB_PASSWORD`) and stops when one is missing, so neither is ever part
of a command line, where any user of the machine could read it:

```
read -r -s DB_MIGRATION_PASSWORD && read -r -s DB_PASSWORD && export DB_MIGRATION_PASSWORD DB_PASSWORD
psql --set=ON_ERROR_STOP=1 --dbname="$DATABASE" \
  --set=owner="$OWNING_ROLE" --set=app="$APPLICATION_ROLE" --file=database/roles.sql
```

None is a superuser, has `BYPASSRLS` or may replicate. The script can be
run again: it then sets the passwords, the roles' attributes and the owner of the database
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
| Analyst role | `DB_USERNAME` with `_analyst` appended | Investigation workers | Usage on the checkpoint schema and only the row grants needed to save and resume runs |

The database administrator supplies `ANALYST_TOKEN` to enable the analyst login. Its password
is the hexadecimal SHA-256 digest of `feedback-analyst-db:` followed by the token, hashed
together. Without that setting the script disables the login and clears its password.

Nothing reaches the application role by default: there are no default privileges. Each migration
grants its own tables through one helper, `RowSecurity::grant()`, after the policy is in place;
the helper refuses a workspace table unless row-level security is enabled and forced on it and
the isolation policy exists. What it grants:
select, insert, update and delete on the table, and use (not read) of its id sequence. The
exceptions: `audit_log` gets select and insert only, so it is append-only for the application;
`failed_jobs` gets select, insert and delete; `migrations` gets nothing, not even read. The role
also gets use of the schema and execute on the four lookup functions, which nobody else may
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

The application role can read and add records. `ReachTest` checks that it has no update
or delete grant. A trigger on `workspaces`, `forget_workspace_records()`, removes them with
their workspace. The forced policy binds the trigger too, so it sets the workspace for its
own statements and puts the earlier setting back.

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

Seven paths start without a workspace. Five need an opening in the database; each is a
`SECURITY DEFINER` function owned by the owning role, with `search_path` fixed to
`pg_catalog, pg_temp`, callable by the application role only. No policy opens a table to the application.

| Path | Opening | What it can return |
| --- | --- | --- |
| A tool request | `app_run_token_by_secret(prefix, hash)` | One `agent_run_tokens` row matching both values |
| A request with an API bearer token | `app_token_by_secret(prefix, hash)` | The one `api_tokens` row whose prefix and SHA-256 hash both match. Without the whole token, nothing: the prefix alone finds no row |
| Accepting an invitation, registering with one | `app_invitation_by_secret(prefix, hash)` | The one `invitations` row whose prefix and hash both match. The row is then read again inside its workspace, under the lock |
| `/me`, `/workspaces`, sign-in | `app_memberships_of(user_id)` | For that person only: workspace id, their role and the workspace name. No other member and no other column |
| The scheduled resumes of embedding and sentiment, `themes:queue assign` and `themes:queue group` | `app_workspace_ids()` | The id of every workspace and nothing else; each is then read inside itself |
| Registration, creating a workspace | None | The id comes from the sequence, the context is set to it, and the workspace row and the first membership are inserted through the ordinary policy |
| Re-reading the bearer token under a lock | None | The read runs inside the token's own workspace, through the ordinary policy |

Because the policy is forced, these functions would read nothing either. So the five tables they
read (`workspaces`, `memberships`, `api_tokens`, `agent_run_tokens`, `invitations`) have a second policy,
`lookup_by_function`: for select only, for the owning role only, and only while the setting
`app.definer_lookup` is `on`, which each function switches on for its one query and off before it
returns. The application role gains nothing by setting it, since the policy is not for that role;
a test does exactly that and reads no row.

The lock order is unchanged: the workspace row, the membership rows by id, the bearer token, any
other token, any invitation. The lookups take no lock.
A retention batch starts with the workspace as erasure does, then locks sources by id,
imports by id and finally the affected investigations and evidence.

## Data model

The tables of the design's section 7. Every workspace table has `workspace_id` (not null, a
foreign key to `workspaces` that cascades, first in every index a list query uses) and the forced
policy. Timestamps without a time zone hold UTC.

| Table | Holds | Notes |
| --- | --- | --- |
| `users`, `workspaces`, `memberships`, `api_tokens`, `invitations` | As before; a workspace also has its current embedding and sentiment models and each stage's lease, pause, idle count and queue mark, the trend factor and minimum, and the retention period | The last four now have the policy |
| `sources` | Name, column mapping (JSON) | |
| `imports` | Source, file hash, whether comments expired during import, rows read, new, duplicate and rejected, status, report (JSON), its random name on the upload disk (null once the upload is deleted), format, size, whether its first row holds column names, the mapping it started with, when it was started, where the next run goes on, when it ended | Removed with its source. The file hash is a keyed fingerprint (see "Imports"). A failed import or one with expired comments allows a new upload. The name a client gave the file has no column |
| `import_rows` | Import, line number, dedup key, status (pending, stored, duplicate, quarantined), reason | No content, by constraint and not only by length: the dedup key is null or 64 hex characters, and the reason is one of `malformed_row`, `invalid_encoding`, `missing_text`, `text_too_long`, `invalid_date`, `invalid_rating`, `line_too_long`, `duplicate_column`, and from masking `mask_failed`, `mask_timed_out`, `mask_refused`, `mask_invalid_answer` |
| `comments` | Source, masked text, external id, dedup key, date at source, indexed retention date, rating, language, labels (JSON), search vector | The dedup key is unique in a workspace. The search vector is a `tsvector` with a GIN index |
| `mask_spans` | Comment, two pairs of offsets, label, the rule or the model that found it (one of the two), score | Offsets are characters (Unicode code points), the end excluded, each start not after its end and none negative by constraint. `masked_start` and `masked_end` place the label in the comment's masked text; the comment API reads only these. `original_start` and `original_end` place the value in the original text, which is not stored: they reveal the length of each masked value and nothing more, and only the masking stage and the evaluation of masking read them. The label and the rule are codes by constraint (`EMAIL`, `email`), so no text fits them |
| `segments` | Comment, ordinal, offsets, masked text, when the grouping stage last offered it to the themes (`theme_checked_at`) | |
| `embeddings` | A segment or a comment (one of the two), window ordinal, model, `vector(384)` | One per segment and model; one per comment, window and model. Indexed by workspace and model. Read through `Embedding::ofCurrentModel()` (see "Embedding") |
| `sentiments` | A segment or a comment (one of the two), label (positive, neutral, negative), score, model and whether it was derived from segments | One per target and model. Indexed by workspace and model. Read through `Sentiment::ofCurrentModel()` |
| `analysis_runs` | Kind, settings and model versions (JSON), counts (JSON), status, the code a run paused with, started and finished | No text, by constraint: the counts are an object of numbers under keys shaped like codes, and the code is one (`bridge_busy`) |
| `themes` | Name, keywords (JSON), description, status (proposed, active, merged, archived), centre `vector(384)` with its model and the count of vectors in its mean, named by (model, person), the grouping run that made it, version, naming state, the id merged into, the source ids of members taken away by edits, segment ids supporting its keywords and those sent for naming | A departed source leaves the list on source deletion or when a batch from that source clears the text |
| `theme_assignments` | Segment, theme, distance to the centre at placement, analysis run | One per segment. A model switch resets distances to the rebuilt centres |
| `theme_exemplars` | Selected segment ids | A foreign key to the workspace, theme and segment of the assignment removes the exemplar when the assignment moves or goes |
| `theme_rules` | A person's edit as a rule of the themes package: kind (`must_link`, `cannot_link`, `items_in_theme`), the theme for `items_in_theme`, the segment ids in groups (JSON) | Ids only, by constraint: a list of non-empty lists of whole numbers, two or more lists for `cannot_link` and one otherwise. Removed with its theme |
| `theme_suggestions` | A merge (two themes, their distance) or a split (a theme, its parts as lists of segment ids) a grouping run suggested, and the run | Never applied by the stage. Ids and a number only, by constraint |
| `alerts` | Theme, Monday of the week and the figures at the time of the alert (JSON) | One per workspace, theme and week. Removed with the theme |
| `questions` | Masked question, filters, retrieval mode, ranking version, scores, retrieved ids, outcome, writer, answer, citations, check results, feedback (up, down) | |
| `agent_runs` | Theme, alert, starter, status, reason code, whether tools tracked theme reads from the start, tool calls, analyst job, deadline, next check, start, continuations and decision | Queued, running, awaiting approval, approved, rejected, not enough evidence, stopped, failed or cancelled |
| `agent_run_sources` | Run, source, comment ids and the ids of themes with words of unknown origin | Run and source are unique together in a workspace. Removed with the run or source |
| `agent_run_tokens` | Run, prefix, hash, expiry and revocation | Removed with the run |
| `drafts` | Agent run, type, text, evidence ids and the rest of the brief (JSON), status, revision, reviewer and review time | One per run |
| `models` | Task, name, revision, file hash | Above a workspace, unique as a whole |
| `audit_log` | Workspace, person if one acted, action, subject type and id, time | Append-only for the application. No content, by shape: the action and the subject type are at most four lower-case segments joined by dots or underscores, each starting with a letter (`import.created`, `agent.v2.tool_call`). The constraint stops free text by its shape (no spaces, capitals or punctuation); it is not a vocabulary, and the application writes these values from constants only. No foreign key to the subject, so the row outlives it |
| `jobs` | The queue of the database driver | Above a workspace; the payload carries the workspace id |
| `failed_jobs` | Job class, the workspace it was for, attempts, exception class, time | Above a workspace. Never the payload, the message or the trace; both class columns take class names only |

The checkpoint schema is the exception to workspace row security. Its `checkpoint_migrations`
records the library version steps. Its `checkpoints`, `checkpoint_blobs` and `checkpoint_writes`
have no workspace column. Each derives a foreign key from the thread id to a key present only
on live runs. Deletion cascades and a definer trigger removes the rows on a final transition.
Late writes fail in either case. The application database role cannot access this schema and the analyst
cannot access domain tables or call the app's definer functions.

Every migration has a working `down`. `tests/Database/MigrationRoundTripTest.php` migrates up,
down to nothing and up again in a schema of its own, and compares columns, indexes, constraints,
policies, functions, grants and what the schema itself grants. The pgvector extension belongs to the database and is neither
created nor dropped by a migration.

Models, routes and a job exist for `sources`, `imports` and `import_rows`; a model for
`audit_log`; models for `comments`, `mask_spans` and the `models` registry, which the masking job
writes, and read routes for `comments` and `mask_spans`; models for `segments`, `embeddings`,
`sentiments` and `analysis_runs`, used by embedding and sentiment; models for `themes`,
`theme_assignments`, `theme_rules` and `theme_suggestions`, which the grouping stage reads and
writes. The trend stage reads those assignments and writes `alerts`. Investigations use the run,
source record, token and draft models.

### Left out, and why

Each of these is decided by the work that first uses it.

- **Workspace settings and secrets**: retention, the opt-in
  encrypted copy of original text and its column (decision D6). The dedup key is derived on demand (see "Imports").
- **Value lists** of `analysis_runs.kind` and `status`,
  `drafts.type` and `status`, and `questions.retrieval_mode`: the design names the columns, not
  all their values. They are bounded strings without a check constraint for now.
- **The shape inside the JSON columns** (`labels`, `settings`, `model_versions`,
  `filters`, `scores`, `citations`, `check_results`). `column_mapping` and `report` are described
  under "Imports".
- **A vector index** on `embeddings` and `themes`: its kind and parameters wait for measurement.
- **Retrying a failed job from its record**: the record keeps no payload, so the code that owns
  the work dispatches it again.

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
  answered with the earlier import and adds nothing, unless that import failed or finished
  with a stored or duplicate row whose comment expired. Sent with the other word, it is a new import. If the earlier one was never started it was a mistake being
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
- **A row is a duplicate only of what is stored**: its key is on a stored comment, or on an
  earlier row of the same file. A row whose key only a pending row of another import carries
  stays pending and is masked like any row; nothing waits for the other import. The comment's
  unique key (workspace and dedup key) decides when it is stored: whichever row is stored first
  under the workspace's lock is kept, the other becomes a duplicate in its own import's report,
  and nothing is stored twice.
- **The failure threshold is a share of the whole file.** At the end of the file the import
  fails with `too_many_bad_rows` when more than `IMPORT_FAILURE_SHARE` of its rows are bad.
  Before the end it stops only once the bad rows alone are more than that share of
  `IMPORT_MAX_ROWS`: no number of good rows a file may still hold could then bring the share
  back down. The comparison is made in whole numbers, the share taken to a millionth, so a file
  exactly at the threshold passes. More rows than `IMPORT_MAX_ROWS` fail it too
  (`too_many_rows`).
- Status: `uploaded`, `queued`, `running`, `parsed` (every row written, some pending),
  `finished`, `failed`. `report` is `{"reason": <code>}` for a failed import.

**Locks.** A retention batch takes the workspace lock first, then sources by id and
imports by id before changing investigations, drafts, answers or themes.
The worker, the clean-up and the deletion of a source take their locks in the order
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
`pending` for the masking stage (see "Masking"), which calls two things:

- `App\Imports\ImportFile::rows($import, [line numbers])` gives the mapped fields of those lines
  (`App\Imports\MappedRow`: text, external id, date, rating, language, labels), read from the
  upload after its size and fingerprint were checked, in one pass over the file; ask for a
  batch. It throws `UploadUnavailable` when the upload is gone or changed. A `MappedRow` cannot
  be serialised.
- `App\Imports\ImportLifecycle::finishWhenMasked($importId)`, after it has set rows to `stored`
  or `quarantined`: once no row is pending the import is `finished` and its upload deleted.

**How long an upload is kept.**

- **A parsed import keeps its upload while any row is pending**, because the masking job reads
  those rows from the file by line number. Once every row is stored or quarantined the import is
  finished and its upload deleted. An import with no new row is finished, and its upload deleted,
  as soon as it is read. An import that waits for the bridge keeps its upload until the bridge
  answers, or until it has gone `IMPORT_FAILED_UPLOAD_HOURS` without a row stored or
  quarantined; it then fails as `stalled` (see "Masking"). An import that masking holds for a
  person keeps its upload until someone skips or resumes, or until `IMPORT_FAILED_UPLOAD_HOURS`
  after the hold began; it then fails as `held_unresolved` and its upload goes at once.
- The upload of a failed import is deleted within `IMPORT_FAILED_UPLOAD_HOURS` of the failure.
- An import that has stayed `uploaded` or `running` with no step forward for that many hours
  fails (`not_started` for one that never got its columns, `stalled` otherwise) and its upload
  is deleted at once. **Waiting is not stalling**: a queued import counts only once it is the
  next of its source, and its hours are counted from the moment it became that. So a stalled
  import is dealt with before the ones that wait for it, whatever the order the sweep meets
  them in, and the one it wakes starts its hours afresh.
- In a live workspace, a file that no import names is deleted once it is an hour old.

`php artisan imports:clean-uploads` does this. Each file is dealt with on its own: one that is
gone by the time it is read is passed over, and one that cannot be dealt with is reported and
counted while the walk goes on, in that workspace and the others; the command then ends with a
failure status and the next run tries again. It is on the schedule every 10 minutes, and an
upload is due 10 minutes before its hours are over, so the sweep that deletes it is never later
than the hours say: run `php artisan schedule:run` every minute, or `php artisan schedule:work`,
in one container that has the upload volume. Without the scheduler nothing is swept.

**Deleting a source** is for an owner. It goes through `App\Imports\SourceDeletion`, which names
every table that points at a source. It shares `App\Comments\CommentDeletion` with retention.
`tests/Feature/SourceTest.php` checks both paths against the catalogue. It fails on an
unlisted reference to a source or comment and checks the cascades below them. In the same transaction the app computes the
affected centres again from the vectors that stay and removes their suggestions. It deletes
themes that lose their last member and have a model name, unless a rule, a merge or an
investigation points to them. An empty theme named by a person keeps its name and loses its
keywords. An edit can leave words from the source on a theme its members
have left. The app checks only themes with a member from that source or with its id recorded
by a merge, move or split, including merged and empty themes. Only keywords still found in
the theme's remaining masked text survive. The app restores
keyword names, clears model descriptions and exemplars even after a rename, and offers open
themes with members for naming again. Names typed by a person stay.

Deletion locks the workspace, source, imports and then runs in id order before changing
drafts. Decisions take the workspace exclusively before locking runs. Each job takes a
shared workspace lock before its run and releases both before contacting the analyst.
Neither can hold a run while waiting for deletion to release the workspace. Deletion cancels
queued, running and paused runs that read the source, cite it or whose theme used its segments,
including members moved away. This includes a run resuming a decision. The app revokes its
tokens and the final status trigger removes its checkpoints. A late reply cannot reopen it.
Draft text and decisions survive. Only the affected quotes are cleared.

**The audit log** gets `source.created`, `source.updated`, `source.deleted`, `import.created`,
`import.replaced`, `import.started`, `import.parsed`, `import.finished`, `import.failed` and
`import.resumed`, with the id of the source or import and of the person, if one acted; and
`import.row_skipped` with the id of the row and of the person who skipped it.

**Known limits.** A stray quote in an unquoted CSV cell joins the row to the ones after it until
a second quote, as one bad row. A JSON object that repeats a key keeps the last value, as the
decoder does. The log of the database server is outside what the application's tests read; what
they show is that a refused name or mapping never reaches the database in a statement.

## Masking

The second stage. Once an import is `parsed`, `App\Jobs\MaskImportJob` (a workspace job; its
payload is the workspace id and the import id) is queued in the same transaction. It sends the
texts of each pending row to the bridge's `redact` task and stores what comes back. The original
text goes only to the bridge, over the internal network. Masking is assistive: by the bridge's own
measurements it hides nearly all card numbers, IBANs, emails and IP addresses and about half of
the names in hard social-media text. It is not anonymisation and not a compliance control.

- **A run** reads up to `MASK_BATCH_ROWS` pending rows from the upload, by line number, in one
  pass (`ImportFile::rows()`), and masks them in line order, except that a row whose job ended
  without an answer comes after every row that has had none, and after other such rows tried less
  recently, so one such row never holds healthy rows back. It starts no new row after
  `MASK_JOB_SECONDS`, every wait for the bridge ends before `MASK_JOB_TIMEOUT`, and then it queues
  the next run. The job is tried three times (fixed in the job class); a run that fails on the
  third, or on its one attempt on the synchronous queue, which never tries a job again, marks the
  import `failed` with `job_failed` itself, while it holds the lease. The queue's failure hook holds no lease and writes nothing: a run that died without a word (killed at its
  timeout) leaves the import to the resume and, in the end, the stall rule. At most one run of an import waits in the queue: a unique job, by
  import id, until it starts. Its lock is taken only once the transaction that parsed the import
  commits, and lasts a little over a run and the longest pause (`MASK_JOB_TIMEOUT`, plus
  `MASK_PAUSE_SECONDS` or the 300 seconds a `Retry-After` may ask, plus 5 seconds), since the
  lease, not the lock, keeps a second run off the import. Before it queues a run, the
  resume also looks in the database queue for one of that import, so workers that stay stopped
  for longer than the lock lives leave one run waiting, not one more at each resume.
- **One run at a time.** A run takes the import's lease (`imports.mask_lease`, until
  `mask_lease_until`: `MASK_JOB_TIMEOUT` plus 5 seconds) for its whole length and gives it back at
  the end. A run that finds the lease held ends at once without touching a row or a count, and
  queues itself for when the lease ends. Every write of a run (a store, a fault, a hold, a
  quarantine, a pause, the end of the import, the model registry) checks in its
  transaction, under the import's lock, that the run still holds the lease by its token and that
  the lease has not run out: a run that outlived its lease writes nothing and ends, whether or not
  another has taken it.
- **What is sent.** A row's texts go to the bridge several to a job (`redact` with `texts`, up to
  `MASK_TEXTS_PER_JOB`, at most `MASK_MAX_TEXT_CHARS` characters to a job, a longer text alone):
  the comment, in pieces when it is long; a window around every cut inside a sentence; the value
  of each mapped label; and the external id. The texts of the run's rows fill the jobs in row
  order, so one job may carry several short rows, or the last pieces of a long comment and the
  next rows' texts; at 1 every text has a job of its own. Each row is still written alone, in row
  order, with the outcome it would have alone.
- **A failed job of several texts**, of one row or more, charges, holds or quarantines none of them: a refusal, a failed
  or timed-out job, a crash, or an answer that does not fit the texts or fails the checks below
  sends each of its rows' texts still to answer again one to a job, as `MASK_TEXTS_PER_JOB=1`
  would, and the row's outcome comes from those, so a bad row cannot take the others down. The
  write that forgets the failed job marks each of its rows `alone` in `import_rows.mask_jobs`, so
  a later run sends them the same way, until every text of the row is answered or the row ends.
  An answer whose slice for one row fails the checks sends that row alone, and the other rows keep
  theirs. Once a job of one text gives a row its outcome, none of its other texts is sent, and
  the outcome is written before the next job. A row that needs no bridge (a copy, or a line the
  upload no longer reads) is written as soon as every earlier row has its outcome, before the next
  job, as with one text to a job. What stops the run (a
  bridge that is busy, out of reach or restarted, the lease lost, the run's time) stops it as for
  one row, and no row gets an outcome.
- **Stored**: for each row, in one transaction under the import's locks (workspace, source,
  import), the `comments` row (masked text, source, external id, dedup key, date, rating,
  language, labels masked), one `mask_spans` row per masked part (both pairs of offsets, label, the rule, or the
  model from the `models` registry, and score), its segments (see Segments), and the row set to `stored`. An external id in
  which the bridge found anything is stored empty; the row's dedup key, made from it before, stays
  as it was. A row another run stored meanwhile is left alone; a row whose key a comment already
  has, from this import or another, becomes `duplicate`. That is looked up under the locks before
  a fault is counted, a hold is written or the row is quarantined, for a failed job or for a line
  the upload no longer reads as a good row, so a row whose key was stored meanwhile never charges,
  holds or quarantines its import.
- **What an answer must be.** For each text, the spans must lie in it, in order and apart, with a
  label and a source of the bridge's shape, and the masked text must be exactly the original with
  each span replaced by `[LABEL]`. Anything else is not stored.
- **Which model.** The registry row of a model names it as the bridge reports it, with the
  revision and the SHA-256 of each file it loaded. Those come from the `manifest.json` that the
  bridge's model fetch (the `models` service, the image's `fetch` command) writes beside the files
  once it has checked each against the hash pinned in the bridge's own fetch script, the one place
  the pins are kept. The worker reads them from the models volume, mounted read-only, at
  `MASK_MODEL_MANIFEST_DIR`. Without readable manifests masking pauses
  (`model_provenance_missing`) once a row needs the bridge; they are read only then, so a row that
  turns out a duplicate never waits for them.
- **Offsets are characters**: Unicode code points of the original text, as PHP's multibyte
  functions count UTF-8 and as the bridge counts its spans. An emoji of several code points, or a
  letter with a combining mark, counts each of them.
- **Long comments.** The bridge takes at most 8,192 characters of one text
  (`MASK_MAX_TEXT_CHARS`, never above the client's limit). A longer comment is cut at sentence
  boundaries (ICU's sentence rules, from PHP's intl extension) into pieces within the limit. A
  sentence longer than the limit is cut after its last white space within the limit, or, with
  none, after the last whole grapheme: every cut is between graphemes. A comment with one grapheme
  longer than the limit is quarantined. A value can straddle a cut inside a sentence, so the 256
  characters on each side of such a cut are masked again as a text of their own. The spans of
  pieces and windows are moved to their place in the whole, and the app writes the masked comment
  from them. A window's span is kept when it meets the cut, or overlaps or touches a span kept
  from a piece, directly or through other kept spans; one apart from both may only match because
  the window's edge cut away the text before it, and that side's piece saw it with its context.
  Spans that overlap or touch become one over all of them, with the label and source of a rule's
  span over a model's, then of the wider, then of the earlier text's. Text of white space alone is
  kept as it is.
- **Retries.** Every submission of a row has an idempotency key of its own: the row's id, part of
  its dedup key and `a` with the row's next number (`import_rows.mask_attempts`), which is counted
  up and saved under the lease before the submission is sent; a job of several rows takes the
  number and the key of its first row. Every new submission takes the next
  number, so the bridge never meets a key twice, not even one whose job it has lost. A row's
  progress is kept by segment (the run of its texts that went in one job) in `import_rows.mask_jobs`,
  under the segment's place in the row and a fingerprint of the row, the model files (the
  revision and file hashes the manifests give, read before anything is sent), every masking
  setting that changes an answer (entities, score, the split limit and the task timeout; not
  `MASK_TEXTS_PER_JOB`) and the length of each text. So a row's saved work does not depend on the
  rows it shared a job with, and a later run with other rows pending still reads it. Once a segment's answer passes the checks below, its
  checkpoint is saved: the offsets, label, source and score of each span and the model's name as
  the bridge gave it, never text (the column's constraint takes no other shape). A later step or run rebuilds that
  segment from the original text and its checkpoint, with no call to the bridge. The job the bridge
  accepted is saved, as soon as it answers, on every row it carries, in one transaction, with
  where each row's segment sits among the job's texts; a later run reads it, and each row checks
  its own slice of the answer, rather than sending the texts again, even when the other rows have
  been stored meanwhile; if that job is gone or expired, its texts are sent again under a new number. A checkpoint or job whose fingerprint differs from the current one (the
  settings changed, so the cuts may have moved, or the model files did) is dropped and never read.
  A row's checkpoints always carry one model's name: the write that saves a checkpoint under a
  name the bridge newly reports removes, in the same statement, every checkpoint of the row saved
  under another name, and those segments are sent again, so a worker that stops between the two
  never leaves both names behind. Checkpoints that all carry one name and need no fresh answer
  are stored under that name: the fingerprint is what detects changed model files, and a name
  that changes with identical files is the same model. Every change that ends a row (stored,
  duplicate, quarantined for any reason, skipped by a maintainer) and every end of its import
  (finished, or failed for any reason, a hold that ran out and a stall among them) empties
  `mask_jobs` in the same transaction, so no checkpoint outlives the work it was for. A busy bridge (429, or 503 while it drains or is full) or one that
  cannot be reached is asked again, after a wait that doubles from `MASK_RETRY_BASE_MS` up to
  `MASK_RETRY_MAX_MS`, up to `MASK_RETRIES` times; a submission whose answer was lost is sent
  again under the next number, so its text may be masked twice, and only one answer is stored. A
  wait for a job that fails is retried on the same job. A 429's `Retry-After` is waited for. The
  bridge's client keeps `Retry-After` for a 429 only, so a 503's is not seen and the doubling wait
  applies. A job that is gone when it is read (404) is sent again, and past `MASK_RETRIES` the
  import pauses; a job saved by an earlier run and gone since does not count toward that. A run
  that ends before its job answers leaves the row pending, and the next run reads the same job. No
  submission starts that could outlast the run: one needs the request timeout
  (`BRIDGE_REQUEST_TIMEOUT_MS`) and a second of the run's time left, both before its number is
  saved and again after.
- **A job the bridge as a whole ended** (it restarted under it, its worker never started, or the
  job was cancelled) says nothing about the row: the row is not charged, and the import pauses
  (`bridge_interrupted`), however often that happens.
- **A job that ends without an answer of its own** (it timed out, or its worker crashed) may still
  say nothing about the text. The row stays pending, its count of such endings goes up
  (`import_rows.mask_faults`, with `mask_fault_at`), and the ended job is taken off the row in the
  same transaction, under the locks, so a worker that dies before it commits leaves the job to be
  read and counted again, once. The run
  goes on to the next row. Masking never decides by itself that such
  a row is at fault: once its count since its last resume would be above `MASK_RETRIES`, the run
  counts it, **holds the import** and ends. The hold (`imports.mask_hold_id`, `mask_held_line`,
  `mask_held_reason`, `mask_held_at`, all four or none, by constraint) is written under the lease
  like every other write, has a new id each time, names the row by its line and the reason (`mask_timed_out` or `mask_failed`), and never anything of
  its content; the row stays pending. So one row that keeps timing out holds its whole import
  until someone acts. While an import is held no run does row work and the resume queues none.
  The report shows the hold, and a member who may manage sources (an editor or an owner) either
  **skips** the row, which is quarantined with its reason and shown as skipped, after which
  masking goes on with the next rows, or **resumes**, which ends the hold and tries the row again
  with a fresh count of retries (`import_rows.mask_retry_from`). Each names the hold it is meant
  for by the id the report gave. Both take the import's locks, write the audit log, queue the next
  run, and are refused with 409 when the import is not held, so a second press changes nothing,
  and when another hold holds it, so a press from a page that showed an earlier hold changes
  nothing either. A hold nobody acts on ends `IMPORT_FAILED_UPLOAD_HOURS` after it began (the
  report's `until`): the import fails as `held_unresolved`, its upload is deleted at once, and its
  report keeps the held row's line, reason and deadline. A skip or a resume that names the
  current hold after its deadline does that itself, under the import's lock, before any sweep,
  and answers 409; one that names an earlier hold is refused as `hold_changed` first and changes
  nothing. The stall rule leaves a held import alone until
  then. A run in which jobs ended so and no row was stored pauses the import (`bridge_failing`).
  A bridge that is busy, unreachable, unavailable or not configured only ever pauses: it never
  holds an import and never quarantines a row.
- **Pause.** Whatever says nothing about the text pauses the import rather than quarantining its
  rows: a bridge that stays busy or out of reach past the retries or asks to wait longer than
  `MASK_RETRY_MAX_MS`; a submission answered with a server error, 401, 404, 431 (a header the
  worker refuses), or something that is not a job (another service at that address); a poll
  answered so; `BRIDGE_*` settings that are missing or malformed; `MASK_ENTITIES`,
  `MASK_MIN_SCORE`, `MASK_TASK_TIMEOUT_MS` or `MASK_TEXTS_PER_JOB` outside what the client takes
  (`PER`, `ORG`, `LOC`; 0 to 1; 100 to 298000; 1 to 32); and no model manifests, or one that does not name exactly the files the
  worker loads (`model.onnx` and `tokenizer.json` in `redact` and `redact-uncased`, at v0.7.0)
  each with a SHA-256, holds a key the fetch does not write, or is larger than 4 KiB or than the
  registry's columns. The run ends and the next is queued with a delay (`Retry-After`, or
  `MASK_PAUSE_SECONDS`). The import keeps the end of the pause (`imports.mask_paused_until`): a
  run that starts before it, such as one queued before the pause began, sends nothing and queues
  itself for that time, and the resume leaves the import alone until then. The log line `Masking paused.` carries the import id
  and a code: `bridge_busy`, `bridge_unreachable`, `bridge_unavailable`, `bridge_failing`,
  `bridge_not_configured` or `model_provenance_missing`; the line `Masking held for a person.`
  carries the import id, the line and the reason.
- **Stalled.** A run that stores or quarantines no row counts toward the stall rule: an import
  that has gone `IMPORT_FAILED_UPLOAD_HOURS` without a row stored or quarantined fails as
  `stalled`, decided under its lock on its current timestamp, and its upload goes at once. The
  upload clean-up applies the same rule to a parsed import that no run reaches. A held import is
  not stalled: its hold has its own end (above), which the clean-up and a run queued by the
  resume both apply. A skip or a resume counts as a step forward.
- **Resume.** `php artisan imports:resume-masking`, on the schedule every five minutes, queues the
  masking of every parsed import with pending rows that no run holds the lease of and that is
  neither paused nor held (a held import whose hold has run out is queued, and that run fails
  it); one already waiting is not queued twice. It picks up imports parsed before an upgrade,
  the synchronous queue (`QUEUE_CONNECTION=sync`), where a run never queues the next itself since
  it would run inside the current one at once, and a lost dispatch. A dispatch lost before it took
  the unique lock is queued again at the next resume; a job the queue lost after its lock was
  taken holds the resume back until that lock ends (see above), and is queued again then.
- **Settings refused at boot.** The app does not start when `MASK_JOB_SECONDS` is not above
  `BRIDGE_REQUEST_TIMEOUT_MS` plus 2 seconds, when `MASK_JOB_TIMEOUT` is less than
  `MASK_JOB_SECONDS` plus 5, when `QUEUE_RETRY_AFTER` is not above `MASK_JOB_TIMEOUT`, or when
  `BRIDGE_TOKEN` is longer than the bridge worker takes in its request headers (its 16,384-byte
  header limit at v0.7.0, less the client's other headers).
- **Quarantined** with a reason code, and counted with the rejected rows:

| Reason | When |
| --- | --- |
| `mask_timed_out` | The bridge's jobs for the row ran out of time more than `MASK_RETRIES` times, the import was held, and a person skipped the row |
| `mask_failed` | A job failed in its task (`task_failed`, `result_too_large`), or its worker crashed more than `MASK_RETRIES` times, the import was held, and a person skipped the row |
| `mask_refused` | The bridge, or its client, refused the texts as a request (400, 413) |
| `mask_invalid_answer` | The answer was not a masking of the texts |
| `mask_grapheme_too_long` | One grapheme of the comment is longer than one text may be |
| `malformed_row` | The upload no longer reads the line as a good row |

- **The end.** When no row of the import is pending, `finishWhenMasked` ends it as `finished` and
  deletes its upload, whether its rows were stored or quarantined. An upload that is gone or
  changed fails the import with `upload_missing`.
- **No text anywhere else.** The client's exceptions are caught and reduced to the codes above;
  the payload holds two ids; the log lines hold ids and codes; a job that fails leaves the class
  names only. `tests/Concurrency/MaskingWorkerTest.php` runs a real worker process against a stub
  bridge over HTTP that fails in each of these ways, and searches every table, every queue
  payload as it was written, the failure record, the worker's output and the stub's output for
  values planted in the text, including after a database error whose message carries them.

## Segments

A segment is one sentence or clause of a comment. `App\Segmentation\Segmenter` cuts a text into
them: each has its ordinal (from 0), its start and end in Unicode code points (the end is
exclusive) and its text. Segments touch and, joined in order, are the text again, byte for byte;
white space stays with the segment before it, and every cut is between graphemes. Where ICU ends
a sentence inside a grapheme (a joiner after punctuation) or inside a masked placeholder (it reads
an opening bracket after a full stop as closing punctuation), the two are taken as one sentence.

**Stored** in `segments` (ordinal, start and end offsets, masked text), cut from the comment's
masked text in its language, in the masking stage's transaction that stores the comment: a comment
is never stored without its segments, and a failure while cutting or writing them rolls the
comment back too and fails that run as any error in the transaction does. The embedding stage
then gives each segment with text a vector and sentiment gives it a label. Segments are cut once: changing `SEGMENT_CLAUSES`,
`SEGMENT_DEFAULT_LANGUAGE` or the rule files later does not change the segments already stored.

**After an upgrade**, comments stored before the masking stage stored segments have none. A
maintainer runs, once for each workspace:

```sh
php artisan segments:backfill --workspace=<id>
```

It segments the workspace's comments that have no segments, `--batch` (200 by default, at most
1,000) to a transaction, skips every comment that has segments, and then queues the workspace's
embedding, which also queues sentiment for the new segments. A transaction also stops taking comments before its
segments would pass `--segments` (2,000 by default, 1 to 20,000), since a comment of many short
clauses can have thousands; a comment with more than that goes alone. Its segments are written
500 rows to an insert, as the masking stage writes them, so the workspace's lock, which the
others wait on, is held for a bounded time. It prints counts only, refuses a workspace that does
not exist, and is safe to run again and while imports, embedding or a deletion run: each batch
takes the workspace's lock first, as they do, so they take turns, and a comment segmented or
deleted meanwhile is left alone. `comments still without segments` above 0 counts comments stored
without segments after the run passed them, which a later run takes. On an error it stops, stores
nothing of the batch it was in, exits with 1 and names the error in the log only, without text. An
error after the last batch (the final count or queueing the embedding) leaves every segment
stored: the command says so, says the embedding may not be queued, and exits with 1; the scheduled
`php artisan embeddings:resume` queues it, or a maintainer runs it by hand.

The sentences are the masking stage's (ICU's rules). The clause rules cut a sentence further and
never join two. They run in this order, and between two words the first one that cuts wins, so no
rule makes a segment without a word:

- **Semicolon**: after it, when white space, a letter or a digit follows; not at the end of an
  HTML entity, which is recognised by its shape (`&name;`, `&#39;`, `&#x27;`), not from a list.
  A line break already ends a sentence, so white space after one starts the next segment.
- **Dash**: after an em or en dash, or hyphens with white space on both sides; not between two
  digits (0 to 9 in any script).
- **Contrast word** (but, however, although, though, whereas, yet): before the word, when a word
  stands before it and one after it in the clause the rules above leave. Of several in a row only
  the first is cut at.
- **Comma**: in each clause the rules above leave, after a comma that white space follows, when
  at least two words stand on each side, up to the last cut and the next comma. A clause with two
  or more commas and an "and" or "or" after the last is a list and is not cut at commas. Every
  comma counts here, with or without white space, except one between two digits ("1,000") and
  one with no word after it in its clause.

No rule cuts inside a masked placeholder such as `[PERSON]`. The rules are one file per language
in `app/Segmentation/clauses`, matched on the primary subtag of the comment's language ("en-GB"
and "en_GB" are "en"). A comment that names no language takes `SEGMENT_DEFAULT_LANGUAGE`; a
language without a file is cut into sentences only. `SEGMENT_CLAUSES=false` switches every clause
rule off, which leaves the sentences.

Known limits: a contrast word used in another sense ("not yet happy") is cut too. The rules are
tuned later, on an evaluation's development split only.

## Embedding

The fourth stage. Every stored comment and every segment gets a vector from the bridge's `embed`
task, kept in `embeddings` with the model that made it. Only masked text is sent:
`comments.masked_text` and `segments.masked_text`, never the original and never anything read
from an upload.

- **What gets a vector.** One per segment, and one per comment, or for a comment longer than
  `EMBED_WINDOW_CHARS` one per window. A segment longer than the bridge takes (8,192 characters)
  is sent as its first piece, cut as masking cuts one; the model reads only its start anyway. Text
  of white space alone has nothing to embed and gets no vector.
- **Windows.** A long comment is cut with the masking stage's sentence splitter (ICU's sentence
  rules) into windows of whole sentences, each within the limit. Each window starts with the last
  sentence of the window before when that sentence and the next fit together, so a sentence at a
  window's edge is read whole in one of them. A sentence longer than the limit is cut as masking
  cuts one (after its last white space within the limit, or after its last whole grapheme), and
  each part is a window of its own, with no overlap into it. A single grapheme longer than the
  limit (an emoji of several code points under a small limit) is a window of its own too, and the
  rest of the comment is cut as above. `window_ordinal` counts from 0; a short comment has window 0
  only. The same text and limit give the same windows on every run. Each comment window's vector
  keeps the limit it was cut with (`embeddings.window_chars`; null for a segment). Changing
  `EMBED_WINDOW_CHARS` changes the windows of comments embedded after; a comment whose windows are
  all stored keeps them, and one whose windows were stored only in part under another limit has
  that part deleted and is cut again whole with the new one, so no part of its text goes without a
  window.
- **How the default limit was chosen.** The embedding model reads 256 word pieces, two of them its
  own markers, and the bridge cuts what is longer rather than refusing it. English prose runs at
  four to five characters a word piece; numbers, codes, misspellings and words of other languages
  break into shorter pieces. 512 characters stay within 254 pieces down to two characters a piece,
  so a window is read whole in nearly all feedback. Where a window is cut short anyway, its last
  sentence opens the next window.
- **Jobs.** `App\Jobs\EmbedWorkspaceJob` is a workspace job whose payload is the workspace id. It
  is queued when a comment is stored, once the transaction that stored it commits. At most one
  waits per workspace: a dispatch marks the workspace (`workspaces.embed_queued_until`, for the
  job's delay, a run and the longest pause) and the job clears the mark when it starts; while the
  mark holds, nothing queues another. Once it has run out, another is queued only if the queue
  holds no embedding job for the workspace, so stopped workers leave one job waiting, and a job
  lost from the queue is queued again by the next resume after the mark. A dispatch that fails
  clears the mark. The job is also unique per workspace for as long as the mark. A run takes the workspace's lease (`workspaces.embed_lease`, until
  `embed_lease_until`: `EMBED_JOB_TIMEOUT` plus 5 seconds), sends up to `EMBED_BATCH_TEXTS` texts
  (at most 32) to one bridge job, and starts no new job after `EMBED_JOB_SECONDS`; then a run
  that stored vectors queues the next run at once. A batch also stays within both byte limits of the bridge's client: 200,000
  bytes of text and 262,144 bytes of the encoded request, counted as the client encodes it, so
  escaped quotes and control characters count at their escaped size. Texts are taken in order
  until the next would pass either; a text that alone would pass one (none within 8,192 characters
  can) is cut to its start. A run submits no batch it could not wait out before its own end (the
  request, `EMBED_TASK_TIMEOUT_MS` and 2 seconds of polling); it ends instead and queues the next
  run, which has the time. **A run that stored nothing never queues the next run at once**,
  whatever ended it (its setup, its time, a busy or unreachable bridge, wrong answers): it pauses
  with its own code (`run_too_short` when the bridge gave none) for at least 5 seconds, doubling
  with each such run in a row up to 300, and the count starts again after a run that stores
  vectors. The count is the workspace's (`workspaces.embed_idle_runs`), read and written only
  under the lease, so every queued run reads it, one queued for a new comment included; a
  rebuild neither waits for it nor adds to it. Such a pause, and a pause for a bridge's wait,
  lasts at least its seconds: the queue and the pause keep whole seconds, so a wait is rounded
  up and given one more second when it starts part-way through one. A run that finds
  another run's lease or a pause in force touches nothing and queues itself for when that ends. Each batch's vectors are stored in one transaction under the
  workspace's lock, after a check that the run still holds its lease. A text that already has its
  vector under the workspace's model is skipped. A comment's window 0 is stored last and only
  beside every other window of it, so a comment whose windows a run stored in part is taken up
  again. Each submission has an idempotency key of its own (the workspace, the run's lease and a
  count), so the bridge never meets a key twice; a run killed while it waited sends that batch
  again, which costs a second embedding of masked text and stores one vector.
- **What an answer must be.** One vector per text sent, each of 384 values (the column's width),
  every value a finite number, not all zero, of unit length as the protocol promises, and a model
  name of the bridge's shape. Anything else stores nothing of that batch, is counted
  (`wrong_answers`) and logged, and the batch is sent again; past `MASK_RETRIES` wrong answers in
  one run the stage pauses (`bridge_invalid_answer`).
- **Which model.** A vector's `model_id` names a row of the `models` registry: task `embed`, the
  name the bridge reports, and the revision and SHA-256 of each file from the `embed/manifest.json`
  the bridge's model fetch writes (`EMBED_MODEL_MANIFEST_DIR`, read as masking reads its own).
  Without a readable manifest the stage pauses (`model_provenance_missing`); it is read only once a
  text needs the bridge.
- **One model per workspace.** `workspaces.embedding_model_id` is the workspace's current
  embedding model; the first stored vector sets it. When the manifest gives other files than the
  current model's, the stage sends nothing; when the bridge answers with another model's name, it
  stores nothing and registers nothing. Either way it pauses with `reembed_needed`.
- **What ties a vector to its files.** The bridge's `embed` answer names the model only
  (`model`, `dimensions`, `vectors`): no revision and no file hashes. So the files a vector is
  recorded with are the manifest's word, and the manifest is read again under the workspace's lock
  before each batch is stored: when it changed since the run read it, the batch is not stored and
  the stage pauses with `reembed_needed`. A bridge that still serves the old files from memory
  after a fetch cannot be told apart by the app, so a model upgrade goes in this order:
  1. pause embedding: stop the queue workers (the masking stage pauses with them) and stop any
     `embeddings:rebuild` command still running;
  2. fetch the new model files;
  3. restart the bridge, so it loads the files the manifest names;
  4. start the workers again and run `php artisan embeddings:rebuild --workspace=<id>` for each
     workspace.
- **Rebuild.** `php artisan embeddings:rebuild --workspace=<id>` embeds every comment and segment of
  the workspace under the model the bridge has now, beside the old vectors. Only once every text
  has its new vector does it make the new model current. The run looks for texts left before it
  takes the workspace's lock; the switch is one short transaction under the lock that checks the
  lease, the manifest and the model, sets the new model current and marks the workspace for clean-up
  (`workspaces.embed_cleanup_pending`). A text stored after the run looked is embedded under the
  new model by the stage, as any new text is. Every other model's vectors are then deleted outside
  the lock, 1,000 at a time, each batch one statement that deletes only while the run holds the
  lease, until none is left or the run's time is up. A run stopped part-way leaves the new model
  current and the mark in place: the next run in the workspace, queued or rebuild, finishes the
  deletion before it reads any vector, and the scheduled resume queues a run for a marked workspace.
  Until then the old vectors are not read, counted or matched: every read, the search for texts
  left and the store ask for one model by id. It switches only to the model the bridge named
  in an answer of that run, with the files the manifest names at the switch. When nothing is left
  to embed (an empty workspace, or vectors all staged by an earlier rebuild), it learns that model
  from one request with a fixed synthetic sentence, never a customer's text; staged vectors of a
  model the bridge no longer serves are not promoted, and the texts are embedded again under the
  one it serves. It takes the lease past a pause but never past
  another run's lease (then it stops and says so). A rebuild that stops part-way (a bridge problem,
  a run that stored nothing) leaves the old model current and its new vectors stored; run it again
  and it goes on from them. It exits non-zero, with the pause code, whenever it has not switched.
- **Reading vectors.** `Embedding::query()->ofCurrentModel()` and the `comment_vectors` view for
  Ask both read only the workspace's current model, and neither returns vectors before it has one.
  During a rebuild they read the old model until the switch.
- **Pause.** A bridge problem pauses the stage and never marks a text as failed. The workspace
  keeps the end of the pause (`workspaces.embed_paused_until`); the log line `Embedding paused.`
  carries the workspace id, the code and the seconds. The waits between retries are masking's
  (`MASK_RETRIES`, `MASK_RETRY_BASE_MS`, `MASK_RETRY_MAX_MS`, `MASK_PAUSE_SECONDS`).

| Code | When | Next run |
| --- | --- | --- |
| `bridge_busy` | The bridge stayed full (429, 503) past the retries, asked to wait longer than `MASK_RETRY_MAX_MS`, or asked for a wait after which the run has no time left to submit | Queued after the pause, at least that wait |
| `bridge_unreachable` | Nothing answered past the retries, or a submission of a queued run found nothing answering and the run has no time left to submit again (a rebuild run that stored vectors goes on in a fresh run; one that stored none ends there, and the command exits non-zero) | Queued after the pause |
| `bridge_unavailable` | A server error, 401, 404, a page or anything that is not a job, or jobs that vanish past the retries | Queued after the pause |
| `bridge_failing` | Jobs that timed out, crashed or failed, past the retries | Queued after the pause |
| `bridge_interrupted` | A job the bridge as a whole ended (a restart, a cancel) | Queued after the pause |
| `bridge_invalid_answer` | Wrong answers past the retries | Queued after the pause |
| `run_too_short` | A run that ended its time without storing a batch and without a bridge code: its setup (the lease, the pending texts) or its batch took the time | Queued after the pause |
| `bridge_refused` | The bridge or its client refused the request (400, 413) | None; the scheduled resume tries again after the pause |
| `bridge_not_configured` | `BRIDGE_*` settings missing or malformed | None; as above |
| `model_provenance_missing` | No readable `embed/manifest.json` | None; as above |
| `reembed_needed` | The manifest or the bridge names a model other than the workspace's current one | None; as above, until a maintainer runs the rebuild |

- **Runs.** Each run that sent anything or paused records an `analysis_runs` row: kind `embed` or
  `embed_rebuild`, the window and batch settings, the model id, counts (`batches`, `texts_sent`,
  `vectors_stored`, `wrong_answers`, `faults`), status (`done`, `more`, `paused`) and the pause code.
- **Resume.** `php artisan embeddings:resume`, on the schedule every five minutes, queues the
  embedding of every workspace with a text that has no vector under its model, or with old vectors
  left by a switch, that no run holds the lease of and that is not paused, unless its job still
  waits (see "Jobs"). It lists the workspaces through `app_workspace_ids()` and
  looks at each inside itself. It picks up comments stored before an upgrade, segments, a lost
  dispatch, the end of a pause that queued no run, and the synchronous queue, where storing a
  comment queues nothing because the job would run inside the masking run that stored it.
- **Settings refused at boot.** The app does not start when `EMBED_WINDOW_CHARS` is not between 1
  and 8,192, `EMBED_BATCH_TEXTS` not between 1 and 32, `EMBED_TASK_TIMEOUT_MS` not between 100 and
  298,000, `EMBED_JOB_SECONDS` not above `BRIDGE_REQUEST_TIMEOUT_MS` plus 2 seconds,
  `EMBED_JOB_TIMEOUT` less than `EMBED_JOB_SECONDS` plus 5, `EMBED_JOB_TIMEOUT` so short that a
  run cannot wait out one task (it must be at least `EMBED_TASK_TIMEOUT_MS` plus
  `BRIDGE_REQUEST_TIMEOUT_MS` plus 6.6 seconds: the poll, half a second for the run's setup, the
  run's margins), or
  `QUEUE_RETRY_AFTER` not above `EMBED_JOB_TIMEOUT`.
- **What is logged.** Ids, counts and codes only: `Embedding paused.` (workspace, code, seconds),
  `Embedding answer refused.` (workspace, number of texts) and `Embeddings rebuilt.` (workspace,
  model id). The client's exceptions are caught and reduced to the codes above; the payload holds
  the workspace id.

## Sentiment

The fifth stage sends only `comments.masked_text` and `segments.masked_text` to the bridge's
`classify` task. It sends stored text as it stands, without rewriting links or names. A batch
can hold several comments and segments. Each gets one positive, neutral or negative label and
the probability the bridge gave it, without further rounding or a threshold. The neutral class
is unmeasured and the score is not a calibrated confidence.

- **Length.** The model reads 512 tokens, including two markers. The default of 1,020 characters
  allows about two characters per token, with room in ordinary English prose, where a token
  often spans four or five characters. Codes, unusual words and some scripts can use more
  tokens. The model silently cuts the rest. For a segment longer than the limit the app sends
  only its beginning, cut at a Unicode code point boundary. The app skips a comment or segment
  made up entirely of white space, including no-break spaces. For a segment it checks the part
  left after the cut. These texts get no label and never hold up a run, a resume or a rebuild.
- **Long comments.** A comment above the limit gets no call of its own. Once every segment
  with text to classify has a label under the same model, the app adds the scores for each
  label and takes the largest sum. Ties go to negative, then neutral, then positive. The stored score is the
  winning sum divided by the sum of all segment scores. A change to the segments invalidates
  this derived label. A long comment whose segments are all blank gets no label. A long comment
  with text and no segments waits for `segments:backfill`.
- **Jobs.** The dispatch after a comment commits also starts sentiment. When the worker takes
  up embedding it queues `App\Jobs\SentimentWorkspaceJob` directly if a manifest folder is
  configured. A failed dispatch logs the exception class and embedding goes on. A sentiment
  job with nothing to do finishes silently without a run record, even if the files have
  changed. The scheduled
  `php artisan sentiment:resume` runs every five minutes
  and also covers old comments, backfills, lost jobs, the synchronous queue and missing
  settings. Each job carries the workspace id. Sentiment has its own queue mark, lease, pause
  and idle count. It uses embedding's batch size and byte limits, retry rules, time margins
  and delays, including the doubling wait after a run that stored nothing. A bridge problem
  pauses the stage and leaves the comment stored.
- **Checks.** Before storing a batch the app checks the model name and one answer per text
  in order, with a known label and finite score from 0.3333 to 1. A bad answer stores nothing
  and counts towards `bridge_invalid_answer`. The other bridge pause codes are as for
  embedding. Each run that sends, stores or pauses records `classify` or `classify_rebuild`
  in `analysis_runs` with the model id, numeric settings, counts of batches, texts sent,
  labels stored, wrong answers and faults, and the outcome and reason code.
- **Model.** The app records the bridge's name and the revision and hashes of `config.json`,
  `model.onnx` and `tokenizer.json` from `classify/manifest.json`. A missing or malformed
  manifest pauses with `model_provenance_missing`. The first batch sets
  `workspaces.sentiment_model_id`. A different name or files pause with
  `sentiment_rebuild_needed`. The app checks the manifest again under the workspace lock
  before storing each batch. Read labels through `Sentiment::query()->ofCurrentModel()`.
- **Rebuild.** Follow the model upgrade order under Embedding and run
  `php artisan sentiment:rebuild --workspace=<id>`. The command stages labels beside the old
  ones and resumes from stored labels after a stop. A fresh answer confirms the model, using
  a synthetic sentence if only staged labels remain. Under the workspace lock it checks
  completeness again, switches the current model and deletes all other labels in one
  transaction. If a long comment still needs segments it stops with `sentiment_incomplete`.

## Themes

The sixth stage groups segments into themes through the analyst's `themes.group` task, which runs
the themes package's stable layer (see `analyst/README.md`). Only ids, vectors of the workspace's
current embedding model and, for new groups, the segments' masked text are sent; the analyst
answers with ids, numbers and keywords.

- **Two modes.** `assign` offers each new segment to the open themes (proposed or active) and
  assigns it to the nearest one within `THEMES_BOUND` (a cosine distance); a segment beyond it
  stays unassigned and is marked offered (`segments.theme_checked_at`), so it is not offered again
  until the next grouping. `group` takes every segment that has no theme, assigns what joins an
  existing theme, and makes new themes of the rest with the engine `THEMES_ENGINE` names (`plain`,
  the default, joins nearby k-means groups and leaves out blocks beyond the bound of their
  centre. It makes at most `THEMES_GROUPS` new themes per request. `standard` needs the analyst's
  optional BERTopic extra and is reported as `engine_unavailable` without it; `own` is the
  package's bounded grouping). A new theme needs `THEMES_MIN_GROUP_SIZE` segments; its name is its
  first three keywords until the model or a person names it, and its centre is the mean of its members'
  vectors.
- **First and later groupings.** The themes of a workspace's first grouping are `active`; those
  of later groupings are `proposed`, for a person to accept. A pass that needs several requests
  counts as one.
- **What a run never does.** It never changes an assignment that exists, never moves a segment
  and never applies a merge or a split: the analyst's suggestions are stored in
  `theme_suggestions` for a person. Theme ids stay what they are: the analyst's own ids for new
  themes are replaced by the app's.
- **Edits as rules.** `theme_rules` hold a person's edits as the package's rules (`rule-<id>` in
  a request). Edits name only assigned segments. Their assignments keep the edit in later runs.
  A rule that names a segment being sent goes with it, with the assignments and themes it
  names. A run that cannot obey a rule fails with `rule_conflict` and the rule's id in its counts,
  and stores nothing. The same holds for `search_budget` when the package gives up looking for
  a grouping that obeys them all.
- **Requests.** The protocol takes at most 262,144 bytes, so a request carries about a hundred
  segments with their 4 nearest open themes, centres and counts, filled to 240,000 bytes.
  Grouping starts with the earliest waiting segment and takes its nearest neighbours across
  the pass. A topic smaller than a request can be cut at a request's edge and stays unassigned
  until more of it arrives.
  Keywords use the first 8,192 characters of masked text and terms up to 64 letters.
  A run sends requests until the pass ends or `THEMES_JOB_SECONDS` is over, then queues the next run.
- **Stored** for each request in one transaction under the workspace's lock: the
  `analysis_runs` row (kind `themes_assign` or `themes_group`, the settings, the model, counts
  `segments_sent`, `assigned`, `unassigned`, `new_themes`, `suggestions`), the assignments, the new
  themes and the suggestions. The store checks the model, rules, assignments and candidates
  again under the lock for the ids sent. A change retries the batch up to three times immediately
  and counts segments placed elsewhere as `assigned_elsewhere`. A zero mean leaves the centre,
  its model and the new distances null.
  A rebuild refreshes centres, removes merge suggestions and makes checks for the old model expire.
  A fresh merge suggestion replaces the one for the same pair in either order. The app
  skips a merge suggestion when a rule keeps the two themes apart.
- **Failures** end the run with a code in a failed `analysis_runs` row and nothing else stored:
  `analyst_busy`, `analyst_unreachable`, `analyst_slow` and `changed_meanwhile` queue the job
  again after a minute; `analyst_failed`, `analyst_invalid_answer` and `no_embedding_model` wait
  for the next scheduled run; `analyst_not_configured`, `analyst_refused`, `engine_unavailable`,
  `rule_conflict` and `search_budget` need a maintainer or a person, so the schedule leaves the
  affected mode alone for an hour after one. Retries of a busy or unreachable analyst use masking's waits (`MASK_RETRIES`,
  `MASK_RETRY_BASE_MS`, `MASK_RETRY_MAX_MS`).
- **Jobs.** `App\Jobs\GroupWorkspaceJob` is a workspace job whose payload is the workspace id, the
  mode, two ids and whether the schedule sent it. The database queue admits one waiting or running job per workspace and mode.
  Each batch saves the cursor, first run, model and upper segment id with the assignments.
  A worker retry or the next schedule resumes an unfinished pass. A job has three attempts. `php artisan
  themes:queue assign` runs every five minutes and `php artisan themes:queue group` on
  `THEMES_GROUP_CRON`; each lists the workspaces through `app_workspace_ids()` and queues a job
  where segments wait.
- **Not built.** Grouping every segment afresh (the package's re-grouping) needs every assigned
  vector in one request, which the protocol's size limit does not allow; it waits for the analyst
  to read vectors from the database.
- **Settings refused at boot.** An unknown engine, a bound outside 0 to 2, a group size or number
  of groups outside 1 to 1,000, a schedule that is not a cron expression, `THEMES_TASK_TIMEOUT_MS`
  outside 100 to 298,000, a `THEMES_JOB_TIMEOUT` too short to wait out one request started at the
  end of `THEMES_JOB_SECONDS`, or a `QUEUE_RETRY_AFTER` not above it.

### Naming and edits

A grouping job that made themes queues `NameWorkspaceJob`. The schedule also runs
`themes:queue name` every five minutes. The database queue admits one waiting or running
naming job per workspace. Each request sends the keywords and up to eight masked segments
of an open theme awaiting a model name. The closest vectors of the current model come first,
with ties by segment id. Without a direction the order is by id. Text is cut at 500 characters.
The call runs outside the lock. The store checks the version, status, author and membership
again under the workspace lock before saving the name, description, ids of all the
segments sent and the chosen exemplars together. The input ids stay on the original
theme after a merge, move or split. A rename keeps them because the description stays.

Each attempt records a `themes_name` run with counts, a failure code if any and a short
model identifier when safe. The job takes the fewest failures first, then the lowest id.
A missing configuration, a redirect or a 401, 403 or 404 holds the workspace for an hour.
A busy or unreachable server retries after a minute without charging the theme. A refusal
of the content or size, a timeout, a failed job or an invalid answer counts against that
theme. After a timeout or failed job the next request also waits a minute. A refusal or
invalid answer lets the job continue straight away. Three failures leave the keywords in
place until grouping adds a member or a person names the theme. A person's name takes precedence,
including when a request is already in flight.

Theme lists and details return `id`, `name`, `keywords`, `description`, `named_by`, `status`,
`member_count`, `version` and `merged_into_id`. The count uses the same assignments as the
segment list. With `board=1` the list returns one page for each status under `data`, with
independent cursors named by status. Each exemplar, example and member has `spans` clipped to
its own masked text. Each span gives only `start`, `end` (exclusive) and `label`. The offsets count
Unicode code points from the start of the segment. The app reads spans for the whole batch
together. A merge suggestion gives the other theme's id, name, status, version and member count.
A split suggestion gives its id for the preview. A new split suggestion replaces the previous
one for the same theme. The old id then gives 409 `stale_theme`.

A preview reads one snapshot. Each group has `ids`, `count` and up to three `examples`.
With `suggestion_id` the preview takes the run's own parts in order, drops members no longer
in the theme and skips empty parts. The preview gives `part_count` before limiting the groups
to the first five. For a manual split it counts the computed groups. Using a suggestion clears
it, including any parts beyond the first five. With `group` (numbered from
one) it also gives a page of that group's `members`, with the usual cursor and total.
The app reads the examples for all groups together.

Each edit takes the current `version` and returns the updated theme and
`destinations` (ids). A stale version gives 409 `stale_theme`. Missing or foreign ids give
404. Each edit advances the version of every theme it changes. Saving a model name also
advances it. Assigning members, updating counts or centres and rebuilding vectors leave
it alone. An optional `suggestion_id` on a merge or split must belong to that edit. A rename
takes one line of 1 to 80 characters without controls, bidirectional or zero-width characters.
The bridge masks it before the write. A masking failure gives 503 `masking_failed`.
The limit includes the labels that replace personal details. A masked name over 80 characters gives 422 `invalid_name`.

The workspace lock covers the edit, its rules and a single audit entry with the person's
id, theme id and action. The newest edit wins. The app removes moved members from earlier
rules they would break and drops empty groups and rules that no longer constrain anything.
A merge carries pins to the destination and combines joined groups in the rule that kept
them apart. The combined group stays separate from every other group in that rule.
Archive keeps the members. Merge includes members that joined before the write, keeps the destination and holds the combined members
together. Later segments near the merged theme's old centre
may be proposed again as a new theme. Move and split pin their members to their new themes.
A split also keeps its parts apart. The unpicked members stay. A single picked group leaves at least one member behind. All groups may be picked together.
The app computes deterministic k-means over the current vectors because a whole theme can
exceed the analyst's request limit. Edits recompute the affected means from the members.

## Theme board

The board takes the comment filter except `q`, `theme` and `theme_sentiment`. Its `data.comments`
counts every matching comment, including those with no segments. The `themes` page lists active
and proposed themes by decreasing `mentions`, then increasing `id`, including zero counts.
Each row gives `id`, `name`, `status`, `version`, `named_by`, `mentions`, `negative`, `mixed`,
`week_start`, `ratio` and `alert`. The `unassigned` counts use the same rules for all unassigned
segments of each comment. Archived assignments stay assigned. The page carries `meta.total` for
open themes and `meta.query` with the applied filter and next cursor.

The board reads one repeatable-read snapshot. The period applies to the counts. The ratio uses
the latest finished week of the workspace's trend series and keeps the other filters. With no
dated comments the week and ratio are null. The alert flag reports a stored alert for the week
across the whole workspace. The board gives `processing` as for the trend.

## Trends

The eighth stage counts comments by `commented_at` from Monday to Sunday in UTC. A comment
without a date belongs to no week. A mention is one comment with at least one segment in
a theme. The share divides mentions by all comments that week, including those with no
theme. A week without comments has a null share. The count uses the workspace's current
sentiment model. A mention is negative when all its labelled segments in that theme are
negative, mixed when their labels disagree. With no labels it counts only as a mention.

The trend divides the week's share by the mean of the preceding four weekly shares.
Weeks without comments leave the mean. With no shares to average, or no comments this
week, the ratio is null. An empty week still shows the mean when there is one. A positive
share after a zero mean gives `new`. Two zero shares give a null ratio. The app compares
exact fractions from the counts.

The trend answer gives `theme` (id, name and status), `weeks` in date order and `alerts`
in that range, newest first. The latest comment dated from 1 January 1970 to now sets
the last week. Without one both lists are empty. Counts exclude future dates.
Each week gives `week_start`, `finished`, `mentions`, `negative`,
`mixed`, `comments`, `share`, `baseline_share` and `ratio`.
The app reads the four earlier weeks even for a request for one week. Only the requested
weeks set the period, so the count ignores dates in a comment filter. An unfinished
week can show a rise but raises no alert.

An owner can set `trend_factor` from 1.1 to 100 with up to two decimal places (default
1.5) and `trend_minimum` from 1 to 1,000,000 whole mentions (default 20). A change
records `workspace.trend_updated` in the audit log and queues a check. A finished week
raises an alert when it meets the minimum and its ratio reaches the factor or is `new`.

Each alert gives `id`, `week_start` and `figures` with the original `mentions`, `comments`,
`share`, `baseline_share`, `ratio`, `factor` and `minimum`. Later counts and settings
leave these figures in place. The alert list adds the current `theme` and pages by week
then id, both descending. It includes active and proposed themes by default. Set
`status` to `merged` or `archived` to see those alerts.

The trend answer gives `data.processing` and the alert list gives `meta.processing`.
When true, counts can still change and the app waits before raising alerts. A queued,
running or parsed import holds the check, including one held for a person. An upload
awaiting a mapping, a finished import and a failed import leave it free. A saved group
pass holds alerts until it ends, even when it needs a person or a maintainer to act.
The schedule resumes it even if the last batch left no segments to group.
With an open theme, the check also waits for unassigned segments with a current vector
and no offer under that model, or without a current vector if the text fits the bridge
and contains more than white space. An offer that finds no match counts.

## Queue and console

- At 01:15 UTC each day `php artisan retention:queue` queues one `RetainCommentsJob`
  for each workspace with retention on, unless one is waiting or working.
  Each job locks the workspace, reads its current setting and deletes at most
  `retention.batch_size` comments (500 by default), oldest first with ties by id.
  Sources and imports are locked in id order after the workspace.
  If more are due, the transaction also queues the next job. A backlog can therefore
  finish in one day while other work takes turns between batches. Switching off
  or erasing the workspace stops the next batch. A longer period protects any comments
  now within it. A failed job waits 60 seconds between attempts. A delayed job still
  occupies the workspace's place in the queue. A third failure goes to `failed_jobs`.
  The next daily check picks up what remains.

- `TrendWorkspaceJob` checks the four latest finished weeks up to the latest dated
  comment at or before now. It checks active and proposed themes in one transaction
  under the workspace lock. The 30-second job sets local limits of 15 seconds per
  statement and 7.5 seconds per lock wait. A check that stored alerts records their
  count in a `trend` run. The job skips weeks that already have an alert for the
  theme, so a second check of the same data leaves the alerts and runs as they are.
  A check with no dated comments returns at once. The queue records a final failure
  in `failed_jobs`.

  Every completed grouping or assignment pass queues one check, even with no placements.
  Each merge, split, move or change to a trend setting also queues one check.
  The app dispatches these jobs after the transaction commits. On the synchronous
  queue a failed check leaves the committed change in place and the request succeeds.

  `php artisan trends:queue` runs daily at midnight UTC and queues one check for each
  workspace. It tries again after a failure or a dispatch lost between the commit and
  the queue. It also covers an import ending last.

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
- A final failure leaves a row in `failed_jobs` unless the workspace is gone. It records its class, its workspace id, the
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
- `php artisan evaluation:predict {mask|sentiment|segment|embed} --input=PATH --output=PATH` reads JSON
  Lines with a string id and text. Use `-` for standard input. The output and its
  `.json` record must be new files on a filesystem that supports hard links. Masking
  writes masked text and spans in original code points. `--min-score` overrides the
  setting for this run. Sentiment takes evaluation text as supplied and writes labels.
  It refuses blanks and comments above the stage limit. Use only the evaluation sets
  here. The command uses no workspace, tables or queue. It reports the model, manifest
  hashes, settings and count on standard error. The fixture alone uses `--demo` with
  the three demo identities and no model files. A bad line gives its number, a stage
  failure its code and item id. A refusal leaves no partial output. Each record gives
  monotonic wall seconds for prediction. Segment needs no bridge. It writes start and
  exclusive end offsets in code points. Use `--clauses=on` or `--clauses=off` to override
  the app setting for this run. Embed uses the app's windows and batch checks and
  writes one base64 vector of 384 little-endian 32-bit floats per id. The app stores
  windows separately. For a text with several windows the command checks all of
  them and returns window zero.
- `php artisan workspace:probe --workspace=<id>` counts the members the command can read and
  queues a job that logs what the worker can read, through the model and with bare SQL. With
  `--without-context` the job carries no workspace and must log zero for both. The check uses it.
- `php artisan demo:seed --owner=EMAIL --file=PATH [--rows=N] [--wait] [--wait-seconds=S]
  [--temporary-directory=PATH]` loads the demo workspace from the Bitext customer support file
  (`scripts/demo_seed.sh` fetches and checks it, and streams it into this in the app container
  with `--file=-`; see
  `scripts/README.md`). It takes only the pinned file: the input, from standard input or a
  regular file given by its path with `--file` (a URL or another stream wrapper is refused
  unopened), is copied first, and one whose size or SHA-256 differs from the
  pin, a cut-off one included, is refused with exit 2 before anything is written. It reads that
  copy and refuses one without the columns `instruction`, `category` and `intent`. It takes `N` rows (10,000 unless given, at least 1 and at most the
  file's rows) with a fixed seed, writes them as a CSV file with a header row to a temporary file,
  and imports that through `App\Imports\ImportIntake`, the code the upload endpoint uses: the same
  checks, fingerprint, upload disk, queued job and masking.
  - **Temporary files.** It copies its input into a temporary file of its own, at most one byte
    more than the pinned file, and removes that copy as it removes every other. Each run makes a directory of its own for its temporary files, mode 700, and writes
    its process id into a file `owner` in it: `demo-seed-` and a random part in the system's
    temporary directory, or the path given with `--temporary-directory`. That path must be
    directly in the system's temporary directory, with a name that starts with `demo-seed-`, and
    must not exist yet; any other is refused with exit 2, and one that exists is left alone. A run
    only ever uses the directory it made. The files are removed as soon as the upload disk has its copy, and the whole directory on
    every exit, a refusal or a failure included; the original text is kept nowhere else. A file or
    directory it cannot remove is named by its path, and the command exits 1. At start it removes
    the `demo-seed-*` directories of its own account that a stopped run left: those older than
    three hours with no `owner` file or whose process is no longer running, so never one of a
    running run. It removes no single file and nothing else.
  - It makes only what a person would make through the API: a workspace with the account of
    `--owner` as its owner, a source named "Bitext customer support sample" with `instruction` as
    the text and `category` and `intent` as labels, and one import. The account must exist; the
    command creates none, sets no password and prints no secret. No id, date, rating or language
    is mapped: the dataset has none, and none is invented. The text is synthetic.
  - The demo workspace is found again by `workspaces.demo`, a marker only this command sets, among
    the workspaces the account owns; a workspace a person made, whatever its name, is never chosen,
    and neither is another account's demo workspace the account was invited to. The source is
    found by `sources.demo`, the same kind of marker, inside that workspace under its lock, so a
    source a person renamed is still the demo's. No request sets or clears either marker. The
    import is found by the upload's own rule: the same file to the same source is answered with the
    earlier import while its fingerprint still matches. So a second run with the same `--rows` adds nothing and queues nothing; another
    `--rows` is a second import. An import that failed is left out of that rule on purpose, as for
    any upload, so a run after a failed import starts a new one: that is how a failure is retried.
  - **Who may seed.** Every write (the source, the upload, the start) checks, in its own
    transaction and under the membership lock, that the account is still an owner of the demo
    workspace. An account demoted since the workspace was found is refused with exit 2, and nothing
    is written from that step on.
  - If another run started the same import and its upload is already gone, the command follows that
    import instead of failing.
  - It prints ids, counts, status codes and the paths of its own temporary files, never a row's
    text. With `--wait` it follows the import and prints the rows stored, quarantined, duplicate
    and pending. It exits 0 when the import finished, 1 when it failed or the seed stopped, 2 for
    refused options, an unknown account, an account that is not an owner of the demo workspace or
    a file not in the Bitext layout, 3 when masking waits, and 4 when the import has not ended
    within `--wait-seconds` (1800 unless given). For 3 it says which case it is: **paused for the
    bridge**, which goes on by itself once the bridge answers, or **a row held for review**, which
    waits for an owner or editor to skip or resume that row (`POST
    /workspaces/{workspace}/imports/{import}/skip` or `/resume`, naming the hold) before the hold
    runs out. With 3 or 4 a second run follows the import.

The worker is the production image with another command:

```
docker run --env-file <settings> --stop-timeout 90 <image> php artisan queue:work --tries=3
```

- It needs the same settings as the web process (`APP_KEY`, `DB_*`, `LOG_*`, `QUEUE_*`,
  `IMPORT_*`), the bridge's (`BRIDGE_*`, `MASK_*`, `EMBED_*`, `SENTIMENT_*`), the analyst's
  (`ANALYST_*`, `THEMES_*`), the same upload volume, and never `MIGRATE_ON_START` or `DB_MIGRATION_*`.
- **Stop grace period.** A worker that is told to stop finishes its job first. A job may run for its
  own timeout, or for 60 seconds (the worker's `--timeout`) without one; the longest by default is
  grouping's 85 seconds (`THEMES_JOB_TIMEOUT`). Docker waits 10 seconds by default before it kills
  the container, which would cut a job off; `--stop-timeout 90` (`stop_grace_period` in Compose)
  gives the job its time. Keep it above the longest job timeout if you raise one.
- **Health.** It listens on no port; `/healthz` and `/readyz` belong to the web process. Every
  turn of the worker's loop touches `QUEUE_HEARTBEAT_FILE`, and the image's health check fails
  once that file is older than `QUEUE_HEARTBEAT_MAX_AGE` seconds, so a worker that hangs or is
  stopped turns unhealthy. The loop does not turn during a job: keep the age above the longest job timeout.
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
| `IMPORT_FAILED_UPLOAD_HOURS` | `24` | The upload of a failed import is deleted within this many hours of the failure; an import never started, or with no step forward for as long, fails and loses its upload; so does an import masking has held this long with nobody acting |
| `LIMIT_UPLOADS_PER_USER` | `10` | File uploads per minute for one person, on top of the API's limits |
| `BRIDGE_URL`, `BRIDGE_TOKEN` | none | The bridge worker's address (an HTTP(S) origin) and its service token, read by the bridge's own Laravel provider. Without them masking pauses (`bridge_not_configured`) |
| `BRIDGE_REQUEST_TIMEOUT_MS` | `2000` | The longest one HTTP call to the bridge may take |
| `MASK_MAX_TEXT_CHARS` | `8192` | Longest text sent to the bridge in one piece, in characters; the bridge's own limit, which a longer comment is split to fit |
| `MASK_ENTITIES`, `MASK_MIN_SCORE` | `PER`, `0.85` | What the bridge's model masks besides its rules (any of `PER`, `ORG`, `LOC`, comma separated; empty for rules only), and its threshold |
| `MASK_TASK_TIMEOUT_MS` | `20000` | The bridge's deadline for one text, its queue time included |
| `MASK_TEXTS_PER_JOB` | `32` | Texts sent to the bridge in one job, of one row or several in row order: 1 to 32 (the client's limit); 1 gives every text a job of its own. Outside that range masking pauses (`bridge_not_configured`) |
| `MASK_BATCH_ROWS` | `100` | Pending rows one run reads from the upload in one pass |
| `MASK_JOB_SECONDS`, `MASK_JOB_TIMEOUT` | `40`, `55` | How long one run of the masking job starts new rows, and when the worker ends it (the job's own timeout, in place of the worker's `--timeout`). The app refuses to boot unless the first is above `BRIDGE_REQUEST_TIMEOUT_MS` plus 2 seconds, the second at least the first plus 5, and `QUEUE_RETRY_AFTER` above the second |
| `MASK_RETRIES` | `3` | Retries of one bridge job on a busy, unreachable or slow bridge before the import pauses, and how many of a row's jobs may end without an answer (since its last resume) before the row holds its import for a person. The masking job's own attempts are fixed at three |
| `MASK_RETRY_BASE_MS`, `MASK_RETRY_MAX_MS` | `250`, `4000` | The first wait before a retry, doubling up to the second; a bridge that asks for longer pauses the import |
| `MASK_PAUSE_SECONDS` | `60` | How long a paused import waits before its next run, when the bridge gave no `Retry-After` |
| `MASK_MODEL_MANIFEST_DIR` | empty | The folder of the bridge's model files (`models` in its cache volume), whose `manifest.json` files give the revision and file hashes the `models` registry records; the stack mounts it read-only into the worker. Empty pauses masking |
| `SEGMENT_CLAUSES` | `true` | `false` switches the clause rules off: a segment is then a whole sentence |
| `SEGMENT_DEFAULT_LANGUAGE` | `en` | The language whose clause rules cut a comment that names none |
| `EMBED_WINDOW_CHARS` | `512` | Longest window of a long comment, in characters; a comment no longer is one window. 1 to 8192, or the app refuses to boot. See "Embedding" for how the default was chosen |
| `EMBED_BATCH_TEXTS` | `32` | Texts to one bridge job, 1 to 32 |
| `EMBED_TASK_TIMEOUT_MS` | `20000` | The bridge's deadline for one embed job, its queue time included; 100 to 298000 |
| `EMBED_JOB_SECONDS`, `EMBED_JOB_TIMEOUT` | `MASK_JOB_SECONDS`, `MASK_JOB_TIMEOUT` | How long one run of the embedding job starts new batches, and when the worker ends it; the masking job's unless set, since one worker runs both. Refused at boot as those are |
| `EMBED_MODEL_MANIFEST_DIR` | `MASK_MODEL_MANIFEST_DIR` | The folder whose `embed/manifest.json` names the embedding model's files; the bridge's model fetch writes it beside the masking models' manifests, so the default is the same folder. Empty pauses embedding |
| `SENTIMENT_TEXT_CHARS` | `1020` | Longest direct classification in code points, 1 to 8192 |
| `SENTIMENT_BATCH_TEXTS` | `32` | Texts per classify job, 1 to 32 |
| `SENTIMENT_TASK_TIMEOUT_MS` | `EMBED_TASK_TIMEOUT_MS`, then `20000` | Deadline including queue time, 100 to 298000 ms |
| `SENTIMENT_JOB_SECONDS`, `SENTIMENT_JOB_TIMEOUT` | `EMBED_JOB_SECONDS`, `EMBED_JOB_TIMEOUT`, then the corresponding `MASK_JOB_SECONDS`, `MASK_JOB_TIMEOUT` | Time to start batches and worker timeout. The app checks the same bounds at boot as for embedding |
| `SENTIMENT_MODEL_MANIFEST_DIR` | `MASK_MODEL_MANIFEST_DIR` | Folder containing `classify/manifest.json`. Empty pauses sentiment |
| `RETRIEVAL_TIMEOUT_MS` | `5000` | The time budget of one search; a search over it answers 503 and writes no record |
| `RETRIEVAL_RERANK_TIMEOUT_MS` | `5000` | The time budget of the bridge's rerank step in Ask, 1 to 300000; every request of the step ends inside it and takes at most `BRIDGE_REQUEST_TIMEOUT_MS`, the job's own deadline is what is left less one request timeout, a job no longer waited for is cancelled while time is left, and a later answer fails the search, which writes no record |
| `ASK_SEARCH` | `vector` | How Ask finds comments: `vector` takes those nearest the question, `fused` merges them with a keyword search. Any other value is refused when a search is built |
| `ASK_RERANK` | `true` | With `ASK_SEARCH=fused` only: Ask reranks the fused candidates through the bridge's `rerank` task and keeps the best 10 by its score; `false` keeps the best 10 of the fused list. A value other than true or false is refused when a search is built |
| `RETRIEVAL_QUERY_DIGEST`, `RETRIEVAL_QUERY_DIGEST_KEY` | `false`, none | With the digest on, each search record keeps an HMAC-SHA-256 of the words, keyed with the secret (at least 32 bytes), so equal searches can be told apart without reading them; with it on and no key, every search is refused |
| `ANALYST_URL`, `ANALYST_TOKEN` | none | The analyst's address (an HTTP(S) origin) and its service token. Without them grouping fails with `analyst_not_configured` |
| `ANALYST_REQUEST_TIMEOUT_MS` | `2000` | The longest one HTTP call to the analyst may take |
| `THEMES_ENGINE` | `plain` | The themes package's engine for new groups: `plain`, `standard` or `own`; sent with each request |
| `THEMES_BOUND` | `0.3` | The maximum cosine distance for joining a theme and for a block from its new plain group's centre |
| `THEMES_MIN_GROUP_SIZE` | `3` | The fewest segments of a new theme |
| `THEMES_GROUPS` | `8` | The most new themes the plain engine can make in one request |
| `THEMES_GROUP_CRON` | `30 2 * * *` | When the scheduled grouping runs (UTC) |
| `THEMES_TASK_TIMEOUT_MS` | `30000` | The analyst's deadline for one request, its queue time included; 100 to 298000 |
| `THEMES_NAME_TASK_TIMEOUT_MS` | `60000` | Naming deadline including queue time, 100 to 298000 milliseconds. The Compose stack does not pass this setting yet |
| `THEMES_NAME_JOB_SECONDS`, `THEMES_NAME_JOB_TIMEOUT` | `5`, `75` | Seconds to start requests and to finish the job. The latter must fit a full call after the former and be below `QUEUE_RETRY_AFTER`. The Compose stack does not pass either setting yet |
| `THEMES_JOB_SECONDS`, `THEMES_JOB_TIMEOUT` | `40`, `85` | How long one run of the grouping job starts new requests, and when the worker ends it |
| `MIGRATE_ON_START` | `0` | `1` on one container or a one-off run: it runs the migrations at start, as the owning role |

A request over a limit answers 429, with `Retry-After` except where a hidden sign-in limit refused it
(see below). Passwords are 12 characters or more and at
most 72 bytes, the length bcrypt reads.

**How limits are counted.** Every limit (sign-in, per token, per person, uploads, exports, bad tokens per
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
client that the email has had many attempts lately, from anywhere, and not when that ends.
This 429 is kept on purpose rather than answered as a wrong password: every email is counted
alike, whether or not an account has it, so it reveals attempts but no account, and a client still
learns that waiting helps. Keys are stored as an HMAC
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
  `users`. It can call the lookup functions: `app_memberships_of` answers for any person id, and `app_workspace_ids` lists every workspace's id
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
a throwaway PostgreSQL, in which it first makes the three roles from `database/roles.sql`: the tests
migrate as the owning role and run as the application role. It then builds the production image
and boots it against that PostgreSQL. As the web process: the migrations run as the owning role,
the configuration and routes are cached, `/healthz` and `/readyz` must answer 200 as the
application role, and the owning role's password must be in neither the cached configuration nor
the server's environment. As a queue worker: two `workspace:probe` jobs are queued, and the
worker must run the one with a workspace inside it and the one without reading no rows, empty the
queue, and pass the image's health check. Everything it created is removed; anything left is
reported and fails the run.

The masking, embedding and sentiment tests need no model files: a stub bridge in `tests/Support` speaks the protocol for `redact`, `embed` and `classify` (in
the test process, and over HTTP for the worker test). `CHECK_BRIDGE=1` adds a step against the
real bridge worker: it fetches the pinned models (about 742 MiB, into a volume of the run, or into
the folder `CHECK_BRIDGE_MODELS` names by its absolute path, so they are fetched once), starts the
bridge's published ONNX image on the run's network (pulled if it is missing, and then removed with
the run), imports a small CSV file with planted fake names, emails and phone numbers through a
queue worker, and shows the comments stored masked, with the model revisions and file hashes from
the fetch's manifests in the registry. It also checks sentiment on two planted comments and their
segments, reranks 100 comments and prints the time that took (`vendor/bin/pest tests/Bridge`, a folder `phpunit.xml` does
not list, so the ordinary run leaves it out). `bash scripts/check.sh` runs it too when
`CHECK_BRIDGE=1` is set. It is not part of the ordinary check because of that download.

`CHECK_ANALYST=1` builds the analyst image with this repository's themes package, starts it
on the check network and runs `tests/Analyst/ThemeTransportTest.php` through the real transport.
The test groups 48 orthogonal vectors into 48 themes and checks their names. The check removes
the container and image when it ends.

The tests drop every table, so they refuse to run unless the database is named `*_test`.
`migrate:fresh` drops tables but not functions, and the retrieval package refuses to take over a
function of its name, so the tests drop its `retrieval_searches_refuse_update()` first. It leaves other schemas alone too,
so they drop `public_checkpoints`. Do both before running `migrate:fresh` by hand on a development database. They
write through the default connection, through `migration` (which drops and rebuilds the tables)
and through their own copy of it, and each can be pointed elsewhere by its own settings; so the
server behind each is asked, and the suite refuses to start unless all name the one database. In
a test database only, a policy on `workspaces` lets the tests list the workspace ids while a
test-only setting is on, so a test can look for rows in every workspace. A
skipped, incomplete or risky test, or a warning, fails the run. To run them outside the check,
the database needs the three roles and the extension, and the environment `DB_USERNAME`,
`DB_PASSWORD`, `DB_MIGRATION_USERNAME` and `DB_MIGRATION_PASSWORD`; `phpunit.xml` has the names
the check uses. One test also needs a third role, named by `DB_DEFAULTED_USERNAME`: a member of
the application role, with the same password, whose own default sets `app.workspace_id` (only a
superuser can give a role that default; `scripts/check_app.sh` shows the two statements).

The default target of the `Dockerfile` is the production image: php-fpm on port 9000 for a front
proxy that speaks FastCGI, or the queue worker when started with `php artisan queue:work`. Its
entrypoint builds the framework caches and runs the migrations only where `MIGRATE_ON_START=1`;
set it on one container or a one-off run, never on every replica and never on a worker.
