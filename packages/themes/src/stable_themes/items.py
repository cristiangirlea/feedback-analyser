"""The ids and unit vectors a caller hands in."""

from collections.abc import Iterable, Sequence

import numpy as np
from numpy.typing import ArrayLike

from ._checks import name
from ._numeric import Matrix, unit_rows
from .errors import InputError

# Vectors stored as 32-bit floats are unit vectors only to about this precision.
UNIT_TOLERANCE = 1e-3


def _holds_boolean(value: object) -> bool:
    if isinstance(value, np.ndarray):
        return bool(value.dtype.kind == "b")
    if isinstance(value, bool | np.bool_):
        return True
    # Any container counts, not only lists; text is left for numpy to refuse.
    if isinstance(value, Iterable) and not isinstance(value, str | bytes):
        return any(_holds_boolean(entry) for entry in value)
    return False


class Items:
    """Ids with one unit vector each, held in canonical order: sorted by id."""

    __slots__ = ("_ids", "_index", "_vectors")

    def __init__(self, ids: Iterable[str], vectors: ArrayLike) -> None:
        given = tuple(ids)
        for item in given:
            name(item, "an item id")
        if len(set(given)) != len(given):
            raise InputError("item ids must be unique")
        # Looked for first: beside a number, numpy would turn a boolean into one.
        if _holds_boolean(vectors):
            raise InputError("vectors must be numbers, not booleans")
        try:
            raw = np.asarray(vectors)
        except (TypeError, ValueError, OverflowError) as err:
            raise InputError("vectors must be numbers") from err
        # Only real number types: text, booleans and objects are refused, not converted.
        if raw.dtype.kind not in "fiu":
            raise InputError("vectors must be numbers")
        matrix = np.array(raw, dtype=np.float64)
        if not given and matrix.size == 0:
            matrix = matrix.reshape(0, matrix.shape[1] if matrix.ndim == 2 else 0)
        if matrix.ndim != 2 or matrix.shape[0] != len(given):
            raise InputError("vectors must be a matrix with one row per id")
        if given and matrix.shape[1] == 0:
            raise InputError("vectors must have at least one dimension")
        if not np.isfinite(matrix).all():
            raise InputError("vectors must be finite")
        norms = np.sqrt(np.einsum("ij,ij->i", matrix, matrix))
        off = np.flatnonzero(~(np.abs(norms - 1.0) <= UNIT_TOLERANCE))
        if off.size:
            raise InputError(f"the vector of item {given[int(off[0])]!r} is not a unit vector")
        order = sorted(range(len(given)), key=given.__getitem__)
        ordered = unit_rows(matrix[order])
        ordered.setflags(write=False)
        self._ids = tuple(given[n] for n in order)
        self._vectors = ordered
        self._index = {item: n for n, item in enumerate(self._ids)}

    @property
    def ids(self) -> tuple[str, ...]:
        return self._ids

    @property
    def vectors(self) -> Matrix:
        return self._vectors

    @property
    def dimensions(self) -> int:
        return int(self._vectors.shape[1])

    def rows(self, ids: Sequence[str]) -> Matrix:
        """The vectors of the given ids, in the order given."""
        return np.asarray(self._vectors[[self._index[item] for item in ids]], dtype=np.float64)

    def __len__(self) -> int:
        return len(self._ids)

    def __contains__(self, item: object) -> bool:
        return item in self._index
