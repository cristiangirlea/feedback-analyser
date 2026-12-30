"""The engine protocol, exercised with a tiny fake engine, and the plain engine itself."""

from typing import Any

import numpy as np
import pytest

from stable_themes import (
    BertopicEngine,
    CannotLink,
    CannotLinkConstraint,
    Engine,
    EngineRequest,
    EngineResult,
    InputError,
    Items,
    KMeansEngine,
    MustLink,
    MustLinkConstraint,
    RuleConflictError,
    SearchBudgetError,
    State,
    ThemesError,
    add_rule,
    run,
)
from synthetic import AXIS, SETTINGS, cluster, gather, join, spot


class ByFirstLetter:
    """A tiny engine: one group per first letter of the id; ids starting with z are left out."""

    def __init__(self) -> None:
        self.seen: list[EngineRequest] = []

    def group(self, request: EngineRequest) -> EngineResult:
        self.seen.append(request)
        groups: dict[str, list[str]] = {}
        for item in request.ids:
            if not item.startswith("z"):
                groups.setdefault(item[0], []).append(item)
        left_out = tuple(item for item in request.ids if item.startswith("z"))
        return EngineResult(tuple(tuple(group) for group in groups.values()), left_out)


def request(ids: list[str], vectors: list[np.ndarray], groups: int | None) -> EngineRequest:
    return EngineRequest(tuple(ids), np.asarray(vectors, dtype=np.float64), groups, 0.15)


def test_a_fake_engine_plugs_into_the_layer() -> None:
    engine = ByFirstLetter()
    typed: Engine = engine
    items = gather(
        cluster("q", AXIS[1], 3, seed=1), cluster("p", AXIS[2], 3, seed=2), (["z-1"], AXIS[3][None])
    )
    state = add_rule(State(), MustLink("together", ("p-000", "p-001")))
    state = add_rule(state, CannotLink("apart", (("p-000",), ("q-000", "z-absent"))))
    result = run(state, items, typed, SETTINGS, groups=5)
    (seen,) = engine.seen
    # The engine gets sorted ids, unit vectors, the settings and the rules among its items.
    assert seen.ids == tuple(sorted(items.ids))
    assert np.allclose(np.linalg.norm(seen.vectors, axis=1), 1.0)
    assert (seen.groups, seen.bound) == (5, SETTINGS.bound)
    assert seen.must_link == (MustLinkConstraint(("together",), ("p-000", "p-001")),)
    assert seen.cannot_link == (CannotLinkConstraint("apart", (("p-000",), ("q-000",))),)
    # The layer, not the engine, names the themes and keeps what was left out apart.
    assert len(result.new_themes) == 2
    assert result.unassigned == ("z-1",)
    placed = dict(result.assigned)
    assert placed["p-000"] == placed["p-002"] != placed["q-000"]


def test_the_plain_engine_groups_clusters() -> None:
    items = gather(cluster("a", AXIS[0], 6, seed=1), cluster("b", AXIS[1], 6, seed=2))
    result = KMeansEngine().group(EngineRequest(items.ids, items.vectors, 2, 0.15))
    assert result.left_out == ()
    assert result.groups == (items.ids[:6], items.ids[6:])
    assert result == KMeansEngine().group(EngineRequest(items.ids, items.vectors, 2, 0.15))


def test_the_plain_engine_needs_a_number_of_groups() -> None:
    with pytest.raises(InputError):
        KMeansEngine().group(request(["x"], [AXIS[0]], None))
    assert KMeansEngine().group(request([], [], 3)) == EngineResult(())
    # More groups than items is not an error: each item is its own group.
    assert KMeansEngine().group(request(["x", "y"], [AXIS[0], AXIS[1]], 5)).groups == (
        ("x",),
        ("y",),
    )


