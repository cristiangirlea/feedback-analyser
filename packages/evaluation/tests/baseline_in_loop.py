"""Runs the baseline from inside a running event loop; started in its own process by a test.

Prints one JSON line: the baseline's faithfulness, how many chains Ragas started and how many
callback handlers those chains had between them.
"""

from __future__ import annotations

import asyncio
import json
import sys
from pathlib import Path
from typing import Any
from unittest.mock import patch

from langchain_core.callbacks.manager import CallbackManager

from answer_fixtures import answers_design, figure, write_answers_experiment
from scorefiles import run_design
from test_baseline import SYSTEMS, _ragas_judge

handlers: list[int] = []
_start = CallbackManager.on_chain_start


def _counted(self: CallbackManager, *args: Any, **kwargs: Any) -> Any:
    handlers.append(len(self.handlers) + len(self.inheritable_handlers))
    return _start(self, *args, **kwargs)


def main(folder: Path) -> None:
    path = write_answers_experiment(folder, answers_design(systems=SYSTEMS))

    async def inside() -> dict[str, Any]:
        return run_design(path, _ragas_judge(), folder / "cache")

    with patch.object(CallbackManager, "on_chain_start", _counted):
        results = asyncio.run(inside())
    value = figure(results, "faithfulness", 1)["value"]
    print(json.dumps({"faithfulness": value, "chains": len(handlers), "handlers": sum(handlers)}))


if __name__ == "__main__":
    main(Path(sys.argv[1]))
