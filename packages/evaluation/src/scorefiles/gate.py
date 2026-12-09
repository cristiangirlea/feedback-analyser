"""Compares the figures of a results document with a thresholds file, exactly."""

from __future__ import annotations

import operator
from collections.abc import Callable
from dataclasses import dataclass
from decimal import Decimal, localcontext
from fractions import Fraction
from pathlib import Path

from .checks import (
    Written,
    as_choice,
    as_decimal,
    as_format,
    as_list,
    as_object,
    as_text,
    fail,
    show,
)
from .files import read_json
from .schema import validate_results

THRESHOLDS_FORMAT = 1
# Enough digits to add any two numbers the bounds allow without rounding.
_EXACT_DIGITS = 4000
# The tolerance moves the bound on the side that lets a figure pass.
_COMPARISONS: dict[str, tuple[Callable[[Fraction, Fraction], bool], int]] = {
    ">=": (operator.ge, -1),
    ">": (operator.gt, -1),
    "<=": (operator.le, 1),
    "<": (operator.lt, 1),
}


@dataclass(frozen=True)
class Threshold:
    measure: str
    comparison: str
    value: Decimal
    tolerance: Decimal
    system: str | None

    @property
    def bound(self) -> Decimal:
        """The value moved by the tolerance, with every digit kept."""
        with localcontext() as context:
            context.prec = _EXACT_DIGITS
            return self.value + _COMPARISONS[self.comparison][1] * self.tolerance


@dataclass(frozen=True)
class Outcome:
    passed: bool
    line: str


def load_thresholds(path: Path, name: str) -> list[Threshold]:
    """Read a thresholds file; an empty or malformed one raises InputError."""
    data, _ = read_json(path, name, exact_numbers=True)
    fields = as_object(data, name, "the thresholds file", ("format", "thresholds"))
    as_format(fields["format"], name, THRESHOLDS_FORMAT)
    thresholds: list[Threshold] = []
    for entry in as_list(fields["thresholds"], name, "thresholds"):
        item = as_object(
            entry, name, "a threshold", ("measure", "comparison", "value"), ("tolerance", "system")
        )
        tolerance = as_decimal(item.get("tolerance", 0), name, "tolerance")
        if tolerance < 0:
            fail(name, "tolerance must not be negative")
        thresholds.append(
            Threshold(
                measure=as_text(item["measure"], name, "measure"),
                comparison=as_choice(item["comparison"], name, "comparison", tuple(_COMPARISONS)),
                value=as_decimal(item["value"], name, "value"),
                tolerance=tolerance,
                system=as_text(item["system"], name, "system") if "system" in item else None,
            )
        )
    return thresholds


@dataclass(frozen=True)
class AbsentFigure:
    reason: str


Figure = int | Decimal | AbsentFigure


def load_figures(path: Path, name: str) -> dict[str, dict[str, Figure]]:
    """Read the figures of a results file as system, then measure, then value or absence."""
    # Read as written: a figure rounded to a float could land on the other side of a bound.
    data, _ = read_json(path, name, exact_numbers=True)
    results = validate_results(data, name)
    return {
        system["name"]: {
            measure["name"]: AbsentFigure(measure["reason"])
            if measure["value"] is None
            else measure["value"]
            for measure in system["measures"]
        }
        for system in results["systems"]
    }


def _judge(threshold: Threshold, figures: dict[str, dict[str, Figure]]) -> Outcome:
    system = threshold.system
    if system is None:
        if len(figures) != 1:
            line = f"{threshold.measure}: names no system and the results hold {len(figures)}"
            return Outcome(False, f"FAIL {line}")
        system = next(iter(figures))
    label = f"{system} {threshold.measure}"
    if system not in figures:
        return Outcome(False, f"FAIL {label}: the system is not in the results")
    if threshold.measure not in figures[system]:
        return Outcome(False, f"FAIL {label}: the measure is not in the results")
    figure = figures[system][threshold.measure]
    # An absent figure fails like a missing measure: no bound is met by no number.
    if isinstance(figure, AbsentFigure):
        return Outcome(False, f"FAIL {label}: the figure is absent, {figure.reason!r}")
    holds = _COMPARISONS[threshold.comparison][0]
    bound = threshold.bound
    # Both sides as exact fractions of what was written: neither is rounded.
    written = figure.text if isinstance(figure, Written) else str(figure)
    passed = holds(Fraction(figure), Fraction(bound))
    text = (
        f"{label}: {written} {threshold.comparison} {show(threshold.value)} "
        f"(tolerance {show(threshold.tolerance)}, effective bound {show(bound)})"
    )
    return Outcome(passed, f"PASS {text}" if passed else f"FAIL {text} does not hold")


def compare(results_path: Path, thresholds_path: Path) -> list[Outcome]:
    """One outcome per threshold, in file order; raises InputError for an unusable file."""
    thresholds = load_thresholds(thresholds_path, str(thresholds_path))
    figures = load_figures(results_path, str(results_path))
    return [_judge(threshold, figures) for threshold in thresholds]
