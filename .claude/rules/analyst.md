---
paths:
  - "analyst/**"
---
# The analyst (Python service)

- Python 3.12. The service speaks the bridge's job protocol v1: submit, poll, cancel, typed result,
  idempotency key, bearer token, `/healthz`, `/readyz`, `/metrics`.
- It reads masked text and vectors through a read-only database role and returns results through
  its job API. The app stores them.
- It writes nothing but the agent's checkpoint tables, which live in a schema of their own.
- It never receives unmasked text, and its logs and metrics hold no comment text.
- Grouping goes through the themes package; the analyst adds no grouping method of its own.
- LangGraph is imported in one module only, behind an interface, so a plain state machine can
  replace it. The pipeline jobs are plain code.
- The agent's tools are read-only calls to the app's internal endpoint; no free-form SQL.
- Dependencies are locked with hashes. Code is typed and linted.
