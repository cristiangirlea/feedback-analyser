"""The stable layer: the same for every engine. It owns the theme ids."""

from collections.abc import Sequence
from dataclasses import dataclass

import numpy as np

from ._checks import real, whole
from ._index import RuleIndex
from ._numeric import (
    BLOCK_CELLS,
    DISTANCE_TOLERANCE,
    Matrix,
    block_rows,
    nearest,
    single_thread,
    unit_rows,
    within,
)
from .engine import (
    CannotLinkConstraint,
    Engine,
    EngineRequest,
    EngineResult,
    MustLinkConstraint,
)
from .errors import EngineResultError, InputError, RuleConflictError
from .items import ROWS_AT_ONCE, Items
from .state import State, Theme, ThemeState, VectorSum, canonical_json, theme_id

# A run returns at most this many merge suggestions: the closest pairs.
MERGE_SUGGESTION_CAP = 1000


@dataclass(frozen=True)
class Settings:
    """`bound` is the one cosine distance bound, for assignment and for new groups."""

    bound: float
    min_group_size: int = 2

    def __post_init__(self) -> None:
        bound = real(self.bound, "the distance bound")
        if not 0.0 < bound < 2.0:
            raise InputError("the distance bound must lie between 0 and 2")
        object.__setattr__(self, "bound", bound)
        whole(self.min_group_size, "the minimum group size", minimum=1)


@dataclass(frozen=True)
class MergeSuggestion:
    """Two themes whose centres lie within the bound of each other."""

    themes: tuple[str, str]
    distance: float


@dataclass(frozen=True)
class SplitSuggestion:
    """A theme that took two or more separate groups of new items in one run."""

    theme: str
    parts: tuple[tuple[str, ...], ...]


@dataclass(frozen=True)
class RunResult:
    """What a run returns. `state` is the value to store; the rest describes this run."""

    state: State
    assigned: tuple[tuple[str, str], ...]
    unassigned: tuple[str, ...]
    new_themes: tuple[str, ...]
    merge_suggestions: tuple[MergeSuggestion, ...]
    split_suggestions: tuple[SplitSuggestion, ...]

    def to_json(self) -> str:
        """Deterministic JSON of the whole result."""
        return canonical_json(
            {
                "assigned": [list(pair) for pair in self.assigned],
                "merge_suggestions": [
                    {"distance": suggestion.distance, "themes": list(suggestion.themes)}
                    for suggestion in self.merge_suggestions
                ],
                "new_themes": list(self.new_themes),
                "split_suggestions": [
                    {"parts": [list(part) for part in suggestion.parts], "theme": suggestion.theme}
                    for suggestion in self.split_suggestions
                ],
                "state": self.state.to_data(),
                "unassigned": list(self.unassigned),
            }
        )


def run(
    state: State,
    items: Items,
    engine: Engine,
    settings: Settings,
    *,
    groups: int | None = None,
    partial: bool = False,
) -> RunResult:
    """A scheduled run: place the items that have no theme yet, and move nothing else.

    Items that already have a theme keep it and are not looked at. `groups` is the number
    of groups asked of the engine for the items no existing theme takes.
    With partial=True, only assignments needed by rules need be named. The caller holds
    the complete membership and supplies the full sums and counts. The returned state
    is also partial and cannot replace a complete saved state.
    """
    _check_call(state, items, settings, groups)
    with single_thread():
        return _Run(state, items, settings, full=False, partial=partial).go(engine, groups)


def regroup(
    state: State,
    items: Items,
    engine: Engine,
    settings: Settings,
    *,
    groups: int | None = None,
) -> RunResult:
    """A full re-grouping, only ever on request: every item is grouped again.

    `items` must hold every item the state has assigned. The rules still hold, and a group
    whose centre lies within the bound of an existing theme keeps that theme's id.
    """
    _check_call(state, items, settings, groups)
    with single_thread():
        return _Run(state, items, settings, full=True).go(engine, groups)


def _check_call(state: object, items: object, settings: object, groups: object) -> None:
    """Every argument is checked before any work, whether or not this run would use it."""
    if not isinstance(state, State):
        raise InputError("the state must be a State")
    if not isinstance(items, Items):
        raise InputError("the items must be an Items")
    if not isinstance(settings, Settings):
        raise InputError("the settings must be a Settings")
    if groups is not None:
        whole(groups, "the number of groups", minimum=1)


