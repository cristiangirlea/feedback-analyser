# web

The Next.js front end of the feedback analyser. What exists: sign-in, sign-out, a workspace
switch, an empty home page for the workspace, the first stage of the pipeline (sources, uploads
with a column chooser, and the import report), the comment browser, theme board, theme editing, Ask and the approval queue. There is no
registration screen, no invitation screen and no member management yet.

Next.js 16 and React 19, TypeScript in strict mode, ESLint, Tailwind CSS. Every dependency is pinned
exactly and `package-lock.json` is committed. What only the build needs is a development dependency.

## How it is built

- **One origin, no token in the browser's script.** The browser talks only to this server. Sign-in
  is `POST /session/login`, which calls the API and keeps its token in the cookie `fa_session`:
  `HttpOnly`, `SameSite=Strict`, path `/`, `Secure` everywhere except `next dev`, with the token's own
  expiry (read from the API's token list; if that cannot be read, `SESSION_FALLBACK_SECONDS`, 30 days
  by default). Pages read the cookie on the server and call the API with the bearer token. Nothing
  from the API is cached between people.
- **Pages:** `/login`, `/` (the workspace's empty home), `/workspaces` (the switch), and for
  imports:

  | Page | Shows |
  | --- | --- |
  | `/workspaces/erase` | An owner confirms the current workspace name and their own password before erasing it |
  | `/sources` | The sources of the workspace, and for an editor or owner the form that makes one |
  | `/sources/{id}` | A source and its imports, each with its status and counts |
  | `/sources/{id}/upload` | The form that uploads one file, with a box, ticked at first, that says its first row holds the column names |
  | `/sources/{id}/delete` | For an owner: the question before a deletion, with a box to tick |
  | `/imports/{id}/mapping` | The column chooser, built from the API's preview of the uploaded file: column names only, never a value. For a file with no rows it offers to start with the columns saved for the source, or says there is nothing to map |
  | `/imports/{id}` | The report: when the file was uploaded, its format and size, status, the four counts, and the rows behind the count the address names. When masking holds the import, the line and reason of the held row, and for an editor or an owner two buttons: skip the row, or try it again |
  | `/comments` | The comments of the filter the address names, the number of them, and a form for the filter and the search words |
  | `/comments/{id}` | One comment: its text with the masked parts as labels, its source, the import that added it, its date, rating, language and labels |
  | `/themes` | Counts, negative shares, weekly trends and alerts for open themes, with proposals under New and a row for Unassigned |
  | `/themes/list` | Active, proposed, archived and merged themes, each status paged separately. The segment count opens the members of that theme |
  | `/themes/{id}` | The name and who chose it, description, keywords, examples, suggestions and paged segments. An editor or owner can accept a proposal, rename a theme or move selected segments to another open theme |
  | `/themes/{id}/archive` | The question before closing a theme to new members |
  | `/themes/{id}/merge` | The choice of destination, then both names and counts before confirmation |
  | `/themes/{id}/split` | A choice of two to five groups or a suggested split, with examples and boxes to tick before confirmation |
  | `/ask` | A question and the comment filters, then earlier questions in reverse order |
  | `/ask/{id}` | The masked question, filters, answer with numbered citations or refusal, figures and shared rating |
  | `/investigations` | The queue, newest first, with status filters, the number awaiting approval and links to later pages |
  | `/investigations/{id}` | One investigation, its figures and evidence, the draft when available and downloads after approval |

  The source page also shows how many comments are stored from the source, and the number opens
  them.

- **Handlers** (under `/session` and `/actions`, never `/api`, which belongs to the API), all `POST`:

  | Handler | Takes | Answers |
  | --- | --- | --- |
  | `/session/login` | JSON from the page's script, or an ordinary form post | JSON, or for a form a redirect to `/` or to `/login?error=...` |
  | `/session/logout` | a form post | a redirect to `/login`; the cookie is always cleared |
  | `/session/switch` | a form post | a redirect to `/` or to `/workspaces?error=...` |
  | `/actions/workspaces/erase` | a form post with workspace id, name and password | A refusal at the form or, on success, sign-out and a notice at sign-in |
  | `/actions/sources` | a form post | a redirect to `/sources`, with a notice or `?error=...` |
  | `/actions/sources/{id}/delete` | a form post with the box ticked | a redirect to `/sources`, or back to the question with `?error=...` |
  | `/actions/upload/{id}` | a multipart form post with one file | a redirect to the column chooser, to the earlier import of the same file, or back with `?error=...` |
  | `/actions/imports/{id}/start` | a form post that names each column by its place in the preview, or asks for the columns saved on the source | a redirect to the report, or back to the chooser with `?error=...` |
  | `/actions/imports/{id}/skip`, `/actions/imports/{id}/resume` | a form post from the report of a held import | a redirect to the report with a notice, or with `?error=not-held` when the hold had already ended, `changed` when another hold holds the import now, `expired` when the hold ran out and the import failed, `forbidden` or `unreachable`. The form carries the id of the hold the page showed |
  | `/actions/themes/{id}/{action}` | A form for `accept`, `archive`, `rename`, `merge`, `move` or `split` with the version shown | A successful acceptance returns to the list. Other edits return to the theme. A stale choice changes nothing and needs a fresh choice |
  | `/actions/themes/{id}/investigations` | A form with an optional alert id or week | A redirect to the investigation or a message on the theme |
  | `/actions/ask` | A form with a question and filters | The stored id or a problem code for the open form, or a redirect for a plain post |
  | `/actions/ask/{id}/feedback` | Up, down or remove | A redirect to the question with the new rating or a problem code |
  | `/actions/investigations/{id}/{action}` | JSON for `draft`, `approve` or `reject` | The checked investigation or a refusal for the open form |

  Each one refuses a request whose `Origin` header is not exactly `SITE_ORIGIN` (403), a content
  type it does not take (415), a body over 8 KB (413) and a body that cannot be read (400), which
  includes a form whose percent-encoding does not decode to UTF-8. The draft handler accepts up to
  24 KB for the three text fields and six quotes in UTF-8. Ask allows 32 KB for a question
  and five labels after form encoding. The upload handler has its own
  bounds: a multipart body with a declared length (411 without one) of at most `UPLOAD_MAX_BYTES`
  and 64 KB for the form around the file.
- **A file passes through as a stream.** The upload handler does not parse the body and does not
  hold it: it hands the stream to the API, cut off if it carries more than it declared. What kind
  of file it is, is for the API to find out from the bytes. The proxy file would hold a request's
  body to read it, so this one route is left out of it; the production entry sets the fixed
  headers on its answers like on every other.
- **A number is a filter.** Each count on the report links to the rows it counts, and the address
  says which (`?show=rejected&reason=missing_text&cursor=...`). The count and the list are the
  API's, from one filter; this server adds up nothing. A row is its line in the file and a reason,
  never its content.
- **Comments are shown masked.** A comment's text is the API's masked text, and each masked part
  is shown as the label of its span, such as `[PERSON]` or `[EMAIL]`; where spans overlap, one
  part shows each label (`[PERSON/EMAIL]`), and spans that only touch stay two. The places come
  from the API's spans, which count Unicode code points, so the page counts code points too
  (`src/lib/masked.ts`), not the UTF-16 units of a JavaScript string. Nothing is read from the
  text to find a masked part, and the masked characters are never shown, whatever they are. A
  label that is not a plain code is shown as `[MASKED]`. A comment whose spans cannot be read is
  not shown at all.
- **The comment list is its address.** `/comments?workspace=7&source=2&from=2026-11-01&to=2026-11-30&rating=1&language=en&label[0][name]=product&label[0][value]=Shoes&q=late`
  lists what the API lists for the same filter and says how many there are; the number links to
  that address. Every list address names its workspace: an address without one is sent on to the
  same list of the current workspace, and one of another workspace shows that it belongs there,
  with a link to the same filter in the current workspace from its first page, never the current
  workspace's rows. A label filter carries its column as
  a value, so any column name, also `0` or `a]b`, reads back as itself. The site reads nothing of the address but the workspace: the production entry passes the query
  string on as it arrived (`entry/query.mjs`), before the framework decodes it, and the page
  forwards it to the API unread. The API alone reads it, and the page's form, captions and links
  come from the query the API says it applied, and its refusals are shown in its own words. After a
  refusal only the form is refilled, from the query that was sent (`src/lib/sent-filter.ts`), with
  the refused fields marked; it takes only what the form itself sends, and nothing else on the page
  is written from it. The form sends the filter with `GET`, so it works without script, and keeps the
  import and the label filters it has no field for. A source, a rating, a language or a label on
  a comment links to the list narrowed by it. With search words the list is the API's keyword
  search inside the filter, best match first, at most the 100 best matches; the page says when
  the API's limit was reached, and when the words were all too common to search for. Its pages
  follow the one search the first page ran.
- **The name of a file is never shown.** The API does not keep it, and no page asks for it: an
  import is told by its upload time, its format and its size. Column names are shown as they
  are, which is why the upload asks whether the first row holds them: a first row that is a
  comment is uploaded with the box unticked, and the columns are then named by position. The
  same file uploaded again with the box the other way is a new upload: the one before it, if it
  was never started, is gone, and its page with the names it showed with it.
- **The role only hides forms.** A viewer is shown no upload, delete, column, question
  or rating form, and an editor no delete form; whether a request is allowed is the API's
  answer, also when a handler is called directly.
- **The cookie is cleared** at sign-out, after a successful erase and when the API
  answers 401 for this token (the proxy does this for pages, the switch and erase handlers
  for their own requests). No address clears it on a plain visit. The API's status is judged before
  its body, so a 401 with an empty or unreadable body counts the same. A 401 that arrives later in
  the same page (the token was revoked in between) sends the person to `/login?expired=1`, and
  that request clears the cookie.
  A 401 that ends the long wait for an answer clears nothing: another tab can have put
  a newer session in the cookie.
- **Forms never put a password in an address.** Forms for changes have `method="post"` and the
  handler as `action`. Editing and deciding on a draft need script to keep refused text in the page.
- **Refusals use the site’s own words.** Messages are written here and chosen by the API's
  status and error key; a person and a workspace are rebuilt from named fields (`id`, `name`,
  `role`; `id`, `name`, `email`).
- **A limit names a time only when the API gave one.** When the API refuses for too many requests
  with a `Retry-After` of whole seconds, the page says to wait that long (at most an hour) and the
  sign-in handler's own answer carries the same `Retry-After`. When the API gives no usable
  `Retry-After`, as for a limit whose numbers it keeps to itself, the page says to try again later,
  with no number, and the handler's answer has no `Retry-After` either.
- **Sign-out always signs the browser out.** If the API could not be told, the sign-in page says
  that the old session stays valid there until it expires or is revoked.
- **Switching workspace asks for the password again, and is all or nothing.** The API issues a
  token for one workspace and only at sign-in. The handler signs in for the chosen workspace, then
  revokes the old token, and only then replaces the cookie. If the old token could not be revoked,
  it revokes the new one, keeps the cookie and says the switch did not happen. If the new one
  could not be revoked either, the message says that a sign-in for the other workspace may still
  be active and where to revoke it. The message is shown even when the page itself cannot be.
- **The current workspace does not depend on a list.** The site uses the membership
  matching the current workspace id from `/me`. If that membership falls outside the first
  page it reads the workspace by id. The switch lists the person's workspaces through the API's
  paged list, following its cursor for at most 20 pages at the API's page size (1,000 workspaces
  with the default of 50); beyond that the page says there are more than it lists.
