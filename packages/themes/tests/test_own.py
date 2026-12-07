"""The package's own engine: its invariants, its rules, what it recovers and what repeats."""

import os
import subprocess
import sys
from typing import Any

import numpy as np
import pytest
from numpy.typing import NDArray

from measure_engine import BOUND, measure, mixture
from stable_themes import (
    BoundEngine,
    CannotLink,
    CannotLinkConstraint,
    EngineRequest,
    EngineResult,
    InputError,
    Items,
    MustLink,
    MustLinkConstraint,
    RuleConflictError,
    Settings,
    State,
    run,
)
from synthetic import AXIS, DIMENSIONS, SETTINGS, cluster, direction, gather, join, spot

# Rounding in the test's own sums, far below any distance the cases are built on.
SLACK = 1e-9


def asked(items: Items, **more: Any) -> EngineRequest:
    return EngineRequest(items.ids, items.vectors, None, SETTINGS.bound, **more)


def scattered(prefix: str, count: int, seed: int) -> Items:
    """Items in random directions: in sixteen dimensions, far from each other."""
    points = np.random.default_rng(seed).standard_normal((count, DIMENSIONS))
    points /= np.linalg.norm(points, axis=1, keepdims=True)
    return Items([f"{prefix}-{number:03d}" for number in range(count)], points)


def check_invariants(request: EngineRequest, result: EngineResult) -> None:
    """Every id once, every group large enough, every item within the bound of its centre.

    Each item is measured by its own vector, must-linked or not, against the normalised
    centre of the whole group and against the centre of the rest of it.
    """
    listed = [item for group in result.groups for item in group] + list(result.left_out)
    assert sorted(listed) == sorted(request.ids)
    row = {item: n for n, item in enumerate(request.ids)}
    where = {item: number for number, group in enumerate(result.groups) for item in group}
    for must in request.must_link:
        assert len({where.get(item, -1) for item in must.items}) == 1, must.rule_ids
    for cannot in request.cannot_link:
        seen: dict[int, int] = {}
        for side, group in enumerate(cannot.groups):
            for item in group:
                if item in where:
                    assert seen.setdefault(where[item], side) == side, cannot.rule_id
    vectors = np.asarray(request.vectors, dtype=np.float64)
    for group in result.groups:
        assert len(group) >= request.min_group_size
        assert list(group) == sorted(group)
        members = vectors[[row[item] for item in group]]
        total = members.sum(axis=0)
        # A centre is a direction: a sum that all but cancels is none.
        assert np.linalg.norm(total) > 1e-6
        for own in members:
            unit = own / np.linalg.norm(own)
            assert 1.0 - unit @ total / np.linalg.norm(total) <= request.bound + SLACK
            rest = total - own
            if len(members) > 1:
                assert 1.0 - unit @ rest / np.linalg.norm(rest) <= request.bound + SLACK


def shuffled(request: EngineRequest, seed: int) -> EngineRequest:
    order = np.random.default_rng(seed).permutation(len(request.ids))
    return EngineRequest(
        tuple(request.ids[int(n)] for n in order),
        request.vectors[order],
        request.groups,
        request.bound,
        request.must_link,
        request.cannot_link,
        request.min_group_size,
    )


def three_clusters() -> Items:
    return gather(
        cluster("a", AXIS[0], 12, seed=1),
        cluster("b", AXIS[1], 9, seed=2),
        cluster("c", AXIS[2], 6, seed=3),
    )


def test_separate_clusters_are_recovered_and_strays_left_out() -> None:
    items = join(three_clusters(), scattered("stray", 5, seed=4))
    request = asked(items)
    result = BoundEngine().group(request)
    assert result.groups == (items.ids[:12], items.ids[12:21], items.ids[21:27])
    assert result.left_out == items.ids[27:]
    check_invariants(request, result)


def test_the_number_of_groups_asked_for_is_not_used() -> None:
    items = three_clusters()
    one = BoundEngine().group(EngineRequest(items.ids, items.vectors, 1, SETTINGS.bound))
    assert one == BoundEngine().group(asked(items))
    assert len(one.groups) == 3


def test_a_mixture_in_many_dimensions_is_recovered() -> None:
    ids, vectors, truth = mixture(3000, 384, 30)
    request = EngineRequest(ids, vectors, None, BOUND)
    result = BoundEngine().group(request)
    check_invariants(request, result)
    where = {item: number for number, group in enumerate(result.groups) for item in group}
    for number in range(30):
        members = [ids[n] for n in np.flatnonzero(truth == number)]
        # One group per cluster, holding all of it and nothing else.
        assert len({where[item] for item in members}) == 1
        assert sorted(result.groups[where[members[0]]]) == sorted(members)
    assert sorted(result.left_out) == sorted(ids[n] for n in np.flatnonzero(truth < 0))


