"""The layer works in blocks and copies no vectors, and returns what it returned before."""

import math
import os
import subprocess
import sys
from typing import Any

import numpy as np
import pytest

import stable_themes.layer as layer
from stable_themes import (
    EngineRequest,
    EngineResult,
    InputError,
    Items,
    KMeansEngine,
    Settings,
    State,
    Theme,
    ThemeState,
    regroup,
    run,
)
from stable_themes._numeric import unit_rows
from stable_themes.items import ROWS_AT_ONCE
from stable_themes.state import VectorSum
from synthetic import AXIS, SETTINGS, cluster, gather


def scattered(count: int, dimensions: int, seed: int, kind: Any) -> Any:
    points = np.random.default_rng(seed).standard_normal((count, dimensions))
    return (points / np.linalg.norm(points, axis=1, keepdims=True)).astype(kind)


def names(count: int) -> list[str]:
    return [f"item-{number:05d}" for number in range(count)]


@pytest.mark.parametrize("kind", [np.float32, np.float64])
def test_items_keep_the_array_they_are_given(kind: Any) -> None:
    given = scattered(50, 8, seed=1, kind=kind)
    items = Items(names(50), given)
    assert np.shares_memory(items.source, given)
    assert items.source.dtype == kind
    assert not items.source.flags.writeable
    # The caller's own array is not locked by it.
    assert given.flags.writeable


def test_items_give_the_same_rows_as_a_whole_copy_would() -> None:
    count = 2 * ROWS_AT_ONCE + 77
    given = scattered(count, 12, seed=2, kind=np.float32)
    ids = names(count)
    order = np.random.default_rng(3).permutation(count)
    items = Items([ids[int(n)] for n in order], given[order])
    # What the layer held before: every row widened and scaled in one piece.
    whole = unit_rows(np.array(given, dtype=np.float64))
    assert items.ids == tuple(ids)
    assert np.array_equal(items.vectors, whole)
    assert np.array_equal(items.rows(ids[5:900]), whole[5:900])
    assert np.array_equal(given[order][items.places(ids)], given)
    assert not items.vectors.flags.writeable


def test_items_refuse_what_they_refused_before() -> None:
    good = scattered(ROWS_AT_ONCE + 5, 4, seed=4, kind=np.float64)
    ids = names(len(good))
    late = good.copy()
    late[-1] = np.nan
    late[0] *= 2.0
    # A value that is not finite is named first, though a row before it is not a unit.
    with pytest.raises(InputError, match="finite"):
        Items(ids, late)
    long = good.copy()
    long[-2] *= 1.01
    with pytest.raises(InputError, match=f"'{ids[-2]}' is not a unit vector"):
        Items(ids, long)


class Watching:
    """An engine that takes row numbers, records its request and groups nothing."""

    takes_row_numbers = True

    def __init__(self) -> None:
        self.seen: list[EngineRequest] = []

    def group(self, request: EngineRequest) -> EngineResult:
        self.seen.append(request)
        return EngineResult((), request.ids)


def test_an_engine_that_takes_row_numbers_is_handed_the_callers_array() -> None:
    given = scattered(40, 8, seed=5, kind=np.float32)
    ids = names(40)
    order = np.random.default_rng(6).permutation(40)
    engine = Watching()
    run(State(), Items([ids[int(n)] for n in order], given[order]), engine, SETTINGS)
    (request,) = engine.seen
    assert request.ids == tuple(ids)
    assert request.vectors.dtype == np.float32
    assert request.rows is not None
    assert np.array_equal(request.vectors[request.rows], given)
    assert not request.vectors.flags.writeable


def test_a_large_group_sums_to_what_it_summed_to_in_one_piece() -> None:
    count = 2 * ROWS_AT_ONCE + 301
    ids, points = cluster("a", AXIS[0], count, seed=7)
    items = Items(ids, points)
    result = run(State(), items, KMeansEngine(), SETTINGS, groups=1)
    (theme,) = result.state.themes
    # Rows are added one after the other, whether read in one block or in several.
    assert theme.vector_sum == tuple(items.vectors.sum(axis=0).tolist())
    again = regroup(result.state, items, KMeansEngine(), SETTINGS, groups=1)
    assert again.state.themes == result.state.themes