- **Errors belong to their control.** A problem with a field is described on that field
  (`aria-describedby`, `aria-invalid` on it alone) and focus moves there. A failure of the service
  is an alert for the page.
- **Headers on every response:** `nosniff`, `Referrer-Policy: same-origin`, `X-Frame-Options: DENY`,
  a permissions policy, and a content security policy with `frame-ancestors 'none'`. Pages get a
  policy with a fresh nonce for scripts and styles (no `unsafe-inline`). The production entry
  (`entry/start.mjs`) sets the fixed headers before the framework sees a request, so its own
  redirects and errors carry them; `next.config.ts` and the proxy file set the same values. The
  page loads nothing from any other site, and telemetry is off.
- **The API is told the browser's address.** Every call to the API carries it in
  `X-Forwarded-For`. The production entry reads it from the connection. With `TRUSTED_PROXY_HOPS`
  above 0 the address is the one that many places from the end of the forwarded chain. That is
  correct only when the listener can be reached solely through that many proxies and each of them
  appends the address it saw. If the listener can also be reached directly, or the number is too
  high, a client can choose the address: leave it at 0 then.

## Settings

| Variable | Default | Meaning |
| --- | --- | --- |
| `SITE_ORIGIN` | none, required | This site's own origin as a browser writes it, such as `https://feedback.example.invalid`: scheme, host, and the port when it is not the default. The server does not start without it or with a malformed value |
| `API_INTERNAL_URL` | `http://localhost:8080` | Where this server reaches the API over the private network. Read on the server only |
| `TRUSTED_PROXY_HOPS` | `0` | How many proxies of the stack stand between the browser and this server. `0` uses the address of the connection. Set it above 0 only when the listener is reachable solely through that many proxies and each appends the address it saw; otherwise leave it at 0. A value that is not a whole number from 0 to 99 stops the start |
| `SESSION_FALLBACK_SECONDS` | `2592000` | Cookie life when the API does not name the token's expiry |
| `UPLOAD_MAX_BYTES` | `20971520` | Largest file the upload handler hands on (20 MiB). Keep it equal to the API's `IMPORT_MAX_FILE_BYTES`; the API applies its own limit whatever this one says |

