"""The stable layer: assignment within the bound, matching by centre, and what never moves."""

from collections import deque
from collections.abc import Iterator
from typing import Any

import numpy as np
import pytest

from scenario import first_items, later_items, play
from stable_themes import (
    MERGE_SUGGESTION_CAP,
    EngineRequest,
    EngineResult,
    EngineResultError,
    InputError,
    Items,
    KMeansEngine,
    RunResult,
    Settings,
    State,
    Theme,
    ThemeState,
    regroup,
    run,
)
from synthetic import AXIS, SETTINGS, cluster, direction, gather, join, spot


@pytest.fixture(scope="module")
def first() -> RunResult:
    return run(State(), first_items(), KMeansEngine(), SETTINGS, groups=4)


class Scripted:
    """An engine that returns what the test wrote down, and keeps what it was asked."""

    def __init__(self, groups: list[list[str]], left_out: list[str] | None = None) -> None:
        self._groups = tuple(tuple(group) for group in groups)
        self._left_out = tuple(left_out or ())
        self.requests: list[EngineRequest] = []

    def group(self, request: EngineRequest) -> EngineResult:
        self.requests.append(request)
        return EngineResult(self._groups, self._left_out)


class NeverCalled:
    def group(self, request: EngineRequest) -> EngineResult:
        raise AssertionError("the engine was called with nothing to group")


def around(axis: int) -> Items:
    """Two items, each outside the bound of AXIS[0], whose centre is AXIS[0]."""
    return Items(
        [f"left-{axis}", f"right-{axis}"],
        [direction((0, 1.0), (axis, 0.7)), direction((0, 1.0), (axis, -0.7))],
    )


def test_an_item_within_the_bound_joins_the_nearest_theme(first: RunResult) -> None:
    theme_a = first.state.assignments["a-000"]
    result = run(first.state, spot("x", AXIS[0]), NeverCalled(), SETTINGS)
    assert result.assigned == (("x", theme_a),)
    assert result.state.theme(theme_a).member_count == 13
    assert result.new_themes == ()


def test_an_item_outside_every_bound_stays_unassigned(first: RunResult) -> None:
    result = run(first.state, spot("x", AXIS[9]), Scripted([], ["x"]), SETTINGS)
    assert result.assigned == ()
    assert result.unassigned == ("x",)
    assert result.state == first.state


def test_a_group_is_matched_to_an_existing_theme_by_its_centre(first: RunResult) -> None:
    theme_a = first.state.assignments["a-000"]
    items = around(4)
    engine = Scripted([list(items.ids)])
    result = run(first.state, items, engine, SETTINGS)
    # Neither item lies within the bound alone, so both reached the engine.
    assert engine.requests[0].ids == items.ids
    assert result.assigned == (("left-4", theme_a), ("right-4", theme_a))
    assert result.new_themes == ()


def test_two_groups_matched_to_one_theme_are_a_split_suggestion(first: RunResult) -> None:
    theme_a = first.state.assignments["a-000"]
    items = join(around(4), around(6))
    engine = Scripted([["left-4", "right-4"], ["left-6", "right-6"]])
    result = run(first.state, items, engine, SETTINGS)
    (suggestion,) = result.split_suggestions
    assert suggestion.theme == theme_a
    assert suggestion.parts == (("left-4", "right-4"), ("left-6", "right-6"))
    # A suggestion is only that: the theme is whole and holds all four.
    assert {theme for _, theme in result.assigned} == {theme_a}


def test_a_group_below_the_minimum_size_is_not_a_theme(first: RunResult) -> None:
    result = run(first.state, spot("x", AXIS[9]), Scripted([["x"]]), SETTINGS)
    assert result.unassigned == ("x",)
    alone = run(first.state, spot("x", AXIS[9]), Scripted([["x"]]), Settings(0.15, 1))
    assert len(alone.new_themes) == 1


def test_old_assignments_never_move_in_a_scheduled_run(first: RunResult) -> None:
    # The old items come again with other vectors and an engine that would regroup them.
    ids = list(first_items().ids)
    elsewhere = Items(ids, np.tile(AXIS[9], (len(ids), 1)))
    result = run(first.state, elsewhere, Scripted([ids]), SETTINGS)
    assert result.assigned == ()
    assert result.state == first.state