def test_many_small_groups_sum_as_they_did_at_once() -> None:
    engine = Watching()
    parts = [cluster(f"c{number:04d}", AXIS[number % 16], 3, seed=number) for number in range(1500)]
    items = gather(*parts)
    state = State(
        (Theme("t", ThemeState.ACTIVE, tuple(AXIS[0].tolist()), 1),), {"seed-item": "t"}, ()
    )
    result = run(state, items, engine, SETTINGS)
    # One in sixteen clusters lies on the theme; each item joins it by its own distance.
    assert len(result.assigned) == 3 * len([n for n in range(1500) if n % 16 == 0])
    assert len(engine.seen[0].ids) == len(items) - len(result.assigned)


def themes_in_a_ring(count: int) -> State:
    angles = np.linspace(0.0, 3.0, count)
    themes = tuple(
        Theme(f"theme-{number:03d}", ThemeState.ACTIVE, (np.cos(angle), np.sin(angle)), 1)
        for number, angle in enumerate(angles)
    )
    return State(themes, {f"seed-{n:03d}": f"theme-{n:03d}" for n in range(count)}, ())


def test_merge_suggestions_in_blocks_are_the_ones_made_at_once(
    monkeypatch: pytest.MonkeyPatch,
) -> None:
    state = themes_in_a_ring(90)
    nothing = Items([], [])
    at_once = run(state, nothing, Watching(), Settings(bound=0.01)).merge_suggestions
    # So small a block that centres are read a few rows and a few columns at a time.
    monkeypatch.setattr(layer, "BLOCK_CELLS", 64)
    in_blocks = run(state, nothing, Watching(), Settings(bound=0.01)).merge_suggestions
    assert len(at_once) > 100
    assert [pair.themes for pair in in_blocks] == [pair.themes for pair in at_once]
    assert [pair.distance for pair in in_blocks] == pytest.approx(
        [pair.distance for pair in at_once], abs=1e-12
    )


def themes_at_one_distance() -> State:
    """Seventeen themes, sixteen of them at one distance from the first in exact arithmetic.

    The sixteen are one vector turned round by an even number of places and the first is
    constant, so their products with it are one number that a library may round in
    several ways, by the shape of the block it is computed in.
    """
    flat = np.full(256, 1 / 16)
    half = np.random.default_rng(4).normal(size=128)
    wave = np.empty(256)
    wave[0::2], wave[1::2] = half, -half
    wave = wave / math.sqrt(np.einsum("i,i->", wave, wave))
    rows = [flat, *(np.roll(0.8 * flat + 0.6 * wave, 2 * turn) for turn in range(16))]
    themes = tuple(
        Theme(f"t{number:02d}", ThemeState.ACTIVE, tuple(row.tolist()), 1)
        for number, row in enumerate(rows)
    )
    return State(themes, {f"seed-{n:02d}": f"t{n:02d}" for n in range(17)}, ())


@pytest.mark.parametrize("cells", [2**21, 1024, 64])
def test_merge_suggestions_at_one_distance_come_in_order_of_id(
    monkeypatch: pytest.MonkeyPatch, cells: int
) -> None:
    monkeypatch.setattr(layer, "BLOCK_CELLS", cells)
    state = themes_at_one_distance()
    found = run(state, Items([], []), Watching(), Settings(bound=0.25)).merge_suggestions
    # Whatever the blocks, and so however the products round: the order of the ids.
    assert [pair.themes for pair in found] == [("t00", f"t{n:02d}") for n in range(1, 17)]


def test_more_ties_than_the_cap_are_cut_in_order_of_id(monkeypatch: pytest.MonkeyPatch) -> None:
    state = themes_at_one_distance()
    monkeypatch.setattr(layer, "MERGE_SUGGESTION_CAP", 5)
    for cells in (2**21, 64):
        monkeypatch.setattr(layer, "BLOCK_CELLS", cells)
        found = run(state, Items([], []), Watching(), Settings(bound=0.25)).merge_suggestions
        assert [pair.themes for pair in found] == [("t00", f"t{n:02d}") for n in range(1, 6)]


def mirrored_request(kind: str, seed: int) -> str:
    """Code that builds a request on which k-means on several threads may land elsewhere.

    Two mirrored clouds, a small third group, and a cannot-link between the last two rows.
    """
    return (
        "import numpy as np\n"
        "from stable_themes import CannotLinkConstraint, EngineRequest, KMeansEngine\n"
        f"g = np.random.default_rng({seed})\n"
        "rows = np.column_stack((np.ones(350), g.normal(0, 0.15, 350), g.normal(0, 0.15, 350)))\n"
        "rows /= np.linalg.norm(rows, axis=1, keepdims=True)\n"
        "back = rows[g.permutation(350)] * np.asarray([-1.0, 1.0, 1.0])\n"
        f"v = np.vstack((rows, back, np.tile([0.0, 1.0, 0.0], (18, 1)))).astype(np.{kind})\n"
        "ids = tuple(f'i{n:04d}' for n in range(len(v)))\n"
        "apart = (CannotLinkConstraint('apart', ((ids[-2],), (ids[-1],))),)\n"
        "request = EngineRequest(ids, v, 3, 0.15, cannot_link=apart)\n"
    )


