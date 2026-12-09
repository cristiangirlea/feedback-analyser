"""Agreement between a judge and a person on the same items: raw agreement and Cohen's kappa."""

from __future__ import annotations

from collections.abc import Sequence

import numpy as np
from numpy.typing import NDArray

from .judge import CANNOT_TELL, UNPARSED, VERDICTS


def _codes(verdicts: Sequence[str]) -> NDArray[np.int64]:
    # An unparsed answer is scored as cannot tell, so it is compared as one.
    return np.array(
        [VERDICTS.index(CANNOT_TELL if v == UNPARSED else v) for v in verdicts], dtype=np.int64
    )


def agreement_figures(hand: NDArray[np.int64], judged: NDArray[np.int64]) -> NDArray[np.float64]:
    """Raw agreement and kappa for coded verdicts; kappa is NaN when chance agreement is 1."""
    n = hand.size
    observed = float(np.mean(hand == judged))
    left = np.bincount(hand, minlength=len(VERDICTS)) / n
    right = np.bincount(judged, minlength=len(VERDICTS)) / n
    chance = float(np.dot(left, right))
    kappa = float("nan") if chance >= 1.0 else (observed - chance) / (1.0 - chance)
    return np.array([observed, kappa], dtype=np.float64)


def raw_agreement(hand: Sequence[str], judged: Sequence[str]) -> float:
    """The share of items on which the two verdicts are the same."""
    return float(_pair(hand, judged)[0])


def cohen_kappa(hand: Sequence[str], judged: Sequence[str]) -> float:
    """Cohen's kappa over the three verdicts; NaN when both sides gave one same verdict only."""
    return float(_pair(hand, judged)[1])


def _pair(hand: Sequence[str], judged: Sequence[str]) -> NDArray[np.float64]:
    if len(hand) != len(judged) or not hand:
        raise ValueError("the two sides must give verdicts on the same, non-empty items")
    for verdict in [*hand, *judged]:
        if verdict not in VERDICTS and verdict != UNPARSED:
            raise ValueError(f"{verdict!r} is not a verdict")
    return agreement_figures(_codes(hand), _codes(judged))


def coded(verdicts: Sequence[str]) -> NDArray[np.int64]:
    return _codes(verdicts)