def test_theme_ids_survive_and_new_themes_are_proposed(first: RunResult) -> None:
    result = run(first.state, later_items(1), KMeansEngine(), SETTINGS, groups=1)
    old = {theme.id for theme in first.state.themes}
    assert old <= {theme.id for theme in result.state.themes}
    (new,) = result.new_themes
    assert new not in old
    assert result.state.theme(new).state is ThemeState.PROPOSED
    assert all(result.state.theme(name).state is ThemeState.ACTIVE for name in old)


def test_an_empty_run_changes_nothing(first: RunResult) -> None:
    result = run(first.state, Items([], []), NeverCalled(), SETTINGS)
    assert result.state == first.state
    assert result.assigned == ()
    assert result.unassigned == ()


def test_a_failed_run_returns_nothing_and_leaves_the_state(first: RunResult) -> None:
    before = first.state.to_json()
    for broken in (
        Scripted([["x", "x"]]),
        Scripted([["x"], ["other"]]),
        Scripted([], []),
    ):
        with pytest.raises(EngineResultError):
            run(first.state, spot("x", AXIS[9]), broken, SETTINGS)
    assert first.state.to_json() == before


def test_input_is_checked(first: RunResult) -> None:
    with pytest.raises(InputError, match="unit vector"):
        Items(["x"], [[3.0, 4.0]])
    with pytest.raises(InputError, match="unique"):
        Items(["x", "x"], [[1.0, 0.0], [1.0, 0.0]])
    with pytest.raises(InputError, match="one row per id"):
        Items(["x"], [1.0, 0.0])
    with pytest.raises(InputError, match="finite"):
        Items(["x"], [[float("nan"), 0.0]])
    with pytest.raises(InputError, match="dimension"):
        run(first.state, Items(["x"], [[1.0, 0.0]]), NeverCalled(), SETTINGS)
    with pytest.raises(InputError):
        Settings(bound=0.0)


@pytest.mark.parametrize(
    "settings",
    [
        {"bound": float("nan")},
        {"bound": float("inf")},
        {"bound": True},
        {"bound": "0.15"},
        {"bound": 2.0},
        {"bound": 0.15, "min_group_size": float("nan")},
        {"bound": 0.15, "min_group_size": 2.0},
        {"bound": 0.15, "min_group_size": True},
        {"bound": 0.15, "min_group_size": 0},
    ],
)
def test_settings_are_checked_by_type_and_range(settings: dict[str, Any]) -> None:
    with pytest.raises(InputError):
        Settings(**settings)


def test_a_whole_number_bound_is_stored_as_a_float() -> None:
    assert Settings(bound=1).bound == 1.0
    assert type(Settings(bound=1).bound) is float


@pytest.mark.parametrize(
    "vectors",
    [
        [[10**400]],
        [["1.0"]],
        [[True]],
        [[True, 0]],
        [[1.0, False]],
        [[None]],
        [[1.0], [1.0]],
        [[float("inf")]],
        "x",
    ],
)
def test_vectors_that_are_not_numbers_raise_the_typed_error(vectors: Any) -> None:
    with pytest.raises(InputError):
        Items(["x"], vectors)


def test_the_arguments_of_a_run_are_checked_before_any_work(first: RunResult) -> None:
    items = spot("x", AXIS[0])
    wrong: Any = first.state.to_json()
    with pytest.raises(InputError):
        run(wrong, items, NeverCalled(), SETTINGS)
    wrong = items.ids
    with pytest.raises(InputError):
        run(first.state, wrong, NeverCalled(), SETTINGS)
    wrong = 0.15
    with pytest.raises(InputError):
        run(first.state, items, NeverCalled(), wrong)
    # x would join a theme without the engine; the number of groups is refused all the same.
    wrong = 1.5
    with pytest.raises(InputError):
        run(first.state, items, NeverCalled(), SETTINGS, groups=wrong)
    with pytest.raises(InputError):
        regroup(first.state, first_items(), NeverCalled(), SETTINGS, groups=0)


