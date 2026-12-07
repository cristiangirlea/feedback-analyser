"""Numeric helpers shared by the layer and the engines."""

import threading
from collections.abc import Iterator
from contextlib import contextmanager

import numpy as np
from numpy.typing import NDArray
from threadpoolctl import threadpool_limits

Matrix = NDArray[np.float64]
Indices = NDArray[np.intp]
# What an engine is handed: the layer passes 64-bit rows, a direct caller may pass 32-bit.
Vectors = NDArray[np.float32] | NDArray[np.float64]

# Two cosine distances closer than this are the same distance.
DISTANCE_TOLERANCE = 1e-12
# A distance block never holds more cells than this: 16 MB of 64-bit floats.
BLOCK_CELLS = 1 << 21

# The thread limit is process-wide, so numeric sections must not overlap.
_LOCK = threading.RLock()


@contextmanager
def single_thread() -> Iterator[None]:
    # The thread count changes the order of floating-point sums in BLAS and OpenMP.
    with _LOCK, threadpool_limits(limits=1):
        yield


def unit_rows(matrix: Matrix) -> Matrix:
    """Each row scaled to length one. A zero row stays zero.

    Rows are divided by their largest component first, so squares neither underflow
    nor overflow.
    """
    if matrix.size == 0:
        return np.asarray(matrix, dtype=np.float64)
    largest = np.abs(matrix).max(axis=1)
    scaled = matrix / np.where(largest > 0.0, largest, 1.0)[:, None]
    norms = np.sqrt(np.einsum("ij,ij->i", scaled, scaled))
    return np.asarray(scaled / np.where(norms > 0.0, norms, 1.0)[:, None], dtype=np.float64)


def block_rows(columns: int) -> int:
    """How many rows of a distance matrix with this many columns fit in one block."""
    return max(1, BLOCK_CELLS // max(1, columns))


def cosine_distances(rows: Matrix, centres: Matrix) -> Matrix:
    """One block of distances. Callers keep `rows` within `block_rows(len(centres))`."""
    return np.asarray(1.0 - unit_rows(rows) @ unit_rows(centres).T, dtype=np.float64)


def within(distances: Matrix, bound: float) -> NDArray[np.bool_]:
    """Whether each distance lies within the bound; the bound itself is within."""
    return np.asarray(distances <= bound + DISTANCE_TOLERANCE, dtype=np.bool_)


def nearest(distances: Matrix, bound: float | None = None) -> Indices:
    """Per row, the column of the smallest distance, or -1 when none lies within the bound.

    This is the one place distances are compared. Distances within the tolerance of the
    smallest count as equal to it, and the lowest column wins such a tie; callers order
    columns by id. A column set to infinity is never chosen.
    """
    if distances.shape[1] == 0:
        return np.full(distances.shape[0], -1, dtype=np.intp)
    # The bound is applied first, so a tie can never reach a column that lies outside it.
    allowed = distances if bound is None else np.where(within(distances, bound), distances, np.inf)
    best = allowed.min(axis=1)
    choice = np.asarray(
        np.argmax(allowed <= (best + DISTANCE_TOLERANCE)[:, None], axis=1), dtype=np.intp
    )
    choice[~np.isfinite(best)] = -1
    return choice
