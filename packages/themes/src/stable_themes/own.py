"""The package's own engine: groups whose members all lie within the bound of their centre."""

from collections.abc import Iterator, Sequence
from itertools import pairwise

import numpy as np
from numpy.typing import NDArray

from ._checks import real, whole
from ._numeric import (
    BLOCK_CELLS,
    DISTANCE_TOLERANCE,
    Indices,
    Matrix,
    block_rows,
    nearest,
    single_thread,
    unit_rows,
    within,
)
from .engine import EngineRequest, EngineResult
from .errors import InputError, RuleConflictError
from .items import first_off_unit

# The default radii of the threshold passes, as multiples of the bound, widest first.
RADII = (2.0, 1.0, 0.5)
# Rows of items handled at once, so no step holds more than a few megabytes of them.
CHUNK_ROWS = 1024
# Rounds of dropping members that lie outside the bound before a group is given up.
TRIM_ROUNDS = 16
# A sum shorter than this per member points nowhere: it is the centre of no group.
CENTRE_FLOOR = 1e-9
# How many partners a group is tried with at once when it looks for one to merge with.
TRIED_AT_ONCE = 64

Flags = NDArray[np.bool_]


class BoundEngine:
    """Groups of at least `min_group_size` items that all lie within the bound of their centre.

    Seeds come from threshold passes over the items still ungrouped, each seed is settled
    by rounds of nearest-centre assignment within the bound, and groups are merged while
    the merged group still meets the bound. Items that fit no group are left out. The
    number of groups comes from the bound; the request's `groups` is not used.
    """

    # The layer then passes the caller's array and row numbers, and copies nothing.
    takes_row_numbers = True

    def __init__(
        self, *, radii: Sequence[float] = RADII, repeats: int = 3, rounds: int = 5
    ) -> None:
        if not isinstance(radii, tuple | list):
            raise InputError("the radii must be a sequence of numbers")
        widths = tuple(real(radius, "a radius") for radius in radii)
        falling = all(later < earlier for earlier, later in pairwise(widths))
        if not widths or min(widths) <= 0.0 or not falling:
            raise InputError("the radii must be positive and fall from the widest on")
        self._radii = widths
        self._repeats = whole(repeats, "the number of repeats", minimum=1)
        self._rounds = whole(rounds, "the number of rounds", minimum=1)

    def group(self, request: EngineRequest) -> EngineResult:
        minimum = whole(request.min_group_size, "the minimum group size", minimum=1)
        bound = real(request.bound, "the distance bound")
        if not 0.0 < bound < 2.0:
            raise InputError("the distance bound must lie between 0 and 2")
        order, places = _checked(request)
        if not request.ids:
            return EngineResult(())
        with single_thread():
            points = _Points(request, order, places)
            labels = np.full(points.count, -1, dtype=np.intp)
            self._passes(points, labels, bound, minimum)
            _alone(points, labels, bound, minimum)
            return points.result(labels)

    def _passes(self, points: "_Points", labels: Indices, bound: float, minimum: int) -> None:
        """Fills in, per point, the number of its group; -1 stays where it joined none."""
        groups = 0
        for radius in self._radii:
            for _ in range(self._repeats):
                free = np.flatnonzero((labels < 0) & points.directed)
                if free.size == 0:
                    return
                cells, count = _cells(points, free, radius * bound)
                # When no two points lie within this radius, none will within a narrower one.
                last = count == free.size
                seeds = np.flatnonzero(_weights(points, free, cells, count) >= minimum)
                if seeds.size == 0:
                    if last:
                        return
                    break
                number = np.full(count, -1, dtype=np.intp)
                number[seeds] = np.arange(seeds.size)
                found = self._settle(points, free, number[cells], bound, minimum)
                taken = found >= 0
                if taken.any():
                    labels[free[taken]] = groups + found[taken]
                    groups += int(found.max()) + 1
                if last:
                    return
                if not taken.any():
                    break

    def _settle(
        self, points: "_Points", free: Indices, seeds: Indices, bound: float, minimum: int
    ) -> Indices:
        """Assignment to the nearest centre within the bound, new centres, merges; repeated.

        `seeds` holds, per point, the number of the seed its cell gave, or -1. The sums
        are made here and nowhere else, so no caller keeps a second set of them alive.
        """
        sums = _recentre(points, free, seeds)[1]
        labels = np.full(free.size, -1, dtype=np.intp)
        for _ in range(self._rounds):
            assigned = _assign(points, free, sums, bound)
            # Dropped before the next sums are made: two sets of them are never held.
            del sums
            assigned, sums = _recentre(points, free, assigned)
            if sums.shape[0] == 0:
                return assigned
            assigned, sums = _merge(points, free, assigned, sums, bound)
            settled = np.array_equal(assigned, labels)
            labels = assigned
            if settled:
                break
        del sums
        return _trim(points, free, labels, bound, minimum)