## Not done yet

- Until the API is set to trust the front end's address, its per-address limits count the front
  end as one address.
- Signing in without script works for an account with one workspace. With several, the page
  says that a choice is needed, and making it needs the page's script.
- The workspace choice at sign-in is the API's list, which holds one page. Someone with more
  workspaces than that signs in to one of the listed ones and switches from there.
- A token that could not be revoked at sign-out can only be revoked through the API.
- The API cannot exchange one token for another, so a switch is a sign-in and a revocation. Two
  switches at the same moment, or an answer lost on the way back from the API, can leave a token
  live until it expires.
- A late answer for an old token can clear a newer session in another tab; the person signs in
  again.
- An answer the HTTP parser gives before any request exists, such as a 431, carries none of the
  headers above.
- A source cannot be renamed from the site, and its saved columns are changed only by choosing
  again with the next file; the API can do both.
- The report does not refresh itself while a file is being read; it offers a link to load it again.
- The column chooser does not show the kind and rough length of the first records that the API's preview
  also gives.
- The comment list offers no field for the import filter and the label filters: they enter the
  address through the links on a comment, and the list keeps them.

## Theme board

The board starts with all dates, including undated comments. The source and date form works without
script. It offers one page of sources at a time and keeps a chosen source in the address. Each page
shows proposals above active themes. A theme name opens its detail. The total, mentions, negative
count and mixed count open the comment browser with the same filter. Unassigned opens comments with
at least one unassigned segment. Its negative and mixed counts open the comments with that sentiment
among their unassigned segments.

