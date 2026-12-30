"""The plain engine: k-means from scikit-learn, made repeatable."""

import warnings
from typing import Any

import numpy as np

from ._checks import MAX_SEED, whole
from ._numeric import (
    DISTANCE_TOLERANCE,
    Indices,
    Matrix,
    cosine_distances,
    single_thread,
    unit_rows,
    within,
)
from .engine import EngineRequest, EngineResult
from .errors import InputError, RuleConflictError, SearchBudgetError

# The default number of placements the search for a grouping may try.
SEARCH_BUDGET = 1_000_000


class KMeansEngine:
    """k-means over the items, with must-linked items grouped as one point.

    The request must name the number of groups. By default nothing is left out.
    With bounded=True the number is a ceiling. Nearby groups join, then blocks
    outside the bound of their group's centre and undersized groups stay loose.
    Where the nearest group would break a cannot-link, a search keeps every rule
    whenever one exists within `search_budget` placements.
    """

    def __init__(
        self,
        *,
        seed: int = 0,
        max_iterations: int = 300,
        search_budget: int = SEARCH_BUDGET,
        bounded: bool = False,
    ) -> None:
        self._bounded = bounded
        self._seed = whole(seed, "the seed", minimum=0, maximum=MAX_SEED)
        self._max_iterations = whole(max_iterations, "the iteration limit", minimum=1)
        self._budget = whole(search_budget, "the search budget", minimum=1)

    def group(self, request: EngineRequest) -> EngineResult:
        if request.groups is None:
            raise InputError("the plain engine needs the number of groups")
        wanted = whole(request.groups, "the number of groups", minimum=1)
        if not request.ids:
            return EngineResult(())
        # Loaded here: a run with another engine then never pays for the library.
        from sklearn.cluster import KMeans

        # Taken after the import, and again inside a caller's limit: a limit set earlier
        # does not reach the thread pools the library has only just loaded.
        with single_thread():
            return self._group(request, wanted, KMeans)

    def _group(self, request: EngineRequest, wanted: int, k_means: Any) -> EngineResult:
        blocks = _blocks(request)
        row = {item: n for n, item in enumerate(request.ids)}
        sums = [request.vectors[[row[item] for item in block]].sum(axis=0) for block in blocks]
        points = unit_rows(np.asarray(sums, dtype=np.float64))
        weights = np.asarray([len(block) for block in blocks], dtype=np.float64)
        count = min(wanted, len(blocks))
        if self._bounded:
            count = min(len(blocks), max(wanted, len(blocks) // request.min_group_size))
        model = k_means(
            n_clusters=count,
            init=_spread_start(points, count),
            n_init=1,
            max_iter=self._max_iterations,
            algorithm="lloyd",
            random_state=self._seed,
        )
        from sklearn.exceptions import ConvergenceWarning

        if self._bounded:
            # Coincident blocks can fill fewer centres than the initial cut asks for.
            with warnings.catch_warnings():
                warnings.filterwarnings(
                    "ignore", message="Number of distinct clusters", category=ConvergenceWarning
                )
                model.fit(points, sample_weight=weights)
        else:
            model.fit(points, sample_weight=weights)
        centres = np.asarray(model.cluster_centers_, dtype=np.float64)
        distances = np.asarray(
            np.einsum("ij,ij->i", centres, centres)[None, :] - 2.0 * (points @ centres.T),
            dtype=np.float64,
        )
        labels = _labels(request, blocks, distances, self._budget)
        if self._bounded:
            return _bounded(request, blocks, np.asarray(sums, dtype=np.float64), labels, wanted)
        groups: dict[int, list[str]] = {}
        for block, label in zip(blocks, labels, strict=True):
            groups.setdefault(label, []).extend(block)
        return EngineResult(tuple(sorted(tuple(sorted(group)) for group in groups.values())))


def _bounded(
    request: EngineRequest,
    blocks: list[tuple[str, ...]],
    sums: Matrix,
    labels: list[int],
    wanted: int,
) -> EngineResult:
    """Join the nearest permitted pair, then trim each group to a stable centre."""
    initial: dict[int, list[int]] = {}
    for index, label in enumerate(labels):
        initial.setdefault(label, []).append(index)
    groups = sorted(initial.values())
    centres = np.asarray([sums[group].sum(axis=0) for group in groups])
    distances = cosine_distances(centres, centres)
    distances[np.tril_indices(len(groups))] = np.inf
    sides: dict[str, list[tuple[int, int]]] = {}
    for number, rule in enumerate(request.cannot_link):
        for side, part in enumerate(rule.groups):
            for item in part:
                sides.setdefault(item, []).append((number, side))
    held = [
        {number: side for i in group for item in blocks[i] for number, side in sides.get(item, [])}
        for group in groups
    ]
    while True:
        first, second = divmod(int(distances.argmin()), len(groups))
        if distances[first, second] > request.bound + DISTANCE_TOLERANCE:
            break
        if any(held[second].get(rule, side) != side for rule, side in held[first].items()):
            distances[first, second] = np.inf
            continue
        groups[first].extend(groups[second])
        groups[second] = []
        held[first].update(held[second])
        centres[first] = sums[sorted(groups[first])].sum(axis=0)
        row = cosine_distances(centres, centres[first : first + 1])[:, 0]
        distances[:first, first] = row[:first]
        distances[first, first + 1 :] = row[first + 1 :]
        distances[:, second] = distances[second, :] = np.inf
        empty = [index for index, group in enumerate(groups) if not group]
        distances[empty, first] = distances[first, empty] = np.inf

    kept: list[tuple[str, ...]] = []
    for group in groups:
        while group:
            centre = sums[group].sum(axis=0, keepdims=True)
            if not np.any(centre):
                break
            fits = within(cosine_distances(sums[group], centre)[:, 0], request.bound)
            if fits.all():
                members = tuple(sorted(item for i in group for item in blocks[i]))
                if len(members) >= request.min_group_size:
                    kept.append(members)
                break
            group = [i for i, good in zip(group, fits, strict=True) if good]
    chosen = sorted(kept, key=lambda group: (-len(group), group[0]))[:wanted]
    placed = {item for group in chosen for item in group}
    return EngineResult(tuple(chosen), tuple(sorted(set(request.ids) - placed)))


def _blocks(request: EngineRequest) -> list[tuple[str, ...]]:
    """Must-linked items as one block each, the rest alone, ordered by smallest id."""
    parent = {item: item for item in request.ids}

    def root(item: str) -> str:
        top = item
        while parent[top] != top:
            top = parent[top]
        while parent[item] != top:
            parent[item], item = top, parent[item]
        return top

    for constraint in request.must_link:
        tops = sorted({root(item) for item in constraint.items})
        for other in tops[1:]:
            parent[other] = tops[0]
    members: dict[str, list[str]] = {}
    for item in request.ids:
        members.setdefault(root(item), []).append(item)
    return sorted(tuple(sorted(block)) for block in members.values())


def _spread_start(points: Matrix, count: int) -> Matrix:
    """Starting centres with no sampling: the most central point, then the farthest each time."""
    mean = points.sum(axis=0)
    chosen = [int(np.argmax(points @ mean))]
    nearest = np.asarray(1.0 - points @ points[chosen[0]], dtype=np.float64)
    while len(chosen) < count:
        nearest[chosen] = -np.inf
        following = int(np.argmax(nearest))
        chosen.append(following)
        nearest = np.minimum(nearest, 1.0 - points @ points[following])
    return np.asarray(points[chosen], dtype=np.float64)


def _labels(
    request: EngineRequest, blocks: list[tuple[str, ...]], distances: Matrix, budget: int
) -> list[int]:
    """The nearest centre per block, changed only as far as the cannot-links need.

    The blocks a cannot-link names are placed in canonical order, each on its nearest
    centre that no rule closes. When a block has none left, the search steps back and
    tries the next centre of the block before it, so a grouping that keeps every rule is
    found whenever one exists and the budget lasts.
    """
    labels = [int(label) for label in np.argmin(distances, axis=1)]
    if not request.cannot_link:
        return labels
    block_of = {item: n for n, block in enumerate(blocks) for item in block}
    sides: dict[int, list[tuple[int, int]]] = {}
    for number, constraint in enumerate(request.cannot_link):
        side_of: dict[int, int] = {}
        for side, group in enumerate(constraint.groups):
            for item in group:
                if side_of.setdefault(block_of[item], side) != side:
                    reason = "items that must be together are on more than one of its sides"
                    raise RuleConflictError(constraint.rule_id, reason)
        for block, side in sorted(side_of.items()):
            sides.setdefault(block, []).append((number, side))
    units = sorted(sides)
    # Per rule and centre, how many placed blocks of each side sit there.
    held: dict[tuple[int, int], dict[int, int]] = {}

    def closing(unit: int, label: int) -> int | None:
        """The rule that closes this centre to the block, if one does."""
        for number, side in sides[unit]:
            present = held.get((number, label))
            if present and any(other != side for other in present):
                return number
        return None

    def put(unit: int, label: int, change: int) -> None:
        for number, side in sides[unit]:
            counts = held.setdefault((number, label), {})
            counts[side] = counts.get(side, 0) + change
            if not counts[side]:
                del counts[side]

    order: list[Indices] = []
    tried = [-1] * len(units)
    first_dead_end: int | None = None
    steps = 0
    depth = 0
    while 0 <= depth < len(units):
        unit = units[depth]
        if depth == len(order):
            order.append(np.argsort(distances[unit], kind="stable"))
        if tried[depth] >= 0:
            # Back at this block: take it off the centre it was on.
            put(unit, int(order[depth][tried[depth]]), -1)
        closers: list[int] = []
        placed = False
        for position in range(tried[depth] + 1, distances.shape[1]):
            label = int(order[depth][position])
            steps += 1
            if steps > budget:
                stopped_on = closers[-1] if closers else sides[unit][0][0]
                raise SearchBudgetError(request.cannot_link[stopped_on].rule_id, budget)
            closer = closing(unit, label)
            if closer is None:
                put(unit, label, 1)
                tried[depth] = position
                labels[unit] = label
                placed = True
                break
            closers.append(closer)
        if placed:
            depth += 1
            continue
        if first_dead_end is None:
            first_dead_end = min(closers) if closers else sides[unit][0][0]
        tried[depth] = -1
        order.pop()
        depth -= 1
    if depth < 0:
        number = first_dead_end if first_dead_end is not None else 0
        reason = f"no grouping into {distances.shape[1]} groups keeps it"
        raise RuleConflictError(request.cannot_link[number].rule_id, reason)
    return labels