class _Run:
    def __init__(
        self, state: State, items: Items, settings: Settings, *, full: bool, partial: bool = False
    ) -> None:
        state.validate(partial=partial)
        if state.themes and len(items) and len(state.themes[0].vector_sum) != items.dimensions:
            raise InputError("the vectors and the theme centres differ in dimension")
        if full:
            missing = sorted(set(state.assignments) - set(items.ids))
            if missing:
                raise InputError(
                    f"a full re-grouping needs every assigned item; {len(missing)} are "
                    f"missing, the first is {missing[0]!r}"
                )
        self.state = state
        self.items = items
        self.settings = settings
        self.full = full
        self.themes = {theme.id: theme for theme in state.themes}
        self.kept = {} if full else dict(state.assignments)
        self.index = RuleIndex(state.rules, self.themes, self.kept)
        self.open = [theme for theme in state.themes if theme.takes_items]
        # The first run for an empty theme set makes its themes active at once.
        self.new_state = ThemeState.PROPOSED if state.themes else ThemeState.ACTIVE
        self.placed: dict[str, str] = {}
        self.created: dict[str, tuple[str, ...]] = {}
        self.matched: dict[str, list[tuple[str, ...]]] = {}
        # Per cannot-link rule and theme, the sides of the rule with an item in the theme.
        self.holds: dict[int, dict[str, set[int]]] = {}
        for item, sides in self.index.sides.items():
            if item in self.kept:
                self._note(sides, self.kept[item])

    def go(self, engine: Engine, groups: int | None) -> RunResult:
        blocks = self._apply_rules()
        if not self.full:
            blocks = self._assign_to_nearest(blocks)
        loose = tuple(sorted(item for block in blocks for item in block))
        left_out = self._group(engine, loose, groups) if loose else []
        self._check_links()
        state = self._new_state()
        # Nothing is returned unless the new state keeps every rule.
        RuleIndex(state.rules, {theme.id: theme for theme in state.themes}, state.assignments)
        return RunResult(
            state=state,
            assigned=tuple(sorted(self.placed.items())),
            unassigned=tuple(sorted(left_out)),
            new_themes=tuple(sorted(self.created)),
            merge_suggestions=self._merge_suggestions(state),
            split_suggestions=tuple(
                SplitSuggestion(theme, tuple(parts))
                for theme, parts in sorted(self.matched.items())
                if len(parts) > 1
            ),
        )

    def _note(self, sides: Sequence[tuple[int, int]], theme: str) -> None:
        for number, side in sides:
            self.holds.setdefault(number, {}).setdefault(theme, set()).add(side)

    def _place(self, members: Sequence[str], theme: str) -> None:
        for item in members:
            self.placed[item] = theme
            sides = self.index.sides.get(item)
            if sides:
                self._note(sides, theme)

    def _has_sides(self, members: Sequence[str]) -> bool:
        return any(item in self.index.sides for item in members)

    def _barred(self, members: Sequence[str], theme: str) -> bool:
        """Whether a cannot-link rule keeps these items out of the theme."""
        for item in members:
            for number, side in self.index.sides.get(item, ()):
                present = self.holds.get(number, {}).get(theme)
                # Barred when the theme holds an item of another side of the same rule.
                if present and (len(present) > 1 or side not in present):
                    return True
        return False

    def _apply_rules(self) -> list[list[str]]:
        """Step one: items the rules fix to a theme go there; the rest form blocks."""
        blocks: dict[str, list[str]] = {}
        for item in self.items.ids:
            if item in self.kept:
                continue
            anchor = self.index.anchor(item)
            if anchor is None:
                blocks.setdefault(self.index.root(item), []).append(item)
                continue
            target = self.themes[anchor]
            if not target.is_open:
                behind = self.index.anchor_rules(item)
                reason = (
                    f"it places item {item!r} in theme {anchor!r}, "
                    f"which is {target.state.value} and takes no items"
                )
                raise RuleConflictError(behind[0], reason, behind[1:])
            self._place([item], anchor)
        return sorted(blocks.values())

    def _total(self, group: Sequence[str]) -> Matrix:
        """The sum of a group's vectors, added in the order given, a block of rows at a time."""
        total = np.zeros((1, self.items.dimensions), dtype=np.float64)
        for start in range(0, len(group), ROWS_AT_ONCE):
            rows = self.items.rows(group[start : start + ROWS_AT_ONCE])
            # The sum so far goes first, so the additions happen in the same order as at once.
            carried = rows if start == 0 else np.vstack((total, rows))
            total = np.add.reduce(carried, axis=0, keepdims=True)
        return np.asarray(total[0], dtype=np.float64)

    def _sums(self, groups: Sequence[Sequence[str]]) -> Matrix:
        """Per group, the sum of its vectors: the direction of its centre."""
        sums = np.zeros((len(groups), self.items.dimensions), dtype=np.float64)
        waiting: list[int] = []
        held = 0
        for number, group in enumerate(groups):
            if len(group) > ROWS_AT_ONCE:
                sums[number] = self._total(group)
                continue
            if held + len(group) > ROWS_AT_ONCE:
                sums[waiting] = self._sums_at_once([groups[n] for n in waiting])
                waiting, held = [], 0
            waiting.append(number)
            held += len(group)
        if waiting:
            sums[waiting] = self._sums_at_once([groups[n] for n in waiting])
        return sums

    def _sums_at_once(self, groups: Sequence[Sequence[str]]) -> Matrix:
        flat = [item for group in groups for item in group]
        starts = np.cumsum([0, *(len(group) for group in groups[:-1])])
        return np.asarray(np.add.reduceat(self.items.rows(flat), starts, axis=0), dtype=np.float64)

    def _nearest_open(self, groups: Sequence[Sequence[str]]) -> list[str | None]:
        """Per group, the nearest open theme within the bound that no rule closes to it.

        Distances are computed a fixed-size block of groups at a time, never all at once.
        Groups are taken in canonical order, so an earlier one is placed first.
        """
        found: list[str | None] = [None] * len(groups)
        if not self.open or not groups:
            return found
        centres = unit_rows(_matrix(self.open))
        # Neither the block of distances nor the block of sums holds more than a block's cells.
        step = max(1, BLOCK_CELLS // max(len(self.open), self.items.dimensions))
        bound = self.settings.bound
        for start in range(0, len(groups), step):
            chunk = groups[start : start + step]
            sums = unit_rows(self._sums(chunk))
            distances = np.asarray(1.0 - sums @ centres.T, dtype=np.float64)
            columns = nearest(distances, bound)
            for offset, group in enumerate(chunk):
                column = int(columns[offset])
                if column >= 0 and self._has_sides(group):
                    row = distances[offset].copy()
                    for near in np.flatnonzero(within(row, bound)):
                        if self._barred(group, self.open[int(near)].id):
                            row[near] = np.inf
                    column = int(nearest(row[None, :], bound)[0])
                if column >= 0:
                    self._place(group, self.open[column].id)
                    found[start + offset] = self.open[column].id
        return found

    def _assign_to_nearest(self, blocks: list[list[str]]) -> list[list[str]]:
        """Step two: a block joins the nearest existing theme when it lies within the bound."""
        found = self._nearest_open(blocks)
        return [block for block, theme in zip(blocks, found, strict=True) if theme is None]

    def _request(self, loose: tuple[str, ...], groups: int | None, numbered: bool) -> EngineRequest:
        present = set(loose)
        blocks: dict[str, list[str]] = {}
        for item in loose:
            blocks.setdefault(self.index.root(item), []).append(item)
        must = tuple(
            MustLinkConstraint(self.index.linked_by(block[0]), tuple(block))
            for block in sorted(blocks.values())
            if len(block) > 1
        )
        cannot: list[CannotLinkConstraint] = []
        for rule in self.index.cannot:
            # One constraint per rule: its sides, cut down to the items in this request.
            sides = [tuple(item for item in group if item in present) for group in rule.groups]
            sides = [side for side in sides if side]
            if len(sides) > 1:
                cannot.append(CannotLinkConstraint(rule.id, tuple(sides)))
        rules = (must, tuple(cannot), self.settings.min_group_size)
        if numbered:
            # No copy: the engine reads the caller's array through the row numbers.
            places = self.items.places(loose)
            source = self.items.source
            return EngineRequest(loose, source, groups, self.settings.bound, *rules, places)
        vectors = self.items.rows(loose)
        vectors.setflags(write=False)
        return EngineRequest(loose, vectors, groups, self.settings.bound, *rules)

    def _group(self, engine: Engine, loose: tuple[str, ...], groups: int | None) -> list[str]:
        """Step three: the engine groups what is left; the layer decides what each group is."""
        numbered = getattr(engine, "takes_row_numbers", False) is True
        request = self._request(loose, groups, numbered)
        found, left_out = _checked(request, engine.group(request))
        taken = set(self.themes)
        for group, theme in zip(found, self._nearest_open(found), strict=True):
            if theme is not None:
                self.matched.setdefault(theme, []).append(group)
            elif len(group) >= self.settings.min_group_size:
                label = theme_id(group, taken)
                taken.add(label)
                self.created[label] = group
                self._place(group, label)
            else:
                left_out.extend(group)
        return left_out

    def _check_links(self) -> None:
        """Linked items of this run end in one theme, or all of them in none."""
        ends: dict[str, tuple[str, str | None]] = {}
        for item in self.items.ids:
            # The rule ids of a block are listed only when a conflict is reported.
            if item in self.kept or not self.index.has_links(item):
                continue
            end = self.placed.get(item)
            first = ends.setdefault(self.index.root(item), (item, end))
            if first[1] != end:
                behind = self.index.linked_by(item)
                reason = f"items {first[0]!r} and {item!r} did not end in the same place"
                raise RuleConflictError(behind[0], reason, behind[1:])

    def _new_state(self) -> State:
        members: dict[str, list[str]] = {}
        for item, target in sorted(self.placed.items()):
            members.setdefault(target, []).append(item)
        dimensions = self.items.dimensions if len(self.items) else 0
        themes: list[Theme] = []
        for theme in self.state.themes:
            added = members.get(theme.id, [])
            if self.full:
                # A full re-grouping rebuilds every sum from the members it ends with.
                total = np.zeros(len(theme.vector_sum))
                count = 0
            else:
                total = np.asarray(theme.vector_sum, dtype=np.float64)
                count = theme.member_count
            if added:
                total = total + self._total(added)
                count += len(added)
            held = VectorSum(total)
            themes.append(Theme(theme.id, theme.state, held, count, theme.merged_into))
        for label, group in self.created.items():
            total = self._total(group) if group else np.zeros(dimensions)
            themes.append(Theme(label, self.new_state, VectorSum(total), len(group)))
        return State(tuple(themes), {**self.kept, **self.placed}, self.state.rules)

    def _kept_apart(self) -> dict[str, dict[int, set[int]]]:
        """Per theme, the cannot-link rules with an item in it, and the sides they hold."""
        by_theme: dict[str, dict[int, set[int]]] = {}
        for number, themes in self.holds.items():
            for theme, sides in themes.items():
                by_theme.setdefault(theme, {})[number] = sides
        return by_theme

    def _merge_suggestions(self, state: State) -> tuple[MergeSuggestion, ...]:
        """The closest pairs of themes within the bound, at most MERGE_SUGGESTION_CAP.

        Distances are computed a block at a time. A pair that a cannot-link rule keeps
        apart is left out; that is checked per pair, through the sides each theme holds.
        """
        open_themes = [theme for theme in state.themes if theme.takes_items]
        if len(open_themes) < 2:
            return ()
        apart = self._kept_apart()
        ruled = np.asarray([theme.id in apart for theme in open_themes], dtype=np.bool_)
        count = len(open_themes)
        dimensions = len(open_themes[0].vector_sum)
        # Few themes: every centre is held at once. Many: a block of rows and one of columns.
        whole = count * dimensions <= BLOCK_CELLS
        # With many, the blocks are a quarter of the size: two of them are read each time.
        step = block_rows(count) if whole else max(1, int((BLOCK_CELLS // 4) ** 0.5))
        width = count if whole else min(step, max(1, BLOCK_CELLS // (4 * dimensions)))
        centres = unit_rows(_matrix(open_themes)) if whole else None
        best = np.empty((0, 3))
        for start, first in _blocks_of_pairs(count, step, width):
            if centres is not None:
                down, across = centres[start : start + step], centres
            else:
                down = unit_rows(_matrix(open_themes[start : start + step]))
                across = unit_rows(_matrix(open_themes[first : first + width]))
            distances = np.asarray(down @ across.T, dtype=np.float64)
            np.subtract(1.0, distances, out=distances)
            rows, columns = np.nonzero(within(distances, self.settings.bound))
            columns = columns + first
            upper = columns > rows + start
            rows, columns = rows[upper], columns[upper]
            found = np.column_stack((distances[rows, columns - first], rows + start, columns))
            # Only a pair with a rule on both themes can be kept apart, so only those are read.
            for at in np.flatnonzero(ruled[rows + start] & ruled[columns]):
                left, right = (
                    open_themes[int(rows[at]) + start].id,
                    open_themes[int(columns[at])].id,
                )
                if _separated(apart[left], apart[right]):
                    found[at, 0] = np.inf
            found = found[np.isfinite(found[:, 0])]
            best = _closest_first(np.vstack((best, found)), whole_ties=True)
        return tuple(
            MergeSuggestion((open_themes[int(left)].id, open_themes[int(right)].id), float(far))
            for far, left, right in _closest_first(best, whole_ties=False)
        )


def _closest_first(pairs: Matrix, *, whole_ties: bool) -> Matrix:
    """Rows of distance and two theme numbers: the closest pairs, at most the cap of them.

    Distances closer than the tolerance to the next one are one distance, and equal
    distances go in order of the two ids, so the last bits of a product, which change
    with the shape of a block, never decide the order. With `whole_ties` the pairs that
    tie with the last one kept are kept as well, for a later block may add to that tie.
    """
    if pairs.shape[0] == 0:
        return pairs
    pairs = pairs[np.lexsort((pairs[:, 2], pairs[:, 1], pairs[:, 0]))]
    steps = np.diff(pairs[:, 0]) > DISTANCE_TOLERANCE
    rank = np.concatenate((np.zeros(1, dtype=np.intp), np.cumsum(steps)))
    pairs = pairs[np.lexsort((pairs[:, 2], pairs[:, 1], rank))]
    if pairs.shape[0] <= MERGE_SUGGESTION_CAP:
        return pairs
    if whole_ties:
        return np.asarray(pairs[rank <= rank[MERGE_SUGGESTION_CAP - 1]], dtype=np.float64)
    return np.asarray(pairs[:MERGE_SUGGESTION_CAP], dtype=np.float64)


def _matrix(themes: Sequence[Theme]) -> Matrix:
    """The vector sums of the given themes, one per row."""
    return np.asarray([theme.vector_sum for theme in themes], dtype=np.float64)


def _blocks_of_pairs(count: int, step: int, width: int) -> list[tuple[int, int]]:
    """The first row and first column of every block that holds a pair above the diagonal."""
    return [
        (start, first)
        for start in range(0, count, step)
        for first in range(0, count, width)
        if first + width > start + 1
    ]


def _separated(one: dict[int, set[int]], other: dict[int, set[int]]) -> bool:
    """Whether some cannot-link rule has different sides in the two themes."""
    return any(len(one[number] | other[number]) > 1 for number in one.keys() & other.keys())


def _checked(
    request: EngineRequest, result: EngineResult
) -> tuple[list[tuple[str, ...]], list[str]]:
    """The engine's groups in canonical order, after checking them against the request."""
    known = set(request.ids)
    where: dict[str, int] = {}
    for number, group in enumerate(result.groups):
        for item in group:
            if item not in known or item in where:
                raise EngineResultError(f"the engine returned item {item!r} twice or unasked")
            where[item] = number
    for item in result.left_out:
        if item not in known or item in where:
            raise EngineResultError(f"the engine returned item {item!r} twice or unasked")
        where[item] = -1
    if len(where) != len(known):
        lost = sorted(known - set(where))
        raise EngineResultError(f"the engine did not return item {lost[0]!r}")
    for must in request.must_link:
        # Together means one group for all of them, or all of them left out.
        if len({where[item] for item in must.items}) > 1:
            reason = "the engine separated items that must be together"
            raise RuleConflictError(must.rule_ids[0], reason, must.rule_ids[1:])
    for cannot in request.cannot_link:
        side_of: dict[int, int] = {}
        for side, group in enumerate(cannot.groups):
            for item in group:
                if where[item] >= 0 and side_of.setdefault(where[item], side) != side:
                    reason = "the engine grouped items that must be apart"
                    raise RuleConflictError(cannot.rule_id, reason)
    groups = sorted(tuple(sorted(group)) for group in result.groups if group)
    return groups, list(result.left_out)