The comment browser names the theme and marks its passages in the full comment. A mask stays
one label even when a passage crosses it. The browser announces the marked passages and links
back to the board with the other filters. Remove the theme to search by words.

Dates narrow counts. Trends use the latest finished week and the four before it. Alerts cover
the whole workspace. A notice says when processing can still change counts. The board normally uses
five API calls, including the session, the queue count and a source page. A comment list with a theme id
adds one call for the name.

## Theme edits

The forms work without script. Merge and move send the versions of both themes. A merge
includes any members that join before confirmation. A move returns to the same member page with a notice
under the Segments heading. If the page is now empty, it links to the first page.
After a failed rename the required field is empty and asks for the name again. The form
posts the name in the body. The limit includes the labels that replace personal details.

A suggested split ticks the first five surviving parts at most. When there are more, the page
says how many the run found and that it shows only the first five. Using the suggestion clears
it. A manual split offers groups computed from the current members. Each tick carries the
SHA-256 digest
of the numerically sorted segment ids joined by commas. The handler reads the same preview
again and matches every tick before sending the selected ids. A changed version or a missing
match stops the whole edit. The API checks the version and membership at the write.
The group count opens a page of those members with the same digest in the address.

Examples and member rows always mark masked parts from the segment's own spans. A repeated
cut of the same comment has its own offsets. Control and direction marks in theme text are
shown as spaces. The API supplies the name and count for every suggested merge. The
destination chooser reads one page per open status and links to further pages.