@pytest.mark.parametrize(
    ("kind", "seed"),
    [
        ("float64", 1),
        ("float64", 2),
        ("float64", 4),
        ("float32", 4),
        ("float32", 2),
        ("float32", 15),
    ],
)
def test_the_plain_engines_first_call_is_like_its_second(kind: str, seed: int) -> None:
    code = mirrored_request(kind, seed) + (
        "import sys\n"
        "from threadpoolctl import threadpool_info\n"
        "first = KMeansEngine().group(request)\n"
        "second = KMeansEngine().group(request)\n"
        "assert 'sklearn' in sys.modules and len(threadpool_info()) > 1\n"
        "sys.exit(0 if first == second else 3)\n"
    )
    # A fresh interpreter: the library and its thread pools are loaded by the first call.
    environment = {**os.environ, "OMP_NUM_THREADS": "4", "OPENBLAS_NUM_THREADS": "4"}
    done = subprocess.run([sys.executable, "-c", code], check=False, env=environment)
    assert done.returncode == 0


def test_the_plain_engine_is_limited_inside_a_run_that_loaded_it_late() -> None:
    code = (
        "import sys, numpy as np\n"
        "from threadpoolctl import threadpool_info\n"
        "import sklearn.cluster as cluster\n"
        "import stable_themes as st\n"
        "seen = []\n"
        "fit = cluster.KMeans.fit\n"
        "def watching(self, *a, **k):\n"
        "    seen.extend(pool['num_threads'] for pool in threadpool_info())\n"
        "    return fit(self, *a, **k)\n"
        "cluster.KMeans.fit = watching\n"
        "v = np.eye(6)\n"
        "st.run(st.State(), st.Items(list('abcdef'), v), st.KMeansEngine(), "
        "st.Settings(bound=0.2), groups=2)\n"
        "sys.exit(0 if seen and set(seen) == {1} else 3)\n"
    )
    environment = {**os.environ, "OMP_NUM_THREADS": "4", "OPENBLAS_NUM_THREADS": "4"}
    assert (
        subprocess.run([sys.executable, "-c", code], check=False, env=environment).returncode == 0
    )


def test_a_vector_sum_reads_and_compares_like_a_tuple() -> None:
    theme = Theme("t", ThemeState.ACTIVE, (0.6, 0.8), 1)
    held = theme.vector_sum
    assert isinstance(held, VectorSum)
    assert held == (0.6, 0.8)
    assert tuple.__eq__((0.6, 0.8), held) is NotImplemented
    assert held != (0.6, 0.9)
    assert held != [0.6, 0.8]
    assert hash(held) == hash((0.6, 0.8))
    assert (len(held), held[1], held[:1], list(held)) == (2, 0.8, (0.6,), [0.6, 0.8])
    assert repr(held) == "(0.6, 0.8)"
    assert theme == Theme("t", ThemeState.ACTIVE, np.asarray([0.6, 0.8]).tolist(), 1)
    assert np.asarray(held).tolist() == [0.6, 0.8]
    # It cannot be changed through the array it shows.
    with pytest.raises(ValueError, match="read-only"):
        held.array[0] = 1.0
    with pytest.raises(InputError, match="finite"):
        Theme("t", ThemeState.ACTIVE, VectorSum(np.asarray([np.nan, 1.0])), 1)
    with pytest.raises(InputError):
        Theme("t", ThemeState.ACTIVE, (True, 1.0), 1)


def test_importing_the_package_does_not_load_the_plain_engines_library() -> None:
    code = (
        "import sys, numpy as np, stable_themes as st\n"
        "v = np.eye(4)\n"
        "st.run(st.State(), st.Items(list('abcd'), v), st.BoundEngine(), st.Settings(bound=0.2))\n"
        "sys.exit(1 if 'sklearn' in sys.modules or 'scipy' in sys.modules else 0)\n"
    )
    assert subprocess.run([sys.executable, "-c", code], check=False).returncode == 0
