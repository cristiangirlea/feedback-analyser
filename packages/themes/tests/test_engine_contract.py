"""What holds for every engine behind the stable layer: the same tests for all three."""

import os
from collections.abc import Callable
from importlib import import_module

import numpy as np
import pytest

from stable_themes import (
    BertopicEngine,
    BoundEngine,
    CannotLink,
    Engine,
    Items,
    KMeansEngine,
    MustLink,
    RunResult,
    State,
    add_rule,
    regroup,
    run,
)
from synthetic import AXIS, SETTINGS, cluster, gather, join

# The number of groups asked for: the plain engine needs it, the others do not use it.
GROUPS = 3


def standard() -> Engine:
    if os.environ.get("THEMES_REQUIRE_EXTRA") == "1":
        import_module("bertopic")
    else:
        pytest.importorskip("bertopic")
    return BertopicEngine()


ENGINES = [
    pytest.param(KMeansEngine, id="plain"),
    pytest.param(BoundEngine, id="own"),
    pytest.param(standard, id="standard", marks=pytest.mark.bertopic),
]


def first_items() -> Items:
    return gather(
        cluster("a", AXIS[0], 30, seed=1),
        cluster("b", AXIS[1], 30, seed=2),
        cluster("c", AXIS[2], 30, seed=3),
    )


def later_items() -> Items:
    return gather(
        cluster("a2", AXIS[0], 30, seed=4),
        cluster("b2", AXIS[1], 30, seed=5),
        cluster("d", AXIS[6], 30, seed=6),
    )


def ruled() -> State:
    state = add_rule(State(), MustLink("tie", ("a-000", "a-001", "b-000")))
    return add_rule(state, CannotLink("apart", (("c-000", "c-001"), ("c-002",))))


def check_result(state: State, items: Items, result: RunResult) -> None:
    """What the layer promises whatever the engine did."""
    result.state.validate()
    assert State.from_json(result.state.to_json()) == result.state
    new = [item for item in items.ids if item not in state.assignments]
    placed = dict(result.assigned)
    # Every item passed is assigned or unassigned, once.
    assert sorted([*placed, *result.unassigned]) == sorted(new)
    for item, theme in state.assignments.items():
        assert result.state.assignments[item] == theme
    for theme in result.new_themes:
        assert sum(1 for target in placed.values() if target == theme) >= SETTINGS.min_group_size


def check_rules(result: RunResult) -> None:
    where = result.state.assignments
    assert len({where.get(item) for item in ("a-000", "a-001", "b-000")}) == 1
    sides = [
        {where.get(item) for item in side} - {None} for side in (("c-000", "c-001"), ("c-002",))
    ]
    assert not sides[0] & sides[1]


@pytest.mark.parametrize("make", ENGINES)
def test_a_first_run_then_a_later_run(make: Callable[[], Engine]) -> None:
    engine = make()
    first = run(State(), first_items(), engine, SETTINGS, groups=GROUPS)
    check_result(State(), first_items(), first)
    # Three separate clusters of thirty: every engine finds them.
    assert len(first.new_themes) == 3
    assert first.unassigned == ()
    later = run(first.state, later_items(), engine, SETTINGS, groups=1)
    check_result(first.state, later_items(), later)
    placed = dict(later.assigned)
    # New items of an old cluster join its theme, by the layer and not by the engine.
    assert placed["a2-000"] == first.state.assignments["a-000"]
    assert placed["b2-000"] == first.state.assignments["b-000"]
    assert set(first.new_themes).isdisjoint(later.new_themes)


@pytest.mark.parametrize("make", ENGINES)
def test_rules_hold_through_a_run(make: Callable[[], Engine]) -> None:
    state = ruled()
    result = run(state, first_items(), make(), SETTINGS, groups=GROUPS + 1)
    check_result(state, first_items(), result)
    check_rules(result)


@pytest.mark.parametrize("make", ENGINES)
def test_a_full_regrouping_keeps_theme_ids_and_rules(make: Callable[[], Engine]) -> None:
    first = run(State(), first_items(), make(), SETTINGS, groups=GROUPS)
    state = add_rule(first.state, MustLink("tie", ("a-000", "a-001")))
    everything = join(first_items(), later_items())
    again = regroup(state, everything, make(), SETTINGS, groups=GROUPS + 1)
    again.state.validate()
    where = again.state.assignments
    assert where["a-000"] == where["a-001"]
    # A group that lies where a theme was keeps that theme's id.
    assert where["a-002"] == first.state.assignments["a-002"]
    assert sorted([*where, *again.unassigned]) == sorted(everything.ids)


@pytest.mark.parametrize("make", ENGINES)
def test_input_order_and_a_repeat_change_nothing(make: Callable[[], Engine]) -> None:
    made = first_items()
    order = np.random.default_rng(7).permutation(len(made))
    # The same rows both times, so only their order differs.
    given = Items(made.ids, made.vectors)
    mixed = Items([made.ids[int(n)] for n in order], made.vectors[order])
    straight = run(ruled(), given, make(), SETTINGS, groups=GROUPS + 1)
    assert run(ruled(), given, make(), SETTINGS, groups=GROUPS + 1).to_json() == straight.to_json()
    assert run(ruled(), mixed, make(), SETTINGS, groups=GROUPS + 1).to_json() == straight.to_json()
