"""A person's merge, split and move hold through later runs with new data."""

import math

import pytest

from scenario import History, first_items, later_items, play
from stable_themes import (
    EngineRequest,
    EngineResult,
    InputError,
    Items,
    ItemsInTheme,
    KMeansEngine,
    MustLink,
    RuleConflictError,
    Settings,
    State,
    Theme,
    ThemeState,
    add_rule,
    merge_themes,
    move_items,
    regroup,
    remove_rule,
    run,
    set_theme_state,
    split_theme,
)
from synthetic import AXIS, SETTINGS, cluster, gather, pick, spot

STEPS = [1, 2, 3]


@pytest.fixture(scope="module")
def history() -> History:
    return play()


def test_the_first_run_finds_the_four_groups(history: History) -> None:
    first = history.first
    assert len(first.new_themes) == 4
    assert len({history.theme_a, history.theme_near, history.theme_c, history.theme_r}) == 4
    assert first.state.assignments["c2-000"] == history.theme_c
    assert all(theme.state is ThemeState.ACTIVE for theme in first.state.themes)
    assert first.unassigned == ()


def test_the_first_run_suggests_the_merge_and_applies_nothing(history: History) -> None:
    pairs = [suggestion.themes for suggestion in history.first.merge_suggestions]
    assert pairs == [tuple(sorted((history.theme_a, history.theme_near)))]
    assert history.first.state.theme(history.theme_near).state is ThemeState.ACTIVE


@pytest.mark.parametrize("step", STEPS)
def test_each_later_run_places_its_own_new_data(history: History, step: int) -> None:
    result = history.later[step - 1]
    placed = dict(result.assigned)
    # Every item of this batch, and only this batch, was placed by this run.
    assert len(placed) == 37
    assert tuple(sorted(placed)) == later_items(step).ids
    assert len(result.new_themes) == 1
    assert result.unassigned == ()


@pytest.mark.parametrize("step", STEPS)
def test_the_merge_holds_in_every_batch(history: History, step: int) -> None:
    result = history.later[step - 1]
    placed = dict(result.assigned)
    merged = result.state.theme(history.theme_near)
    assert merged.state is ThemeState.MERGED
    assert merged.merged_into == history.theme_a
    assert merged.member_count == 0
    assert history.theme_near not in result.state.assignments.values()
    # This batch's items like either merged theme join the theme that was kept.
    for number in range(5):
        assert placed[f"a{step}-{number:03d}"] == history.theme_a
        assert placed[f"n{step}-{number:03d}"] == history.theme_a
    # Far from every theme, and placed only because a rule ties it to a merged item.
    assert placed[f"kin-merge-{step}"] == history.theme_a


@pytest.mark.parametrize("step", STEPS)
def test_the_split_holds_in_every_batch(history: History, step: int) -> None:
    result = history.later[step - 1]
    placed = dict(result.assigned)
    assert history.part_one != history.part_two
    for number in range(8):
        assert result.state.assignments[f"c1-{number:03d}"] == history.part_one
        assert result.state.assignments[f"c2-{number:03d}"] == history.part_two
    assert result.state.theme(history.theme_c).member_count == 0
    # This batch's items like each half join that half; the emptied theme takes nothing.
    for number in range(5):
        assert placed[f"c1x{step}-{number:03d}"] == history.part_one
        assert placed[f"c2x{step}-{number:03d}"] == history.part_two
    # It lies on the first part; its rule ties it to an item of the second.
    assert placed[f"kin-split-{step}"] == history.part_two


@pytest.mark.parametrize("step", STEPS)
def test_the_move_holds_in_every_batch(history: History, step: int) -> None:
    result = history.later[step - 1]
    placed = dict(result.assigned)
    assert result.state.assignments[history.moved] == history.part_one
    assert result.state.assignments["r-001"] == history.theme_r
    for number in range(5):
        assert placed[f"r{step}-{number:03d}"] == history.theme_r
    # It lies on the theme the moved item left; its rule ties it to the moved item.
    assert placed[f"kin-move-{step}"] == history.part_one


