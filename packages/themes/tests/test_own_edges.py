"""The package's own engine at its edges: blocks, merges, ties, centres and bad requests."""

import math
import os
import subprocess
import sys
from typing import Any

import numpy as np
import pytest
from numpy.typing import NDArray

import stable_themes.own as own
from measure_engine import measure, mixture, pairs
from stable_themes import (
    BoundEngine,
    CannotLinkConstraint,
    EngineRequest,
    EngineResult,
    InputError,
    Items,
    MustLink,
    MustLinkConstraint,
    Settings,
    State,
    run,
)
from test_own import check_invariants

Rows = NDArray[np.float64]


def turned(*degrees: float) -> Rows:
    """Unit vectors in the plane at the given angles."""
    angles = np.radians(np.asarray(degrees, dtype=np.float64))
    return np.column_stack((np.cos(angles), np.sin(angles)))


def tied_three() -> EngineRequest:
    """Three vectors, two of them equally near the third in exact arithmetic.

    `c` is `a` with neighbouring components swapped and `b` is constant, so the two
    products with `b` are one number that a library may round in two ways.
    """
    b = np.full(256, 1 / 16)
    q = np.random.default_rng(4).normal(size=128)
    u = np.empty(256)
    u[0::2], u[1::2] = q, -q
    u = u / math.sqrt(np.einsum("i,i->", u, u))
    a = math.cos(math.radians(40)) * b + math.sin(math.radians(40)) * u
    c = a.reshape(-1, 2)[:, ::-1].reshape(-1)
    return EngineRequest(("a", "b", "c"), np.asarray([a, b, c]), None, 0.3, min_group_size=1)


def two_families(count: int) -> EngineRequest:
    """Twice `count` pairs of twins in two families, each family round one axis.

    Any two pairs of a family could merge. A cannot-link keeps every pair of the first
    family apart from every other pair of it; the second family is free.
    """
    rows, ids = [], []
    for family in range(2):
        for number in range(count):
            row = np.zeros(2 + 2 * count)
            row[family] = math.sqrt(0.8)
            row[2 + family * count + number] = math.sqrt(0.2)
            rows += [row, row]
            ids += [f"f{family}-{number:03d}-a", f"f{family}-{number:03d}-b"]
    sides = tuple((f"f0-{number:03d}-a", f"f0-{number:03d}-b") for number in range(count))
    apart = (CannotLinkConstraint("apart", sides),)
    return EngineRequest(tuple(ids), np.asarray(rows), None, 0.3, cannot_link=apart)


def test_a_must_linked_pair_wider_than_the_bound_stays_together_and_ungrouped() -> None:
    vectors = turned(0, 90)
    tie = (MustLinkConstraint(("tie",), ("x", "y")),)
    request = EngineRequest(("x", "y"), vectors, None, 0.15, tie)
    # Each is 0.29 from the centre of the two: no group may hold them.
    assert BoundEngine().group(request) == EngineResult((), ("x", "y"))
    state = State(rules=(MustLink("tie", ("x", "y")),))
    result = run(state, Items(["x", "y"], vectors), BoundEngine(), Settings(bound=0.15))
    assert result.assigned == ()
    assert result.unassigned == ("x", "y")


def test_every_item_of_a_block_is_measured_inside_a_larger_group() -> None:
    # A block whose sum points at the cluster, though one of its items lies far from it.
    vectors = turned(0, 1, 2, 3, 4, 40, -36)
    ids = ("a", "b", "c", "d", "e", "far", "near")
    tie = (MustLinkConstraint(("tie",), ("far", "near")),)
    request = EngineRequest(ids, vectors, None, 0.15, tie)
    result = BoundEngine().group(request)
    check_invariants(request, result)
    assert result == EngineResult((("a", "b", "c", "d", "e"),), ("far", "near"))


def test_a_block_that_is_a_group_by_itself_is_returned_when_it_can_join_no_other() -> None:
    vectors = np.tile(turned(30), (3, 1))
    tie = (MustLinkConstraint(("tie",), ("b", "c")),)
    apart = (CannotLinkConstraint("apart", (("a",), ("b", "c"))),)
    request = EngineRequest(("a", "b", "c"), vectors, None, 0.15, tie, apart)
    result = BoundEngine().group(request)
    # `a` comes first and takes the seed, then is too few; the block is a group alone.
    assert result == EngineResult((("b", "c"),), ("a",))
    check_invariants(request, result)


