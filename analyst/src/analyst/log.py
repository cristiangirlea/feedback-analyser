"""One JSON object per line; keys outside each event's list are dropped."""

from __future__ import annotations

import contextlib
import json
import queue
import threading
from datetime import UTC, datetime
from typing import TextIO

QUEUE_SIZE = 1024
CLOSE_WAIT_SECONDS = 2.0

ALLOWED: dict[str, frozenset[str]] = {
    "start": frozenset(
        {
            "port",
            "concurrency",
            "capacity",
            "result_capacity",
            "retention_seconds",
            "drain_seconds",
            "max_connections",
            "test_tasks",
        }
    ),
    "request": frozenset({"method", "route", "status", "duration_ms"}),
    "job": frozenset({"job_id", "task", "job_status", "queue_ms", "run_ms"}),
    "drain": frozenset({"duration_ms", "running", "interrupted"}),
    "stop": frozenset({"cancelled"}),
    "monitor_error": frozenset(),
}


class JsonLog:
    """Lines are written by a thread of their own, so a stuck stream never holds a request."""

    def __init__(self, stream: TextIO | None) -> None:
        self._stream = stream
        self._lines: queue.Queue[str | None] = queue.Queue(QUEUE_SIZE)
        self._thread: threading.Thread | None = None
        if stream is not None:
            self._thread = threading.Thread(target=self._write, args=(stream,), daemon=True)
            self._thread.start()

    def emit(self, level: str, event: str, **fields: str | int | bool | None) -> None:
        if self._stream is None or event not in ALLOWED:
            return
        stamp = datetime.now(UTC).isoformat(timespec="milliseconds").replace("+00:00", "Z")
        line: dict[str, object] = {"ts": stamp, "level": level, "event": event}
        line.update({k: v for k, v in fields.items() if k in ALLOWED[event]})
        with contextlib.suppress(queue.Full):
            self._lines.put_nowait(json.dumps(line, separators=(",", ":")))

    def close(self) -> None:
        if self._thread is None:
            return
        try:
            self._lines.put(None, timeout=CLOSE_WAIT_SECONDS)
        except queue.Full:
            return
        self._thread.join(CLOSE_WAIT_SECONDS)

    def _write(self, stream: TextIO) -> None:
        while (line := self._lines.get()) is not None:
            try:
                stream.write(line + "\n")
                stream.flush()
            except (OSError, ValueError):
                continue