def test_the_history_would_differ_if_later_runs_ignored_the_rules(history: History) -> None:
    # The same batches with the rules withheld: the checks above could not pass.
    ignoring = play(obey_rules=False)
    for step in STEPS:
        placed = dict(ignoring.later[step - 1].assigned)
        assert placed.get(f"kin-merge-{step}") != history.theme_a
        assert placed[f"kin-split-{step}"] == history.part_one
        assert placed[f"kin-move-{step}"] == history.theme_r


def test_the_rules_are_carried_unchanged(history: History) -> None:
    ids = [rule.id for rule in history.edited.rules]
    kin = [f"kin-{edit}-{step}" for edit in ("merge", "move", "split") for step in STEPS]
    assert ids == [*kin, "merge-1", "move-1", "split-1/1", "split-1/2", "split-1/apart"]
    for result in history.later:
        assert result.state.rules == history.edited.rules


def test_old_assignments_never_move_and_ids_survive(history: History) -> None:
    before = history.edited
    for result in history.later:
        after = result.state
        for item, theme in before.assignments.items():
            assert after.assignments[item] == theme
        assert {theme.id for theme in before.themes} <= {theme.id for theme in after.themes}
        before = after


def test_later_themes_are_proposed(history: History) -> None:
    for result in history.later:
        (label,) = result.new_themes
        assert result.state.theme(label).state is ThemeState.PROPOSED


def test_the_split_parts_are_never_suggested_as_a_merge(history: History) -> None:
    parts = tuple(sorted((history.part_one, history.part_two)))
    for result in history.later:
        assert parts not in [suggestion.themes for suggestion in result.merge_suggestions]


def test_an_edit_keeps_the_counts_and_sums_in_step(history: History) -> None:
    edited = history.edited
    edited.validate()
    assert edited.theme(history.theme_a).member_count == 24
    assert edited.theme(history.part_one).member_count == 9
    assert edited.theme(history.theme_r).member_count == 11
    assert edited.theme(history.part_one).state is ThemeState.ACTIVE
    # The stored sum is the sum of the members' vectors, so the centre is their mean.
    items = first_items()
    members = [item for item, theme in edited.assignments.items() if theme == history.part_one]
    expected = items.rows(members).sum(axis=0)
    assert edited.theme(history.part_one).vector_sum == pytest.approx(tuple(expected), abs=1e-12)
    assert edited.theme(history.part_one).centre == pytest.approx(tuple(expected / 9), abs=1e-12)


def test_an_edit_does_not_change_the_state_it_was_given(history: History) -> None:
    before = history.first.state.to_json()
    merge_themes(history.first.state, "m", into=history.theme_a, merged=history.theme_near)
    assert history.first.state.to_json() == before


def test_edits_refuse_what_they_cannot_do(history: History) -> None:
    state = history.edited
    items = first_items()
    with pytest.raises(InputError, match="already in use"):
        merge_themes(state, "merge-1", into=history.theme_a, merged=history.theme_r)
    with pytest.raises(InputError, match="already merged"):
        merge_themes(state, "m", into=history.theme_a, merged=history.theme_near)
    with pytest.raises(InputError, match="merged"):
        move_items(state, "m", theme=history.theme_near, items=pick(items, ["r-001"]))
    with pytest.raises(InputError, match="is not in theme"):
        split_theme(state, "s", theme=history.theme_r, parts=[pick(items, ["a-000"])])
    with pytest.raises(InputError, match="not in the state"):
        remove_rule(state, "nothing")


def test_merging_the_parts_of_a_split_is_refused_until_the_split_is_removed(
    history: History,
) -> None:
    with pytest.raises(RuleConflictError) as caught:
        merge_themes(history.edited, "merge-2", into=history.part_one, merged=history.part_two)
    assert caught.value.rule_id == "merge-2"
    assert "split-1/apart" in caught.value.conflicts_with
    state = remove_rule(history.edited, "split-1/apart")
    merged = merge_themes(state, "merge-2", into=history.part_one, merged=history.part_two)
    assert merged.assignments["c2-000"] == history.part_one


