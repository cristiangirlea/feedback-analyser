"""A person's edits. Each one is stored as rules and applied to the state at once."""

import math
from collections.abc import Sequence
from dataclasses import replace

import numpy as np

from ._index import RuleIndex
from ._numeric import Matrix, single_thread
from .errors import InputError, RuleConflictError
from .items import Items
from .rules import CannotLink, ItemsInTheme, MustLink, Rule, ThemesAreOne
from .state import State, Theme, ThemeState, possible_sum, theme_id

# How far rounding may have carried a stored sum from what its count says, as a share of
# one. A sum keeps the rounding of every member it ever held, so this cannot follow the count.
EDIT_TOLERANCE = 1e-6
# One unit of rounding in a 64-bit sum; in one large edit it can grow with the square.
ROUNDING_UNIT = 2.0**-52


def _checked(state: State) -> None:
    state.validate()
    RuleIndex(state.rules, {theme.id: theme for theme in state.themes}, state.assignments)


def _with_rules(state: State, changed: State, added: Sequence[Rule]) -> State:
    """The changed state with the new rules, or an error that names the first new rule."""
    taken = {rule.id for rule in state.rules}
    for rule in added:
        if rule.id in taken:
            raise InputError(f"rule id {rule.id!r} is already in use")
        taken.add(rule.id)
    result = replace(changed, rules=(*changed.rules, *added))
    new = {rule.id for rule in added}
    try:
        _checked(result)
    except RuleConflictError as err:
        if err.rule_id in new:
            raise
        # The state kept its rules before, so the new rule is the one that cannot be kept.
        others = [err.rule_id, *err.conflicts_with]
        named = next((rule.id for rule in added if rule.id in others), added[0].id)
        raise RuleConflictError(named, err.reason, others) from err
    return result


def _shifted(theme: Theme, added: Matrix | None, removed: Matrix | None) -> Theme:
    """The theme after members joined or left, with its sum and count kept in step."""
    total = np.asarray(theme.vector_sum, dtype=np.float64)
    count = theme.member_count
    if added is not None and len(added):
        total = total + added.sum(axis=0)
        count += len(added)
    if removed is not None and len(removed):
        total = total - removed.sum(axis=0)
        count -= len(removed)
    vector_sum = tuple(float(value) for value in total)
    length = math.hypot(*vector_sum)
    summed = theme.member_count + (len(added) if added is not None else 0)
    slack = EDIT_TOLERANCE + ROUNDING_UNIT * summed * summed
    # The count says what the sum must be; rounding within the slack is put right.
    wanted: float | None = None
    if count == 0 and length <= slack:
        wanted = 0.0
    elif count == 1 and abs(length - 1.0) <= slack:
        wanted = 1.0
    elif count > 1 and count < length <= count * (1.0 + slack):
        wanted = float(count)
    elif count < 0 or not possible_sum(vector_sum, count):
        raise InputError(
            f"the vectors given leave theme {theme.id!r} with a sum that {count} unit "
            "vectors cannot make; pass each item's own vector"
        )
    if wanted == 0.0:
        vector_sum = (0.0,) * len(vector_sum)
    elif wanted is not None:
        vector_sum = tuple(value / length * wanted for value in vector_sum)
    return replace(theme, vector_sum=vector_sum, member_count=count)


def _open_theme(state: State, label: str) -> Theme:
    theme = state.theme(label)
    if not theme.is_open:
        raise InputError(f"theme {label!r} is {theme.state.value}; it must be proposed or active")
    return theme


def _same_dimension(state: State, items: Items) -> None:
    if not isinstance(items, Items):
        raise InputError("items must be given as Items, with their vectors")
    if state.themes and len(items) and len(state.themes[0].vector_sum) != items.dimensions:
        raise InputError("the vectors and the theme centres differ in dimension")


def add_rule(state: State, rule: MustLink | CannotLink) -> State:
    """Add a must-link or cannot-link over item ids.

    The rule must already hold for the items that have a theme; an edit that has to move
    something is a merge, a split or a move.
    """
    if not isinstance(rule, MustLink | CannotLink):
        raise InputError("add_rule takes a must-link or a cannot-link")
    _checked(state)
    return _with_rules(state, state, [rule])


def remove_rule(state: State, rule_id: str) -> State:
    """Drop a rule. Nothing it did is undone: assignments and merged themes stay."""
    if all(rule.id != rule_id for rule in state.rules):
        raise InputError(f"rule {rule_id!r} is not in the state")
    return replace(state, rules=tuple(rule for rule in state.rules if rule.id != rule_id))