def test_a_refused_nearest_partner_does_not_hide_a_later_one() -> None:
    ids = ("a1", "a2", "m1", "m2", "z1", "z2")
    apart = (CannotLinkConstraint("apart", (("m1", "m2"), ("a1", "a2", "z1", "z2"))),)
    request = EngineRequest(ids, turned(0, 0, 10, 10, 30, 30), None, 0.15, cannot_link=apart)
    result = BoundEngine(radii=(0.1,)).group(request)
    # The middle pair is nearest to both outer pairs and forbidden to both.
    assert result == EngineResult((("a1", "a2", "z1", "z2"), ("m1", "m2")))
    check_invariants(request, result)


def test_the_merge_step_compares_a_bounded_number_of_centres(
    monkeypatch: pytest.MonkeyPatch,
) -> None:
    count = 64
    request = two_families(count)
    compared = 0
    inner = own._centre_gaps

    def counting(sums: Any, long: Any, lost: Any, rows: Any, columns: Any) -> Any:
        nonlocal compared
        compared += len(rows) * len(sums if columns is None else columns)
        return inner(sums, long, lost, rows, columns)

    monkeypatch.setattr(own, "_centre_gaps", counting)
    result = BoundEngine(radii=(0.5,), rounds=1).group(request)
    groups = 2 * count
    # Every forbidden pair is passed over each time it is met, and none is remembered.
    assert compared < 3 * groups * groups
    assert not hasattr(own, "_closest")
    check_invariants(request, result)
    sizes = sorted(len(group) for group in result.groups)
    assert sizes == [2] * count + [2 * count]


def test_distances_equal_but_for_rounding_are_ordered_by_number() -> None:
    columns = np.asarray([3, 5, 8, 9], dtype=np.intp)
    exact = np.asarray([0.25, 0.25, 0.25, 0.2])
    for last_bits in ((0, 0, 0, 0), (1, 0, -1, 0), (-1, 1, 0, 0), (0, -1, 1, 0)):
        nudged = exact + np.asarray(last_bits) * 2.0**-54
        assert own._nearest_first(nudged, columns).tolist() == [9, 3, 5, 8]


def test_an_exact_tie_goes_to_the_smaller_id() -> None:
    result = BoundEngine(radii=(0.5,), rounds=1).group(tied_three())
    assert result == EngineResult((("a", "b"), ("c",)))


def kernels_agree(code: str) -> list[str]:
    """Runs the code under several kernels of the linear-algebra library; the names that ran."""
    outputs: dict[str, bytes] = {}
    for kernel in ("NEHALEM", "SANDYBRIDGE", "HASWELL", "SKYLAKEX"):
        environment = {**os.environ, "OPENBLAS_CORETYPE": kernel, "PYTHONHASHSEED": "0"}
        done = subprocess.run(
            [sys.executable, "-c", code], capture_output=True, check=False, env=environment
        )
        # A kernel this processor cannot run ends the process; it is left out.
        if done.returncode == 0:
            outputs[kernel] = done.stdout
    assert len(set(outputs.values())) == 1, sorted(outputs)
    return sorted(outputs)


def test_the_same_output_under_other_kernels_of_the_library() -> None:
    code = (
        "import sys\n"
        "sys.path.insert(0, sys.argv[1])\n"
        "from measure_engine import BOUND, mixture\n"
        "from stable_themes import BoundEngine, EngineRequest\n"
        "from test_own_edges import tied_three, two_families\n"
        "print(BoundEngine(radii=(0.5,), rounds=1).group(tied_three()))\n"
        "print(BoundEngine(radii=(0.5,)).group(two_families(12)))\n"
        "for size in ((1500, 24, 12), (1500, 384, 15)):\n"
        "    ids, vectors, _ = mixture(*size)\n"
        "    print(BoundEngine().group(EngineRequest(ids, vectors, None, BOUND)))\n"
    ).replace("sys.argv[1]", repr(os.path.dirname(os.path.abspath(__file__))))
    ran = kernels_agree(code)
    # The promise is only as wide as what ran: two kernels at the least.
    assert len(ran) >= 2 or sys.platform != "linux"


def test_an_opposite_pair_is_no_group_at_a_bound_next_to_two() -> None:
    request = EngineRequest(("x", "y"), turned(0, 180), None, 2 - 5e-13)
    # Their sum is zero: there is no centre to be within any bound of.
    assert BoundEngine().group(request) == EngineResult((), ("x", "y"))


@pytest.mark.parametrize("bound", [1.0, 1.5, 1.999, 2 - 5e-13])
def test_a_wide_bound_returns_no_group_without_a_centre(bound: float) -> None:
    generator = np.random.default_rng(11)
    spread = generator.standard_normal((60, 3))
    spread /= np.linalg.norm(spread, axis=1, keepdims=True)
    # Opposite pairs on top of points all over the sphere: many sums nearly cancel.
    vectors = np.vstack((spread, -spread, turned(0, 180, 90, 270) @ np.eye(2, 3)))
    ids = tuple(f"p{number:03d}" for number in range(len(vectors)))
    request = EngineRequest(ids, vectors, None, bound)
    result = BoundEngine().group(request)
    check_invariants(request, result)