def test_32_bit_rows_are_grouped_as_given() -> None:
    items = three_clusters()
    narrow = EngineRequest(items.ids, items.vectors.astype(np.float32), None, SETTINGS.bound)
    result = BoundEngine().group(narrow)
    assert result == BoundEngine().group(asked(items))


def test_the_same_input_gives_the_same_output_in_any_order() -> None:
    items = join(three_clusters(), scattered("stray", 6, seed=5))
    rules = (
        (MustLinkConstraint(("tie",), ("a-000", "b-000")),),
        (CannotLinkConstraint("apart", (("a-001",), ("a-002", "c-000"))),),
    )
    request = asked(items, must_link=rules[0], cannot_link=rules[1])
    first = BoundEngine().group(request)
    assert first == BoundEngine().group(request)
    for seed in (1, 2, 3):
        assert BoundEngine().group(shuffled(request, seed)) == first
    check_invariants(request, first)


def test_overlapping_clusters_give_the_same_output_in_any_order() -> None:
    ids, vectors, _ = mixture(1500, 24, 12)
    request = EngineRequest(ids, vectors, None, BOUND)
    first = BoundEngine().group(request)
    check_invariants(request, first)
    assert BoundEngine().group(shuffled(request, 9)) == first
    # The case is not an easy one: items are left out and several groups are found.
    assert first.left_out
    assert len(first.groups) > 3


def test_the_same_output_in_two_processes() -> None:
    code = (
        "import sys, numpy as np\n"
        "from stable_themes import BoundEngine, CannotLinkConstraint, EngineRequest\n"
        "g = np.random.default_rng(3)\n"
        "c = g.standard_normal((8, 12)); c /= np.linalg.norm(c, axis=1, keepdims=True)\n"
        "v = np.repeat(c, 40, axis=0) + 0.12 * g.standard_normal((320, 12))\n"
        "v /= np.linalg.norm(v, axis=1, keepdims=True)\n"
        "ids = tuple(f'i{n:03d}' for n in range(320))\n"
        "apart = (CannotLinkConstraint('r', (ids[:3], ids[3:9])),)\n"
        "r = BoundEngine().group(EngineRequest(ids, v, None, 0.15, cannot_link=apart))\n"
        "sys.stdout.write(repr(r))\n"
    )
    outputs = []
    for hash_seed in ("1", "2"):
        environment = {**os.environ, "PYTHONHASHSEED": hash_seed}
        done = subprocess.run(
            [sys.executable, "-c", code], capture_output=True, check=True, env=environment
        )
        outputs.append(done.stdout)
    assert outputs[0] == outputs[1]
    assert b"EngineResult" in outputs[0]


def generated(seed: int) -> EngineRequest:
    """Clusters and strays with rules drawn at random, many of them against the geometry."""
    generator = np.random.default_rng(seed)
    parts = [
        cluster(chr(ord("a") + number), AXIS[number], int(generator.integers(4, 30)), seed)
        for number in range(6)
    ]
    # Two clusters that overlap: their centres lie within the bound of each other.
    parts.append(cluster("near", direction((0, 1.0), (1, 0.3)), 15, seed, spread=0.03))
    items = join(gather(*parts), scattered("stray", 12, seed))
    ids = list(items.ids)
    must: list[MustLinkConstraint] = []
    tied: set[str] = set()
    for number in range(int(generator.integers(3, 9))):
        chosen = generator.choice(len(ids), size=int(generator.integers(2, 5)), replace=False)
        names = tuple(sorted(ids[int(n)] for n in chosen))
        if tied.isdisjoint(names):
            tied.update(names)
            must.append(MustLinkConstraint((f"must-{number}",), names))
    block = {item: constraint.items for constraint in must for item in constraint.items}
    cannot: list[CannotLinkConstraint] = []
    for number in range(int(generator.integers(3, 9))):
        chosen = generator.choice(len(ids), size=int(generator.integers(2, 9)), replace=False)
        sides: dict[tuple[str, ...], int] = {}
        for n in chosen:
            # A whole block goes on one side, so no rule here is one that cannot be met.
            sides.setdefault(block.get(ids[int(n)], (ids[int(n)],)), len(sides) % 3)
        groups = [
            tuple(sorted(item for point, side in sides.items() if side == wanted for item in point))
            for wanted in range(3)
        ]
        groups = [group for group in groups if group]
        if len(groups) > 1:
            cannot.append(CannotLinkConstraint(f"cannot-{number}", tuple(groups)))
    return asked(items, must_link=tuple(must), cannot_link=tuple(cannot))


