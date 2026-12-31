# Feedback analyser

A self-hosted web application that turns a company's free-text customer feedback into themes,
sentiment and trends, lets staff ask questions about it in plain language with the sources shown,
and drafts follow-up actions for a person to approve. It runs on the company's own server: each
comment is masked before it is stored, the uploaded file is kept only while its import runs (24
hours at most after a failure), an encrypted original is an opt-in setting, off by default, and no
text goes to a hosted AI service.

It is also a worked, measured example of production AI engineering: retrieval, an agent that waits
for human approval, and a published evaluation that states where the system fails. Three parts are
packages other projects can use: evaluation, retrieval with proof for Laravel, and stable themes.

The masking is assistive: it is not anonymisation and not a compliance control.

## Status

The web application runs imports and shows masked comments. The theme board shows mentions,
negative and mixed sentiment, weekly trends and alerts. People can open the comments behind a
theme's counts, review themes and edit them.
The [evaluation](eval/README.md) runs masking and sentiment experiments.
Version 0.1 has yet to be released.

| Release | What a user gets |
| --- | --- |
| 0.1 | Import, masking, themes, sentiment, trends, evidence behind every number |
| 0.2 | "Ask": questions answered from the comments, with citations and a refusal path |
| 0.3 | An agent that investigates a theme and drafts an action for approval; an MCP server |
| 1.0 | Capacity limits, metrics, erase and restore, a deploy guide, images with build provenance |

## Layout

```
app/        Laravel API, queue jobs, tool layer, MCP server
web/        Next.js front end
analyst/    Python service (grouping, theme naming, agent)
packages/   retrieval (PHP), themes and evaluation (Python)
eval/       dataset pins, experiment designs, results pages
deploy/     compose files, the OpenTofu module, alert rules, dashboard
docs/       design, protocol, operations, security, data, decisions
scripts/    check.sh (what CI runs), fetch scripts, demo seed
```

## Documents

- [docs/design.md](docs/design.md): the product design.
- [docs/decisions/README.md](docs/decisions/README.md): the decisions behind it.
- [CHANGELOG.md](CHANGELOG.md): what changed, newest first.

Licence: MIT, see [LICENSE](LICENSE).