def _checked(request: EngineRequest) -> tuple[Indices, Indices]:
    """A request is refused before any work: the checks the layer makes of its own input.

    Returns, per rank in order of id, the place of the id in the request and the row of
    its vector.
    """
    ids, vectors = request.ids, request.vectors
    if not isinstance(vectors, np.ndarray) or vectors.ndim != 2 or vectors.dtype.kind != "f":
        raise InputError("vectors must be a matrix of floats")
    if ids and vectors.shape[1] == 0:
        raise InputError("vectors must have at least one dimension")
    order = _canonical(ids)
    if request.rows is None:
        if vectors.shape[0] != len(ids):
            raise InputError("vectors must be a matrix with one row per id")
        places = order
    else:
        rows = request.rows
        numbers = isinstance(rows, np.ndarray) and rows.ndim == 1 and rows.dtype.kind in "iu"
        if not numbers or rows.size != len(ids):
            raise InputError("the row numbers must be whole numbers, one per id")
        if rows.size and (int(rows.min()) < 0 or int(rows.max()) >= vectors.shape[0]):
            raise InputError("a row number lies outside the vectors")
        places = np.asarray(rows[order], dtype=np.intp)
    if request.must_link or request.cannot_link:
        known = set(ids)
        named = [item for must in request.must_link for item in must.items]
        named += [item for cannot in request.cannot_link for side in cannot.groups for item in side]
        for item in named:
            if item not in known:
                raise InputError(f"a constraint names item {item!r}, which is not among the ids")
    in_place = request.rows is None and bool((order == np.arange(len(ids))).all())
    off = first_off_unit(vectors, None if in_place else places)
    if off is not None:
        raise InputError(f"the vector of item {ids[int(order[off])]!r} is not a unit vector")
    return order, places


