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
- A `tools` service in the Compose stack: five read-only calls on one workspace's themes and comments, for the investigations that come later. It publishes no port, every call is in the audit log, and nothing uses it yet. Before a restore on a running stack, stop it together with the other services.

### Fixed

- Rate limits count exactly when requests arrive at the same moment.
- A first start of the Compose stack no longer fails now and then because two services fill the same volume at once.

### Security

- Updated PHP packages past the advisories published in December 2026, the most serious in `egulias/email-validator`.
