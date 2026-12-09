"""Helpers shared by the tests."""

from __future__ import annotations

import json
import os
import shutil
import subprocess
import sys
from pathlib import Path
from typing import Any

GATE_FIXTURES = Path(__file__).parent / "gate_fixtures"
# The same command line reached as a module and as the installed console command.
LAUNCHERS = ("module", "command")
# A command line that blocks fails its test after this many seconds instead of hanging it.
TIMEOUT = 180


def installed_command() -> str:
    # An environment that is not activated keeps its commands beside its interpreter.
    beside = str(Path(sys.executable).parent)
    command = shutil.which("scorefiles", path=os.pathsep.join([beside, os.environ.get("PATH", "")]))
    assert command is not None
    return command


def run_as(
    launcher: str, *args: str | Path, cwd: Path | None = None
) -> subprocess.CompletedProcess[str]:
    """Run the command line in a fresh process, so the exit code is the real one."""
    prefix = (
        [installed_command()] if launcher == "command" else [sys.executable, "-m", "scorefiles"]
    )
    command = [*prefix, *(str(arg) for arg in args)]
    return run_bounded(command, cwd=cwd)


def run_bounded(
    command: list[str], cwd: Path | None = None, env: dict[str, str] | None = None
) -> subprocess.CompletedProcess[str]:
    """Run a command in a fresh process; one that outlives TIMEOUT raises TimeoutExpired."""
    return subprocess.run(
        command, capture_output=True, text=True, cwd=cwd, env=env, check=False, timeout=TIMEOUT
    )


def run_cli(*args: str | Path, cwd: Path | None = None) -> subprocess.CompletedProcess[str]:
    return run_as("module", *args, cwd=cwd)


def write_json(path: Path, value: Any) -> Path:
    path.write_bytes((json.dumps(value, indent=2) + "\n").encode("utf-8"))
    return path


def write_jsonl(path: Path, rows: list[dict[str, Any]]) -> Path:
    path.write_bytes("".join(json.dumps(row) + "\n" for row in rows).encode("utf-8"))
    return path


def design(task: str, measures: list[str], **extra: Any) -> dict[str, Any]:
    base: dict[str, Any] = {
        "format": 1,
        "name": "case",
        "task": task,
        "reference": "reference.jsonl",
        "systems": [{"name": "a", "predictions": "a.jsonl"}],
        "measures": measures,
        "bootstrap": {"seed": 3, "repeats": 50},
    }
    return {**base, **extra}


def write_experiment(
    folder: Path, design_document: dict[str, Any], files: dict[str, list[dict[str, Any]]]
) -> Path:
    """Write a design and its JSON Lines files; returns the design's path."""
    for name, rows in files.items():
        write_jsonl(folder / name, rows)
    return write_json(folder / "design.json", design_document)


def labelled(labels: list[Any], field: str = "label") -> list[dict[str, Any]]:
    return [{"id": f"i{index}", field: label} for index, label in enumerate(labels)]


def figures(results: dict[str, Any], system: int = 0) -> dict[str, float]:
    return {m["name"]: m["value"] for m in results["systems"][system]["measures"]}