class _Points:
    """What a run groups: single items, and each block of must-linked items as one point.

    Points are held in canonical order, by the smallest id of each. A block is placed by
    the sum of its vectors, as in the layer, and goes where it goes as a whole; the bound
    is still checked for each of its items.
    """

    def __init__(self, request: EngineRequest, order: Indices, places: Indices) -> None:
        self._ids = request.ids
        self._vectors = request.vectors
        self._order = order
        self._places = places
        total = len(request.ids)
        rank: dict[str, int] = {}
        if request.must_link or request.cannot_link:
            rank = {request.ids[int(place)]: n for n, place in enumerate(order)}
        blocks, behind = _blocks(request, rank)
        first = np.arange(total, dtype=np.intp)
        single = np.ones(total, dtype=np.bool_)
        for block in blocks:
            first[block] = block[0]
            single[block[1:]] = False
        # Per point, the rank of its first item; per rank, the point it belongs to.
        self._rank = np.flatnonzero(single)
        point_of = (np.cumsum(single) - 1)[first]
        self.count = int(self._rank.size)
        self.weight = np.ones(self.count, dtype=np.intp)
        self.directed = np.ones(self.count, dtype=np.bool_)
        self._slot = np.full(self.count, -1, dtype=np.intp)
        self.dimensions = int(self._vectors.shape[1])
        self._block_sums = np.zeros((len(blocks), self.dimensions), dtype=np.float64)
        self._members: dict[int, Indices] = {}
        for slot, block in enumerate(blocks):
            point = int(point_of[block[0]])
            members = np.asarray(block, dtype=np.intp)
            for start in range(0, members.size, CHUNK_ROWS):
                self._block_sums[slot] += self._wide(members[start : start + CHUNK_ROWS]).sum(
                    axis=0
                )
            self._slot[point] = slot
            self._members[point] = members
            self.weight[point] = members.size
            # A block whose vectors cancel has no direction: it can be near no centre.
            length = float(_lengths(self._block_sums[slot : slot + 1])[0])
            self.directed[point] = length > CENTRE_FLOOR * members.size
        # Per point a cannot-link names, the rules and the side of each it is on.
        self.sides: dict[int, list[tuple[int, int]]] = {}
        self.ruled = np.zeros(self.count, dtype=np.bool_)
        for number, constraint in enumerate(request.cannot_link):
            side_of: dict[int, int] = {}
            for side, group in enumerate(constraint.groups):
                for item in group:
                    point = int(point_of[rank[item]])
                    if side_of.setdefault(point, side) != side:
                        reason = "items that must be together are on more than one of its sides"
                        linked = behind.get(int(first[rank[item]]), ())
                        raise RuleConflictError(constraint.rule_id, reason, linked)
            for point, side in sorted(side_of.items()):
                self.sides.setdefault(point, []).append((number, side))
                self.ruled[point] = True

    def _wide(self, ranks: Indices) -> Matrix:
        """The vectors of the items at the given ranks, as 64-bit floats."""
        return np.array(self._vectors[self._places[ranks]], dtype=np.float64)

    def raw(self, points: Indices) -> Matrix:
        """The vectors of the given points, a block as the sum of its vectors."""
        rows = self._wide(self._rank[points])
        slots = self._slot[points]
        blocks = slots >= 0
        if blocks.any():
            rows[blocks] = self._block_sums[slots[blocks]]
        return rows

    def unit(self, points: Indices) -> Matrix:
        """The directions of the given points."""
        return unit_rows(self.raw(points))

    def items(self, points: Indices) -> Iterator[tuple[Matrix, Indices]]:
        """The vectors of every item of the given points, a chunk at a time.

        With each chunk comes, per row, the position in `points` of the point it is of.
        """
        slots = self._slot[points]
        singles = np.flatnonzero(slots < 0)
        for start in range(0, singles.size, CHUNK_ROWS):
            part = singles[start : start + CHUNK_ROWS]
            yield self._wide(self._rank[points[part]]), part
        for position in np.flatnonzero(slots >= 0):
            members = self._members[int(points[position])]
            for start in range(0, members.size, CHUNK_ROWS):
                rows = self._wide(members[start : start + CHUNK_ROWS])
                yield rows, np.full(rows.shape[0], position, dtype=np.intp)

    def result(self, labels: Indices) -> EngineResult:
        groups: dict[int, list[str]] = {}
        left_out: list[str] = []
        for point in range(self.count):
            members = self._members.get(point)
            ranks = [int(self._rank[point])] if members is None else members.tolist()
            names = [self._ids[int(self._order[place])] for place in ranks]
            label = int(labels[point])
            if label < 0:
                left_out.extend(names)
            else:
                groups.setdefault(label, []).extend(names)
        found = sorted(tuple(sorted(group)) for group in groups.values())
        return EngineResult(tuple(found), tuple(sorted(left_out)))


def _canonical(ids: tuple[str, ...]) -> Indices:
    """Per rank in order of id, the place of that id. Ids in order already cost no sort."""
    total = len(ids)
    if all(ids[n] < ids[n + 1] for n in range(total - 1)):
        return np.arange(total, dtype=np.intp)
    order = sorted(range(total), key=ids.__getitem__)
    if any(ids[order[n]] == ids[order[n + 1]] for n in range(total - 1)):
        raise InputError("item ids must be unique")
    return np.asarray(order, dtype=np.intp)


def _blocks(
    request: EngineRequest, rank: dict[str, int]
) -> tuple[list[list[int]], dict[int, tuple[str, ...]]]:
    """Must-linked items as blocks of ranks, each sorted, and the rule ids behind each."""
    parent: dict[int, int] = {}

    def top(place: int) -> int:
        root = place
        while parent[root] != root:
            root = parent[root]
        while parent[place] != root:
            parent[place], place = root, parent[place]
        return root

    for constraint in request.must_link:
        places = [rank[item] for item in constraint.items]
        for place in places:
            parent.setdefault(place, place)
        tops = sorted({top(place) for place in places})
        # The smallest rank stays on top, so a block is named by its first item.
        for other in tops[1:]:
            parent[other] = tops[0]
    members: dict[int, list[int]] = {}
    for place in sorted(parent):
        members.setdefault(top(place), []).append(place)
    behind: dict[int, set[str]] = {}
    for constraint in request.must_link:
        if constraint.items:
            behind.setdefault(top(rank[constraint.items[0]]), set()).update(constraint.rule_ids)
    blocks = [block for _, block in sorted(members.items()) if len(block) > 1]
    return blocks, {first: tuple(sorted(names)) for first, names in behind.items()}