def test_a_group_whose_vectors_cancel_is_given_up() -> None:
    ids = ("x", "y", "z")
    tie = (MustLinkConstraint(("tie",), ids),)
    request = EngineRequest(ids, turned(0, 120, 240), None, 1.9, tie)
    assert BoundEngine().group(request) == EngineResult((), ids)


def refused(request: EngineRequest, match: str) -> None:
    with pytest.raises(InputError, match=match):
        BoundEngine().group(request)


def test_a_direct_request_is_checked_like_the_layers_input() -> None:
    row = turned(0)
    refused(EngineRequest(("x", "y"), np.asarray([[2.0, 0.0], [2.0, 0.0]]), None, 0.15), "'x'")
    refused(EngineRequest(("x", "y"), np.asarray([[1.0, 0.0], [0.0, 0.0]]), None, 0.15), "'y'")
    off = np.asarray([[1.0, 0.0], [1.002, 0.0]], dtype=np.float32)
    refused(EngineRequest(("x", "y"), off, None, 0.15), "'y' is not a unit vector")
    for bad in (np.nan, np.inf, -np.inf):
        refused(
            EngineRequest(("x", "y"), np.asarray([[1.0, 0.0], [bad, 0.0]]), None, 0.15), "finite"
        )
    refused(EngineRequest(("x",), np.zeros((1, 0)), None, 0.15), "at least one dimension")
    refused(EngineRequest(("x", "x"), np.vstack((row, row)), None, 0.15), "unique")
    refused(EngineRequest(("y", "x", "y"), np.vstack((row, row, row)), None, 0.15), "unique")
    refused(EngineRequest(("x",), np.vstack((row, row)), None, 0.15), "one row per id")
    whole: Any = np.asarray([[1, 0]])
    refused(EngineRequest(("x",), whole, None, 0.15), "floats")
    listed: Any = [[1.0, 0.0]]
    refused(EngineRequest(("x",), listed, None, 0.15), "floats")


def test_rules_that_name_absent_ids_are_refused_even_with_no_items() -> None:
    tie = (MustLinkConstraint(("tie",), ("p", "q")),)
    apart = (CannotLinkConstraint("apart", (("x",), ("gone",))),)
    refused(EngineRequest((), np.zeros((0, 2)), None, 0.15, tie), "'p'")
    refused(EngineRequest((), np.zeros((0, 2)), None, 0.15, cannot_link=apart), "'x'")
    refused(EngineRequest(("x",), turned(0), None, 0.15, cannot_link=apart), "'gone'")
    # The bound and the minimum are checked first of all, items or none.
    refused(EngineRequest((), np.zeros((0, 2)), None, 2.0), "bound")


def test_row_numbers_read_the_same_vectors_without_a_copy() -> None:
    ids, vectors, _ = mixture(600, 24, 6)
    plain = BoundEngine().group(EngineRequest(ids, vectors, None, 0.3))
    order = np.random.default_rng(3).permutation(len(ids))
    mixed = np.empty_like(vectors)
    mixed[order] = vectors
    numbered = EngineRequest(ids, mixed, None, 0.3, rows=order)
    assert BoundEngine().group(numbered) == plain
    # More rows than ids: the engine reads only the rows it is pointed at.
    part = EngineRequest(ids[:300], mixed, None, 0.3, rows=order[:300])
    assert BoundEngine().group(part) == BoundEngine().group(
        EngineRequest(ids[:300], vectors[:300], None, 0.3)
    )
    for rows in (order[:-1], order + 1, order.astype(np.float64), order.tolist()):
        wrong: Any = rows
        refused(EngineRequest(ids, mixed, None, 0.3, rows=wrong), "row number")


def test_the_cases_of_the_measurement() -> None:
    result, report = measure(400, 384, 0, paired=True)
    assert (report["case"], report["groups"], report["left_out"]) == ("pairs", 200, 0)
    assert all(len(group) == 2 for group in result.groups)
    for layer in (True, False):
        result, report = measure(500, 64, 0, layer=layer)
        assert (report["case"], report["groups"], report["left_out"]) == ("noise", 0, 500)
        assert report["through"] == ("run" if layer else "engine")
    with pytest.raises(ValueError, match="pairs need"):
        pairs(401, 384)
    with pytest.raises(ValueError, match="pairs need"):
        pairs(400, 64)
