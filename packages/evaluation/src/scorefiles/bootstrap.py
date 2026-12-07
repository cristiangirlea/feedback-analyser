"""Percentile bootstrap over items, with resamples drawn from the raw PCG64 stream."""

from __future__ import annotations

import math
from collections.abc import Callable, Iterator, Sequence

import numpy as np
from numpy.typing import NDArray

LEVEL = 0.95
METHOD = "percentile"
BIT_GENERATOR = "PCG64"
_LOW, _HIGH = 0.025, 0.975
_RAW_VALUES = 2**64

Compute = Callable[[NDArray[np.int64]], NDArray[np.float64]]


def _draw(stream: np.random.PCG64, n: int) -> NDArray[np.int64]:
    """n indices below n, each raw value used in stream order."""
    # Raw values under this bound are skipped, so every index is equally likely.
    skipped = np.uint64(_RAW_VALUES % n)
    indices = np.empty(n, dtype=np.int64)
    filled = 0
    while filled < n:
        raw = stream.random_raw(n - filled)
        kept = raw[raw >= skipped]
        indices[filled : filled + kept.size] = (kept % np.uint64(n)).astype(np.int64)
        filled += kept.size
    return indices


def resamples(n: int, seed: int, repeats: int) -> Iterator[NDArray[np.int64]]:
    """Yield `repeats` index samples of size n; a seed and an n always give the same samples."""
    # Only the raw stream is used: numpy keeps it fixed, not its sampling functions.
    stream = np.random.PCG64(seed)
    for _ in range(repeats):
        yield _draw(stream, n)


def sample(compute: Compute, n: int, seed: int, repeats: int) -> NDArray[np.float64]:
    """Return one row of figures per resample."""
    return np.stack([compute(indices) for indices in resamples(n, seed, repeats)])


def _percentile(ordered: NDArray[np.float64], fraction: float) -> float:
    position = (ordered.size - 1) * fraction
    lower = math.floor(position)
    upper = min(lower + 1, ordered.size - 1)
    return float(ordered[lower] + (ordered[upper] - ordered[lower]) * (position - lower))


def interval(samples: NDArray[np.float64]) -> tuple[float, float]:
    """The 2.5th and 97.5th percentiles, with linear interpolation between neighbours."""
    ordered = np.sort(samples)
    return _percentile(ordered, _LOW), _percentile(ordered, _HIGH)


def _mean_samples(values: Sequence[float], seed: int, repeats: int) -> NDArray[np.float64]:
    data = np.asarray(values, dtype=np.float64)
    if data.ndim != 1 or data.size == 0:
        raise ValueError("values must be a non-empty flat sequence")
    if repeats < 1:
        raise ValueError("repeats must be at least 1")
    return sample(lambda indices: np.atleast_1d(data[indices].mean()), data.size, seed, repeats)


def mean_interval(values: Sequence[float], seed: int, repeats: int) -> tuple[float, float]:
    """The 95% interval of the mean of per-item values."""
    return interval(_mean_samples(values, seed, repeats)[:, 0])


def paired_mean_difference(
    system: Sequence[float], baseline: Sequence[float], seed: int, repeats: int
) -> tuple[float, tuple[float, float]]:
    """The difference of two means on the same items (system minus baseline) and its interval."""
    if len(system) != len(baseline):
        raise ValueError("the two systems must be scored on the same items")
    # The same seed and size give both systems the same resamples, which is what pairs them.
    difference = _mean_samples(system, seed, repeats) - _mean_samples(baseline, seed, repeats)
    value = float(np.mean(np.asarray(system, dtype=np.float64))) - float(
        np.mean(np.asarray(baseline, dtype=np.float64))
    )
    return value, interval(difference[:, 0])