@pytest.mark.parametrize("seed", range(12))
def test_every_rule_holds_on_generated_cases(seed: int) -> None:
    request = generated(seed)
    result = BoundEngine().group(request)
    check_invariants(request, result)
    assert result == BoundEngine().group(shuffled(request, seed))
    # The rules did not empty the result: most clusters are still found.
    assert len(result.groups) >= 4


def test_a_must_link_against_the_geometry_is_kept() -> None:
    items = three_clusters()
    tie = (MustLinkConstraint(("tie",), ("a-000", "b-000")),)
    request = asked(items, must_link=tie)
    result = BoundEngine().group(request)
    check_invariants(request, result)
    # The two lie in different clusters: no group holds both within the bound, so they
    # stay together and ungrouped.
    assert result.left_out == ("a-000", "b-000")
    assert result.groups == (items.ids[1:12], items.ids[13:21], items.ids[21:27])


def test_must_linked_items_in_one_cluster_stay_in_its_group() -> None:
    items = three_clusters()
    tie = (MustLinkConstraint(("tie",), ("a-000", "a-001", "a-002")),)
    result = BoundEngine().group(asked(items, must_link=tie))
    assert result.groups == (items.ids[:12], items.ids[12:21], items.ids[21:27])


def test_a_block_large_enough_is_a_group_of_its_own() -> None:
    items = join(spot("x", AXIS[0]), spot("y", direction((0, 1.0), (1, 0.3))), spot("z", AXIS[5]))
    tie = (MustLinkConstraint(("tie",), ("x", "y")),)
    request = asked(items, must_link=tie)
    result = BoundEngine().group(request)
    assert result == EngineResult((("x", "y"),), ("z",))
    check_invariants(request, result)


def test_a_block_whose_vectors_cancel_is_left_out() -> None:
    items = join(spot("x", AXIS[0]), spot("y", -AXIS[0]), three_clusters())
    tie = (MustLinkConstraint(("tie",), ("x", "y")),)
    request = asked(items, must_link=tie)
    result = BoundEngine().group(request)
    assert result.left_out == ("x", "y")
    check_invariants(request, result)


def test_a_cannot_link_inside_one_cluster_is_kept() -> None:
    items = three_clusters()
    sides = (tuple(items.ids[:6]), tuple(items.ids[6:12]))
    request = asked(items, cannot_link=(CannotLinkConstraint("halves", sides),))
    result = BoundEngine().group(request)
    check_invariants(request, result)
    # The cluster comes back as its two halves, never as one group.
    assert result.groups[:2] == sides
    assert result.left_out == ()


def test_a_rule_that_cannot_be_met_is_named() -> None:
    items = three_clusters()
    tie = (MustLinkConstraint(("tie", "tie-2"), ("a-000", "a-001")),)
    apart = (
        CannotLinkConstraint("fine", (("b-000",), ("b-001",))),
        CannotLinkConstraint("apart", (("a-000",), ("a-001", "c-000"))),
    )
    with pytest.raises(RuleConflictError) as caught:
        BoundEngine().group(asked(items, must_link=tie, cannot_link=apart))
    assert caught.value.rule_id == "apart"
    assert caught.value.conflicts_with == ("tie", "tie-2")


def test_the_layer_names_the_same_rule_before_the_engine_runs() -> None:
    rules = (
        MustLink("tie", ("a-000", "a-001")),
        CannotLink("apart", (("a-000",), ("a-001",))),
    )
    with pytest.raises(RuleConflictError) as caught:
        run(State(rules=rules), three_clusters(), BoundEngine(), SETTINGS)
    assert caught.value.rule_id == "apart"
    assert caught.value.conflicts_with == ("tie",)


def test_empty_input_one_item_and_too_few_items() -> None:
    engine = BoundEngine()
    assert engine.group(EngineRequest((), np.zeros((0, 4)), None, 0.15)) == EngineResult(())
    one = spot("x", AXIS[0])
    assert engine.group(asked(one)) == EngineResult((), ("x",))
    assert engine.group(asked(one, min_group_size=1)) == EngineResult((("x",),))
    few = gather(cluster("a", AXIS[0], 3, seed=1))
    assert engine.group(asked(few, min_group_size=4)) == EngineResult((), few.ids)
    assert engine.group(asked(few, min_group_size=3)) == EngineResult((few.ids,))


def test_identical_vectors_are_one_group() -> None:
    ids = tuple(f"same-{number:02d}" for number in range(40))
    vectors = np.tile(direction((0, 1.0), (3, 2.0)), (40, 1))
    request = EngineRequest(ids, vectors, None, 0.15)
    result = BoundEngine().group(request)
    assert result == EngineResult((ids,))
    check_invariants(request, result)