def _lengths(sums: Matrix) -> Matrix:
    return np.asarray(np.sqrt(np.einsum("ij,ij->i", sums, sums)), dtype=np.float64)


def _gaps(left: Matrix, lengths: Matrix | None, sums: Matrix, long: Matrix, lost: Flags) -> Matrix:
    """A block of distances from the rows of `left` to the centres of the given sums.

    The sums are divided by their lengths here, so no second array of centres is held.
    `lengths` is None for rows that are unit vectors already. A lost centre is at infinity.
    """
    gaps = np.asarray(left @ sums.T, dtype=np.float64)
    if lengths is not None:
        gaps /= lengths[:, None]
    gaps /= long
    np.subtract(1.0, gaps, out=gaps)
    gaps[:, lost] = np.inf
    return gaps


def _centre_gaps(
    sums: Matrix, long: Matrix, lost: Flags, rows: Indices, columns: Indices | None
) -> Matrix:
    """Distances between centres: those of `rows` against those of `columns`, or against all."""
    if columns is None:
        # Against all of them the sums are read where they are: picking them would copy them.
        return _gaps(sums[rows], long[rows], sums, long, lost)
    return _gaps(sums[rows], long[rows], sums[columns], long[columns], lost[columns])


def _nearest_first(distances: Matrix, columns: Indices) -> Indices:
    """The columns in order of distance, then of number.

    Distances closer than the tolerance to the next one are one distance, so the last
    bits of a product never decide the order: among equals the smaller number goes first.
    """
    order = np.argsort(distances, kind="stable")
    steps = np.diff(distances[order]) > DISTANCE_TOLERANCE
    rank = np.concatenate((np.zeros(1, dtype=np.intp), np.cumsum(steps)))
    return np.asarray(columns[order[np.lexsort((columns[order], rank))]], dtype=np.intp)


