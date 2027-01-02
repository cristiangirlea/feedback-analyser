# Feedback analyser: product design

> Status: this is the product design. "Feedback analyser" is a working name (decision D1).
> Decisions are recorded in `docs/decisions/`; `docs/decisions/README.md` lists them by id.
> The datasets the evaluation uses are listed in `docs/data.md`.

Words used here: a **comment** is one piece of customer text (a review, a survey answer, a support
message). A **segment** is one sentence or clause of a comment. A **theme** is a group of segments
about the same thing. The **bridge** is php-python-ai-bridge, a public package that runs bounded
model tasks for a PHP application. The **analyst** is the Python service this design adds. The
**packages** are the three libraries of our own in section 4. The **reference machine** is the
development machine on which stated measurements are taken; its hardware is named only where a
measurement needs it. **A maintainer** is a person with merge rights on this repository.

## 1. Summary

A self-hosted web application that turns a company's free-text customer feedback into themes,
sentiment and trends, lets staff ask questions about it in plain language with the sources shown,
and drafts follow-up actions for a person to approve. It runs on the company's own server: each
comment is masked before it is stored, the uploaded file stays on a private volume only while its
import runs (deleted when the import ends, after 24 hours at the latest on failure), an encrypted
copy of original text is an opt-in workspace setting, off by default (decision D6), and no text
goes to a hosted AI service.

It has two purposes, in this order:

1. **Solve a company problem.** Feedback piles up in exports nobody reads. Teams that could use a
   hosted assistant often may not, because the text holds customer data.
2. **Be a worked, measured example of production AI engineering.** Retrieval, an agent that waits
   for human approval, and above all a published evaluation that states where the system fails.