def test_the_plain_engine_treats_must_linked_items_as_one_point() -> None:
    items = join(
        gather(cluster("a", AXIS[0], 6, seed=1), cluster("b", AXIS[1], 6, seed=2)),
        spot("stray", AXIS[1]),
    )
    tied = EngineRequest(
        items.ids,
        items.vectors,
        2,
        0.15,
        must_link=(MustLinkConstraint(("r",), ("a-000", "a-001", "a-002", "stray")),),
    )
    result = KMeansEngine().group(tied)
    group = next(group for group in result.groups if "stray" in group)
    assert {"a-000", "a-001", "a-002", "a-005"} <= set(group)


def test_the_plain_engine_repairs_a_broken_cannot_link() -> None:
    ids = ["x", "y", "z"]
    vectors = [AXIS[0], AXIS[0], AXIS[1]]
    apart = (CannotLinkConstraint("apart", (("x",), ("y",))),)
    asked = EngineRequest(tuple(ids), np.asarray(vectors), 2, 0.15, cannot_link=apart)
    result = KMeansEngine().group(asked)
    # x and y are the same point; y gives way and takes the other group.
    assert result.groups == (("x",), ("y", "z"))
    assert result == KMeansEngine().group(asked)


def test_the_plain_engine_names_the_rule_it_cannot_keep() -> None:
    ids = ("x", "y", "z")
    vectors = np.asarray([AXIS[0], AXIS[1], AXIS[2]])
    apart = (
        CannotLinkConstraint("pair", (("x",), ("y",))),
        CannotLinkConstraint("triple", (("x", "y"), ("z",))),
    )
    with pytest.raises(RuleConflictError) as caught:
        KMeansEngine().group(EngineRequest(ids, vectors, 2, 0.15, cannot_link=apart))
    assert caught.value.rule_id == "triple"
    both = (MustLinkConstraint(("tie",), ("x", "y")), apart[0])
    with pytest.raises(RuleConflictError) as caught:
        KMeansEngine().group(EngineRequest(ids, vectors, 2, 0.15, both[:1], both[1:]))
    assert caught.value.rule_id == "pair"


def crossed(budget: int) -> tuple[KMeansEngine, EngineRequest]:
    """Three items on one point and one apart; the nearest groups cannot keep the rules."""
    ids = ("a", "b", "c", "d")
    vectors = np.asarray([[1.0, 0.0], [1.0, 0.0], [1.0, 0.0], [0.0, 1.0]])
    apart = (
        CannotLinkConstraint("a-c", (("a",), ("c",))),
        CannotLinkConstraint("b-d", (("b",), ("d",))),
        CannotLinkConstraint("c-d", (("c",), ("d",))),
    )
    asked = EngineRequest(ids, vectors, 2, 0.15, cannot_link=apart)
    return KMeansEngine(search_budget=budget), asked


def test_the_plain_engine_finds_a_grouping_the_first_try_misses() -> None:
    engine, asked = crossed(budget=1000)
    # Taking each item's nearest free group in turn strands d; stepping back does not.
    assert engine.group(asked).groups == (("a", "d"), ("b", "c"))
    assert engine.group(asked) == engine.group(asked)


def test_the_plain_engine_says_when_its_search_budget_ran_out() -> None:
    engine, asked = crossed(budget=5)
    with pytest.raises(SearchBudgetError) as caught:
        engine.group(asked)
    assert caught.value.budget == 5
    assert caught.value.rule_id in {"a-c", "b-d", "c-d"}
    assert "within the search budget" in str(caught.value)
    # It is not the error that says a rule cannot be kept.
    assert not isinstance(caught.value, RuleConflictError)
    assert isinstance(caught.value, ThemesError)


def test_a_many_sided_constraint_is_one_constraint() -> None:
    ids = tuple(f"i{number}" for number in range(6))
    vectors = np.asarray([AXIS[0]] * 6)
    sides = (CannotLinkConstraint("all-apart", tuple((item,) for item in ids)),)
    result = KMeansEngine().group(EngineRequest(ids, vectors, 6, 0.15, cannot_link=sides))
    assert sorted(result.groups) == [(item,) for item in ids]
    with pytest.raises(RuleConflictError) as caught:
        KMeansEngine().group(EngineRequest(ids, vectors, 5, 0.15, cannot_link=sides))
    assert caught.value.rule_id == "all-apart"


