# T4: Agent checkpoints in PostgreSQL

Status: Decided by measurement, 2026-12-05
Date: 2026-12-05

## Decision

The agent keeps its state in PostgreSQL through LangGraph's PostgreSQL checkpointer, in a schema
of its own, so a paused run survives a restart of the analyst.

## What was found

- Tested with langgraph 1.2.25, langgraph-checkpoint-postgres 3.2.1, psycopg 3.3.9 and
  PostgreSQL 17.12.
- A run paused at an interrupt, the process was killed, and a new process resumed the same
  thread through approval and publishing to the end.
- The checkpointer's setup creates four tables: `checkpoints`, `checkpoint_blobs`,
  `checkpoint_writes` and `checkpoint_migrations`.
- The checkpointer has no schema parameter and its SQL does not qualify table names. Without
  further options the tables land in `public`. Setting `search_path` in the connection string
  options put all four in a schema of their own; that schema has to exist before setup runs.
- On resume the interrupted node runs again from its first line, so code before the interrupt
  runs twice.

## What this changes in the build

- The checkpointer's tables live in a schema of their own, chosen by putting `search_path` in
  the connection string options.
- The product's own migration creates that schema before the checkpointer's setup runs.
- The saver is built with `from_conn_string`, which sets the connection options it needs.
- Nothing with a side effect sits before an interrupt in a node. Side effects go after the
  interrupt or into a node of their own.