def test_a_merge_names_the_items_it_joined(history: History) -> None:
    merge = next(rule for rule in history.edited.rules if rule.id == "merge-1")
    members = [item for item in first_items().ids if item.startswith(("a-", "n-"))]
    assert getattr(merge, "items", None) == tuple(sorted(members))


def test_a_split_that_would_undo_a_merge_is_refused_and_names_the_merge(
    history: History,
) -> None:
    items = first_items()
    near = [item for item in items.ids if item.startswith("n-")]
    with pytest.raises(RuleConflictError) as caught:
        split_theme(history.edited, "split-2", theme=history.theme_a, parts=[pick(items, near)])
    assert "merge-1" in caught.value.conflicts_with
    assert "'merge-1'" in str(caught.value)
    # Once the merge rule is removed the same split goes through.
    freed = remove_rule(history.edited, "merge-1")
    for step in STEPS:
        freed = remove_rule(freed, f"kin-merge-{step}")
    state, (label,) = split_theme(
        freed, "split-2", theme=history.theme_a, parts=[pick(items, near)]
    )
    assert state.assignments["n-000"] == label
    assert state.assignments["a-000"] == history.theme_a


def test_a_move_that_would_undo_a_merge_is_refused_and_names_the_merge(
    history: History,
) -> None:
    with pytest.raises(RuleConflictError) as caught:
        move_items(
            history.edited,
            "move-2",
            theme=history.theme_r,
            items=pick(first_items(), ["n-000"]),
        )
    assert caught.value.rule_id == "move-2"
    assert "merge-1" in caught.value.conflicts_with


def test_a_merge_still_holds_after_a_full_regrouping_would_part_it() -> None:
    # Two far clusters merged by a person: no engine would put them in one group.
    items = gather(cluster("p", AXIS[0], 6, seed=1), cluster("q", AXIS[9], 6, seed=2))
    first = run(State(), items, KMeansEngine(), SETTINGS, groups=2)
    one, two = first.state.assignments["p-000"], first.state.assignments["q-000"]
    merged = merge_themes(first.state, "merge-1", into=one, merged=two)
    again = regroup(merged, items, KMeansEngine(), SETTINGS, groups=2)
    assert len(set(again.state.assignments.values())) == 1


def test_a_vector_that_leaves_an_impossible_centre_is_refused() -> None:
    # Two members at the same point; moving one out while claiming it pointed the other way.
    state = State(
        themes=(
            Theme("A", ThemeState.ACTIVE, (2.0, 0.0), 2),
            Theme("B", ThemeState.ACTIVE, (0.0, 1.0), 1),
        ),
        assignments={"a": "A", "b": "A", "c": "B"},
    )
    with pytest.raises(InputError, match="cannot make"):
        move_items(state, "move-1", theme="B", items=Items(["a"], [[-1.0, 0.0]]))
    moved = move_items(state, "move-1", theme="B", items=Items(["a"], [[1.0, 0.0]]))
    assert moved.theme("A").vector_sum == (1.0, 0.0)
    assert moved.theme("B").vector_sum == (1.0, 1.0)
    with pytest.raises(InputError, match="cannot make"):
        split_theme(state, "split-1", theme="A", parts=[Items(["a"], [[0.0, 1.0]])])


def test_a_theme_emptied_by_an_edit_has_no_leftover_sum() -> None:
    names, points = cluster("e", AXIS[1], 3, seed=9)
    items = gather((names, points))
    total = tuple(float(value) for value in items.vectors.sum(axis=0))
    state = State(
        themes=(
            Theme("A", ThemeState.ACTIVE, total, 3),
            Theme("B", ThemeState.ACTIVE, tuple(float(v) for v in AXIS[2]), 1),
        ),
        assignments={**dict.fromkeys(names, "A"), "other": "B"},
    )
    emptied = move_items(state, "move-1", theme="B", items=items)
    assert emptied.theme("A").member_count == 0
    assert emptied.theme("A").vector_sum == (0.0,) * len(total)
    emptied.validate()


