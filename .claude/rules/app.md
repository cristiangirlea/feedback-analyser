---
paths:
  - "app/**"
---
# The app (Laravel API)

- Laravel 13 on PHP 8.4. The app is the only writer of domain tables; the analyst's results arrive
  through its job API and the app stores them.
- Every workspace-scoped table carries `workspace_id`; the exceptions are `users`, `workspaces`,
  the model registry and the agent's checkpoint tables. The scope is enforced twice: in the global
  query scope and in PostgreSQL row-level security. Never bypass one because the other exists.
- Queue jobs and console commands carry the workspace id and set it before any query; a job
  without one reads no rows.
- No unmasked text in queue payloads or logs, ever. None in database tables either, except the
  opt-in encrypted copy (decision D6). Original text leaves the app only for the bridge's masking
  job. Retries read rows from the uploaded file by line number; text that staff type is masked
  before it is stored or sent to a model.
- Search and Ask go through the retrieval package, never through ad hoc queries.
- Language-model calls go through the Laravel AI SDK.
- The audit log is append-only and holds ids and actions, never comment text.
- A count and its list come from the same filter, and a test asserts that they agree.
