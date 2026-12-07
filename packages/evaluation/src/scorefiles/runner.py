"""Scores the systems of a design and builds the results document."""

from __future__ import annotations

import json
from dataclasses import dataclass
from pathlib import Path
from typing import Any

import numpy as np
from numpy.typing import NDArray

from . import bootstrap
from ._version import __version__
from .checks import fail
from .design import Design, load_design
from .files import check_same_ids, input_path, read_records
from .scoring import Scored

RESULTS_FORMAT = 1
PACKAGE = "scorefiles"
STATUS = "measured"


@dataclass(frozen=True)
class _Figure:
    value: float
    samples: NDArray[np.float64]
    n: int


def _interval(samples: NDArray[np.float64]) -> dict[str, float]:
    low, high = bootstrap.interval(samples)
    return {"low": low, "high": high}


def _figures(design: Design, system: str, scored: Scored) -> dict[str, _Figure]:
    wanted = [name for measure in design.measures for name in scored.figures[measure]]
    found: dict[str, _Figure] = {}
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
            found[block.names[index]] = _Figure(float(values[index]), samples[:, index], block.n)
    return {name: found[name] for name in wanted}


def run_design(design_path: Path) -> dict[str, Any]:
    """Score every system of the design; raises InputError for any unusable input."""
    design = load_design(design_path)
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
        figures[system.name] = _figures(design, system.name, scored)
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
                "measures": [
                    {
                        "name": name,
                        "value": figure.value,
                        "interval": _interval(figure.samples),
                        "n": figure.n,
                        "status": STATUS,
                    }
                    for name, figure in figures[system.name].items()
                ],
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
        "format": RESULTS_FORMAT,
        "package": {"name": PACKAGE, "version": __version__},
        "design": {
            "name": design.name,
            "path": design.file_name,
            "sha256": design.sha256,
            "task": design.task,
            "measures": list(design.measures),
            "options": design.options,
        },
        "bootstrap": {
            "method": bootstrap.METHOD,
            "level": bootstrap.LEVEL,
            "seed": design.seed,
            "repeats": design.repeats,
            "bit_generator": bootstrap.BIT_GENERATOR,
        },
        "inputs": inputs,
        "counts": {"items": len(reference.rows), "systems": len(systems)},
        "systems": systems,
        "comparisons": comparisons,
    }


def to_json(results: dict[str, Any]) -> str:
    """Serialise a results document; a figure that is not finite is refused."""
    return json.dumps(results, indent=2, ensure_ascii=False, allow_nan=False) + "\n"