def test_the_same_partition_gives_the_same_rules_whatever_the_order(history: History) -> None:
    items = first_items()
    one = pick(items, ["r-001", "r-002"])
    two = pick(items, ["r-003", "r-004"])
    straight, straight_ids = split_theme(
        history.edited, "split-2", theme=history.theme_r, parts=[one, two]
    )
    turned, turned_ids = split_theme(
        history.edited, "split-2", theme=history.theme_r, parts=[two, one]
    )
    assert straight.to_json() == turned.to_json()
    # The ids come back in the order the parts were given.
    assert straight_ids == tuple(reversed(turned_ids))
    first_rule = next(rule for rule in straight.rules if rule.id == "split-2/1")
    assert getattr(first_rule, "items", None) == ("r-001", "r-002")


def test_a_removed_rule_no_longer_binds(history: History) -> None:
    state = history.edited
    for step in STEPS:
        state = remove_rule(state, f"kin-move-{step}")
    state = remove_rule(state, "move-1")
    assert "move-1" not in [rule.id for rule in state.rules]
    back = move_items(
        state, "move-2", theme=history.theme_r, items=pick(first_items(), [history.moved])
    )
    assert back.assignments[history.moved] == history.theme_r


def test_a_person_accepts_and_archives_themes(history: History) -> None:
    state = history.later[0].state
    (proposed,) = history.later[0].new_themes
    accepted = set_theme_state(state, proposed, ThemeState.ACTIVE)
    assert accepted.theme(proposed).state is ThemeState.ACTIVE
    archived = set_theme_state(state, history.theme_r, ThemeState.ARCHIVED)
    # An archived theme takes nothing: items like it are grouped afresh.
    items = gather(cluster("rx", AXIS[5], 6, seed=77))
    result = run(archived, items, KMeansEngine(), SETTINGS, groups=1)
    assert len(result.new_themes) == 1
    assert {theme for _, theme in result.assigned} == set(result.new_themes)
    with pytest.raises(InputError):
        set_theme_state(state, history.theme_near, ThemeState.ACTIVE)


def test_a_rule_that_places_an_item_in_an_archived_theme_fails_the_run(
    history: History,
) -> None:
    state = add_rule(history.first.state, MustLink("later", ("r-000", "x")))
    archived = set_theme_state(state, history.theme_r, ThemeState.ARCHIVED)
    with pytest.raises(RuleConflictError) as caught:
        run(archived, spot("x", AXIS[9]), KMeansEngine(), SETTINGS, groups=1)
    assert caught.value.rule_id == "later"
    assert "archived" in str(caught.value)
    # Brought back, the theme takes the item its rule ties to it.
    restored = set_theme_state(archived, history.theme_r, ThemeState.ACTIVE)
    result = run(restored, spot("x", AXIS[9]), KMeansEngine(), SETTINGS, groups=1)
    assert result.assigned == (("x", history.theme_r),)


def test_a_pin_into_an_archived_theme_fails_the_run(history: History) -> None:
    archived = set_theme_state(history.first.state, history.theme_r, ThemeState.ARCHIVED)
    pin = ItemsInTheme("pin-x", history.theme_r, ("x",))
    waiting = State(archived.themes, archived.assignments, (pin,))
    with pytest.raises(RuleConflictError) as caught:
        run(waiting, spot("x", AXIS[9]), KMeansEngine(), SETTINGS, groups=1)
    assert caught.value.rule_id == "pin-x"


class LeavesOut:
    def group(self, request: EngineRequest) -> EngineResult:
        return EngineResult((), request.ids)