A signed-in page normally uses three calls for the session and queue count, including the
proxy check. A membership beyond the first page costs one more call. The theme list adds
one call for all four statuses. A theme adds one for its detail and one for the member page.
An open theme reads the trend for its alerts. Editing adds up to two calls for destinations.
A merged theme reads its destination. A post uses one identity check and one write.
Split also reads the preview.

## Ask

An editor can ask a question and rate the answers. A viewer reads the earlier questions, the
answers and the current rating, and sees no form, rating buttons or link to ask. The form shares the comment list's source, date,
rating and language fields. **Ask with these filters** on that list carries the import, labels,
theme and sentiment too. It leaves out search words. Questions about counts belong on the
theme board.

The question travels in the post body alone. The server waits up to five minutes for this one
API call. Keep any intervening proxy's response timeout at least that long. The button and a
live message show when a request is in progress. A failure keeps the form in the tab. If the
connection ends, check earlier questions before submitting again. The site never retries.
Without script the result opens in a new tab so the original form keeps its text without
the server sending it back. A stored answer or refusal opens by id.

Claim numbers lead to quotes. Deleted sources keep their numbers and lose the comment link.
The three counts come from the API. Each opens its query in this workspace's comment list,
except for the unlinked zero when an unmatched language or label was discarded. Those values
cannot be restored. The cited and read lists keep `question` and `part` through filtering and
paging. Remove the question to search by words. Rating works without script and a second
press of the selected button removes it for everyone.

## Investigations

An editor or owner can start an investigation on an open theme. The board links an alert
to its week on the theme page. That page lists the alerts returned by the 52-week trend.
The alert on the board also has a start button. The handler looks up its week in the trend
when pressed. Both buttons send the alert id to the API. A second start while work is under
way links to the queue.

The navigation links to the queue and the waiting count opens that status. The API gives
the count for the whole workspace even when the queue shows another status. Opening a row
keeps the filter and cursor for the return link. A queued or running investigation offers
a reload link and checks again every ten seconds while the tab is visible. It also does so
after a check that the API refused or did not answer, unless the session itself could not be read.

Figures show the two periods recorded with the draft. The counts open the current comments
for the same dates, theme and sentiment. Each surviving quote opens its comment in a new tab.
An editor or owner can change the pending draft, shorten or drop quotes and add a comment by
id. A refusal keeps the edits in the tab, and leaving the page with unsaved edits asks first. A stale revision offers the latest draft in a
separate tab. Save shows the stored text and says when masking changed it.

Approve and Reject each need confirmation and send only the saved revision to the API.
A decision can still be finishing. When the status is approved, or failed after an approval,
`GET /investigations/{id}/export?format=markdown` and `format=json` stream the API file
with its type, attachment name and cache and content handling headers. Viewers can download.

## Exporting the workspace

`GET /workspaces/{id}/export` streams the API's ZIP of the whole workspace to an owner. The
page `/workspaces` links to it and the page for erasing links there. The id must be the
session's current workspace, so a tab left open after a switch downloads nothing. The handler
checks the type and file name the API gives. It holds back the last 22 bytes until the stream
ends. Unless they are a ZIP's end record that fits the bytes sent, it fails the download, so the browser never shows a
broken archive as finished. It gives up after 630 seconds, a little after the API's own limit.

## A held import

