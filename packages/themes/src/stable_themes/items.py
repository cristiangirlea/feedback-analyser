"""The ids and unit vectors a caller hands in."""

from collections.abc import Iterable, Sequence

import numpy as np
from numpy.typing import ArrayLike

from ._checks import name
from ._numeric import Indices, Matrix, Vectors, unit_rows
from .errors import InputError

# Vectors stored as 32-bit floats are unit vectors only to about this precision.
UNIT_TOLERANCE = 1e-3
# Rows widened to 64-bit floats at once: a few megabytes at a few hundred dimensions.
ROWS_AT_ONCE = 4096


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
    """Ids with one unit vector each, read in canonical order: sorted by id.

    An array of 32-bit or 64-bit floats is kept as it is given, not copied: do not change
    it afterwards. Rows are checked, widened and scaled to length one a block at a time.
    """

    __slots__ = ("_ids", "_index", "_order", "_source", "_vectors")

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
        source: Vectors
        if raw.dtype == np.float32 or raw.dtype == np.float64:
            source = raw
        else:
            source = np.array(raw, dtype=np.float64)
        if not given and source.size == 0:
            source = source.reshape(0, source.shape[1] if source.ndim == 2 else 0)
        if source.ndim != 2 or source.shape[0] != len(given):
            raise InputError("vectors must be a matrix with one row per id")
        if given and source.shape[1] == 0:
            raise InputError("vectors must have at least one dimension")
        off = first_off_unit(source, None)
        if off is not None:
            raise InputError(f"the vector of item {given[off]!r} is not a unit vector")
        order = sorted(range(len(given)), key=given.__getitem__)
        in_order = all(place == row for place, row in enumerate(order))
        held = source.view()
        held.setflags(write=False)
        self._ids = given if in_order else tuple(given[n] for n in order)
        self._order = np.asarray(order, dtype=np.intp)
        self._source = held
        self._vectors: Matrix | None = None
        self._index = {item: n for n, item in enumerate(self._ids)}

    @property
    def ids(self) -> tuple[str, ...]:
        return self._ids

    @property
    def vectors(self) -> Matrix:
        """Every vector as 64-bit floats in order of id: a full copy, made on first use."""
        if self._vectors is None:
            made = np.empty(self._source.shape, dtype=np.float64)
            for start in range(0, len(self._ids), ROWS_AT_ONCE):
                rows = self._order[start : start + ROWS_AT_ONCE]
                made[start : start + ROWS_AT_ONCE] = self._unit(rows)
            made.setflags(write=False)
            self._vectors = made
        return self._vectors

    @property
    def source(self) -> Vectors:
        """The array as given, read-only and in the caller's row order."""
        return self._source

    @property
    def dimensions(self) -> int:
        return int(self._source.shape[1])

    def places(self, ids: Sequence[str]) -> Indices:
        """Per id, the row of `source` its vector is at."""
        return np.asarray(self._order[[self._index[item] for item in ids]], dtype=np.intp)

    def rows(self, ids: Sequence[str]) -> Matrix:
        """The vectors of the given ids, in the order given, as 64-bit unit rows."""
        return self._unit(self.places(ids))

    def _unit(self, rows: Indices) -> Matrix:
        return unit_rows(np.asarray(self._source[rows], dtype=np.float64))

    def __len__(self) -> int:
        return len(self._ids)

    def __contains__(self, item: object) -> bool:
        return item in self._index


def first_off_unit(vectors: Vectors, rows: Indices | None) -> int | None:
    """The first row that is not a unit vector, of all rows or of those named.

    Rows are widened a block at a time. A value that is not finite anywhere is refused
    first, whichever row it is in.
    """
    total = vectors.shape[0] if rows is None else int(rows.size)
    found: int | None = None
    for start in range(0, total, ROWS_AT_ONCE):
        chosen = slice(start, start + ROWS_AT_ONCE) if rows is None else rows[start:][:ROWS_AT_ONCE]
        block = np.asarray(vectors[chosen], dtype=np.float64)
        if not np.isfinite(block).all():
            raise InputError("vectors must be finite")
        norms = np.sqrt(np.einsum("ij,ij->i", block, block))
        off = np.flatnonzero(~(np.abs(norms - 1.0) <= UNIT_TOLERANCE))
        if off.size and found is None:
            found = start + int(off[0])
    return found
