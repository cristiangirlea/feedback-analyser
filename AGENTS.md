# Feedback analyser

A self-hosted web application that turns a company's free-text customer feedback into themes,
sentiment and trends, answers questions about it with the sources shown, and drafts follow-up
actions for a person to approve. Status: import, masking, sentiment, themes and trends run; 0.1
is not released.

`docs/design.md` is the design and `docs/decisions/README.md` lists the decisions behind it. Read
the section for the part you touch; don't reopen a decision, and don't copy the design into code
comments or other files.

## Layout

| Path | Holds |
|---|---|
| `app/` | Laravel API, queue jobs, tool layer, MCP server. |
| `web/` | Next.js front end. |
| `analyst/` | Python service: grouping, theme naming, the agent. |
| `packages/` | The three packages of our own: `packages/retrieval` (PHP), `packages/themes` and `packages/evaluation` (Python). |
| `eval/` | Dataset pins, experiment designs, results pages. |
| `deploy/` | Compose files, the OpenTofu module (`deploy/tofu`), alert rules, dashboard. |
| `docs/` | Design, protocol, operations, security, data, `decisions/`. |
| `scripts/` | `check.sh` (what CI runs), fetch scripts, demo seed. |

Each package has its own manifest, README, tests and version, and imports nothing from `app/`,
`analyst/` or `eval/`. Path-scoped detail is in `.claude/rules/`.

## Commands

`bash scripts/check.sh` is the one command CI runs. Run it from the repository root before every
push. Nothing else exists yet; a new check is added to that script, not beside it.

## Working rules

- **A branch delivers what it is for, nothing else.** One purpose per branch (one issue) and one
  pull request. Larger work is a feature branch: each piece is a branch merged into it, and the
  feature branch reaches `main` through one pull request.
- **A branch finishes everything its issue asks**, with no refactors, renames or extras beyond it.
- **Review findings.** Every defect, security point or missing test in what the branch touches is
  fixed in the branch before the push. Nits (wording, naming, style) are dropped, at most one line
  in the pull request. Only real work outside the branch's code, or something that needs a
  maintainer's decision, becomes an issue, and never a follow-up of a follow-up.
- **The default branch is merged in once before the final checks**, or for a conflict: CI tests
  the merge with `main`, so the local check should see the same.
- **Reviews are text, commits are changes.** Findings and the reason for a fix go into the review
  on the pull request. One commit per slice of work; a later finding is one more review entry and
  one more commit for all of it.
- **Tests arrive in the same pull request as the code.**
- Never push to `main`, force-push, tag or release: hand the command to a maintainer. Secrets are
  never read, printed or committed. Small diffs: don't restyle what you didn't change.

## Changelog and releases

`CHANGELOG.md` follows Keep a Changelog. Code branches leave it alone; one Markdown-only pull
request adds the lines under `## [Unreleased]` after a batch of merges. A release happens only when
a maintainer asks: a release-prep pull request, then a tag on its merge commit, then release notes
from that changelog section.

## Repository text

- Commits use a no-reply address: check `git config user.email` first.
- No AI attribution lines in commits or pull requests (no `Co-Authored-By`, no "Generated with").
- Say "a maintainer" for the people who run the repository.
- Name dependencies, but never compare the product with other products. The only exception: a
  results page may name the open-source part it was measured against, with figures only.
- Code comments are short one-line whys. No issue numbers or history in comments.
- British English, plain sentences, files in LF.

## Product rules

An agent must not break these; `docs/design.md` has the reasons.

- Only the app writes domain tables.
- No unmasked text leaves the app except to the bridge's masking job; none in logs, queues, metrics or traces.
- Every domain query is scoped to a workspace.
- Masking is never called anonymisation or a compliance control.
- `eval/` and the evaluation package never re-implement a stage of the product.

## CI

CI runs `scripts/check.sh` on GitHub's runners. Documentation-only changes are skipped.
