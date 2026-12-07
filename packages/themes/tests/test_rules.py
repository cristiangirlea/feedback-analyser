"""Rules are checked when added and at every run; one that cannot be kept is named."""

import pytest

from scenario import first_items
from stable_themes import (
    CannotLink,
    EngineRequest,
    EngineResult,
    InputError,
    Items,
    ItemsInTheme,
    KMeansEngine,
    MustLink,
    RuleConflictError,
    RunResult,
    Settings,
    State,
    StateFormatError,
    Theme,
    ThemesAreOne,
    ThemeState,
    add_rule,
    move_items,
    run,
)
from synthetic import AXIS, SETTINGS, join, pick, spot


@pytest.fixture(scope="module")
def first() -> RunResult:
    return run(State(), first_items(), KMeansEngine(), SETTINGS, groups=4)


class OneGroup:
    """An engine that puts everything in one group, whatever the constraints say."""

    def group(self, request: EngineRequest) -> EngineResult:
        return EngineResult((request.ids,))


class Halves:
    """An engine that cuts the ids in two, whatever the constraints say."""

    def group(self, request: EngineRequest) -> EngineResult:
        middle = len(request.ids) // 2
        return EngineResult((request.ids[:middle], request.ids[middle:]))


def test_a_rule_that_already_holds_is_added(first: RunResult) -> None:
    state = add_rule(first.state, MustLink("together", ("a-000", "a-001")))
    state = add_rule(state, CannotLink("apart", (("a-000",), ("r-000",))))
    assert [rule.id for rule in state.rules] == ["apart", "together"]


def test_a_must_link_across_two_themes_is_refused_and_named(first: RunResult) -> None:
    with pytest.raises(RuleConflictError) as caught:
        add_rule(first.state, MustLink("together", ("a-000", "r-000")))
    assert caught.value.rule_id == "together"
    assert "'together'" in str(caught.value)


def test_a_cannot_link_inside_one_theme_is_refused_and_named(first: RunResult) -> None:
    with pytest.raises(RuleConflictError) as caught:
        add_rule(first.state, CannotLink("apart", (("a-000",), ("a-001",))))
    assert caught.value.rule_id == "apart"


def test_a_contradiction_names_the_new_rule_and_the_ones_in_its_way() -> None:
    state = add_rule(State(), MustLink("link-1", ("x", "y")))
    state = add_rule(state, MustLink("link-2", ("y", "z")))
    with pytest.raises(RuleConflictError) as caught:
        add_rule(state, CannotLink("apart", (("x",), ("z",))))
    assert caught.value.rule_id == "apart"
    assert caught.value.conflicts_with == ("link-1", "link-2")


def test_a_must_link_over_items_another_rule_separates_is_refused() -> None:
    state = add_rule(State(), CannotLink("apart", (("x",), ("z",))))
    with pytest.raises(RuleConflictError) as caught:
        add_rule(state, MustLink("together", ("x", "z")))
    assert caught.value.rule_id == "together"
    assert caught.value.conflicts_with == ("apart",)


def test_a_rule_against_a_move_is_refused(first: RunResult) -> None:
    theme_r = first.state.assignments["r-000"]
    state = move_items(first.state, "move-1", theme=theme_r, items=spot("far", AXIS[9]))
    assert state.assignments["far"] == theme_r
    with pytest.raises(RuleConflictError) as caught:
        add_rule(state, MustLink("together", ("far", "a-000")))
    assert caught.value.rule_id == "together"
    assert caught.value.conflicts_with == ("move-1",)
    with pytest.raises(RuleConflictError) as caught:
        move_items(
            state, "move-2", theme=first.state.assignments["a-000"], items=spot("far", AXIS[9])
        )
    assert caught.value.rule_id == "move-2"
    assert caught.value.conflicts_with == ("move-1",)


def test_rules_are_checked_for_shape() -> None:
    with pytest.raises(InputError):
        MustLink("one", ("x",))
    with pytest.raises(InputError):
        CannotLink("one", (("x",),))
    with pytest.raises(InputError):
        ThemesAreOne("one", "t", "t")
    with pytest.raises(RuleConflictError) as caught:
        CannotLink("both-sides", (("x", "y"), ("y",)))
    assert caught.value.rule_id == "both-sides"
    state = add_rule(State(), MustLink("one", ("x", "y")))
    with pytest.raises(InputError, match="already in use"):
        add_rule(state, MustLink("one", ("p", "q")))


