# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- Accounts, workspaces, roles and API tokens, with sign-in and a workspace switch in the web app.
- Row-level security in the database, so one workspace's rows cannot be read from another.
- CSV and JSON import with sources, an upload form and a report of the rows that were refused.
- Masking of emails, phone numbers and names before a comment is stored.
- A comment browser with filters and keyword search.
- Splitting of comments into sentences and clauses, stored as segments.
- Vectors for comments and segments, one model per workspace, and `embeddings:rebuild` to change the model.
- A sentiment label with its score for every comment and segment, and `sentiment:rebuild` to change the model.
- Grouping of segments into themes on a schedule: new comments join existing themes, and a theme keeps its id from run to run.
- Names and short descriptions for themes from an optional model server; without one a theme shows its keywords.
- Pages to accept, archive, rename, merge and split themes and to move segments between them. Later grouping runs keep these edits.
- Weekly trends for each theme, and an alert when a theme's share of the comments rises well above its last four weeks. A workspace owner can change both limits.
- A theme board with filters, where every count opens the comments behind it.
- The retrieval package: keyword, vector and fused search, with an optional rerank, usable on its own.
- The themes package: grouping of texts with stable theme ids, and its own grouping engine.
- The evaluation package: scores for classification, grouping, retrieval and answers, a threshold gate and a results page.
- The Compose stack with backups, a restore and a check of the whole deployment.
- An optional `llm` profile that runs a small language model on the CPU.
- `demo:seed`, which loads a demo workspace from a public data set.
- A `tools` service in the Compose stack: five read-only calls on one workspace's themes and comments, for the investigations. It publishes no port, and every call is in the audit log.
- Investigations of a theme, started from the theme or one of its alerts: the analyst reads the evidence, writes a brief with word-for-word quotes and stops for a person. They need a model server. `db-init` now makes a third database role, whose password comes from `ANALYST_TOKEN`; run it again after an update or a new token.
- A read-only MCP server at `/api/v1/mcp`, so an assistant can list themes, read their figures and search comments in one workspace. An API token that can only read is enough for it.
- An approval queue for those investigations. Editors can correct a draft, approve it or reject it, and an approved draft can be downloaded as Markdown or JSON. Nothing is sent anywhere. Deleting a source cancels the unfinished investigations that read it.
- Search by meaning over a workspace's comments, as the groundwork for Ask, or by meaning and words together with `ASK_SEARCH` set to `fused` in the Compose file.
- Ask, as a page and an API: a question about a workspace's comments gets an answer from the local model with numbered quotes, or a plain refusal. Every figure opens the comments behind it. Editors can ask and rate an answer; every member can read them. The question is masked before it is stored, and deleting a source removes its quotes. Broad questions are often refused, even when comments exist.
- An answer shows low, medium or high confidence, from how often the search was right on the questions used for tuning. With `ASK_SEARCH` set to `fused` and no rerank, none is shown.
- In the retrieval package, a corpus can keep several vectors for each row in a table of their own.
- In the retrieval package, answers with checked citations: the application supplies the writer, and a claim comes back only when its quotes are found word for word in the search results. Under a score the application sets, it refuses without calling the writer.
- A checked set of questions about product reviews, and the steps that make one, to measure search and answers.
- Measured results for the four search modes behind Ask in `eval/results/retrieval/`, on the questions used for tuning, on the part held back and on a public set of claims. On the questions held back no mode met both bars: search by meaning returned something for 11 of 31 questions that have no answer, where 10 were allowed.
- Measured results for the answers Ask writes in `eval/results/answers/`, with the bundled model and the questions used for tuning. In each of three rounds it answered 34 of the 76 questions that have an answer and refused 27 of the 30 that have none. Whether the quotes support the answers is not scored yet.
- Twenty fixed investigation tasks on invented comments, and the results of the bundled model in `eval/results/investigations/`. Its drafts keep to the limits, propose an action and quote comments word for word. It often states a possible cause as a fact, and it can quote a comment that also holds a planted instruction, so read a draft before you approve it.
- The steps to publish a version: signed images for AMD64 and ARM64, and a bundle that starts the stack from them without a build. No version is published yet.
- An owner can erase a workspace with everything in it, its audit log and uploads included, on a page that asks for its name and the owner's password. Accounts stay, and so do copies in the nightly backups until they are replaced.
- An owner can have comments older than a chosen number of months deleted every night, with their quotes in answers and drafts. It is off until an owner sets it, and the page shows how many comments the next run would delete. Sentences that the model wrote in an answer stay, and nightly backups keep copies until they are replaced.
- An owner can download a whole workspace as one ZIP, for example before erasing it: its settings, sources, masked comments, themes, questions and investigations. A file inside explains every field.
- A restore counts the rows of every table against the dump, and a difference leaves the running database as it was.

### Changed

- A new named API token can only read unless its maker lets it write too. Tokens issued before keep their access. Before going back to an older version, follow the steps in `deploy/README.md`, since that version would let such a token write.
- The update that adds the deletion of old comments rewrites the `comments` table, and the app waits while it does. Plan a pause on a large installation.
- Investigation drafts propose an action. The change between the two periods and the mark for comments that disagree come from the figures, not from the model. Update the analyst and the app together: an older app refuses the new analyst's searches.
- Before a restore on a running stack, stop `tools` and `analyst` together with the other services. The steps in `deploy/README.md` name them all.

### Fixed

- Rate limits count exactly when requests arrive at the same moment.
- A first start of the Compose stack no longer fails now and then because two services fill the same volume at once.
- Deleting a source no longer hangs when the database has recorded full tables as empty, as can happen beside a large import.
- Searching the comment list with a language that no comment has no longer stores the typed text in the search record.
- Imports that wait while the workers are stopped queue one masking job each, not one more at every resume.

### Security

- Updated PHP packages past the advisories published in December 2026, the most serious in `egulias/email-validator`.
- Every base image is pinned by digest, and the repository check refuses one that is not.
