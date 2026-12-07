"""Distances and their comparisons, and the one-thread limit under overlapping runs."""

import math
import threading

import numpy as np
import pytest
from threadpoolctl import threadpool_info

from stable_themes import Items, Settings, State, Theme, ThemeState, run
from stable_themes._numeric import (
    DISTANCE_TOLERANCE,
    cosine_distances,
    nearest,
    single_thread,
    unit_rows,
    within,
)
from stable_themes.engine import EngineRequest, EngineResult

# Two centres at exactly the same cosine distance from (1, 0, 0), in a different order of
# components, so that summing their squares in order rounds the two lengths differently.
QUERY = (1.0, 0.0, 0.0)
ONE = (0.85, 0.32813382897115106, 0.4121021600097862)
OTHER = (0.85, 0.4121021600097862, 0.32813382897115106)


class NeverCalled:
    def group(self, request: EngineRequest) -> EngineResult:
        raise AssertionError("the engine was called with nothing to group")


def themes_at(*sums: tuple[float, ...]) -> State:
    themes = tuple(
        Theme(f"t{number}", ThemeState.ACTIVE, total, 1) for number, total in enumerate(sums, 1)
    )
    return State(themes, {f"old{number}": f"t{number}" for number in range(1, len(sums) + 1)})


def test_equal_distances_are_equal_whatever_the_rounding() -> None:
    distances = cosine_distances(np.asarray([QUERY]), np.asarray([ONE, OTHER]))
    assert abs(float(distances[0, 0] - distances[0, 1])) <= DISTANCE_TOLERANCE
    # Both lie on the bound, and the bound is within the bound.
    assert within(distances, 0.15).all()
    assert list(nearest(distances, 0.15)) == [0]
    assert list(nearest(distances[:, ::-1], 0.15)) == [0]


@pytest.mark.parametrize("sums", [(ONE, OTHER), (OTHER, ONE)])
def test_a_tie_between_centres_goes_to_the_smaller_theme_id(
    sums: tuple[tuple[float, ...], tuple[float, ...]],
) -> None:
    for bound in (0.15, 0.5):
        result = run(themes_at(*sums), Items(["x"], [QUERY]), NeverCalled(), Settings(bound))
        assert result.assigned == (("x", "t1"),)


def test_a_distance_on_the_bound_is_within_it() -> None:
    result = run(themes_at(OTHER), Items(["x"], [QUERY]), NeverCalled(), Settings(0.15))
    assert result.assigned == (("x", "t1"),)
    result = run(themes_at(ONE), Items(["x"], [QUERY]), NeverCalled(), Settings(0.15))
    assert result.assigned == (("x", "t1"),)


def test_a_tiny_centre_keeps_its_direction() -> None:
    # The sum of (1e-200, 1) and (1e-200, -1): its square underflows, its direction does not.
    assert unit_rows(np.asarray([[2e-200, 0.0]])).tolist() == [[1.0, 0.0]]
    assert unit_rows(np.asarray([[3e200, 4e200]]))[0].tolist() == pytest.approx([0.6, 0.8])
    assert unit_rows(np.asarray([[0.0, 0.0]])).tolist() == [[0.0, 0.0]]
    state = State((Theme("t1", ThemeState.ACTIVE, (2e-200, 0.0), 2),), {"up": "t1", "down": "t1"})
    result = run(state, Items(["x"], [[1.0, 0.0]]), NeverCalled(), Settings(0.15))
    assert result.assigned == (("x", "t1"),)


def test_nearest_skips_closed_columns_and_respects_the_bound() -> None:
    distances = np.asarray([[0.3, 0.1, 0.2], [np.inf, np.inf, np.inf], [0.5, 0.6, 0.7]])
    assert list(nearest(distances, 0.4)) == [1, -1, -1]
    assert list(nearest(distances)) == [1, -1, 0]
    assert list(nearest(np.empty((2, 0)), 0.4)) == [-1, -1]


def limits() -> list[int]:
    return [int(pool["num_threads"]) for pool in threadpool_info()]


def test_overlapping_numeric_sections_cannot_lift_each_others_limit() -> None:
    inside_first = threading.Event()
    leave_first = threading.Event()
    second_trying = threading.Event()
    seen: dict[str, list[int]] = {}
    order: list[bool] = []

    def first() -> None:
        with single_thread():
            inside_first.set()
            leave_first.wait(timeout=30)
            seen["first"] = limits()

    def second() -> None:
        inside_first.wait(timeout=30)
        second_trying.set()
        with single_thread():
            # Had this section begun while the first was open, the first would by now have
            # restored the pool to its full size underneath it.
            order.append("first" in seen)
            seen["second"] = limits()

    threads = [threading.Thread(target=first), threading.Thread(target=second)]
    for thread in threads:
        thread.start()
    second_trying.wait(timeout=30)
    # Give the second section every chance to start early, were nothing holding it.
    threads[1].join(timeout=0.5)
    assert "second" not in seen
    leave_first.set()
    for thread in threads:
        thread.join(timeout=30)
    assert order == [True]
    assert set(seen["first"]) == {1}
    assert set(seen["second"]) == {1}


def test_a_numeric_section_may_open_another_on_the_same_thread() -> None:
    with single_thread(), single_thread():
        assert set(limits()) == {1}


def test_a_tie_never_reaches_a_theme_outside_the_bound() -> None:
    # Two centres nearer to each other than the tolerance, one on each side of the bound.
    outside = (0.8499999999985, math.sqrt(1.0 - 0.8499999999985**2))
    inside = (0.84999999999925, math.sqrt(1.0 - 0.84999999999925**2))
    query = [[1.0, 0.0]]
    distances = cosine_distances(np.asarray(query), np.asarray([outside, inside]))
    assert abs(float(distances[0, 0] - distances[0, 1])) <= DISTANCE_TOLERANCE
    assert within(distances, 0.15).tolist() == [[False, True]]
    assert list(nearest(distances, 0.15)) == [1]
    # The smaller id is the one outside the bound, so the tie-break must not reach it.
    result = run(themes_at(outside, inside), Items(["x"], query), NeverCalled(), Settings(0.15))
    assert result.assigned == (("x", "t2"),)
