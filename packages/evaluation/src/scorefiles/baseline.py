"""The baseline's judged measures: Ragas' faithfulness and answer correctness, as an extra."""

from __future__ import annotations

from collections.abc import Callable, Sequence
from dataclasses import dataclass
from importlib import import_module, metadata

from .checks import fail

EXTRA = "baseline"
RAGAS_VERSION = "0.4.4"
# Factuality only: the judge is the only model, so the embedding part is weighted 0.
ANSWER_CORRECTNESS_WEIGHTS = (1.0, 0.0)
# Ragas' own prompts are cached under this version, so its keys never meet ours.
TEMPLATE = f"ragas-{RAGAS_VERSION}"
# What Ragas reads as the contexts of an answer: the comments the writer saw.
CONTEXTS = "retrieved"


@dataclass(frozen=True)
class Sample:
    """One answer as the baseline sees it: the answer as shown, its contexts, the reference."""

    question: str
    response: str
    contexts: tuple[str, ...]
    reference: str


@dataclass(frozen=True)
class Scores:
    """One score per sample, None where Ragas gave none; and how many calls were not cached."""

    values: list[float | None]
    missing: int


def require() -> None:
    """Raise InputError, naming the extra, when Ragas is not installed at the pinned version."""
    try:
        found = metadata.version("ragas")
    except metadata.PackageNotFoundError:
        fail(
            "the ragas scorer",
            f"needs the optional extra {EXTRA!r}: pip install 'scorefiles[{EXTRA}]'",
        )
    if found != RAGAS_VERSION:
        fail(
            "the ragas scorer",
            f"needs ragas {RAGAS_VERSION} from the extra {EXTRA!r}, and {found} is installed",
        )


def score(measure: str, samples: Sequence[Sample], ask: Callable[[str], str]) -> Scores:
    """Score each sample with Ragas' metric of that name, every judge call through `ask`."""
    require()
    adapter = import_module("scorefiles._ragas")
    result: Scores = adapter.score(measure, samples, ask)
    return result
