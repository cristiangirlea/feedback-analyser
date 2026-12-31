"""The task allowlist: names, input validation and the code each task runs."""

from __future__ import annotations

import os
import re
import signal
import tempfile
import time
from pathlib import Path
from typing import Final

from analyst import grouping, investigation, naming
from analyst.settings import InvestigationSettings, ModelServer

JsonObject = dict[str, object]

MAX_DELAY_MS: Final = 5000
MAX_HOLD_SECONDS: Final = 60.0
HOLD_POLL_SECONDS: Final = 0.01
PUBLIC_TASKS: Final = (
    "test.delay",
    grouping.TASK,
    naming.TASK,
    "agent.investigate",
    "agent.resume",
)
FAULT_TASKS: Final = ("test.hold", "test.die", "test.env")

_HOLD_NAME = re.compile(r"[a-z0-9]{1,32}")


class InvalidInputError(ValueError):
    """The task name or its input does not match the task's contract."""


def enabled(test_tasks: bool) -> tuple[str, ...]:
    return PUBLIC_TASKS + FAULT_TASKS if test_tasks else PUBLIC_TASKS


def release_file(name: str) -> Path:
    """The file whose arrival lets a held task go on; the name is checked, never a path."""
    if _HOLD_NAME.fullmatch(name) is None:
        raise InvalidInputError
    return Path(tempfile.gettempdir()) / f"analyst-hold-{name}"


def _bounded(payload: JsonObject, name: str, low: int, high: int) -> int:
    value = payload.get(name)
    if (
        set(payload) != {name}
        or not isinstance(value, int)
        or isinstance(value, bool)
        or not low <= value <= high
    ):
        raise InvalidInputError
    return value


def _hold_name(payload: JsonObject) -> str:
    value = payload.get("name")
    if set(payload) != {"name"} or not isinstance(value, str):
        raise InvalidInputError
    release_file(value)
    return value


def validate(task: str, payload: JsonObject, test_tasks: bool) -> JsonObject:
    """Return the normalised input, or raise for an unknown task or a bad input."""
    if task not in enabled(test_tasks):
        raise InvalidInputError
    if task == "test.delay":
        return {"delay_ms": _bounded(payload, "delay_ms", 0, MAX_DELAY_MS)}
    if task.startswith("agent."):
        try:
            investigation.validate(task, payload)
            return payload
        except (ValueError, KeyError, TypeError, OverflowError):
            raise InvalidInputError from None
    if task == naming.TASK:
        try:
            return naming.validate(payload)
        except ValueError:
            raise InvalidInputError from None
    if task == grouping.TASK:
        try:
            return grouping.validate(payload)
        except grouping.GroupingInputError:
            raise InvalidInputError from None
    if task in ("test.hold", "test.die"):
        return {"name": _hold_name(payload)}
    if payload:
        raise InvalidInputError
    return {}


def _wait_for_release(name: str) -> bool:
    path = release_file(name)
    end = time.monotonic() + MAX_HOLD_SECONDS
    while not path.exists():
        if time.monotonic() >= end:
            return False
        time.sleep(HOLD_POLL_SECONDS)
    return True


def run(
    task: str,
    payload: JsonObject,
    test_tasks: bool,
    server: ModelServer | None = None,
    deadline: float = float("inf"),
    *,
    settings: InvestigationSettings | None = None,
) -> JsonObject:
    """Run a validated task; called in a worker process only."""
    checked = validate(task, payload, test_tasks)
    if task.startswith("agent."):
        from analyst import graph  # noqa: PLC0415

        return graph.run(
            task, checked, settings or InvestigationSettings(), server or ModelServer(), deadline
        )
    if task == "test.delay":
        delay = int(str(checked["delay_ms"]))
        time.sleep(delay / 1000)
        return {"slept_ms": delay}
    if task == naming.TASK:
        return naming.run(checked, server or ModelServer(), deadline)
    if task == grouping.TASK:
        # Imported here, in a worker, so the service process never loads numpy or the package.
        from analyst import grouping_run  # noqa: PLC0415

        return grouping_run.run(checked)
    if task == "test.hold":
        # Held until the test says so, so no test depends on how long a job takes.
        return {"released": _wait_for_release(str(checked["name"]))}
    if task == "test.die":
        _wait_for_release(str(checked["name"]))
        os.kill(os.getpid(), signal.SIGKILL)
        return {}
    return {"analyst_variables": sorted(n for n in os.environ if n.startswith("ANALYST_"))}
