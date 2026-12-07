"""Grouping scores against reference groups, from scikit-learn's functions."""

from __future__ import annotations

from collections.abc import Callable, Sequence
from dataclasses import dataclass
from typing import Any

import numpy as np
from numpy.typing import NDArray
from sklearn.metrics import homogeneity_completeness_v_measure
from sklearn.metrics.cluster import contingency_matrix

from .checks import as_choice
from .errors import InputError
from .files import Records
from .scoring import Block, Scored, TaskKind

MEASURES = ("v_measure", "homogeneity", "completeness", "purity", "unassigned_share")
UNASSIGNED = ("one_group", "singletons")


@dataclass(frozen=True)
class GroupingScores:
    v_measure: float
    homogeneity: float
    completeness: float
    purity: float
    unassigned_share: float


@dataclass(frozen=True)
class _Encoded:
    truth: NDArray[np.int64]
    groups: NDArray[np.int64]
    assigned: NDArray[np.bool_]
    reference_groups: int
    predicted_groups: int


def _encode(
    reference: Sequence[Any],
    predicted: Sequence[Any],
    unassigned: str,
    where_reference: Callable[[int], str],
    where_predicted: Callable[[int], str],
) -> _Encoded:
    truth_codes: dict[str, int] = {}
    group_codes: dict[str, int] = {}
    size = len(reference)
    truth = np.empty(size, dtype=np.int64)
    groups = np.empty(size, dtype=np.int64)
    assigned = np.ones(size, dtype=np.bool_)
    for index, (label, group) in enumerate(zip(reference, predicted, strict=True)):
        if not isinstance(label, str) or not label:
            raise InputError(f"{where_reference(index)} needs a group that is a non-empty string")
        truth[index] = truth_codes.setdefault(label, len(truth_codes))
        if group is None:
            assigned[index] = False
        elif isinstance(group, str) and group:
            groups[index] = group_codes.setdefault(group, len(group_codes))
        else:
            raise InputError(
                f"{where_predicted(index)} needs a group that is a non-empty string or null"
            )
    spare = len(group_codes)
    for offset, position in enumerate(np.flatnonzero(~assigned)):
        # One shared code puts the unassigned in one group; a code each makes them singletons.
        groups[position] = spare + (offset if unassigned == "singletons" else 0)
    return _Encoded(truth, groups, assigned, len(truth_codes), len(group_codes))


def _vector(
    truth: NDArray[np.int64], groups: NDArray[np.int64], assigned: NDArray[np.bool_]
) -> NDArray[np.float64]:
    """V-measure, homogeneity, completeness, purity and the unassigned share, in that order."""
    homogeneity, completeness, v_measure = homogeneity_completeness_v_measure(truth, groups)
    purity = 0.0
    if assigned.any():
        table = contingency_matrix(truth[assigned], groups[assigned])
        # An unassigned item is in no group's majority, so it counts as wrong.
        purity = float(table.max(axis=0).sum()) / truth.size
    # A count over a count, so 1 of 5 is exactly 0.2.
    share = float(np.count_nonzero(~assigned)) / truth.size
    return np.array([v_measure, homogeneity, completeness, purity, share], dtype=np.float64)


def grouping_scores(
    reference: Sequence[str], predicted: Sequence[str | None], unassigned: str = "one_group"
) -> GroupingScores:
    """Score predicted groups against reference groups; None marks an unassigned item."""
    if len(reference) != len(predicted) or not reference:
        raise ValueError("reference and predicted must be non-empty and of the same length")
    if unassigned not in UNASSIGNED:
        raise ValueError("unassigned must be one_group or singletons")
    encoded = _encode(
        reference,
        predicted,
        unassigned,
        lambda index: f"reference item {index}",
        lambda index: f"predicted item {index}",
    )
    vector = _vector(encoded.truth, encoded.groups, encoded.assigned)
    return GroupingScores(*(float(figure) for figure in vector))


def _options(fields: dict[str, Any], source: str) -> dict[str, Any]:
    choice = as_choice(fields.get("unassigned", "one_group"), source, "unassigned", UNASSIGNED)
    return {"unassigned": choice}


def _score(options: dict[str, Any], reference: Records, predictions: Records) -> Scored:
    by_id = {row["id"]: row for row in predictions.rows}
    guesses = [by_id[row["id"]]["group"] for row in reference.rows]
    encoded = _encode(
        [row["group"] for row in reference.rows],
        guesses,
        options["unassigned"],
        reference.where,
        lambda index: f"{predictions.name}: id {reference.rows[index]['id']!r}",
    )
    truth, groups, assigned = encoded.truth, encoded.groups, encoded.assigned
    block = Block(
        names=MEASURES,
        n=len(reference.rows),
        compute=lambda indices: _vector(truth[indices], groups[indices], assigned[indices]),
    )
    items = [
        {"id": row["id"], "reference": row["group"], "group": guess}
        for row, guess in zip(reference.rows, guesses, strict=True)
    ]
    return Scored(
        blocks=(block,),
        figures={name: (name,) for name in MEASURES},
        counts={
            "items": len(items),
            "unassigned": int(np.count_nonzero(~assigned)),
            "reference_groups": encoded.reference_groups,
            "predicted_groups": encoded.predicted_groups,
        },
        items=items,
    )


KIND = TaskKind(
    measures=MEASURES,
    required_options=(),
    optional_options=("unassigned",),
    reference_fields=("group",),
    prediction_fields=("group",),
    options=_options,
    score=_score,
)
