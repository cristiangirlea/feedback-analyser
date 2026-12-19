"""The design file: what is scored, how, and with which seed."""

from __future__ import annotations

from dataclasses import dataclass
from pathlib import Path
from typing import Any

from . import answers, classification, grouping, retrieval
from .checks import as_choice, as_format, as_int, as_list, as_object, as_seed, as_text, fail
from .files import read_json, relative_input
from .scoring import TaskKind

FORMAT = 1
TASKS: dict[str, TaskKind] = {
    "classification": classification.KIND,
    "grouping": grouping.KIND,
    "retrieval": retrieval.KIND,
    "answers": answers.KIND,
}
_REQUIRED = ("format", "name", "task", "reference", "systems", "measures", "bootstrap")
_OPTIONAL = ("comparisons",)


@dataclass(frozen=True)
class System:
    name: str
    predictions: str
    hand_scores: str | None = None
    scorer: str = answers.OURS


@dataclass(frozen=True)
class Comparison:
    system: str
    baseline: str


@dataclass(frozen=True)
class Design:
    file_name: str
    sha256: str
    base: Path
    name: str
    task: str
    reference: str
    systems: tuple[System, ...]
    measures: tuple[str, ...]
    seed: int
    repeats: int
    comparisons: tuple[Comparison, ...]
    options: dict[str, Any]

    @property
    def kind(self) -> TaskKind:
        return TASKS[self.task]


def load_design(path: Path) -> Design:
    """Read and check a design file; an unknown field anywhere in it is an error."""
    source = path.name
    # Numbers as written: a minimum agreement is compared exactly, never as a rounded float.
    data, digest = read_json(path, source, exact_fractions=True)
    if not isinstance(data, dict):
        fail(source, "the design must be an object")
    task = data.get("task")
    if not isinstance(task, str) or task not in TASKS:
        fail(source, f"task must be one of {', '.join(TASKS)}")
    kind = TASKS[task]
    as_object(
        data,
        source,
        "the design",
        (*_REQUIRED, *kind.required_options),
        (*_OPTIONAL, *kind.optional_options),
    )
    as_format(data["format"], source, FORMAT)

    systems: list[System] = []
    for entry in as_list(data["systems"], source, "systems"):
        fields = as_object(entry, source, "a system", ("name", "predictions"), kind.system_fields)
        name = as_text(fields["name"], source, "a system's name")
        if any(system.name == name for system in systems):
            fail(source, f"the system {name!r} is listed twice")
        predictions = as_text(fields["predictions"], source, f"predictions of {name!r}")
        hand_scores = None
        if "hand_scores" in fields:
            what = f"hand scores of {name!r}"
            hand_scores = relative_input(as_text(fields["hand_scores"], source, what), source, what)
        scorer = as_choice(
            fields.get("scorer", answers.OURS), source, f"the scorer of {name!r}", answers.SCORERS
        )
        systems.append(
            System(
                name,
                relative_input(predictions, source, f"predictions of {name!r}"),
                hand_scores,
                scorer,
            )
        )

    measures = [
        as_text(m, source, "a measure") for m in as_list(data["measures"], source, "measures")
    ]
    for measure in measures:
        if measure not in kind.measures:
            fail(source, f"measure {measure!r} is not one of {', '.join(kind.measures)}")
    if len(set(measures)) != len(measures):
        fail(source, "a measure is listed twice")

    bootstrap = as_object(data["bootstrap"], source, "bootstrap", ("seed", "repeats"))
    names = {system.name for system in systems}
    comparisons: list[Comparison] = []
    listed = data.get("comparisons", [])
    if not isinstance(listed, list):
        fail(source, "comparisons must be a list")
    for entry in listed:
        fields = as_object(entry, source, "a comparison", ("system", "baseline"))
        pair = Comparison(
            as_text(fields["system"], source, "a comparison's system"),
            as_text(fields["baseline"], source, "a comparison's baseline"),
        )
        if pair.system not in names or pair.baseline not in names or pair.system == pair.baseline:
            fail(source, "a comparison must name two different systems of the design")
        if pair in comparisons:
            fail(
                source, f"the comparison of {pair.system!r} with {pair.baseline!r} is listed twice"
            )
        comparisons.append(pair)

    reference = as_text(data["reference"], source, "reference")
    return Design(
        file_name=source,
        sha256=digest,
        base=path.parent,
        name=as_text(data["name"], source, "name"),
        task=task,
        reference=relative_input(reference, source, "reference"),
        systems=tuple(systems),
        measures=tuple(measures),
        seed=as_seed(bootstrap["seed"], source, "bootstrap seed"),
        repeats=as_int(bootstrap["repeats"], source, "bootstrap repeats", 1),
        comparisons=tuple(comparisons),
        options=kind.options(data, source),
    )