@pytest.mark.parametrize("groups", [1.5, True, 0, -1, float("nan"), "2"])
def test_the_number_of_groups_is_checked_by_type_and_range(groups: Any) -> None:
    with pytest.raises(InputError):
        KMeansEngine().group(request(["x", "y"], [AXIS[0], AXIS[1]], groups))
    with pytest.raises(InputError):
        # Checked up front, even when the engine would never have been called.
        run(State(), Items([], []), KMeansEngine(), SETTINGS, groups=groups)


def test_engine_settings_are_checked() -> None:
    wrong: Any
    for wrong in (1.0, True, -1, None):
        with pytest.raises(InputError):
            KMeansEngine(seed=wrong)
    with pytest.raises(InputError):
        KMeansEngine(search_budget=0)


def test_the_seed_is_one_the_dependency_accepts() -> None:
    largest = 2**32 - 1
    asked = request(["x", "y"], [AXIS[0], AXIS[1]], 2)
    assert KMeansEngine(seed=largest).group(asked).groups == (("x",), ("y",))
    with pytest.raises(InputError, match="at most 4294967295"):
        KMeansEngine(seed=largest + 1)
    # The standard engine checks its seed before it looks for the extra.
    with pytest.raises(InputError, match="at most 4294967295"):
        BertopicEngine(seed=largest + 1)


def test_bounded_plain_keeps_the_core() -> None:
    ids = tuple(f"{n:03}" for n in range(100))
    vectors = np.eye(11)[[0] * 90 + list(range(1, 11))]
    result = KMeansEngine(bounded=True).group(EngineRequest(ids, vectors, 8, 0.3, min_group_size=3))
    assert result == EngineResult((ids[:90],), ids[90:])


def test_bounded_plain_limits_whole_topics_by_size_then_id() -> None:
    ids = tuple("abcdefghijkl")
    vectors = np.eye(3)[[0] * 3 + [1] * 3 + [2] * 6]
    result = KMeansEngine(bounded=True).group(EngineRequest(ids, vectors, 2, 0.3, min_group_size=3))
    assert result == EngineResult((ids[6:], ids[:3]), ids[3:6])


def test_bounded_plain_respects_apart_sides() -> None:
    ids = tuple("abcdef")
    apart = CannotLinkConstraint("apart", (ids[:3], ids[3:]))
    result = KMeansEngine(bounded=True).group(
        EngineRequest(ids, np.ones((6, 1)), 2, 0.3, cannot_link=(apart,), min_group_size=3)
    )
    assert result.groups == (ids[:3], ids[3:])


def test_bounded_plain_drops_a_whole_block_and_checks_again() -> None:
    ids = tuple("abcdefg")
    together = MustLinkConstraint(("together",), ("f", "g"))
    vectors = np.array([[1.0, 0.0]] * 4 + [[0.6, 0.8], [0.0, 1.0], [0.0, 1.0]])
    result = KMeansEngine(bounded=True).group(
        EngineRequest(ids, vectors, 1, 0.2, must_link=(together,), min_group_size=4)
    )
    assert result == EngineResult((ids[:4],), ids[4:])


def test_bounded_plain_uses_closest_pair_then_smallest_id() -> None:
    # Each outer direction is near the middle, but the pair's centre is too far from the third.
    ids = ("a", "b", "c")
    vectors = np.array([[0.8, 0.6], [1.0, 0.0], [0.8, -0.6]])
    engine = KMeansEngine(bounded=True)
    expected = EngineResult((("a", "b"),), ("c",))
    assert engine.group(EngineRequest(ids, vectors, 3, 0.2)) == expected
    assert engine.group(EngineRequest(ids[::-1], vectors[::-1], 3, 0.2)) == expected
    vectors[2] = [0.96, -0.28]
    assert engine.group(EngineRequest(ids, vectors, 3, 0.2)) == EngineResult((("b", "c"),), ("a",))
