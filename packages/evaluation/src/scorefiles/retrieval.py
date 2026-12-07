"""Retrieval scores computed from ids alone."""

from __future__ import annotations

import math
from collections.abc import Mapping, Sequence
from typing import Any

import numpy as np

from .checks import as_choice, as_int, fail
from .files import Records
from .scoring import Block, Scored, TaskKind

MEASURES = ("hit_rate", "mrr", "ndcg", "no_answer_returned_share")
RELEVANCE = ("binary", "graded")
MAX_GRADE = 1_000_000


def _repeated(ids: Sequence[str]) -> str | None:
    seen: set[str] = set()
    for identifier in ids:
        if identifier in seen:
            return identifier
        seen.add(identifier)
    return None


def _check(ranked: Sequence[str], grades: Mapping[str, int]) -> None:
    """Refuse what would give a figure outside 0 to 1 or overflow."""
    twice = _repeated(ranked)
    if twice is not None:
        raise ValueError(f"the id {twice!r} is ranked twice")
    for identifier, grade in grades.items():
        if type(grade) is not int or not 1 <= grade <= MAX_GRADE:
            raise ValueError(
                f"the grade of {identifier!r} must be a whole number from 1 to {MAX_GRADE}"
            )


def hit_at_k(ranked: Sequence[str], grades: Mapping[str, int], k: int) -> float:
    """1 when one of the first k ids is relevant, else 0."""
    _check(ranked, grades)
    return 1.0 if any(identifier in grades for identifier in ranked[:k]) else 0.0


def reciprocal_rank_at_k(ranked: Sequence[str], grades: Mapping[str, int], k: int) -> float:
    """One over the rank of the first relevant id among the first k, else 0."""
    _check(ranked, grades)
    for rank, identifier in enumerate(ranked[:k], 1):
        if identifier in grades:
            return 1.0 / rank
    return 0.0


def _dcg(gains: Sequence[int]) -> float:
    return sum(gain / math.log2(rank + 1) for rank, gain in enumerate(gains, 1))


def ndcg_at_k(ranked: Sequence[str], grades: Mapping[str, int], k: int) -> float:
    """Discounted gain of the first k ids over that of the reference's ideal ranking.

    The gain of an id is its grade (1 for binary relevance, 0 when it is not in the reference).
    """
    if not grades:
        raise ValueError("a query with no relevant id has no ideal ranking")
    _check(ranked, grades)
    gains = [grades.get(identifier, 0) for identifier in ranked[:k]]
    ideal = sorted(grades.values(), reverse=True)[:k]
    return _dcg(gains) / _dcg(ideal)


def _grades(value: Any, relevance: str, where: str) -> dict[str, int]:
    if relevance == "binary":
        if not isinstance(value, list) or not all(isinstance(i, str) and i for i in value):
            fail(where, "relevant must be a list of ids")
        twice = _repeated(value)
        if twice is not None:
            fail(where, f"relevant names the id {twice!r} twice")
        return dict.fromkeys(value, 1)
    if not isinstance(value, dict):
        fail(where, "relevant must be an object of id and grade")
    for identifier, grade in value.items():
        if not identifier or type(grade) is not int or not 1 <= grade <= MAX_GRADE:
            fail(
                where,
                f"the grade of {identifier!r} must be a whole number from 1 to {MAX_GRADE}",
            )
    return dict(value)


def _ranked(value: Any, where: str) -> list[str]:
    if not isinstance(value, list) or not all(isinstance(i, str) and i for i in value):
        fail(where, "ranked must be a list of ids")
    twice = _repeated(value)
    if twice is not None:
        fail(where, f"ranked names the id {twice!r} twice")
    return value


def _options(fields: dict[str, Any], source: str) -> dict[str, Any]:
    return {
        "k": as_int(fields["k"], source, "k", 1),
        "relevance": as_choice(fields["relevance"], source, "relevance", RELEVANCE),
    }


def _score(options: dict[str, Any], reference: Records, predictions: Records) -> Scored:
    k: int = options["k"]
    by_id = {row["id"]: row for row in predictions.rows}
    answered: list[list[float]] = []
    unanswerable: list[float] = []
    items: list[dict[str, Any]] = []
    empty_lists = 0
    for index, row in enumerate(reference.rows):
        identifier = row["id"]
        grades = _grades(row["relevant"], options["relevance"], reference.where(index))
        ranked = _ranked(by_id[identifier]["ranked"], f"{predictions.name}: id {identifier!r}")
        empty_lists += not ranked
        item: dict[str, Any] = {
            "id": identifier,
            "answerable": bool(grades),
            "returned": len(ranked),
        }
        if grades:
            figures = [
                hit_at_k(ranked, grades, k),
                reciprocal_rank_at_k(ranked, grades, k),
                ndcg_at_k(ranked, grades, k),
            ]
            answered.append(figures)
            item.update(hit=figures[0] == 1.0, reciprocal_rank=figures[1], ndcg=figures[2])
        else:
            unanswerable.append(1.0 if ranked else 0.0)
            item.update(returned_something=bool(ranked))
        items.append(item)
    by_query = np.array(answered, dtype=np.float64).reshape(len(answered), 3)
    returned = np.array(unanswerable, dtype=np.float64)
    names = (f"hit_rate@{k}", f"mrr@{k}", f"ndcg@{k}")
    return Scored(
        blocks=(
            Block(names, len(answered), lambda indices: by_query[indices].mean(axis=0)),
            Block(
                ("no_answer_returned_share",),
                len(unanswerable),
                lambda indices: np.atleast_1d(returned[indices].mean()),
            ),
        ),
        figures={
            "hit_rate": names[0:1],
            "mrr": names[1:2],
            "ndcg": names[2:3],
            "no_answer_returned_share": ("no_answer_returned_share",),
        },
        counts={
            "queries": len(items),
            "answerable": len(answered),
            "no_answer": len(unanswerable),
            "no_answer_returned": int(sum(unanswerable)),
            "empty_lists": int(empty_lists),
        },
        items=items,
    )


KIND = TaskKind(
    measures=MEASURES,
    required_options=("k", "relevance"),
    optional_options=(),
    reference_fields=("relevant",),
    prediction_fields=("ranked",),
    options=_options,
    score=_score,
)