def test_members_that_cancel_leave_a_theme_that_takes_nothing_by_distance() -> None:
    tiny = 2.0**-54
    members = Items(["a", "b", "c"], [[1.0, 0.0], [tiny, 1.0], [tiny, -1.0]])
    total = tuple(float(value) for value in members.vectors.sum(axis=0))
    # The two tiny components are below what a sum next to 1.0 can hold.
    assert total == (1.0, 0.0)
    state = State(
        (Theme("A", ThemeState.ACTIVE, total, 3), Theme("B", ThemeState.ACTIVE, (0.0, 1.0), 1)),
        {"a": "A", "b": "A", "c": "A", "d": "B"},
    )
    moved = move_items(state, "move-1", theme="B", items=Items(["a"], [[1.0, 0.0]]))
    moved.validate()
    left = moved.theme("A")
    assert (left.member_count, left.vector_sum) == (2, (0.0, 0.0))
    assert not left.takes_items
    # With no direction it is near nothing, however wide the bound.
    for bound in (0.15, 1.5):
        result = run(moved, Items(["x"], [[-1.0, 0.0]]), LeavesOut(), Settings(bound))
        assert result.assigned == ()
        assert result.unassigned == ("x",)
    # A member that brings a direction back makes it a theme to join again.
    back = move_items(moved, "move-2", theme="A", items=Items(["e"], [[1.0, 0.0]]))
    assert back.theme("A").takes_items
    joined = run(back, Items(["x"], [[1.0, 0.0]]), LeavesOut(), Settings(0.15))
    assert joined.assigned == (("x", "A"),)


CROWD = 10_000
ALONG = [0.6, 0.8]
ROOMY = Settings(bound=0.15, min_group_size=1)


def crowded() -> tuple[State, list[str], str, str]:
    """Ten thousand members on one point, gathered over two runs, and one theme beside it."""
    ids = [f"p-{number:05d}" for number in range(CROWD)]
    half = CROWD // 2
    first = Items([*ids[:half], "q"], [*[ALONG] * half, [-0.8, 0.6]])
    state = run(State(), first, KMeansEngine(), ROOMY, groups=2).state
    state = run(state, Items(ids[half:], [ALONG] * half), KMeansEngine(), ROOMY, groups=2).state
    return state, ids, state.assignments["p-00000"], state.assignments["q"]


def crowd_items(ids: list[str]) -> Items:
    return Items(ids, [ALONG] * len(ids))


def settled(state: State) -> None:
    """The state is one the package accepts, writes, reads and runs on."""
    state.validate()
    assert State.from_json(state.to_json()) == state
    result = run(state, Items(["fresh"], [ALONG]), KMeansEngine(), ROOMY, groups=1)
    assert len(result.assigned) == 1
    result.state.validate()


@pytest.mark.parametrize("moved", [CROWD - 1, CROWD])
def test_rounding_in_a_large_sum_never_refuses_a_move(moved: int) -> None:
    state, ids, crowd, other = crowded()
    after = move_items(state, "move-1", theme=other, items=crowd_items(ids[:moved]))
    left = after.theme(crowd)
    assert left.member_count == CROWD - moved
    # What the count says: nothing left is exactly zero, one member left is of length one.
    assert math.hypot(*left.vector_sum) == pytest.approx(CROWD - moved, abs=1e-12)
    if not left.member_count:
        assert left.vector_sum == (0.0, 0.0)
    assert after.theme(other).member_count == moved + 1
    settled(after)


@pytest.mark.parametrize("cut", [3_000, 9_990])
def test_a_move_made_in_two_batches_gives_a_state_that_validates(cut: int) -> None:
    state, ids, crowd, other = crowded()
    one = move_items(state, "move-1", theme=other, items=crowd_items(ids[:cut]))
    settled(one)
    two = move_items(one, "move-2", theme=other, items=crowd_items(ids[cut : CROWD - 1]))
    assert two.theme(crowd).member_count == 1
    assert math.hypot(*two.theme(crowd).vector_sum) == pytest.approx(1.0, abs=1e-12)
    settled(two)
