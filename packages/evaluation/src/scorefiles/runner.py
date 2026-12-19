"""Scores the systems of a design and builds the results document."""

from __future__ import annotations

import json
import math
import secrets
from dataclasses import dataclass
from decimal import Decimal
from pathlib import Path
from typing import Any

import numpy as np
from numpy.typing import NDArray

from . import bootstrap
from ._version import __version__
from .checks import fail, show
from .design import Design, load_design
from .files import check_same_ids, input_path, read_records
from .judge import Judge
from .scoring import Scored

RESULTS_FORMAT = 1
PACKAGE = "scorefiles"
STATUS = "measured"
ABSENT = "absent"
ANSWERS = "answers"


@dataclass(frozen=True)
class _Figure:
    value: float
    samples: NDArray[np.float64]
    n: int


@dataclass(frozen=True)
class Absent:
    """A figure that is not a number, with the reason; never written as 0."""

    reason: str


Figures = dict[str, _Figure | Absent]


def _interval(samples: NDArray[np.float64]) -> dict[str, float]:
    low, high = bootstrap.interval(samples)
    return {"low": low, "high": high}


def figures_of(design: Design, system: str, scored: Scored) -> Figures:
    """The figures of the design's measures, in its order, each measured or absent."""
    wanted = [name for measure in design.measures for name in scored.figures[measure]]
    found: Figures = {name: Absent(reason) for name, reason in scored.absent.items()}
    for block in scored.blocks:
        columns = [index for index, name in enumerate(block.names) if name in wanted]
        if not columns:
            continue
        if block.n == 0:
            fail(
                design.file_name,
                f"measure {block.names[columns[0]]!r} has no item to score for system {system!r}",
            )
        values = block.compute(np.arange(block.n, dtype=np.int64))
        samples = bootstrap.sample(block.compute, block.n, design.seed, design.repeats)
        for index in columns:
            name, column = block.names[index], samples[:, index]
            undefined = int(np.isnan(column).sum())
            if block.undefined is not None and math.isnan(values[index]):
                found[name] = Absent(block.undefined)
            elif block.undefined is not None and undefined:
                found[name] = Absent(
                    f"{block.undefined} on {undefined} of {design.repeats} resamples"
                )
            else:
                found[name] = _Figure(float(values[index]), column, block.n)
    return {name: found[name] for name in wanted}


def measure_entries(figures: Figures) -> list[dict[str, Any]]:
    entries: list[dict[str, Any]] = []
    for name, figure in figures.items():
        if isinstance(figure, Absent):
            entries.append(
                {
                    "name": name,
                    "value": None,
                    "interval": None,
                    "n": 0,
                    "status": ABSENT,
                    "reason": figure.reason,
                }
            )
        else:
            entries.append(
                {
                    "name": name,
                    "value": figure.value,
                    "interval": _interval(figure.samples),
                    "n": figure.n,
                    "status": STATUS,
                }
            )
    return entries


def header(design: Design, results_format: int, options: dict[str, Any]) -> dict[str, Any]:
    """The fields of a results document that describe the run rather than a system."""
    return {
        "format": results_format,
        "package": {"name": PACKAGE, "version": __version__},
        "design": {
            "name": design.name,
            "path": design.file_name,
            "sha256": design.sha256,
            "task": design.task,
            "measures": list(design.measures),
            "options": options,
        },
        "bootstrap": {
            "method": bootstrap.METHOD,
            "level": bootstrap.LEVEL,
            "seed": design.seed,
            "repeats": design.repeats,
            "bit_generator": bootstrap.BIT_GENERATOR,
        },
    }


def run_design(
    design_path: Path, judge: Judge | None = None, judge_cache: Path | None = None
) -> dict[str, Any]:
    """Score every system of the design; raises InputError for any unusable input.

    The judge and its cache serve the judged measures of an answers design. Without a judge a
    run scores from the cache alone.
    """
    design = load_design(design_path)
    if design.task == ANSWERS:
        # Imported here: the other tasks never need the answer runner.
        from .answer_run import run_answers

        return run_answers(design, judge, judge_cache)
    if judge is not None:
        fail(design.file_name, "the design lists no judged measure, so it takes no judge")
    kind = design.kind
    reference = read_records(
        input_path(design.base, design.reference, design.file_name),
        design.reference,
        kind.reference_fields,
    )
    inputs: list[dict[str, Any]] = [
        {
            "role": "reference",
            "path": design.reference,
            "sha256": reference.sha256,
            "records": len(reference.rows),
        }
    ]
    systems: list[dict[str, Any]] = []
    figures: dict[str, dict[str, _Figure]] = {}
    for system in design.systems:
        predictions = read_records(
            input_path(design.base, system.predictions, design.file_name),
            system.predictions,
            kind.prediction_fields,
        )
        check_same_ids(reference, predictions)
        scored = kind.score(design.options, reference, predictions)
        measured = figures_of(design, system.name, scored)
        figures[system.name] = {n: f for n, f in measured.items() if isinstance(f, _Figure)}
        inputs.append(
            {
                "role": "predictions",
                "system": system.name,
                "path": system.predictions,
                "sha256": predictions.sha256,
                "records": len(predictions.rows),
            }
        )
        systems.append(
            {
                "name": system.name,
                "measures": measure_entries(measured),
                "counts": scored.counts,
                "items": scored.items,
            }
        )

    comparisons: list[dict[str, Any]] = []
    for pair in design.comparisons:
        measures: list[dict[str, Any]] = []
        for name, ours in figures[pair.system].items():
            theirs = figures[pair.baseline][name]
            # Both systems saw the same resamples, so the rows subtract item set by item set.
            span = _interval(ours.samples - theirs.samples)
            measures.append(
                {
                    "name": name,
                    "difference": ours.value - theirs.value,
                    "interval": span,
                    "interval_includes_zero": span["low"] <= 0 <= span["high"],
                    "n": ours.n,
                    "status": STATUS,
                }
            )
        comparisons.append({"system": pair.system, "baseline": pair.baseline, "measures": measures})

    return {
        **header(design, RESULTS_FORMAT, design.options),
        "inputs": inputs,
        "counts": {"items": len(reference.rows), "systems": len(systems)},
        "systems": systems,
        "comparisons": comparisons,
    }


def _swap(value: Any, nonce: str, exact: dict[str, str]) -> Any:
    """The document with each Decimal replaced by a marker; `exact` maps markers to digits."""
    if isinstance(value, Decimal):
        if not value.is_finite():
            raise ValueError("a number that is not finite cannot be written")
        marker = f"{nonce}:{len(exact)}"
        exact[json.dumps(marker)] = show(value)
        return marker
    if isinstance(value, dict):
        return {key: _swap(entry, nonce, exact) for key, entry in value.items()}
    if isinstance(value, list | tuple):
        return [_swap(entry, nonce, exact) for entry in value]
    return value


def to_json(results: dict[str, Any]) -> str:
    """Serialise a results document; a figure that is not finite is refused.

    A Decimal (a number read as written, such as a minimum agreement) is written as its exact
    digits, never through a float.
    """
    while True:
        # A fresh marker per try, so no string of the document can be taken for one.
        nonce = secrets.token_hex(16)
        exact: dict[str, str] = {}
        swapped = _swap(results, nonce, exact)
        text = json.dumps(swapped, indent=2, ensure_ascii=False, allow_nan=False) + "\n"
        # A string that holds a marker would be cut by the swap below; draw another nonce.
        if all(text.count(marker) == 1 for marker in exact):
            break
    for marker, digits in exact.items():
        text = text.replace(marker, digits)
    return text