def test_a_run_that_cannot_keep_a_rule_fails_and_names_it(first: RunResult) -> None:
    rules = (MustLink("together", ("x", "y")), CannotLink("apart", (("x",), ("y",))))
    state = State(first.state.themes, first.state.assignments, rules)
    with pytest.raises(RuleConflictError) as caught:
        run(state, spot("new", AXIS[9]), KMeansEngine(), SETTINGS, groups=1)
    assert caught.value.rule_id == "apart"
    assert caught.value.conflicts_with == ("together",)


def test_a_run_fails_when_the_state_breaks_a_rule(first: RunResult) -> None:
    theme_r = first.state.assignments["r-000"]
    for rule in (
        ItemsInTheme("pin", theme_r, ("a-000",)),
        ThemesAreOne("one", theme_r, first.state.assignments["a-000"]),
    ):
        state = State(first.state.themes, first.state.assignments, (rule,))
        with pytest.raises(RuleConflictError) as caught:
            run(state, spot("new", AXIS[9]), KMeansEngine(), SETTINGS, groups=1)
        assert caught.value.rule_id == rule.id


def test_a_rule_that_names_a_missing_theme_fails_the_run_and_is_named(first: RunResult) -> None:
    rule = ItemsInTheme("lost", "no-such-theme", ("a-000",))
    state = State(first.state.themes, first.state.assignments, (rule,))
    with pytest.raises(StateFormatError, match="rule 'lost'"):
        run(state, spot("new", AXIS[9]), KMeansEngine(), SETTINGS, groups=1)


class LeavesOut:
    """An engine that puts nothing in a group, as an engine does with too few items."""

    def group(self, request: EngineRequest) -> EngineResult:
        return EngineResult((), request.ids)


def test_linked_items_an_engine_leaves_out_stay_together_unassigned(first: RunResult) -> None:
    state = add_rule(first.state, MustLink("together", ("x", "y")))
    items = join(spot("x", AXIS[9]), spot("y", AXIS[10]))
    result = run(state, items, LeavesOut(), SETTINGS)
    # The link holds: both of its items are in the same place, which is no theme.
    assert result.assigned == ()
    assert result.unassigned == ("x", "y")
    assert result.state.rules == state.rules


def test_a_linked_group_below_the_minimum_size_stays_together_unassigned(
    first: RunResult,
) -> None:
    state = add_rule(first.state, MustLink("together", ("x", "y")))
    items = join(spot("x", AXIS[9]), spot("y", AXIS[10]))
    result = run(state, items, OneGroup(), Settings(bound=0.15, min_group_size=3))
    assert result.assigned == ()
    assert result.unassigned == ("x", "y")
    # Passed again with company, the two are placed, and placed together.
    more = join(items, spot("z", AXIS[9]))
    again = run(result.state, more, OneGroup(), Settings(bound=0.15, min_group_size=3))
    placed = dict(again.assigned)
    assert placed["x"] == placed["y"] == placed["z"]


class OneAndRest:
    """An engine that groups the first id alone and leaves the rest out."""

    def group(self, request: EngineRequest) -> EngineResult:
        return EngineResult((request.ids[:1],), request.ids[1:])


def test_a_link_split_between_a_theme_and_no_theme_fails_the_run(first: RunResult) -> None:
    state = add_rule(first.state, MustLink("together", ("x", "y")))
    items = join(spot("x", AXIS[9]), spot("y", AXIS[10]))
    with pytest.raises(RuleConflictError) as caught:
        run(state, items, OneAndRest(), Settings(bound=0.15, min_group_size=1))
    assert caught.value.rule_id == "together"


def test_the_plain_engine_fails_when_too_few_groups_can_keep_a_rule(first: RunResult) -> None:
    rule = CannotLink("three-apart", (("x",), ("y",), ("z",)))
    state = add_rule(first.state, rule)
    items = join(spot("x", AXIS[9]), spot("y", AXIS[10]), spot("z", AXIS[11]))
    before = state.to_json()
    with pytest.raises(RuleConflictError) as caught:
        run(state, items, KMeansEngine(), SETTINGS, groups=2)
    assert caught.value.rule_id == "three-apart"
    # No partial result: the state the caller holds is as it was.
    assert state.to_json() == before


def test_an_engine_that_breaks_a_cannot_link_fails_the_run(first: RunResult) -> None:
    state = add_rule(first.state, CannotLink("apart", (("x",), ("y",))))
    items = join(spot("x", AXIS[9]), spot("y", AXIS[10]))
    with pytest.raises(RuleConflictError) as caught:
        run(state, items, OneGroup(), SETTINGS)
    assert caught.value.rule_id == "apart"