def test_merge_suggestions_are_the_closest_pairs_up_to_the_cap() -> None:
    # Sixty themes on one point: 1,770 pairs lie within the bound, more than the cap.
    themes = tuple(
        Theme(f"t{number:02d}", ThemeState.ACTIVE, tuple(map(float, AXIS[0])), 1)
        for number in range(60)
    )
    far = Theme("far", ThemeState.ACTIVE, tuple(map(float, direction((0, 1.0), (1, 0.3)))), 1)
    assignments = {f"i{number:02d}": f"t{number:02d}" for number in range(60)} | {"f": "far"}
    result = run(State((*themes, far), assignments), Items([], []), NeverCalled(), SETTINGS)
    assert len(result.merge_suggestions) == MERGE_SUGGESTION_CAP
    # The pairs at distance zero come before any pair with the farther theme.
    assert all("far" not in suggestion.themes for suggestion in result.merge_suggestions)
    assert result.merge_suggestions[0].themes == ("t00", "t01")
    assert result.merge_suggestions[1].themes == ("t00", "t02")


def test_vectors_stored_as_32_bit_floats_are_accepted() -> None:
    names, points = cluster("s", AXIS[0], 6, seed=1)
    items = Items(names, points.astype(np.float32))
    assert items.vectors.dtype == np.float64
    assert np.allclose(np.linalg.norm(items.vectors, axis=1), 1.0, atol=1e-12)


def test_a_full_regrouping_is_a_separate_call_and_keeps_the_ids(first: RunResult) -> None:
    result = regroup(first.state, first_items(), KMeansEngine(), SETTINGS, groups=4)
    assert result.new_themes == ()
    assert result.state.assignments == first.state.assignments
    assert [theme.id for theme in result.state.themes] == [t.id for t in first.state.themes]


def test_a_full_regrouping_may_move_old_items(first: RunResult) -> None:
    result = regroup(first.state, first_items(), KMeansEngine(), SETTINGS, groups=5)
    # Five groups cut the theme with two halves in two; one half keeps the id by its centre.
    assert len(result.new_themes) + len(result.split_suggestions) >= 1
    assert len(result.assigned) == len(first.state.assignments)


def test_a_full_regrouping_needs_every_assigned_item(first: RunResult) -> None:
    some = gather(cluster("a", AXIS[0], 12, seed=1))
    with pytest.raises(InputError, match="every assigned item"):
        regroup(first.state, some, KMeansEngine(), SETTINGS, groups=4)


def test_a_full_regrouping_obeys_the_rules() -> None:
    history = play()
    state = history.later[-1].state
    everything = join(first_items(), later_items(1), later_items(2), later_items(3))
    result = regroup(state, everything, KMeansEngine(), SETTINGS, groups=7)
    after = result.state
    assert after.rules == state.rules
    for number in range(8):
        assert after.assignments[f"c1-{number:03d}"] == history.part_one
        assert after.assignments[f"c2-{number:03d}"] == history.part_two
    assert after.assignments[history.moved] == history.part_one
    merged = after.theme(history.theme_near)
    assert merged.state is ThemeState.MERGED
    assert merged.member_count == 0
    assert history.theme_near not in after.assignments.values()
    after.validate()


class Lazy:
    """A row that is no list: read through its length, its indices or a generator."""

    def __init__(self, values: list[object]) -> None:
        self._values = values

    def __len__(self) -> int:
        return len(self._values)

    def __getitem__(self, position: int) -> object:
        return self._values[position]

    def __iter__(self) -> Iterator[object]:
        yield from self._values


def test_a_boolean_is_refused_in_a_row_of_any_kind() -> None:
    rows: list[Any] = [
        deque([True, 0]),
        deque([1.0, np.False_]),
        Lazy([True, 0]),
        Lazy([0, True]),
        np.asarray([True, False]),
    ]
    for row in rows:
        with pytest.raises(InputError, match="numbers"):
            Items(["x"], [row])
    # The same containers holding numbers are read as before.
    assert Items(["x"], [deque([1.0, 0.0])]).vectors.tolist() == [[1.0, 0.0]]
    lazy: Any = [Lazy([0, 1])]
    assert Items(["x"], lazy).vectors.tolist() == [[0.0, 1.0]]