def _cells(points: _Points, free: Indices, radius: float) -> tuple[Indices, int]:
    """A threshold pass: per point the number of its cell, and the number of cells.

    In canonical order, each point joins the first cell whose first point it lies within
    the radius of, or else starts a cell. Only the cells' first points are compared with,
    a block of them at a time.
    """
    cells = np.full(free.size, -1, dtype=np.intp)
    firsts = np.empty(free.size, dtype=np.intp)
    count = 0
    step = max(1, BLOCK_CELLS // CHUNK_ROWS)
    for start in range(0, free.size, CHUNK_ROWS):
        rows = points.unit(free[start : start + CHUNK_ROWS])
        loose = np.arange(rows.shape[0], dtype=np.intp)
        for at in range(0, count, step):
            if loose.size == 0:
                break
            block = points.unit(free[firsts[at : min(count, at + step)]])
            distances = np.asarray(rows[loose] @ block.T, dtype=np.float64)
            # In place: a second block of this size would be the largest thing in memory.
            np.subtract(1.0, distances, out=distances)
            hit = within(distances, radius)
            found = hit.any(axis=1)
            cells[start + loose[found]] = at + hit[found].argmax(axis=1)
            loose = loose[~found]
        if loose.size == 0:
            continue
        left = rows[loose]
        near = within(np.asarray(1.0 - left @ left.T, dtype=np.float64), radius)
        taken = np.zeros(loose.size, dtype=np.bool_)
        for n in range(loose.size):
            if taken[n]:
                continue
            mine = near[n] & ~taken
            mine[n] = True
            cells[start + loose[mine]] = count
            firsts[count] = start + loose[n]
            taken |= mine
            count += 1
    return cells, count


def _weights(points: _Points, free: Indices, labels: Indices, count: int) -> Indices:
    """Per group, the number of items in it."""
    held = labels >= 0
    totals = np.bincount(labels[held], weights=points.weight[free[held]], minlength=count)
    return np.asarray(np.rint(totals), dtype=np.intp)


def _compact(labels: Indices) -> Indices:
    """The labels renumbered without gaps, in their order."""
    held = np.flatnonzero(labels >= 0)
    renumbered = np.full(labels.size, -1, dtype=np.intp)
    renumbered[held] = np.unique(labels[held], return_inverse=True)[1]
    return renumbered


def _recentre(points: _Points, free: Indices, labels: Indices) -> tuple[Indices, Matrix]:
    """The labels renumbered without gaps, and per group the sum of its members' vectors."""
    renumbered = _compact(labels)
    held = np.flatnonzero(renumbered >= 0)
    count = int(renumbered.max()) + 1 if held.size else 0
    sums = np.zeros((count, points.dimensions), dtype=np.float64)
    order = held[np.argsort(renumbered[held], kind="stable")]
    for start in range(0, order.size, CHUNK_ROWS):
        part = order[start : start + CHUNK_ROWS]
        numbers = renumbered[part]
        starts = np.flatnonzero(np.r_[True, numbers[1:] != numbers[:-1]])
        sums[numbers[starts]] += np.add.reduceat(points.raw(free[part]), starts, axis=0)
    return renumbered, sums


def _assign(points: _Points, free: Indices, sums: Matrix, bound: float) -> Indices:
    """Per point, the nearest centre within the bound that no rule closes to it, or -1."""
    lengths = _lengths(sums)
    lost = lengths <= CENTRE_FLOOR
    long = np.where(lost, 1.0, lengths)
    labels = np.empty(free.size, dtype=np.intp)
    step = min(CHUNK_ROWS, block_rows(sums.shape[0]))
    for start in range(0, free.size, step):
        rows = points.unit(free[start : start + step])
        labels[start : start + step] = nearest(_gaps(rows, None, sums, long, lost), bound)
    ruled = np.flatnonzero(points.ruled[free])
    # Per rule and centre, the side that holds it: ruled points are placed in canonical order.
    held: dict[tuple[int, int], int] = {}
    for start in range(0, ruled.size, step):
        part = ruled[start : start + step]
        distances = _gaps(points.unit(free[part]), None, sums, long, lost)
        for offset, position in enumerate(part):
            sides = points.sides[int(free[position])]
            row = distances[offset]
            for near in np.flatnonzero(within(row, bound)):
                if any(held.get((number, int(near)), side) != side for number, side in sides):
                    row[near] = np.inf
            choice = int(nearest(row[None, :], bound)[0])
            labels[position] = choice
            if choice >= 0:
                for number, side in sides:
                    held[(number, choice)] = side
    return labels


def _apart(rows: Matrix, cross: Matrix, squared: Matrix) -> Matrix:
    """Per item, its distance from the centre of the rest of a group.

    `cross` is the item's product with the sum of the whole group and `squared` that
    sum's squared length; with several sums per item, a column for each. The item's own
    vector is taken out of the sum first: a centre leans towards each member it includes,
    most of all in a small group. A rest that cancels leaves no centre, and the item is
    then as far as an item can be.
    """
    own = np.einsum("ij,ij->i", rows, rows)
    if cross.ndim == 2:
        own = own[:, None]
    others = squared - 2.0 * cross + own
    centred = others > CENTRE_FLOOR**2
    along = (cross - own) / np.sqrt(own)
    distances = 1.0 - along / np.sqrt(np.where(centred, others, 1.0))
    return np.asarray(np.where(centred, distances, 2.0), dtype=np.float64)


def _outside(
    points: _Points, free: Indices, labels: Indices, sums: Matrix, weights: Indices, bound: float
) -> Indices:
    """The grouped points with an item outside the bound of the rest of its group.

    Every item of a must-linked block is measured, each by its own vector. The members of
    a group whose sum points nowhere are all outside.
    """
    held = np.flatnonzero(labels >= 0)
    lengths = _lengths(sums)
    lost = lengths <= CENTRE_FLOOR * weights
    squared = lengths**2
    far = np.zeros(held.size, dtype=np.bool_)
    for rows, which in points.items(free[held]):
        own = labels[held[which]]
        distances = _apart(rows, np.einsum("ij,ij->i", rows, sums[own]), squared[own])
        # A group of one item is that item: it is at its centre.
        distances[weights[own] == 1] = 0.0
        far[which[~within(distances, bound) | lost[own]]] = True
    return held[far]


def _fit(points: _Points, members: Indices, totals: Matrix, counts: Indices, bound: float) -> Flags:
    """Per sum, whether every item of these points would lie within the bound in such a group."""
    lengths = _lengths(totals)
    fits = np.asarray(lengths > CENTRE_FLOOR * counts, dtype=np.bool_)
    squared = lengths**2
    for rows, _ in points.items(members):
        if not fits.any():
            break
        distances = _apart(rows, np.asarray(rows @ totals.T, dtype=np.float64), squared)
        fits &= within(distances, bound).all(axis=0)
    return fits


def _fit_each(points: _Points, members: Sequence[Indices], totals: Matrix, bound: float) -> Flags:
    """Per sum, whether every item of its own points would lie within the bound in such a group."""
    owner = np.repeat(np.arange(len(members)), [group.size for group in members])
    squared = _lengths(totals) ** 2
    fits = np.ones(len(members), dtype=np.bool_)
    for rows, which in points.items(np.concatenate(members)):
        own = owner[which]
        distances = _apart(rows, np.einsum("ij,ij->i", rows, totals[own]), squared[own])
        fits[own[~within(distances, bound)]] = False
    return fits


class _Groups:
    """The groups of one merge step: their sums in place, their members and their sides."""

    def __init__(self, points: _Points, free: Indices, labels: Indices, sums: Matrix) -> None:
        self.points = points
        self.free = free
        self.sums = sums
        count = sums.shape[0]
        order = np.argsort(labels, kind="stable")
        order = order[labels[order] >= 0]
        self.members = np.split(order, np.flatnonzero(np.diff(labels[order])) + 1)
        # Per group that holds a point a cannot-link names: the rules and the side of each.
        self.sides: dict[int, dict[int, int]] = {}
        for position in np.flatnonzero(points.ruled[free] & (labels >= 0)):
            self.sides.setdefault(int(labels[position]), {}).update(
                points.sides[int(free[position])]
            )
        self.weights = _weights(points, free, labels, count)
        self.alive = np.ones(count, dtype=np.bool_)
        # Read where they are: picking every row would copy the sums.
        lengths = _lengths(sums)
        self.lost = np.asarray(lengths <= CENTRE_FLOOR * self.weights, dtype=np.bool_)
        self.long = np.where(self.lost, 1.0, lengths)

    def measure(self, group: int) -> None:
        length = float(_lengths(self.sums[group : group + 1])[0])
        self.lost[group] = length <= CENTRE_FLOOR * self.weights[group]
        self.long[group] = 1.0 if self.lost[group] else length

    def kept_apart(self, one: int, other: int) -> bool:
        """Whether a cannot-link has different sides in the two groups."""
        mine, theirs = self.sides.get(one), self.sides.get(other)
        if not mine or not theirs:
            return False
        return any(mine.get(number, side) != side for number, side in theirs.items())

    def partner(self, current: int, candidates: Indices, bound: float) -> int | None:
        """The first of the candidates the group can merge with and still meet the bound."""
        mine = self.free[self.members[current]]
        for start in range(0, candidates.size, TRIED_AT_ONCE):
            batch = np.asarray(
                [
                    int(other)
                    for other in candidates[start : start + TRIED_AT_ONCE]
                    if not self.kept_apart(current, int(other))
                ],
                dtype=np.intp,
            )
            if batch.size == 0:
                continue
            totals = self.sums[batch] + self.sums[current]
            counts = self.weights[batch] + self.weights[current]
            fits = _fit(self.points, mine, totals, counts, bound)
            open_to = np.flatnonzero(fits)
            if open_to.size:
                theirs = [self.free[self.members[int(batch[n])]] for n in open_to]
                fits[open_to] = _fit_each(self.points, theirs, totals[open_to], bound)
            if fits.any():
                return int(batch[int(np.argmax(fits))])
        return None

    def join(self, keep: int, gone: int) -> None:
        self.sums[keep] = self.sums[keep] + self.sums[gone]
        self.weights[keep] += self.weights[gone]
        self.members[keep] = np.sort(np.concatenate((self.members[keep], self.members[gone])))
        self.members[gone] = self.members[gone][:0]
        if gone in self.sides:
            self.sides[keep] = {**self.sides.get(keep, {}), **self.sides.pop(gone)}
        self.alive[gone] = False
        self.measure(keep)


def _merge(
    points: _Points, free: Indices, labels: Indices, sums: Matrix, bound: float
) -> tuple[Indices, Matrix]:
    """Each group in turn takes the nearest group it can merge with and still meet the bound.

    The sums are changed in place. A group reads one row of distances to the other
    centres, nearest first, and passes over a partner a cannot-link forbids or the bound
    does not allow; nothing about a refusal is kept. After a merge it reads a new row,
    so a group is read once and once more per merge. With G groups there are fewer than
    G merges, so fewer than 3 * G * G comparisons of two centres are made in all.
    """
    count = sums.shape[0]
    if count < 2:
        return labels, sums
    groups = _Groups(points, free, labels, sums)
    everyone = np.arange(count, dtype=np.intp)
    step = block_rows(count)
    for start in range(0, count, step):
        rows = everyone[start : start + step]
        block = _centre_gaps(sums, groups.long, groups.lost, rows, None)
        # The groups whose sum changed since the block was made: their columns are stale.
        changed: list[int] = []
        for own in rows:
            if not groups.alive[own] or groups.lost[own]:
                continue
            row = block[own - start]
            if changed:
                stale = np.asarray(changed, dtype=np.intp)
                row[stale] = _centre_gaps(
                    sums, groups.long, groups.lost, rows[own - start :][:1], stale
                )
            current = int(own)
            while True:
                row[current] = np.inf
                near = np.flatnonzero(within(row, bound) & groups.alive)
                if near.size == 0:
                    break
                partner = groups.partner(current, _nearest_first(row[near], near), bound)
                if partner is None:
                    break
                current, gone = min(current, partner), max(current, partner)
                groups.join(current, gone)
                changed.append(current)
                row = _centre_gaps(sums, groups.long, groups.lost, everyone[current:][:1], None)[0]
    kept = np.flatnonzero(groups.alive)
    if kept.size == count:
        return labels, sums
    renumbered = np.full(labels.size, -1, dtype=np.intp)
    for number, group in enumerate(kept):
        renumbered[groups.members[int(group)]] = number
    # Moved up a chunk at a time: a row only ever moves to a place before its own.
    for start in range(0, kept.size, CHUNK_ROWS):
        part = kept[start : start + CHUNK_ROWS]
        sums[start : start + part.size] = sums[part]
    return renumbered, sums[: kept.size]


def _trim(points: _Points, free: Indices, labels: Indices, bound: float, minimum: int) -> Indices:
    """The check: members outside the bound of their centre leave, then groups too small go."""
    labels = labels.copy()
    for attempt in range(TRIM_ROUNDS + 1):
        labels, sums = _recentre(points, free, labels)
        weights = _weights(points, free, labels, sums.shape[0])
        far = _outside(points, free, labels, sums, weights, bound)
        # Dropped before the next sums are made: two sets of them are never held.
        del sums
        if far.size == 0:
            break
        if attempt == TRIM_ROUNDS:
            # Still not within the bound: the groups concerned are given up whole.
            labels[np.isin(labels, np.unique(labels[far]))] = -1
            break
        labels[far] = -1
    labels = _compact(labels)
    count = int(labels.max()) + 1 if labels.size else 0
    small = np.flatnonzero(_weights(points, free, labels, count) < minimum)
    labels[np.isin(labels, small)] = -1
    return _compact(labels)


def _alone(points: _Points, labels: Indices, bound: float, minimum: int) -> None:
    """A point that joined no group and is a group by itself becomes one.

    That is a must-linked block of enough items that each lie within the bound of the
    rest of the block, or any item when one item is enough.
    """
    groups = int(labels.max()) + 1 if labels.size else 0
    for point in np.flatnonzero((labels < 0) & points.directed & (points.weight >= minimum)):
        one = np.asarray([point], dtype=np.intp)
        single = points.weight[point] == 1
        if single or _fit(points, one, points.raw(one), points.weight[one], bound)[0]:
            labels[point] = groups
            groups += 1
