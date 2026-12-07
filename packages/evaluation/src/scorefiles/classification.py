"""Classification scores over a declared label set, from scikit-learn's functions."""

from __future__ import annotations

from collections.abc import Callable, Sequence
from dataclasses import dataclass
from typing import Any

import numpy as np
from numpy.typing import NDArray
from sklearn.metrics import accuracy_score, confusion_matrix, precision_recall_fscore_support

from .checks import as_choice, as_list, as_text, fail
from .errors import InputError
from .files import Records
from .scoring import Block, Scored, TaskKind

MEASURES = ("macro_f1", "accuracy", "precision", "recall")
UNKNOWN_LABEL = ("error", "wrong")


@dataclass(frozen=True)
class ClassificationScores:
    macro_f1: float
    accuracy: float
    precision: dict[str, float]
    recall: dict[str, float]
    # One cell per pair; `predicted` is None for a label outside the set.
    confusion: list[dict[str, Any]]
    outside_label_set: int


def _encode(
    reference: Sequence[Any],
    predicted: Sequence[Any],
    labels: Sequence[str],
    unknown_label: str,
    where_reference: Callable[[int], str],
    where_predicted: Callable[[int], str],
) -> tuple[NDArray[np.int64], NDArray[np.int64]]:
    codes = {label: code for code, label in enumerate(labels)}
    outside = len(labels)
    y_true = np.empty(len(reference), dtype=np.int64)
    y_pred = np.empty(len(reference), dtype=np.int64)
    for index, (truth, guess) in enumerate(zip(reference, predicted, strict=True)):
        if not isinstance(truth, str) or truth not in codes:
            raise InputError(
                f"{where_reference(index)} has the label {truth!r} outside the label set"
            )
        y_true[index] = codes[truth]
        if isinstance(guess, str) and guess in codes:
            y_pred[index] = codes[guess]
        elif isinstance(guess, str) and guess and unknown_label == "wrong":
            # A code of its own: wrong for the reference class, and no declared class gains it.
            y_pred[index] = outside
        else:
            raise InputError(
                f"{where_predicted(index)} has the label {guess!r} outside the label set"
            )
    return y_true, y_pred


def _vector(y_true: NDArray[np.int64], y_pred: NDArray[np.int64], size: int) -> NDArray[np.float64]:
    """Macro F1, accuracy, then precision and recall per label; an empty denominator gives 0."""
    precision, recall, f1, _ = precision_recall_fscore_support(
        y_true, y_pred, labels=np.arange(size), average=None, zero_division=0
    )
    head = [float(np.mean(f1)), float(accuracy_score(y_true, y_pred))]
    return np.concatenate((head, precision, recall)).astype(np.float64)


def _confusion(
    y_true: NDArray[np.int64], y_pred: NDArray[np.int64], labels: Sequence[str], with_outside: bool
) -> list[dict[str, Any]]:
    size = len(labels)
    matrix = confusion_matrix(y_true, y_pred, labels=np.arange(size + 1))
    columns: list[str | None] = [*labels, None] if with_outside else list(labels)
    return [
        {"reference": labels[row], "predicted": name, "count": int(matrix[row, column])}
        for row in range(size)
        for column, name in enumerate(columns)
    ]


def _scores(
    y_true: NDArray[np.int64], y_pred: NDArray[np.int64], labels: Sequence[str], unknown_label: str
) -> ClassificationScores:
    size = len(labels)
    vector = _vector(y_true, y_pred, size)
    return ClassificationScores(
        macro_f1=float(vector[0]),
        accuracy=float(vector[1]),
        precision={label: float(vector[2 + i]) for i, label in enumerate(labels)},
        recall={label: float(vector[2 + size + i]) for i, label in enumerate(labels)},
        confusion=_confusion(y_true, y_pred, labels, unknown_label == "wrong"),
        outside_label_set=int(np.count_nonzero(y_pred == size)),
    )


def classification_scores(
    reference: Sequence[str],
    predicted: Sequence[str],
    labels: Sequence[str],
    unknown_label: str = "error",
) -> ClassificationScores:
    """Score predicted labels against reference labels, item by item in the same order."""
    if len(reference) != len(predicted) or not reference:
        raise ValueError("reference and predicted must be non-empty and of the same length")
    if unknown_label not in UNKNOWN_LABEL or len(set(labels)) != len(labels) or len(labels) < 2:
        raise ValueError("labels must be two or more distinct labels, unknown_label error or wrong")
    y_true, y_pred = _encode(
        reference,
        predicted,
        labels,
        unknown_label,
        lambda index: f"reference item {index}",
        lambda index: f"predicted item {index}",
    )
    return _scores(y_true, y_pred, labels, unknown_label)


def _options(fields: dict[str, Any], source: str) -> dict[str, Any]:
    labels = [
        as_text(label, source, "a label") for label in as_list(fields["labels"], source, "labels")
    ]
    if len(labels) < 2 or len(set(labels)) != len(labels):
        fail(source, "labels must hold two or more distinct labels")
    unknown_label = as_choice(
        fields.get("unknown_label", "error"), source, "unknown_label", UNKNOWN_LABEL
    )
    return {"labels": labels, "unknown_label": unknown_label}


def _score(options: dict[str, Any], reference: Records, predictions: Records) -> Scored:
    labels: list[str] = options["labels"]
    unknown_label: str = options["unknown_label"]
    by_id = {row["id"]: row for row in predictions.rows}
    guesses = [by_id[row["id"]]["label"] for row in reference.rows]
    y_true, y_pred = _encode(
        [row["label"] for row in reference.rows],
        guesses,
        labels,
        unknown_label,
        reference.where,
        lambda index: f"{predictions.name}: id {reference.rows[index]['id']!r}",
    )
    size = len(labels)
    scores = _scores(y_true, y_pred, labels, unknown_label)
    names = (
        "macro_f1",
        "accuracy",
        *(f"precision:{label}" for label in labels),
        *(f"recall:{label}" for label in labels),
    )
    block = Block(
        names=names,
        n=len(reference.rows),
        compute=lambda indices: _vector(y_true[indices], y_pred[indices], size),
    )
    items = [
        {
            "id": row["id"],
            "reference": row["label"],
            "predicted": guess,
            "correct": bool(y_true[index] == y_pred[index]),
        }
        for index, (row, guess) in enumerate(zip(reference.rows, guesses, strict=True))
    ]
    return Scored(
        blocks=(block,),
        figures={
            "macro_f1": ("macro_f1",),
            "accuracy": ("accuracy",),
            "precision": names[2 : 2 + size],
            "recall": names[2 + size :],
        },
        counts={
            "items": len(items),
            "correct": int(np.count_nonzero(y_true == y_pred)),
            "outside_label_set": scores.outside_label_set,
            "confusion": scores.confusion,
        },
        items=items,
    )


KIND = TaskKind(
    measures=MEASURES,
    required_options=("labels",),
    optional_options=("unknown_label",),
    reference_fields=("label",),
    prediction_fields=("label",),
    options=_options,
    score=_score,
)