Masking holds an import when one row's jobs keep ending without an answer (see the app's README,
"Masking"). The report then says so with the row's line and the reason, never its content. A
member who may manage sources (an editor or an owner) sees two buttons: **Skip this row**, which
quarantines it with its reason and lets masking go on with the next rows (the row is then listed
as a bad row skipped by a maintainer), and **Try this row again**, which starts it again with a
fresh count of retries. A viewer sees the hold without the buttons. The report shows the time
the API gives for the hold's end (`IMPORT_FAILED_UPLOAD_HOURS` after it began): if nobody acts by
then, the import fails and its upload is deleted, and the failure shows that time too. Each button
sends the id of the hold the page showed, so a press from a page loaded before the hold changed is
refused and changes nothing.

## Image

`Dockerfile` has three targets: `check`, `e2e` (the Playwright runner) and the default, the
production image. It runs `entry/start.mjs` as user 10001 with a read-only root file system and a
tmpfs on `/app/.next/cache`, and listens on port 3000. `npm start` runs the same entry on the
build in a checkout. `.dockerignore` keeps every `.env*` file, at any depth, out of the build
context, and the build fails if one is found in anything the image is made from. The API
speaks FastCGI, so a front proxy has to give this server an HTTP address for it.

## Checks

`bash scripts/check.sh` from the repository root runs them all; the web part is
`scripts/check_web.sh`. It:

1. builds the check image and runs lint, the type check, the unit tests (`npm run unit`, Node's own
   test runner) and the production build with no network, then starts `npm start` once and
   expects the security headers on a redirect of the framework's own;
2. builds the production image from a copy of the build context with a `.env.production` file
   and a `public/.env.check` file planted in it, searches the whole image, and fails if either
   file or its content is found or the search itself fails;
3. starts the image without `SITE_ORIGIN`, with malformed values, and with a malformed
   `TRUSTED_PROXY_HOPS`, and expects it to stop each time;
4. starts the app's production image with its PostgreSQL, its queue worker (which shares the
   API's upload volume), a front proxy and this server, and runs the Playwright suite (Chromium,
   one worker) in a container that shares the web server's network. The suite registers the first
   account and creates its other data through the API itself; files are uploaded through the
   site and read by the real worker. The worker masks through a stub bridge served from the app's
   check image, with fake model manifests in a volume and no retries: every job answers with a
   server error, so masking pauses, except a text holding the suite's marker, whose job runs out
   of time, which holds its import, so the suite can press skip and see the import finish, and a
   text holding the second marker, whose job runs out of time once and is masked after that, so
   the suite can press **Try this row again** and see the row stored, and a text holding the third,
   which is masked at once, so a file's rows are stored before the same rows come again in another
   file and are seen before. The API runs with a list page
   of 2, a sign-in token life of 14 days and 30 hours for a failed upload, so the tests can tell
   paging, the token's expiry and a hold's deadline from the defaults. The comment pages need
   comments with known masked parts, so a set-up run (`e2e/comments.setup.ts`) makes a workspace
   with two sources, and the check stores synthetic, already-masked comments there through the
   app's own models (`app/tests/E2e/seed_comments.php`, run inside the app's production image).
   Both workspaces supply themes. The check stores segments, vectors, themes, an example
   and suggestions through the app's models (`e2e/seed_themes.php`). A fixture inside the app
   adds a member between reading and submitting a split or merge, in the seeded workspace
   only. The API uses the stub bridge
   to mask a rename. The browser checks the edits and the lists with script disabled.
   One test also opens the theme pages with script enabled. The same seed stores synthetic
   investigations and drafts through the app models. `e2e/seed_investigations.ts` sets up
   reviewers for the queue tests. There is no analyst in this stack. The tests check recorded
   decisions and use completed fixtures for downloads. The same app process seeds questions
   with shared and deleted quotes and each refusal. `e2e/seed_questions.ts` adds an unmatched
   language through the API. The browser exercises a stored refusal and a failure to reach
   the unconfigured writer, plus the links, lists and ratings of stored answers.
5. reads the front proxy's log: every call from this server carries the connection's address, and
   an address a test wrote into its own `X-Forwarded-For` appears nowhere;
6. stops the API and runs the tests that need it stopped.

The Playwright image is pinned by digest and matches the version in `package.json`.