def merge_themes(state: State, rule_id: str, *, into: str, merged: str) -> State:
    """These two themes are one: the members of `merged` join `into`, which keeps its id.

    The rule also names every item the two themes hold now. Those items stay together: a
    later split or move that would part them is refused until the rule is removed.
    """
    _checked(state)
    target = _open_theme(state, into)
    source = state.theme(merged)
    if source.state is ThemeState.MERGED:
        raise InputError(f"theme {merged!r} is already merged")
    together = [item for item, theme in state.assignments.items() if theme in (into, merged)]
    rule = ThemesAreOne(rule_id, into, merged, tuple(together))
    with single_thread():
        total = np.asarray(target.vector_sum, dtype=np.float64) + np.asarray(
            source.vector_sum, dtype=np.float64
        )
    themes = {theme.id: theme for theme in state.themes}
    themes[into] = replace(
        target,
        vector_sum=tuple(float(value) for value in total),
        member_count=target.member_count + source.member_count,
    )
    themes[merged] = replace(
        source,
        state=ThemeState.MERGED,
        vector_sum=(0.0,) * len(source.vector_sum),
        member_count=0,
        merged_into=into,
    )
    assignments = {
        item: into if theme == merged else theme for item, theme in state.assignments.items()
    }
    changed = State(tuple(themes.values()), assignments, state.rules)
    return _with_rules(state, changed, [rule])


def move_items(state: State, rule_id: str, *, theme: str, items: Items) -> State:
    """These items belong to that theme: they move there now and stay there."""
    _checked(state)
    _open_theme(state, theme)
    _same_dimension(state, items)
    if not len(items):
        raise InputError("a move needs at least one item")
    rule = ItemsInTheme(rule_id, theme, items.ids)
    with single_thread():
        changed = _moved(state, {theme: items})
    return _with_rules(state, changed, [rule])


def split_theme(
    state: State, rule_id: str, *, theme: str, parts: Sequence[Items]
) -> tuple[State, tuple[str, ...]]:
    """Each part becomes an active theme of its own; the rest of the theme stays.

    Returns the new state and the new theme ids, in the order the parts were given. The
    split is stored as one rule per part, `<rule_id>/1` onwards, and for two or more parts
    a cannot-link `<rule_id>/apart` that keeps the parts in separate themes. The parts are
    numbered by their smallest id, so the same partition always stores the same rules.
    """
    _checked(state)
    _open_theme(state, theme)
    if not parts:
        raise InputError("a split needs at least one part")
    seen: set[str] = set()
    for part in parts:
        _same_dimension(state, part)
        if not len(part):
            raise InputError("a part of a split cannot be empty")
        for item in part.ids:
            if state.assignments.get(item) != theme:
                raise InputError(f"item {item!r} is not in theme {theme!r}")
            if item in seen:
                raise InputError(f"item {item!r} is in two parts of the split")
            seen.add(item)
    ordered = sorted(parts, key=lambda part: part.ids[0])
    taken = {existing.id for existing in state.themes}
    labels: dict[str, str] = {}
    for part in ordered:
        labels[part.ids[0]] = theme_id(part.ids, taken)
        taken.add(labels[part.ids[0]])
    rules: list[Rule] = [
        ItemsInTheme(f"{rule_id}/{number}", labels[part.ids[0]], part.ids)
        for number, part in enumerate(ordered, 1)
    ]
    if len(ordered) > 1:
        rules.append(CannotLink(f"{rule_id}/apart", tuple(part.ids for part in ordered)))
    dimensions = ordered[0].dimensions
    with single_thread():
        created = tuple(
            Theme(labels[part.ids[0]], ThemeState.ACTIVE, (0.0,) * dimensions, 0)
            for part in ordered
        )
        widened = replace(state, themes=(*state.themes, *created))
        changed = _moved(widened, {labels[part.ids[0]]: part for part in ordered})
    return _with_rules(state, changed, rules), tuple(labels[part.ids[0]] for part in parts)


def _moved(state: State, moves: dict[str, Items]) -> State:
    """The state after each batch of items joined its theme and left the one it was in."""
    themes = {theme.id: theme for theme in state.themes}
    assignments = dict(state.assignments)
    for target, items in moves.items():
        leaving: dict[str, list[str]] = {}
        joining: list[str] = []
        for item in items.ids:
            current = assignments.get(item)
            if current == target:
                continue
            if current is not None:
                leaving.setdefault(current, []).append(item)
            joining.append(item)
            assignments[item] = target
        for source, gone in sorted(leaving.items()):
            themes[source] = _shifted(themes[source], None, items.rows(gone))
        themes[target] = _shifted(themes[target], items.rows(joining), None)
    return State(tuple(themes.values()), assignments, state.rules)


def set_theme_state(state: State, theme: str, new: ThemeState) -> State:
    """Accept a proposed theme, archive a theme or bring an archived one back."""
    if not isinstance(new, ThemeState):
        raise InputError("the new state must be a ThemeState")
    current = state.theme(theme)
    if current.state is ThemeState.MERGED or new is ThemeState.MERGED:
        raise InputError("a theme is merged with merge_themes, and a merged theme stays merged")
    if new is ThemeState.PROPOSED and current.state is not ThemeState.PROPOSED:
        raise InputError("only a run proposes a theme")
    themes = tuple(replace(t, state=new) if t.id == theme else t for t in state.themes)
    return replace(state, themes=themes)
