"""The worker process: takes one job at a time from its parent and answers on the same pipe."""

from __future__ import annotations

import logging
import os
import signal
from collections.abc import Callable
from multiprocessing.connection import Connection

from analyst import tasks
from analyst.settings import InvestigationSettings, ModelServer

GO_WAIT_SECONDS = 30.0

Run = Callable[[str, tasks.JsonObject, bool], tasks.JsonObject]


def main(
    conn: Connection, test_tasks: bool, server: ModelServer, investigation: InvestigationSettings
) -> None:
    for name in tuple(os.environ):
        if name.startswith(("LANGCHAIN_", "LANGSMITH_", "LANGGRAPH_", "OTEL_")):
            del os.environ[name]
    os.environ.update(
        LANGSMITH_TRACING="false",
        LANGCHAIN_TRACING_V2="false",
        LANGCHAIN_TRACING="false",
        LANGGRAPH_STRICT_MSGPACK="true",
    )
    # A library's log line or warning is raw text, and the service's log holds checked fields only.
    logging.captureWarnings(True)
    logging.disable(logging.CRITICAL)
    # A terminal's Ctrl-C reaches the whole group; the parent decides when a worker ends.
    signal.signal(signal.SIGINT, signal.SIG_IGN)
    serve(conn, test_tasks, server=server, investigation=investigation)


def serve(
    conn: Connection,
    test_tasks: bool,
    run: Run = tasks.run,
    go_wait: float = GO_WAIT_SECONDS,
    server: ModelServer | None = None,
    *,
    investigation: InvestigationSettings | None = None,
) -> None:
    """Answer `run` with `taken`, then run the task only when the parent says `go`."""
    conn.send(("ready",))
    while True:
        try:
            message = conn.recv()
            if not isinstance(message, tuple) or len(message) != 3 or message[0] != "run":
                return
            conn.send(("taken",))
            # The parent first records the job as running; without its word nothing runs.
            if not conn.poll(go_wait):
                return
            answer = conn.recv()
        except (EOFError, OSError):
            return
        if answer == ("drop",):
            # The job ended before it began: back to waiting for work.
            continue
        if answer != ("go",) and not (
            isinstance(answer, tuple) and len(answer) == 2 and answer[0] == "go"
        ):
            return
        try:
            if len(answer) == 2:
                result = tasks.run(
                    message[1], message[2], test_tasks, server, answer[1], settings=investigation
                )
            else:
                result = run(message[1], message[2], test_tasks)
            conn.send(("done", result))
        except Exception:
            conn.send(("failed",))