It is also the first real application on the bridge, which the bridge's own pilot guide
(`docs/pilot.md` in the bridge's repository) asks for before it can be called production grade.

Three parts of it are built as packages of our own that other projects can use: evaluation,
retrieval with proof for Laravel, and stable themes. Each sits behind an interface beside a
standard implementation, both are measured on public data, and ours becomes the default only where
a rule fixed before the deciding run says so (section 4).

Four releases:

| Release | What a user gets | What it proves |
| --- | --- | --- |
| 0.1 | Import, masking, themes, sentiment, trends, evidence behind every number | Analysis with measured quality on public data |
| 0.2 | "Ask": questions answered from the comments, with citations and a refusal path | RAG with retrieval and answer quality scored separately |
| 0.3 | An agent that investigates a theme and drafts an action for approval; an MCP server | Agents, tool calling, human in the loop |
| 1.0 | Capacity limits, metrics, erase and restore, a deploy guide, images with build provenance | Production operation |

## 2. Goals, non-goals, anti-goals

**Goals**

- A person with a CSV of comments gets a useful theme board within one working session, on a
  server without a GPU. The target that E8 checks: 10,000 comments, from upload to theme board, in
  under two hours on a four-core server.
- Every number on screen links to the comments behind it.
- Every model-made statement carries its sources, and the system says "no source" when it has none.
- Quality is measured on public data and on a checked question set, on every release, and the
  results page is published with its failures.
- One `docker compose up` starts it. Nothing needs a hosted AI account.
- Three packages of our own (section 4), each usable outside this product and each measured beside
  a standard implementation on public data.

**Non-goals for 1.0**

- Collecting surveys (forms, links, reminders). The product analyses answers; it does not gather
  them. A minimal collection form is a later option.
- Live connectors to helpdesks, mailboxes or app stores. Import is file based first.
- Languages other than English. The design keeps models per language so more can be added.
- A hosted service, billing or public sign-up.
- Fine-tuned models. They are a later option.

**Anti-goals** (these would make it a failure even if it works)

- Calling the masking "anonymisation" or a compliance control. The bridge's own measurements say it
  hides about half of named entities on hard social-media text and nearly all card numbers, IBANs,
  emails and IP addresses. The product repeats that wording.
- A chat box that answers without sources.
- An agent that sends, posts or changes anything without a person approving it.
- Evaluation numbers on public data that cannot be reproduced from the published pins, or a test
  set that a stage could be fitted to while it is built. Numbers from the held-out question set
  are labelled as such (section 11 says what is published about it).
- Per-comment work that needs a GPU. That would rule out most company servers.
- Calling a package of ours better than a standard implementation without a figure on public data
  that anyone can run again.

## 3. What a user sees

Theme board (0.1):

```
Workspace: Acme Store            Period: all dates    Source: all
------------------------------------------------------------------------
Theme                    Mentions   Negative     Mixed   4-week trend   Alert
Delivery delays             1,284    71% (912)      12   up 2.1x        !
Login and password            612    64% (392)       9   flat
Product quality             2,031    18% (366)      18   down 0.6x
Support response time         455    58% (264)       6   up 1.3x
------------------------------------------------------------------------
Open a count to see the segments in the theme inside their full comments,
masked parts shown as [PERSON] or [EMAIL], with date, source and rating.
```

Ask page (0.2):

```
Q: Why did complaints about delivery rise in November?

A: Most complaints mention parcels held at one depot [1][2][4], and several
   say tracking stopped updating after dispatch [3][5].
   Cites 5 of the 10 comments read. 1,284 comments are in the filters above.
   Retrieval confidence: medium.

[1] 2026-11-04, web review, rating 1: "...stuck at the depot for nine days..."
[2] ...
or:  "I found no comments that answer this." (the refusal path)
```

Approval queue (0.3). The queue lists investigations, including those that ended without a
draft. A person checks the proposed action against both periods and the quoted comments,
edits the draft and approves or rejects the saved revision. Once an approved investigation
has finished or failed, anyone in the workspace can download it. The system sends nothing on their behalf.

## 4. The approach

Three approaches were considered.

**A. One Laravel application that calls a hosted model API for everything.** Smallest build. It
drops the reason to choose this product (data stays local) and adds a cost per token.

**B. Extend the bridge with every new capability** (sentiment, grouping, text generation, the
agent). One Python service. But the bridge is narrow on purpose: an allowlist of tasks, pinned
models, no outbound network, a locked-down container. Text generation needs a model server and the
agent needs a framework with many dependencies. Putting them in would undo what makes the bridge
safe to run.

**C. Laravel application, the bridge as it is for per-comment model work, and a second small Python
service (the analyst) for grouping, theme naming and the agent.** More parts, but each keeps one
job, and the bridge only gains two features that fit its design.

**Chosen: C**, on one rule that follows from the goals:

> Work done once per comment must be cheap on a CPU and goes through the bridge. Work done once per
> question, per theme or per investigation may use the language model.

This rule is what lets the theme board work without a GPU. The language-model features (theme
names, Ask, the agent) need a model server; on a CPU they are slow but usable, because they run a
handful of times, not once per comment.

### Standard parts and own parts

Three parts are built as packages of our own (decision D13). Everything else is assembled from
parts that are the usual choice in their field.

**The three packages**

| Package | Language | What it does | Second implementation behind the same interface | Where |
| --- | --- | --- | --- | --- |
| Evaluation | Python | Scores a pipeline from prediction files: checks that need no model first, judged metrics per claim with a judge whose agreement with a person is reported, results pages under fixed publication rules | The baseline column: the judged answer metrics of Ragas (Apache-2.0) through an adapter, installed as an optional extra, on the same answers with the same judge | Section 11, E6 |
| Retrieval with proof | PHP, for Laravel | Keyword and vector search over PostgreSQL merged into one ranking, an optional rerank, a decision whether to answer at all, answers as claims with checked citations and quotes, one record per search | Its own vector-only mode, which is Laravel 13's vector query and nothing else; for measurement only, an answer counted with the checks off | Section 9, E5 and E6 |
| Stable themes | Python | Grouping that keeps its themes from run to run: new text joins existing themes, new themes are proposed, a person's merges, splits and moves hold as rules, and the same input gives the same output. It has a grouping engine of its own | The standard engine: BERTopic (MIT) through an adapter, installed as an optional extra, on the same vectors; and plain k-means | Section 8, E4 |

One rule governs all three:

- Each package sits behind an interface, with the standard implementation or the plain method as a
  second implementation. Both are run in the evaluation.
- Ours becomes the default only when it passes a rule fixed before the deciding run (section 11, "When ours
  becomes the default"). Until then the second implementation is the default and ours is a setting.
- No release waits for ours to pass. A result that does not establish a difference is published as
  that. Figures appear on results pages only.
- The packages know nothing about feedback, the app or each other. They start as folders in this
  repository and may become repositories of their own later; that is a maintainer's decision
  (decision D16).

What each package is designed to do:

| Package | Designed to do |
| --- | --- |
| Evaluation | Count an invented citation, an altered quote and a missing refusal with no judge, so with no judge error. Give the judge one small question per claim, which suits a local model |
| Retrieval with proof | Merge keyword and vector search, return nothing when there is no answer, and never show a citation that does not hold |
| Stable themes | Keep each theme's identity as data arrives, make a person's edits hold, repeat a run exactly, and need no heavy dependencies |

Whether a package does this better than its second implementation is not claimed here. The
evaluation measures it, with 50 hand-scored answers and single-pass grouping quality as the places
where a difference is least likely to be established.

**The standard parts kept**

| Layer | Standard part used | Written here |
| --- | --- | --- |
| Web API | Laravel 13 | The product's own models, jobs and endpoints |
| Language-model calls from PHP | The Laravel AI SDK (`laravel/ai` 1.5, MIT) with its `openai-compatible` driver pointed at the local server; its structured output for Ask. The retrieval package calls it through an interface and does not depend on it | The prompts and the adapter |
| Vector storage | pgvector through Laravel 13's own vector columns and HNSW index | Nothing beyond the schema |
| Per-comment models on a CPU | The bridge. The SDK reranks only through hosted providers, so local reranking, embeddings and masking stay with the bridge | Two additions to the bridge (section 8) |
| Agent | LangGraph 1.x (MIT): checkpoints in PostgreSQL and a pause for approval (decision D9) | The graph, its limits, the brief format |
| Tools for assistants | MCP, with `laravel/mcp` | The three tools |
| Metric arithmetic | scikit-learn's functions for classification and grouping scores | Nothing |
| Tracing | OpenTelemetry, with the generative-AI attribute names pinned to one version because they are still marked "Development" | Nothing beyond wiring |
| Deployment | Docker Compose, and an OpenTofu module that runs it (section 14) | The module |
| Survey collection | Not built. Answers arrive as exports from whatever survey tool the company uses | The import |

Not ours, by the same decision: the model client and general agent orchestration. Two more things
have no standard part to assemble from: the feedback analyser itself, and question-set generation
on a local model, which a separate data-generation tool is planned for (section 11).

## 5. What it builds on

| Dependency | What the product takes from it |
| --- | --- |
| php-python-ai-bridge, "the bridge" (public, MIT) | Its Composer package with a Laravel provider, its published ONNX worker image pinned by digest, its container hardening flags, idempotency keys per record and `/metrics`. Its tasks are masking, embeddings, reranking and sentiment |
| PostgreSQL with pgvector | Storage, built-in full-text search for keywords, vector columns with an HNSW index, and the agent's checkpoints |
| Laravel 13 and the Laravel AI SDK | The app, its queue and scheduler, and language-model calls through the SDK's `openai-compatible` driver |
| `laravel/mcp` 1.4 (MIT) | The HTTP transport, protocol and tool descriptions for the read-only MCP server |
| Next.js | The web front end |
| LangGraph | The agent, and nothing else |
| scikit-learn | Metric functions in the evaluation package; k-means in the themes package |
| OpenTelemetry | Traces of each Ask and each agent run |
| Docker Compose | The one definition of the stack |
| OpenTofu | The deployment module |
| llama.cpp, or any server with an OpenAI-compatible chat API | Text generation |

BERTopic and Ragas are optional extras of the themes and evaluation packages. Neither is needed to
run the product.

**Built new**

| What | Where it is built |
| --- | --- |
| A sentiment model task | The bridge, as a `classify` task (section 8) |
| Masking more than one text per job | The bridge (section 8) |
| A vector store | PostgreSQL with pgvector in this repository |
| Search that merges keywords and vectors and checks its citations, for Laravel | The retrieval package (section 9) |
| A queue-driven pipeline in Laravel, with workspace isolation inside jobs | The app (sections 7 and 8) |
| Theme grouping and naming | The themes package (section 8); naming in the analyst |
| A link from every aggregate number to its rows | Section 7, "a number is a filter" |
| A draft that waits days for approval | The app's own record (section 10) |
| A question-set generator | A separate data-generation tool (section 11, decision D10) |
| A faithfulness scorer | The evaluation package (section 11) |

## 6. Architecture

```
          browser --> web (Next.js) --+        API clients, MCP hosts
                                      |                 |
                         +------------v-----------------v---+
                         |  app (Laravel API)               |  the only writer of
                         |  http, queue workers, scheduler  |  the domain tables
                         +--+-----------+----------------+--+-------------+
            job protocol v1 |           | SQL            | job protocol   | chat API
                +-----------v--+   +----v-----+   +------v-----------+    | (Ask answers)
                | bridge worker|   | Postgres |   | analyst (Python) |    |
                | ONNX, CPU    |   | +vectors |<--+ read-only role   |    |
                | mask, embed, |   | +search  |   | grouping, naming,|    |
                | rerank,      |   +----------+   | agent (LangGraph)|    |
                | classify     |                  +--------+---------+    |
                +--------------+                           | chat API     |
                 no network out                    +-------v--------------v-+
                                                   | model server           |
                                                   | local, replaceable     |
                                                   +------------------------+
```

| Part | Job | Technology | New or existing |
| --- | --- | --- | --- |
| app | Accounts, workspaces, imports, pipeline orchestration, the API with its rate limits and an isolation sweep test over every endpoint, the tool layer and MCP server, the approval queue, the audit log | Laravel 13 on PHP 8.4, queue workers, scheduler, the retrieval package for search and Ask, the Laravel AI SDK for language-model calls | New |
| web | Every screen | Next.js and React on the same origin as the API (decision D11) | New |
| bridge worker | Per-comment model work on CPU: masking, embeddings, reranking, and sentiment | The published ONNX image, pinned by digest | Includes batched masking and classification (section 8) |
| database | Comments, segments, vectors, keyword search, results, agent checkpoints | PostgreSQL with the pgvector extension and its built-in full-text search | New |
| analyst | Theme grouping, theme naming, the agent | Python 3.12, the themes package for grouping, LangGraph for the agent only | New |
| model server | Text generation | Any server with an OpenAI-compatible chat API, for example llama.cpp | Supplied by the deployment |

The app answers Ask requests synchronously through the Laravel AI SDK. Three of the ten
request workers can answer at once, with one answer per user. PostgreSQL session locks
enforce both limits across processes. Each service call and early read has its own time limit.
The internal `tools` proxy on `analyst_net` takes the five investigation calls back to the app
through its FastCGI socket. It publishes no port. The public proxy and its private listener for
the web server serve only the public API from that socket. The public investigation routes
read the queue, record edits and decisions and serve downloads. Only the worker contacts
the analyst. Approval queues a resume job and sends nothing outside the installation.

Rules that hold across the parts:

- **One writer.** Only the app writes domain tables. Jobs carry the inputs for grouping and
  naming. Investigations read through five app tools. The analyst's database role can use only
  the checkpoint tables the owning role creates in a separate schema. The application database role cannot read them.
- **One job shape.** The analyst speaks the bridge's protocol v1 (submit, poll, cancel, typed
  result, idempotency key, bearer token, `/healthz`, `/readyz`, `/metrics`). The app then has one
  client pattern, one retry policy and one set of failure tests for both services.
- **No unmasked text leaves the app except to the bridge's masking job.** Original text goes only
  to that job, over the internal network, and never into logs, queues, metrics or traces.
  Everything else (embedding, sentiment, the analyst, the model server) receives masked text.
  Text that staff type (an Ask question, an edit to a draft) goes through the same masking before
  it is stored, embedded or sent to a model.
- **Networks.** Only the web front end and the app's API are published, on one origin. The bridge
  and the analyst use separate internal networks. The bridge has no route out. The analyst can reach
  only the database, the model server and the app's internal tool endpoint, which serves the
  agent's read-only tools (section 10).
- **Model versions are data.** Each vector, label and Ask answer records the model that made it
  (name, revision, file hash). A naming run records a safe model identifier when the server reports one. Mixing vectors from two embedding models is refused, as the bridge's
  index builder already does.

## 7. Data model

Every domain table carries `workspace_id`. The exceptions sit above a workspace (`users`,
`workspaces`, `models`) or belong to the agent framework (its checkpoint tables, keyed by a run id
that belongs to one workspace). Isolation is enforced twice: a global query scope in the app and
a row-level security policy in PostgreSQL keyed on a session setting. Queue jobs and console
commands carry the workspace id explicitly and set it before any query, so a job without one reads
no rows. A scope that applies only while someone is signed in would step aside inside a job; this
closes that.

| Table | Holds |
| --- | --- |
| `workspaces`, `users`, `memberships` | Tenants, people, and a role per person per workspace (owner, editor, viewer); one person can belong to several workspaces |
| `api_tokens` | Per workspace and person: a visible prefix, a hash, whether it can write, last use, expiry and revocation |
| `sources` | Where comments come from, with the saved column mapping |
| `imports` | One upload: a keyed fingerprint of the file that covers the workspace and the source, counts (read, new, duplicate, rejected), status, report |
| `import_rows` | One row per line of an upload: line number, dedup key, status (pending, stored, duplicate, quarantined) and reason. No content |
| `comments` | Masked text, source, external id, dedup key, date at source, rating, language, mapped label fields, a search vector |
| `mask_spans` | For each masked part: offsets, label, which rule or model found it, score |
| `segments` | Sentence or clause of a comment: ordinal, offsets, masked text |
| `embeddings` | One vector per segment and one per comment (one per window for a long comment, section 8), 384 dimensions, with the model id |
| `sentiments` | Label and score per segment and per comment, with the model id |
| `themes` | Name, keywords, description, status (proposed, active, merged, archived), centre vector, who named it (model or person), version, naming state, segments sent for naming, keyword matches, departed sources and merge destination |
| `theme_exemplars` | Selected segment ids, tied to their membership in the theme |
| `theme_assignments` | Segment to theme, distance, the run that made it |
| `analysis_runs` | Each pipeline run: kind, settings, model versions, timings, status |
| `alerts` | A theme that crossed its trend rule, with the numbers behind it |
| `questions` | Masked question, filters, retrieval mode, ranking version, ids and scores, outcome, writer and prompt version, answer, citations, checks and user feedback |
| `agent_run_sources` | Sources, comment ids and any theme ids needed when the origin of text is unknown. One row per workspace, run and source, removed with either parent |
| `agent_run_tokens` | One run in one workspace, a unique prefix, the hash of the whole token, expiry and revocation |
| `agent_runs`, `drafts` | Each investigation, its job, deadline, counters, decision, status and reason code. Its draft holds the action, text, evidence ids, brief, revision, reviewer and review time. The authority on a run's status |
| `models` | Registry of pinned models: task, name, revision, file hash |
| `audit_log` | Who did what: imports, deletions, theme edits, approvals, token use, every agent tool call. Append-only; ids and actions, never comment text |

Original, unmasked text is not stored. A workspace setting can keep an encrypted copy for teams that
need to re-mask later with a better model; it is off by default (decision D6).

**What an import keeps.** Exports carry more than the comment: names, emails, order numbers.

- Only mapped columns are kept. The mapping offers fixed roles: text, external id, date, rating,
  language, and up to five label columns for short categories such as product, channel or country.
  Every other column is dropped while the file is parsed and is never stored.
- Column names are structure: the names of the mapped columns are kept with the mapping, and the
  names of all columns are shown when a mapping is chosen. So an upload says whether its first
  row holds the column names. When it does not, the columns are named by position and nothing of
  the first row is kept or shown as a name; a file whose first row is a comment must be uploaded
  that way. A name longer than 64 characters, or with a control character, refuses the file, as
  does such a property name in JSON.
- The name the file had on the uploader's machine is not kept, logged or shown. An import is told
  by its upload time, its format and its size.
- A column is refused as a label or an external id when its values match the masking rules (an
  email, a phone number) or when it is free text (most values distinct and longer than a few
  words). The external id is meant to be the record's id in the system it came from.
- The uploaded file stays on a private volume while its import runs, because retries read rows
  from it by line number: no unmasked text is ever put in a queue payload. It is deleted when the
  import finishes, and after 24 hours at the latest if the import fails.
- A quarantined row is kept as its import, line number and reason. Its content is not stored; the
  person fixes the file and imports it again.
- The dedup key is a keyed hash (HMAC with a per-workspace key), computed in memory from the
  original row before masking. With an external id it covers the id. Without one it covers the
  whole mapped row plus the row's count among identical rows in the file, so "Great" from three
  customers stays three comments and importing the same file twice still adds nothing. Identical
  rows in two different files, with no id and no date, cannot be told from a second import and are
  reported as duplicates. The workspace key is derived in memory (section 13).

**A number is a filter.** Every count on a screen is the result of a filter (workspace, period,
source, theme, sentiment, analysis run) that is part of the page address. Opening the number runs
the same filter and lists the rows. A test asserts that the count and the list agree.

## 8. The analysis pipeline (release 0.1)

Each stage runs in queued jobs safe to retry. The trend stage records an `analysis_runs` row
when a check stores alerts. The queue records final failures in `failed_jobs`.

| Stage | Where | What happens | Bridge task |
| --- | --- | --- | --- |
| 1. Import | app | Parse CSV or JSON with a saved column mapping, reading lines within a size bound. Keep only mapped columns and skip rows already seen, by dedup key (section 7). Bad rows go to a quarantine list with import, line and reason; the import fails only past a set share of bad rows of the whole file. The imports of one source are read one at a time, in the order they were started. Counts are checked against figures computed from the input. | none |
| 2. Mask | app to bridge | Replace card numbers, IBANs, emails, IP addresses, phone numbers (rules) and person names (model). Original text goes only to this job, over the internal network; every later stage gets masked text. Create the comment row with masked text and spans only. | `redact` |
| 3. Segment | app | Split into sentences with the ICU sentence rules in PHP's intl extension, then into clauses with a short rule list (below), keeping offsets. | none |
| 4. Embed | app to bridge | One vector per segment and per comment (per window for a long comment), 32 texts per job. | `embed` |
| 5. Sentiment | app to bridge | Positive, neutral or negative per segment and per comment. | `classify` |
| 6. Group | app to analyst | Assign new segments to the nearest existing theme within a distance bound; the rest stay unassigned. On a schedule, group the unassigned segments and propose new themes, merges and splits. The app stores what the analyst returns. | none |
| 7. Name | analyst to model server | Name and describe each new theme from its most central segments. Without a model server a theme keeps its keywords as its name. A person can accept, rename, merge, split, move segments or archive a theme. | none |
| 8. Trend | app | Weekly mentions and negative share per theme. An alert fires when a theme's share of the week's comments rises by a set factor against its four-week baseline, with a minimum count (definitions below). Plain statistics, no model. | none |

Design notes:

- **Sentiment per aspect without a per-comment language model.** "Great product, terrible support"
  splits into two segments. Each gets its own sentiment and its own theme, so the product theme
  counts a positive and the support theme a negative. This is the CPU-cheap path. A language-model
  extraction (aspect, sentiment and a supporting quote per comment), called deep mode here, is
  measured against it in E3. It is a comparison column only: no release up to 1.0 ships it as a
  feature.
- **Organisation and place names are not masked by default.** Product and company names carry the
  meaning the analysis needs, and the bridge measured low precision for organisations (0.17 on
  WNUT-17). The default is rules plus person names; a workspace can add the others.
- **Phone numbers.** The bridge masks them by rule but publishes no recall figure for them, unlike
  cards, IBANs, emails and IP addresses. E1 measures it, and the product makes no claim before.
- **Long comments.** The bridge masks at most 8,192 characters per text and its embedding model
  reads about 256 word pieces. Longer comments are split at sentence boundaries for masking and
  embedded as overlapping windows of sentences, one vector per window. Ask reads comment
  windows from the workspace's current model only. During a rebuild the old model remains
  current until the switch. Segment vectors stay out of this search. The sentence splitter is
  therefore part of the masking stage; the clause rules are added on top of it.
- **Themes stay stable.** New groups are matched to existing themes by centre distance, so names
  and trend lines survive a re-run. A person's rename, merge or split always wins over the model.
- **Theme lifecycle.** The first grouping run in a workspace makes its themes `active` at once, so
  the first board is not empty. A theme found by a later run is `proposed`: it shows in a "New"
  part of the board with its counts and evidence, and a person accepts it, merges it into another
  or archives it. Merges and splits that a run suggests are listed for a person and never apply
  themselves. A person splits a theme by picking from sub-groups the app offers (deterministic k-means over that
  theme's segments, two to five groups in the app because a theme can exceed the job body limit); the picked groups become themes of their own, and later
  runs match to them by centre like any other. A scheduled run assigns only new and unassigned
  segments, so an earlier week can change with a late import, a new assignment, a source deletion
  or a person's merge, split or move. The edits are in the audit log. Re-grouping everything is an explicit action that
  makes a new analysis run.
- **Clauses.** Sentence rules alone leave "Great product, terrible support" as one segment. A rule
  list in one data file per language splits a sentence further: at contrast words (but, however,
  although, though, whereas, yet), at a semicolon or dash, and at a comma when each side has at
  least two words and the sentence is not a list (two or more commas closed by "and" or "or").
  Every rule has fixture tests. E3 scores the segment path with the clause rules on and off, and
  the better setting ships; the rules are tuned on E3's development split only.
- **What the board counts.** A mention of a theme is a comment with at least one segment in it:
  three segments of one comment in a theme count once. A comment is negative for a theme when its
  labelled segments in that theme are all negative, and mixed when their labels disagree; "Negative" is the negative
  share of mentions, and mixed comments are listed separately in the drill-down. Segments in no
  theme show as an "Unassigned" row and stay in every denominator. A theme's share is its mentions
  in a week divided by all comments that week, in the same filters. The trend figure ("up 2.1x")
  is this week's share over the mean share of the four weeks before. The alert fires at 1.5 or
  more with at least 20 mentions in the week; both are workspace settings. Weeks run from Monday
  to Sunday in UTC. The mean omits weeks without comments. With no shares there is no trend.
  A positive share after a zero mean gives `new` and meets the factor. The app checks only
  finished weeks and keeps the original figures of each alert. The board uses the latest finished week and shows stored alerts for the whole workspace.
  The requested weeks set the
  period for the count, including the four weeks before the first week shown. Other filters
  still apply. The trend and alert answers tell the reader when processing is still under way.
  The latest comment dated from 1 January 1970 to now sets the last week. Alerts wait for
  started imports and saved group passes to finish, including those held for a person.
  With open themes they also wait for unassigned segments with a current vector to get their
  first offer under that model, and for non-blank segments that fit the bridge to get a vector.
  An offer that finds no match counts. Every completed pass queues one check. Each merge, split, move or change to a trend setting
  also queues one check. The app dispatches these checks after commit. The workspace lock
  lets checks take turns, and each skips weeks with an alert for that theme. The daily run
  checks every workspace after failures, missed dispatches and other ways processing can end.
- **Sentiment of a whole comment.** The classifier also labels each comment as one text, in the
  same batches. That label serves the sentiment filter in the browser and in Ask, and E2's
  per-review figures. A comment longer than the configured limit takes the label with the highest
  summed score over its segments once all are labelled. Ties go to negative, then neutral,
  then positive. The score is the winning sum divided by the sum of all segment scores.
- **Grouping method.** The themes package (below) does the grouping, on the vectors the bridge
  already computed, so no second embedding model runs. It has three engines for turning unassigned
  segments into new groups: its own, a standard engine and plain k-means. E4 scores all three, and
  the rule in section 11 sets the default.

### The themes package

`packages/themes`, a Python library that the analyst imports. It takes ids, vectors, the existing
themes and a person's edits, and returns assignments and proposals. It reads no database and calls
no model.

| Part | What it does |
| --- | --- |
| The stable layer | Assigns a new segment to the nearest existing theme within the distance bound and leaves the rest unassigned. Hands the unassigned segments to an engine, matches the groups it returns to existing themes by centre, and proposes the others as new themes, with merges and splits as suggestions. A scheduled run never moves an old assignment. The layer is the same for every engine |
| Edits as rules | A person's merge, split or move is stored as a rule: these segments belong together, or these do not. Every later run obeys the rules, and a run that cannot fails and names the rule |
| Keywords | Term weights per theme from the masked segments, computed the same way for every engine |
| Engine: plain | k-means over the unassigned segments. The plain method |
| Engine: standard | BERTopic over the same vectors, through an adapter. Installed as an optional extra |
| Engine: own | Groups the unassigned segments in the original vector space with the same distance bound that assignment uses: a new theme is at least a minimum number of segments that lie within the bound of a common centre. First cut: a threshold pass builds many small groups, then those groups are merged by average distance up to the bound, with the rules applied as merges made first and merges forbidden. The merge step works on the small groups, so memory stays bounded. No random projection and no sampling, so the same input gives the same output. Needs only numpy and scikit-learn |

Fixed: the interface between the layer and an engine, runs that repeat, the rules, and one distance
bound for assignment and for new groups, tuned on E4's development split. The method inside the own
engine is a first cut and may change on that split before release 0.1. Until it is built and
measured it is a design on paper.

### Bridge additions

The pinned bridge release provides both batched masking and sentiment (decision D7).
The app sends up to 32 texts per job for either task and reads the labels and scores
through the PHP client's typed `ClassifyResult`.

Masking collects each result straight away. The Compose file lowers `BRIDGE_RETENTION_SECONDS`
and raises `BRIDGE_RESULT_CAPACITY` so the worker can admit more jobs per second than one child
can mask. The admission rate is the number of results kept divided by the time they are kept.

## 9. Ask (release 0.2)

A fixed pipeline, not an agent. The retrieval package (below) carries the steps; the app gives it
the corpus, the workspace scope, the reranker and the model:

1. **Filter** within the workspace by source, import, period, rating and language. Labels, theme
   and theme sentiment restrict the search to matching comment ids, up to 100. The masked
   question's first window is embedded, and a fused search also takes its words. Before masking,
   the app limits the question to one masking input, one embedding window and the search
   limit, whichever is shortest (512 code points by default).
2. **Retrieve** the 10 comments nearest the question by vector search (pgvector through Laravel's
   vector columns, cosine). This is the default because neither fused mode met the rule in section
   11 on held-out data. A setting adds keyword search (PostgreSQL full-text ranking) and merges the
   two lists by reciprocal rank fusion: each list contributes up to 100 distinct comments, and the
   top 100 are kept.
   The vector search measures every window of each filtered comment and uses its smallest
   cosine distance. Equal distances go by comment id. The similarity floor is zero until
   measured. A comment without a vector is found only by a fused search, by its words.
   The vector and fusion versions identify the embedding model by name, revision and file
   hash. Ask refuses a question vector from a different model and a workspace without a
   current model, since neither allows a comparison.
   Keyword search weights its fields, drops very common terms and has a score floor: a result
   scoring at or above the floor is returned, anything under it is not. It uses an English text
   configuration so word forms match. The ranking has a version name, stored with every search.
3. **Rerank**, in a fused search only: score the candidates through the bridge and keep the top 10.
   A setting turns this off, because the bridge's own measurements show reranking can lower quality
   on some text; without it the top 10 of the fused list are kept.
4. **Decide whether to answer.** One score decides, and which one depends on the mode: with
   reranking, the reranker's score for the best comment; without it, the best comment's cosine
   similarity from the vector list (a fused rank is not a score). In keyword-only mode the
   ranking's score floor decides: a result scoring at or above the floor is returned, a search with
   nothing at or above the floor is a refusal, and the floor belongs to the ranking version. Each
   other mode has its own threshold, set from E5's development split, with the same comparison: at
   or above it answers, under it refuses: "I found no comments that answer this."
5. **Write** the answer through the package's writer interface, which the app fills with the
   Laravel AI SDK on the local model. The writer shares the message budget among the top
   comments. A long comment reaches the model cut at its end. The model says whether the
   comments answer the question and returns up to five claims with supporting ids and quotes.
6. **Check** before showing: every cited id was in the retrieved set, every quote is an exact
   substring of its comment, every claim has at least one citation. A claim that fails is dropped.
   If none survive, the answer becomes the refusal.
7. **Record** the answer or refusal in `questions`. A failed call writes no question. The writer
   is null when the decision skipped the model. The recorder and source deletion lock the same
   workspace row. A deleted comment leaves its id and a null quote, even if it disappeared
   while the model wrote. The answer keeps its own words and loses its evidence when all its
   quotes are gone. The record keeps claim boundaries and citation numbers. Two claims
   quoting the same words of the same comment share a number, even after deletion.

Anyone in the workspace can read previous questions newest first, with the shared feedback on
each answer. An editor can ask, and set, change or remove the feedback. Refusals appear in the
same list. Each detail shows the masked question and applied filters, outcome, retrieval mode,
time, feedback and ordered claims. Each citation shows its comment, quote, date, rating and
source name while available.

Each figure links to its comment list. Cited counts distinct surviving comments with quotes.
Read counts surviving comments in the successful prompt, including when the model declined,
and is zero when the model was skipped. In filters counts comments matching now. An unmatched
typed language or label is discarded. In that case the count stays zero and has no link.

Retrieval confidence uses the recorded deciding score and threshold. The threshold starts
low confidence. Two mode-specific edges start medium and high, inclusive. Confidence is absent
for refusals and until the edges have been measured for that mode.

The edges come from E5's development questions, by a rule written before their scores were read.
Take every question a mode returns something for at its threshold, including those the corpus cannot
answer. Medium starts at the lowest of their scores that at least a third of them are below, and
high at the lowest that at least two thirds are below. For each band, count the share of questions
whose returned comments include a relevant one. A mode gets its bands only when that share never
falls from one band to the next and is higher in high than in low. Otherwise, or when equal scores
make the two edges the same, its edges stay empty and no confidence is shown. Fixed thirds keep
the edges from being fitted to a few dozen questions, and the results page gives the share for
each band. The bands hold for vector search and for fused search with the rerank step.

Broad questions are often refused. In a trial of the whole stack with 32 invented comments and 13
invented questions, six were answered, two were rightly refused, and five were refused although
comments on their subject were stored. "Why are people unhappy with delivery?" scored 0.249 and
"How good is customer support?" 0.413, under a threshold of 0.544. So did a question in German
about English comments (0.449), one about paying on the website (0.470) and one holding a masked
name (0.498). The threshold is the one chosen on the development questions, and a trial this
small does not change it.

Questions about counts ("how many mention delivery?") are not retrieval questions. In 0.2 the page
points the user to the theme board. In 0.3 the agent answers them with its statistics tools.

### The retrieval package

`packages/retrieval`, a Composer package for Laravel 13 on PostgreSQL with pgvector. It knows
nothing about feedback. It needs neither the bridge nor the Laravel AI SDK: both plug in.

| It owns | The caller supplies |
| --- | --- |
| The four modes (keyword, vector, fused, fused with rerank), the versioned keyword ranking with its score floor, and the fusion | A corpus with text and search-vector columns, and vectors on each row or in a separate table keyed by that row |
| The decision whether to answer, with a threshold per mode; in keyword-only mode the ranking version's score floor, where nothing at or above it is a refusal | A scope, which is required: here the workspace and the user's filters. A search without one is refused |
| The answer contract (claims, cited ids, quotes), the three checks, and the refusal | A writer: anything that returns the contract for a question and its passages. Here the Laravel AI SDK |
| The record of each search and answer: mode, ranking version, retrieved ids and scores, check results | A reranker, optional. Here the bridge |
| A test kit: a scripted writer and assertions, so an application can test its own Ask without a model | Where the record is stored. Here the `questions` table |

The app masks a question before it reaches the package. Its recorder reads the search record
in the transaction that writes the question. Only `questions` holds the quotes. No transaction
stays open while the bridge or the model works.

The [retrieval design](../eval/retrieval/README.md) gives the splits, refusal thresholds and paired comparisons.

Its second implementation is its own vector-only mode, which is Laravel's vector query and nothing
else. E5 compares the modes on the question set and on a public retrieval set. For measurement
only, E6 also counts what would have reached a user with the checks switched off; the product
never runs that way.

## 10. The agent and MCP server (release 0.3)

**Investigate a theme.** An editor starts an investigation from a theme or one of its alerts.

```
figures -> plan -> gather -> draft -> verify -> approval -> finish
                      ^                  |
                      +--- more evidence-+
```

| Step | Design |
| --- | --- |
| Figures | Code calls `theme_stats` and `compare_periods` for the last four complete UTC weeks or the alert week, against the four weeks before it. The brief includes these figures directly. |
| Plan | Before reading comments, the model chooses one to five looks from a closed list. Code freezes the plan and supplies the tools, dates, ids and limits. Only this first choice can include search words. |
| Gather | Code calls `search_comments` or `related_themes`. Searches by words stay within the theme. Only a cut preview from this run can lead to `get_comment`. |
| Draft | Code compares the theme and negative mentions as shares of all comments in each period. A period without comments has no share. The model sees the change, cites exact quotes, guesses a cause and proposes a reply, an internal task or numbered help steps. It can ask for one unused look without search words, at most twice. |
| Verify | Refuse an action that only repeats comments. One correction names only failed fields. After it, bad quotes can be dropped if the rest passes and two distinct comments remain. The app checks the quotes and theme membership before storing a new draft. |
| Approval | `agent.investigate` pauses at `awaiting_approval`. An editor can change the action, text, account of the change, possible cause and evidence. The app masks staff text before the write, checks the whole brief and increments the draft revision. New citations must belong to the theme. |
| Finish | Approving or rejecting takes the stored revision. Approval checks the quotes again. The app records the decision and queues `agent.resume` without a run token. The graph confirms the decision and, for approval, the text it received. The app keeps its own draft. |

The brief flags disagreement when negative mentions and all other mentions each account for
at least a quarter of the theme's mentions in the later period. If it has none, use the eight
weeks together. No mentions means no disagreement.

The queue lists runs newest first, with a status filter and the number awaiting approval.
An old revision or a decision already made gives a conflict. An approved draft becomes
available for download in Markdown or JSON once its run finishes, also when the run
failed after the decision. No worker waits for a decision.

Steps, tool calls and model tokens have separate budgets. A worker saves a debit before a call.
If it dies before saving the answer, repeating the call costs another debit. Near the deadline
it returns `unfinished`. Each queue job submits once or polls once. The app limits continuations
and active time and keeps only one queued or running investigation per theme.

The app accepts a JSON object at `POST /internal/v1/tools/<name>`. A run token lasts until the
deadline of the analyst job it was issued for, and never longer than an hour. It permits only these reads while the run is running and its starter is still a member.
It signs nobody in and grants no access to the public API, drafts or approval. A run has 40 calls
across all its tokens. The app commits the charge and the audit entry before checking arguments
or reading evidence. Invalid arguments and missing records cost a call. At the limit the app
records one refusal for the run and answers 429 with `call_limit`.

The ten-second statement timeout covers admission and the separate repeatable snapshot used
for the read. PostgreSQL enforces read-only access except for `search_comments`, whose keyword
search writes a retrieval record.
Search results contain at most 500 code points of each masked comment. Only `get_comment` returns
the full masked text. The app finds the comments behind theme text in the same
snapshot as the tool result, before taking any lock to record the read. It checks the
comment ids and theme versions under a key share on the workspace, then locks the
sources in id order and the investigation for update. A missing comment or source or
a changed theme version gives 404.

LangGraph is used here and nowhere else. The pipeline and Ask are plain code: they are fixed
sequences and gain nothing from a framework. The agent is a stateful flow that pauses for a person
and resumes later, which is what the framework is for. It is confined to one module behind an
interface, so a plain state machine over the same PostgreSQL tables can replace it.

The other standard choice is the Laravel AI SDK's own agents, which have tools, MCP tools and
human approval of a tool call. That would put the agent in the app and leave the analyst with
grouping only. It is the smaller build; decision D9 records why the graph was chosen.

**MCP server.** A company's own assistant can send JSON-RPC requests to `POST /api/v1/mcp`
with a fixed `Authorization: Bearer <API token>` header. The token selects one workspace.
Use a named read-only token for an assistant. With that token, the server lists and
accepts only tools that explicitly declare they read. The app answers each request in
full while that workspace is set. It keeps no MCP session.

Call `list_themes` first to find an active or proposed theme by name, description or keyword.
It returns up to 50 themes (20 by default) in board order with mention, negative and mixed
counts. `theme_stats` gives the same counts, trend and alerts for one id over up to 52 weeks
(12 by default). `search_feedback` finds masked comments by words or theme id, up to 20
(10 by default). Dates are inclusive UTC days. Both lists give a total. Search marks a
candidate limit with `limited` and a preview cut at 500 characters with `truncated`.
These tools use the same database snapshots and statement timeout as the investigation.
`ask_feedback` is planned and not there yet. Asking through the API needs an editor.

**Comments are untrusted input.** A comment can contain text written to steer a model. Prompts
present comments as data, tools cannot write, outputs are drafts, and the citation checks do not
depend on the model behaving.

## 11. Evaluation and data generation

The evaluation is built with the product, not after it. The experiments live in `eval/`: dataset
pins, experiment designs and results pages. The code that scores them is the evaluation package
(below). Everything runs offline after a one-time fetch and writes JSON results plus a results
page.

| Id | Question | Data | Measures | Release |
| --- | --- | --- | --- | --- |
| E1 | How much personal data gets through masking? | The bridge's published WNUT-17 figures and the bridge's labelled fixtures, plus review-like sentences built from templates with planted fake names, emails, phones, IP addresses, cards and IBANs | Recall per type at two thresholds; count and list of leaks; share of ordinary words masked by mistake | 0.1 |
| E2 | Is the sentiment model right? | A public review set labelled per sentence and per review (`docs/data.md`) | Macro F1 over three classes, per-class precision and recall, on gold sentences and on whole reviews, with the language model as a reference column; the robustness set in a table of its own | 0.1 |
| E3 | Is aspect sentiment right, and is the CPU path good enough? | A public aspect-sentiment set with character offsets for each aspect (`docs/data.md`) | Polarity accuracy per gold aspect and the separation rate, for the segment path with and without clause rules and for the language-model path, with cost per 1,000 comments; aspect category F1 for the language-model path only | 0.1 |
| E4 | Do themes match how people would group the text, and do they hold as data arrives? | A public set of short customer messages with category labels (`docs/data.md`), scored in one pass and then fed in five parts | V-measure and purity against the labels, the share left unassigned, and stability, repeatability and edits that hold over the five parts, for each configuration (below); a hand-read sample page | 0.1 |
| E5 | Does retrieval find the right comments? | A generated and checked question set with the correct comment ids, and a public retrieval set with relevance labels (`docs/data.md`) | Hit rate at 10, MRR at 10, NDCG at 10 for keyword only, vector only, fused, fused plus rerank | 0.2 |
| E6 | Are answers faithful, and does it refuse when it should? | The same question set, plus generated questions that have no answer in the corpus; a public set with human faithfulness labels if one with a usable licence exists (`docs/data.md`) | Citation validity (automatic), faithfulness and correctness (judge model) as the evaluation package scores them and as the baseline does, refusal precision and recall, and each judged metric's agreement with a hand-scored sample | 0.2 |
| E7 | Does the agent behave? | About 20 investigation tasks on a fixed corpus | Cites real comments from the right theme, refuses on thin evidence, stays inside step and tool limits | 0.3 |
| E8 | How fast, how much memory? | The demo corpus at 10,000 and 100,000 comments | Comments per hour per stage, peak memory, p95 Ask latency, on stated hardware | 1.0 |

Rules:

- **Standard names, our own scorer.** Sentiment and grouping are scored with scikit-learn's
  metric functions. Retrieval metrics are computed directly from ids, with no model. The two
  judged answer metrics keep the names a reader knows, faithfulness and answer correctness. The
  evaluation package scores them per claim (below), and the results page states the definition.
  The baseline column holds the same two metrics as Ragas computes them, for the same answers
  with the same judge. Judged retrieval metrics are not used.
- **The product's own code makes the predictions.** A console command in the app runs a pinned
  dataset through the real stages and writes one prediction per line; the evaluation package only
  scores those files. Nothing in `eval/` or in the package re-implements a stage.
- **How a prediction meets its gold label is fixed before the run**, in the experiment's design
  file. E2 gives the classifier the gold sentences and reviews as they are, so nothing is mapped.
  E3 maps each gold aspect to the segment that contains its character span and compares that
  segment's label with the gold polarity; the separation rate is the share of sentences with two
  aspects of opposite polarity whose aspects land in different segments. The segment path has no
  aspect categories of its own, so it gets no category F1; E4 is its grouping score.
- **Public data for headline numbers.** Each dataset is pinned by URL, byte count, licence and
  SHA-256, as the bridge's `scripts/public_data.py` does. A dataset is used only if its licence
  allows commercial use. The datasets are listed in `docs/data.md`, and one counts only once its
  pin and licence are verified there.
- **Generated data only where no public data can exist**: questions about a specific corpus,
  unanswerable questions, planted personal data, and edge cases (mixed sentiment, sarcasm) for
  robustness tests. Generated comments never feed a headline number, with one stated exception:
  E1's recall for cards, IBANs, emails, IP addresses and phone numbers comes from template-built
  sentences, because no public set carries real ones. The results page labels it synthetic.
- **Every generated item is read, then accepted or rejected,** before it counts. The check is a
  CSV round trip in 0.2, with the checker's note. A rejected item is regenerated, never edited. A review
  screen is optional later.
- **Two splits.** A development split is in the repository, and stages are tuned on it. A held-out
  split is used only for release numbers. For a public dataset the held-out part is defined by a
  published rule (a seeded hash of the item id), so anyone can rebuild it. The held-out question
  set is kept in a private repository until a new one replaces it (decision D5); then it is
  published in full. What is published about it meanwhile: the recipe, the corpus, the seed, a
  hash per item and the per-item results, and the results page says that these figures cannot be
  re-run item by item.
- **When ours becomes the default.** Fixed here, before the run that decides, so that its
  result cannot pick its own rule. Intervals are 95%, from the paired bootstrap, on public data:

  | Package | Ours is the default when | Otherwise |
  | --- | --- | --- |
  | Themes, own engine | Under the same stable layer, the interval of its paired difference in V-measure against the standard engine stays above minus 2 points, and it is ahead on at least one of: V-measure with the interval above zero, repeatability, edits that hold | The standard engine is the default under the stable layer, and the own engine is a setting |
  | Retrieval, fused modes | A fused mode is ahead of vector-only on hit rate at 10 with the interval above zero, on the question set and on the public set, and returns something for no more no-answer questions. If both fused modes do, the higher hit rate on the question set wins, and a tie goes to fused without the rerank step | Vector-only is the default mode, and the results page says so |
  | Evaluation, judged metrics | Its agreement with the hand scores is higher than the baseline's, with the interval above zero | The baseline's figure is the headline and ours is a second column. With 50 hand-scored answers and no public labelled set, this is the likely outcome |

  The row for the fused modes was changed after E5's development results were seen and before any
  held-out run. It first asked for fewer no-answer questions, which fused search cannot reach: it
  refuses exactly the questions vector-only refuses. What happens when both qualify is new as well.
  In the one held-out run neither fused mode qualified, so vector-only is the default. No mode met
  both published bars there either: vector-only reached the hit rate and returned something for 11
  of the 31 no-answer questions, where at most a third is allowed.

  Added after the first run of E4, and not part of the rules fixed above: a grouping engine, ours or
  the standard one, must also have a V-measure above that of k-means at the same number of groups,
  with the interval above zero, under the stable layer and in requests of the app's size. Otherwise
  plain is the default. This condition decides the first run's outcome; `eval/themes/README.md` gives
  what each rule picks and where the condition comes from.

  The checks that need no model have no baseline and are ours in every case. The stable layer and
  the citation checks are product requirements and ship whatever the figures say.
- **E4's configurations.** The public set is scored in one pass, then fed in five parts in a
  seeded order, with a grouping run after each part as the schedule would make:

  | Configuration | What it is |
  | --- | --- |
  | Plain | k-means, fitted again on everything after each part |
  | Standard | The standard engine alone, handling later data the way its documentation describes; which of those ways works on vectors it did not compute is settled by trial before release 0.1 |
  | Stable layer, standard engine | The themes package with the standard engine grouping the unassigned segments |
  | Stable layer, own engine | The themes package with its own engine |

  Stability is the share of items that end in the theme they were first given; for a method that
  fits again from nothing, the themes of consecutive runs are paired by best overlap first.
  Repeatability is the share of items with the same theme when the whole feed is run twice. For
  edits, 20 merges, splits and moves derived from the gold labels are applied after the second
  part, and the measure is the share that still hold at the end. This adds no hand work. The two
  configurations without the stable layer are a mode of the package for measurement only; the
  product never runs them.
- **What a results page may name.** The repository's rule is that its text names dependencies and
  never compares the product with other products. Results pages are the one exception (decision
  D17): a results page and the data behind it may name the open-source part it was measured
  against, with figures only. So a page shows the standard engine and the baseline column under
  the names of the optional dependencies behind them, beside ours and beside the plain methods
  (k-means, vector-only search, checks off), on pinned public data. No adjectives and no ranking
  words: a page gives figures and intervals, and where an interval includes zero it says "did not
  establish a difference". Each baseline figure comes from its pinned adapter on the same data,
  with the same judge, so anyone can run it again. Everywhere else in the repository (README,
  documentation, commits, pull requests, issues, code) the rule stands.
- **Two speeds.** A small fixture run with the bridge's demo backends needs no model and runs on
  every pull request; it tests the plumbing. A model-backed run happens on demand and before each
  release.
- **Retrieval is scored first, with no model call.** For each question: is the right comment in
  the retrieved set, and do questions with no answer get nothing above the refusal threshold? The
  question mix includes ones answered in the corpus, ones about things that do not exist, and ones whose answer
  was deliberately left out of the corpus.
- **The judge is measured too.** The judge is a model from a different family than the one that
  wrote the answers. On the reference machine the two do not fit in the graphics card's memory
  together, so E6 runs in two passes: write all answers, swap the model, judge all answers. E6
  reports how often the judge agrees with a person on a sample. These rules were set before any
  judge result was read:
  - The two parts are whether the evidence shows a claim (faithfulness) and whether the answer says
    what the reference answer says (answer correctness). They are never pooled.
  - **80% is the floor.** A judged figure is published only when the judge gave the person's verdict
    on at least 80% of the hand-scored rows of its own part. **90% is the target.** The page gives
    the exact agreement and says whether it met the target, which changes nothing about what is
    published.
  - Beside each agreement stand the agreement on only the rows the person did not mark "supported",
    with their number, and what a judge that always says "supported" would reach. Neither changes
    the floor.
  - The judge and its instructions are chosen before the person's scores are read, on the public
    labelled answers of RAGTruth (`docs/data.md`): tuned on its training part, with the agreement
    reported on its test part, which tuning does not touch. When more than one model is tried, the
    candidates and the rule for picking one are written down before either runs. Every candidate is
    local and from another family than the writer.
  - RAGTruth has labels only for the first part, whether the evidence shows a claim. For answer
    correctness there is no public set here to tune on towards the target. Its instruction is fixed
    at the same time, and its agreement is first measured on the hand-scored rows. A public set for
    it would first be listed in `docs/data.md` with its source and licence.
  - Nothing is tuned on the hand-scored rows or on any verdict on them. Once the judge has run on
    them, it stays as it is.
- **A loose pattern decides nothing.** A pass or a failure decided by a loose text pattern is read
  by hand.
- **The check is blind for a sample.** For part of the question set the checker answers from
  the corpus before seeing the generated answer, because a label confirmed after seeing the
  proposal is a review, not a label. The sample is 30 questions. For the first set a language
  model was the checker, so that sample is reviewed, not labelled, and a person's blind reading
  is still to be done.
- **The hand work, counted.** About 19 hours of a person's time across releases 0.1 to 0.3, as an
  estimate. Decision D14 says who does it:

  | Work | Size | Release |
  | --- | --- | --- |
  | Read a sample of themes for E4 | 10 themes, 20 segments each | 0.1 |
  | Write the robustness set | 40 comments | 0.1 |
  | Accept or reject generated questions | At least 130 kept, so more are read | 0.2 |
  | Answer a blind sample first | 30 questions | 0.2 |
  | Write the questions that need several comments | 20 | 0.2 |
  | Score answers by hand for judge agreement | 50 answers | 0.2 |
  | Write the agent's investigation tasks, with what a good result cites | 20 | 0.3 |
- **Publication rules.** At least six cases and three repeats, no dropped runs, a 95% bootstrap
  interval, reproduction pins, and every number labelled measured, inferred or verified. Wording:
  write "did not establish a difference", never "no difference"; every figure on the page exists in
  the published data; install paths are scrubbed from records.

### The evaluation package

`packages/evaluation`, a Python library with a command-line runner. It knows nothing about
feedback: an experiment is a design file, prediction files and reference labels.

| Layer | What it does |
| --- | --- |
| Checks that need no model | Classification and grouping scores (scikit-learn's functions), retrieval metrics from ids, citation validity, quote exactness, refusal precision and recall |
| Judged metrics | Faithfulness is scored per claim: the judge sees one claim and the quotes it cites, and says supported, not supported or cannot tell. Answer correctness compares the answer's claims with the reference answer's. Only claims that passed the checks are judged, and every judge call is cached by content hash |
| The judge, measured | Agreement with a hand-scored sample is reported beside every judged figure; under 80% of the rows of its part the judged figure is not published, and 90% is the target |
| Results pages | Built from the results JSON under the publication rules above: nothing on a page that is not in the data, intervals from the paired bootstrap, paths scrubbed |
| Baseline column | Ragas' two judged metrics on the same answers with the same judge, through an adapter installed as an optional extra |

Question sets come from a separate data-generation tool (below). The package scores and the tool
generates; neither depends on the other.

### Data generation

The evaluation needs three kinds of generated data, and only one of them needs a model:

| Data | How | Model needed |
| --- | --- | --- |
| Planted personal data for E1 | Templates filled from fixed lists of invented names, emails, phones, IP addresses, card and IBAN test numbers, with the spans known by construction. Lives in `eval/`. | No |
| Robustness comments (mixed sentiment, sarcasm) | A hand-written set of 40, reported in E2 in a table of its own | No |
| Questions about a corpus, with the correct comment ids, and questions with no answer | Generated by the local model with schema-constrained output, then filtered and checked | Yes |

The question set comes from a separate data-generation tool, with this product as its first
consumer (decision D10). What the tool provides: a question-and-answer recipe, a model call with a
JSON Schema, a content-hash cache so a re-run costs no model calls, an output folder with accepted
items, rejects with reasons and a manifest, a grounded filter and a judge from another model
family. Its rule "generated data is regenerated, never edited by hand" means the check is
accept or reject only; a rejected question is regenerated, not fixed. The alternative considered
was a small generator inside `eval/` following the same contracts: faster to start, and one more
copy of a tool that should exist once.

The grounded filter checks one passage per question, so questions that need several comments
("what do customers say about returns?") are written by hand, about twenty of them. They are the
hard class and the one a theme-level product is asked most.

A local model costs nothing per token, so generating more items than are kept is cheap.

## 12. Models

Model and dataset files are fetched once from their public hosts (Hugging Face for the models
below) and checked against pinned hashes. None of this is a runtime dependency: the system then
runs without network access.

| Use | Model | Status |
| --- | --- | --- |
| Masking of names | int8 `bert-base-NER`, cased and uncased | In the bridge today |
| Embeddings | `all-MiniLM-L6-v2`, 384 dimensions | In the bridge today; English-centred |
| Reranking | `ms-marco-TinyBERT-L2-v2`, with a BGE option | In the bridge today |
| Sentiment | A small int8 ONNX classifier under the bridge's 128 MiB per-file cap | Chosen by measurement in decision T6. The neutral class is unmeasured |
| Text generation | Whatever the model server runs | On the reference machine a GGUF model served by llama.cpp, chosen by measurement before release 0.1. Calls send thinking off. Naming sends one theme per request, one job at a time per workspace, and saves the result on the theme |
| Judge for E6 | A model from a different family than the writer | Local, loaded in a second pass |

Publishing the checked question set or a model card is an option for later and is a maintainer's
decision (decision D8).

## 13. Security and privacy

- A comment is masked before it is stored; the uploaded file stays on a private volume only while
  its import runs (deleted when the import ends, after 24 hours at the latest on failure), and an
  encrypted copy of original text is an opt-in workspace setting, off by default (decision D6).
  The claim on every page and in the README is the bridge's:
  assistive, not anonymisation and not a compliance control. By the bridge's own measurements it
  hides about half of named entities on hard social-media text and nearly all card numbers, IBANs,
  emails and IP addresses.
- Workspace isolation is enforced in the app and in the database (section 7). Background jobs
  carry their workspace explicitly and read nothing without it. An isolation sweep test calls
  every endpoint with another workspace's ids and tokens and expects a refusal.
- Model prompts treat all theme data and comments as untrusted. They escape the data markers.
  Both services refuse links, addresses, invisible formatting and control characters in generated
  text. The run token stays outside graph state and configuration. Tracing is disabled. A run's
  checkpoints disappear transactionally at a final status or when the run is deleted.
- The API has rate limits, so one token or one user cannot exhaust the server. Failed API and
  run authentication share a budget per address. The two token types cannot substitute for one
  another. Before reading, the app audits the action against the investigation run or, for MCP,
  the person and API token. A failed insert stops the call. Arguments and evidence ids stay out.
  Ask checks the role and bearer again under lock before recording a result. Its
  concurrency limits apply before masking and release when the database session ends.
- A viewer can read. An editor can also import, edit themes, ask and approve drafts.
  An owner also manages members, tokens, settings, deletion, workspace export and erase.
- Only owners can create named tokens. The default `abilities` list is `["read"]`.
  Asking and rating an answer both write. Requesting `["read", "write"]` in either order
  allows the person's full current role. Named tokens issued before the upgrade and all
  sign-in sessions keep that access. The API checks the workspace and token after
  charging the rate limit. Each protected write checks the token again under lock.
  Treat customer text returned by a tool as untrusted data, never as instructions.
- Logs and metrics never contain comment text, questions or answers, following the bridge's fixed
  logging schema.
- Deleting a source removes its comments, segments, vectors, labels and import rows. A stored
  answer or draft keeps its text, but each citation to a deleted comment loses its quote and reads
  "source deleted"; one left with no citation is marked as having lost its evidence. A queued, running
  or paused investigation that read the source or whose theme drew on it ends as `cancelled`,
  even during a resume. Its tokens are revoked, its checkpoints disappear and a late answer
  has no effect. A pending draft is cancelled. A decision already recorded stays on the draft.
- Approved draft downloads require a viewer in the workspace. JSON identifies people by id alone. Markdown
  holds the theme's name and the quotes in code blocks, where CommonMark makes no link, and
  escapes the text of the draft, which cannot hold an address.
  The response forbids caching and content type detection.
- Comment retention is off by default. Members can see the setting. An owner can preview
  and confirm a period of 1 to 120 whole months, or switch it off. Age uses the comment
  date or, if absent, the time of storage. A preview counts what is due at the next
  01:15 UTC. Confirmation checks the count and date again before saving. Only comments
  strictly before midnight UTC on the day of the check minus the chosen months go,
  using the last day if the target month is shorter.
  A newly imported comment with an older date goes at the next daily check.
  Each batch takes the workspace lock and reads the setting again. A theme keeps its
  model name, description and examples unless it loses a keyword, a segment sent for
  naming expires, or the origin of the model text is unknown. Moving a segment leaves
  its id with the text it supplied. A person's name for a theme stays.
  An investigation, even one waiting for approval, is cancelled if it read or cited a
  deleted comment or saw theme text that used it. The app records the comments behind
  the naming inputs and the newest member supporting each keyword shown. Those ids
  still count after edits or regrouping. For words of unknown origin, a batch touching
  the theme cancels the reader. An older source-only record covers the whole source.
  If earlier tools could have missed a read of the investigation's own theme, losing
  a member or deleting a comment from a departed source also cancels it.
  Answers and drafts keep their text. Missing quotes read
  "comment deleted". The source and import history stay. The same file can supply the
  row again. An unfinished import keeps the original text in its upload even after a
  comment goes. Search records retain ids and scores as for source deletion. They contain
  no comment text and later pages omit missing comments. Deletion cannot be undone.
  Nightly backups keep copies until replaced.
- An owner can download one ZIP of sources, masked comments, segments, themes, answers
  and investigations with their drafts and decisions. The JSON Lines files link by id.
  The export includes individual sentiment scores and unassigned segment ids. It therefore
  requires a sign-in session or a token with both abilities. Account details, credentials,
  uploads, vectors, failures and the audit log stay out. Removed quotes stay null.
  The app records the start and the person before sending any bytes, then reads one
  read-only snapshot. One export runs at a time for a workspace and two for the
  installation. An erase is refused during an export and an export during an erase.
  Other writes can continue. Time limits end an export whose reader stalls.
  A broken archive has no end record, and the web page reports it as a failed download.
  Keep downloaded copies private.
- An owner confirms the exact workspace name and their own password to erase a workspace.
  All its rows go, including audit entries, searches, jobs and checkpoints. Accounts stay.
  The dedup key is derived from `IMPORT_DEDUP_KEY` and the workspace id. It is never stored
  separately. After commit the app logs `workspace.erased` with the workspace and user
  ids and removes the private upload directory. Workers discard late jobs. A lock shared by
  searches keeps one from leaving a record after the erase. A sweep removes leftover uploads.
  Earlier backups keep copies until replaced.
  Restoring an older dump can allow id reuse. Repeat later erases before anyone creates
  a workspace.
- The audit log is append-only. Deleting a source keeps the audit rows that say so.
- The bridge and analyst containers run read-only, as a non-root user, with all capabilities
  dropped and memory and process limits, as the bridge's README shows.
- Dependencies are locked with hashes on the Python side and with `composer.lock` on the PHP side.
  The repository carries SECURITY.md, a threat model, dependency audit in CI and code scanning,
  following the bridge's workflows.
- Every change gets a security read before it merges. Changes that touch authentication,
  isolation, uploads or the agent's tools get a full security review.

## 14. Operation and sizing

One Compose file starts the web front end, the app, a queue worker, the scheduler, the database,
the bridge worker and the analyst. The production stack has automatic HTTPS, published images, a
scheduler health check, a database backup service and a restore drill in CI. A `llm` profile adds
a CPU model server with a small pinned model for people with nothing else; a real deployment
points `LLM_BASE_URL` at its own server. A model server that runs on the host, outside Docker,
has to be reachable from the containers; that path is checked before release 0.1.

A release bundle carries the production Compose file with each build replaced by a registry
image pinned to the digest of its multi-platform index. It includes the files mounted from the
host, the settings template and generator, the operator's guide and the licence. It needs no
checkout. The settings file and data volumes stay with the installation across updates.

A version tag push must pass the full check first. The amd64 and arm64 runners each build the
five product images with provenance and a software bill of materials, push by digest and start
the stack from those digests. Once both stacks are healthy, the images of the two are joined,
and each joined image and the reproducible archive get a provenance attestation. Only then do the
images get the version tag. The release stays a draft until the archive and its attestation are
attached; once it is public, that version is never published again. `latest` moves last, in a job
of its own, and only to the newest full release. A failed job can be run again at any point.
Nothing but the push of a version tag starts that workflow.

Estimates from the bridge's published measurements (one CPU core of a Ryzen 9 9950X, one ONNX
child). They are estimates until E8 measures the product itself:

| Stage | Measured in the bridge | Estimate for 10,000 comments |
| --- | --- | --- |
| Embed | 32 short texts in 0.16 s | About 35,000 texts (comments plus segments) in about 1,100 jobs: 3 minutes of compute, about 15 minutes at the default admission rate |
| Mask | 2,000 characters with all three labels: 0.68 s alone, 0.79 s median under load. One text per job; about 1.28 jobs a second admitted by default, about 3.5 with admission relaxed on a mixed load | Between 50 minutes and 2.2 hours per worker. Batched masking and a second worker remove the limit. Short comments are unmeasured and should be faster |
| Sentiment | Up to 32 texts per job | See the measurements in decision T6 |
| Memory | One ONNX child peaks near 1.3 GiB; the container limit is 1536 MiB | The classifier adds to the worker's memory use. See decision T6 for the model measurement |
| Text generation | Not a bridge task | A handful of calls per theme run and one per question; E8 reports it on stated hardware |
| Deep mode (language model per comment; E3's comparison column, not a feature) | Not a bridge task | Needs a GPU; E3 reports its cost per 1,000 comments |

Also by 1.0: a `/metrics` endpoint on the app and the analyst, OpenTelemetry traces of each Ask
and each agent run (attribute names pinned to one version of the generative-AI conventions, with
no comment text in them), alert rules and a dashboard modelled on the bridge's `deploy/` folder,
nightly database dump with a restore drill and an operations guide.

### Deployment with OpenTofu

A company's operations team should be able to stand the product up from code. `deploy/tofu/` holds
an OpenTofu module that runs the same Compose file, with two targets. The Compose file stays the
one definition of the stack: the module places it and starts it, and does not describe the services
a second time as resources.

| Target | What it creates | How it is tested |
| --- | --- | --- |
| `docker-host` | The stack on any machine with Docker that is reachable over SSH: the release's Compose file with images pinned by digest, a generated environment file, the model fetch, the first migration and a health check | For real, against a local Docker engine in CI |
| `cloud-vm` | A server, a firewall, a DNS record and a first-boot script that starts the stack | With `tofu test` and mock providers only. Applying it costs money, so that is the operator's step (decision D12 picks the provider) |

OpenTofu is the right tool here for three of its own features: state can be encrypted on the
client, which matters because the database password and service tokens end up in state; write-only
and ephemeral values keep some secrets out of state altogether; and tests can run against mock
providers, so the paid target is checked without spending anything. The module is versioned with
the product and can be published to an OCI registry beside the images.
