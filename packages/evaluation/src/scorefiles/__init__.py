"""Scores prediction files against reference files."""

from importlib import import_module
from typing import TYPE_CHECKING

from ._version import __version__
from .errors import InputError

if TYPE_CHECKING:
    from .bootstrap import mean_interval, paired_mean_difference
    from .classification import ClassificationScores, classification_scores
    from .gate import Outcome, compare
    from .grouping import GroupingScores, grouping_scores
    from .page import build_page, format_figure
    from .retrieval import hit_at_k, ndcg_at_k, reciprocal_rank_at_k
    from .runner import run_design, to_json

# Loaded on first use, so the threshold and page commands start without the scoring libraries.
_HOME = {
    "mean_interval": "bootstrap",
    "paired_mean_difference": "bootstrap",
    "ClassificationScores": "classification",
    "classification_scores": "classification",
    "Outcome": "gate",
    "compare": "gate",
    "GroupingScores": "grouping",
    "grouping_scores": "grouping",
    "build_page": "page",
    "format_figure": "page",
    "hit_at_k": "retrieval",
    "ndcg_at_k": "retrieval",
    "reciprocal_rank_at_k": "retrieval",
    "run_design": "runner",
    "to_json": "runner",
}

__all__ = [
    "ClassificationScores",
    "GroupingScores",
    "InputError",
    "Outcome",
    "__version__",
    "build_page",
    "classification_scores",
    "compare",
    "format_figure",
    "grouping_scores",
    "hit_at_k",
    "mean_interval",
    "ndcg_at_k",
    "paired_mean_difference",
    "reciprocal_rank_at_k",
    "run_design",
    "to_json",
]


def __getattr__(name: str) -> object:
    if name not in _HOME:
        raise AttributeError(f"module {__name__!r} has no attribute {name!r}")
    return getattr(import_module(f".{_HOME[name]}", __name__), name)