def test_two_items_alone_are_a_group_only_when_they_lie_within_the_bound() -> None:
    close = join(spot("x", AXIS[0]), spot("y", direction((0, 1.0), (1, 0.3))))
    assert BoundEngine().group(asked(close)) == EngineResult((("x", "y"),))
    # These two are within the bound of their midpoint, but not of each other.
    apart = join(spot("x", AXIS[0]), spot("y", direction((0, 1.0), (1, 1.0))))
    assert BoundEngine().group(asked(apart)) == EngineResult((), ("x", "y"))


def test_the_layer_passes_its_minimum_group_size() -> None:
    items = three_clusters()
    result = run(State(), items, BoundEngine(), Settings(bound=0.15, min_group_size=7))
    assert len(result.new_themes) == 2
    assert result.unassigned == items.ids[21:]


def test_a_later_run_finds_only_the_new_theme() -> None:
    first = run(State(), three_clusters(), BoundEngine(), SETTINGS)
    later = join(
        gather(cluster("a2", AXIS[0], 4, seed=7), cluster("new", AXIS[9], 8, seed=8)),
        spot("stray", AXIS[12]),
    )
    result = run(first.state, later, BoundEngine(), SETTINGS)
    placed = dict(result.assigned)
    assert placed["a2-000"] == first.state.assignments["a-000"]
    assert len(result.new_themes) == 1
    assert placed["new-000"] == result.new_themes[0]
    assert result.unassigned == ("stray",)


def wrong_vectors() -> list[NDArray[Any]]:
    return [np.zeros((2, 4)), np.zeros(4), np.zeros((1, 4), dtype=np.int64)]


def test_the_request_is_checked() -> None:
    engine = BoundEngine()
    for vectors in wrong_vectors():
        broken: Any = vectors
        with pytest.raises(InputError):
            engine.group(EngineRequest(("x",), broken, None, 0.15))
    row = AXIS[0][None, :]
    for bound in (0.0, 2.0, float("nan")):
        with pytest.raises(InputError):
            engine.group(EngineRequest(("x",), row, None, bound))
    with pytest.raises(InputError):
        engine.group(EngineRequest(("x",), row, None, 0.15, min_group_size=0))
    with pytest.raises(InputError, match="unique"):
        engine.group(EngineRequest(("y", "x", "x"), np.vstack([row] * 3), None, 0.15))
    unknown = (MustLinkConstraint(("tie",), ("x", "absent")),)
    with pytest.raises(InputError, match="absent"):
        engine.group(EngineRequest(("x",), row, None, 0.15, must_link=unknown))


@pytest.mark.parametrize(
    "wrong",
    [
        {"radii": ()},
        {"radii": (1.0, 2.0)},
        {"radii": (1.0, 1.0)},
        {"radii": (1.0, 0.0)},
        {"radii": (True,)},
        {"radii": 2.0},
        {"radii": "21"},
        {"repeats": 0},
        {"rounds": 0},
        {"rounds": 1.0},
    ],
)
def test_the_settings_are_checked(wrong: Any) -> None:
    with pytest.raises(InputError):
        BoundEngine(**wrong)


def test_narrower_radii_find_less_and_break_nothing() -> None:
    ids, vectors, _ = mixture(1500, 384, 15)
    request = EngineRequest(ids, vectors, None, BOUND)
    full = BoundEngine().group(request)
    narrow = BoundEngine(radii=(0.5,), repeats=1, rounds=1).group(request)
    check_invariants(request, narrow)
    assert len(narrow.left_out) > len(full.left_out)


def test_the_measurement_reports_what_it_grouped() -> None:
    result, report = measure(2000, 64, 8)
    assert (report["case"], report["through"]) == ("mixture", "run")
    assert report["items"] == 2000
    assert report["groups"] == len(result.groups) == 8
    recovered = report["clustered_items_recovered"]
    assert isinstance(recovered, float)
    assert recovered > 0.99
    assert report["noise_items_grouped"] == 0
    assert report["noise_items"] == 400
    assert report["left_out"] == 2000 - sum(len(group) for group in result.groups)


def test_a_chain_longer_than_the_bound_is_cut_and_breaks_nothing() -> None:
    angles = np.linspace(0.0, 3.0, 600)
    vectors = np.cos(angles)[:, None] * AXIS[0] + np.sin(angles)[:, None] * AXIS[1]
    ids = tuple(f"link-{number:03d}" for number in range(600))
    request = EngineRequest(ids, vectors, None, 0.3)
    result = BoundEngine().group(request)
    check_invariants(request, result)
    assert len(result.groups) > 1
    # Each piece is a run of neighbours: the ids are in the order of the chain.
    for group in result.groups:
        assert list(group) == list(ids[ids.index(group[0]) : ids.index(group[-1]) + 1])