def test_an_engine_that_breaks_a_must_link_fails_the_run(first: RunResult) -> None:
    state = add_rule(first.state, MustLink("together", ("x", "y")))
    items = join(spot("x", AXIS[9]), spot("y", AXIS[10]))
    with pytest.raises(RuleConflictError) as caught:
        run(state, items, Halves(), SETTINGS)
    assert caught.value.rule_id == "together"


def test_a_cannot_link_keeps_new_items_out_of_one_theme(first: RunResult) -> None:
    theme_r = first.state.assignments["r-000"]
    state = add_rule(first.state, CannotLink("apart", (("x",), ("y",))))
    items = Items(["x", "y"], [AXIS[5], AXIS[5]])
    result = run(state, items, KMeansEngine(), SETTINGS, groups=1)
    # Both lie on the theme's centre; the first by id takes it and the other gives way.
    assert result.assigned == (("x", theme_r),)
    assert result.unassigned == ("y",)


def test_a_cannot_link_with_an_old_item_closes_its_theme(first: RunResult) -> None:
    state = add_rule(first.state, CannotLink("apart", (("r-000",), ("x",))))
    result = run(state, spot("x", AXIS[5]), KMeansEngine(), SETTINGS, groups=1)
    # The only theme within the bound is closed to x, at assignment and at matching.
    assert result.assigned == ()
    assert result.unassigned == ("x",)


def test_a_must_link_with_an_old_item_draws_new_items_to_its_theme(first: RunResult) -> None:
    theme_a = first.state.assignments["a-000"]
    state = add_rule(first.state, MustLink("together", ("a-000", "far")))
    result = run(state, spot("far", AXIS[9]), KMeansEngine(), SETTINGS, groups=1)
    assert result.assigned == (("far", theme_a),)


def test_must_linked_new_items_are_placed_as_one(first: RunResult) -> None:
    state = add_rule(first.state, MustLink("together", ("x", "y")))
    items = join(spot("x", AXIS[0]), spot("y", AXIS[9]))
    result = run(state, items, KMeansEngine(), SETTINGS, groups=2)
    placed = dict(result.assigned)
    # Alone, x would join the theme at its centre; tied to y it lies outside every bound.
    assert placed["x"] == placed["y"]
    assert placed["x"] in result.new_themes


def test_rules_hold_for_items_in_a_later_run(first: RunResult) -> None:
    state = add_rule(first.state, MustLink("together", ("x", "y")))
    one = run(state, spot("x", AXIS[0]), KMeansEngine(), SETTINGS, groups=1)
    theme = dict(one.assigned)["x"]
    two = run(one.state, spot("y", AXIS[9]), KMeansEngine(), SETTINGS, groups=1)
    assert two.assigned == (("y", theme),)
    assert pick(first_items(), ["a-000"]).ids == ("a-000",)


def test_placement_is_greedy_and_does_not_step_back() -> None:
    east, north = (1.0, 0.0), (0.0, 1.0)
    rules = (
        CannotLink("x-y", (("x",), ("y",))),
        CannotLink("y-old2", (("y",), ("old2",))),
        CannotLink("y-z", (("y",), ("z",))),
    )
    themes = (Theme("t1", ThemeState.ACTIVE, east, 1), Theme("t2", ThemeState.ACTIVE, east, 1))
    state = State(themes, {"old1": "t1", "old2": "t2"}, rules)
    before = state.to_json()
    # x takes t1, the first of two equal themes. That shuts y out of both, so y is left to
    # share the one group with z, which a rule forbids.
    with pytest.raises(RuleConflictError) as caught:
        run(state, Items(["x", "y", "z"], [east, east, north]), KMeansEngine(), SETTINGS, groups=1)
    assert caught.value.rule_id == "y-z"
    assert state.to_json() == before
    # Another placement keeps every rule: x in t2, y in t1 and z alone.
    doubled = (2.0, 0.0)
    other = State(
        (Theme("t1", ThemeState.ACTIVE, doubled, 2), Theme("t2", ThemeState.ACTIVE, doubled, 2)),
        {"old1": "t1", "old2": "t2", "x": "t2", "y": "t1"},
        rules,
    )
    alone = run(other, Items(["z"], [north]), KMeansEngine(), Settings(0.15, 1), groups=1)
    assert len(alone.new_themes) == 1
