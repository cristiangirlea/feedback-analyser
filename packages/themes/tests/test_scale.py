"""A large run stays within a stated amount of memory and time."""

import time
import tracemalloc

import numpy as np
import pytest

from stable_themes import (
    CannotLink,
    EngineRequest,
    EngineResult,
    Items,
    MustLink,
    Rule,
    Settings,
    State,
    Theme,
    ThemeState,
    run,
)
from stable_themes._index import RuleIndex

ITEMS = 100_000
THEMES = 5_000
DIMENSIONS = 8
# One full distance matrix here would be 4 GB; the bound leaves no room for one.
PEAK_BYTES = 200 * 1024 * 1024
SECONDS = 300.0


class LeavesOut:
    """An engine that groups nothing, so the test measures the layer alone."""

    def __init__(self) -> None:
        self.requests: list[EngineRequest] = []

    def group(self, request: EngineRequest) -> EngineResult:
        self.requests.append(request)
        return EngineResult((), request.ids)


def unit(generator: np.random.Generator, count: int) -> np.ndarray:
    points = generator.standard_normal((count, DIMENSIONS))
    return np.asarray(points / np.linalg.norm(points, axis=1, keepdims=True))


@pytest.mark.scale
def test_a_hundred_thousand_items_against_five_thousand_themes() -> None:
    generator = np.random.default_rng(5)
    centres = unit(generator, THEMES)
    themes = tuple(
        Theme(f"theme-{number:05d}", ThemeState.ACTIVE, tuple(map(float, centre)), 1)
        for number, centre in enumerate(centres)
    )
    assignments = {f"seed-{number:05d}": f"theme-{number:05d}" for number in range(THEMES)}
    ids = [f"item-{number:06d}" for number in range(ITEMS)]
    rules: tuple[Rule, ...] = (
        # A chain in which every link brings in a smaller id than any before it.
        *(
            MustLink(f"chain-{number:05d}", (ids[number], ids[number + 1]))
            for number in range(19_999, -1, -1)
        ),
        # Ten thousand sides: as pairs this one rule would be fifty million constraints.
        CannotLink("apart", tuple((item,) for item in ids[30_000:40_000])),
        # Two sides spread over thousands of themes.
        CannotLink("sides", (tuple(ids[40_000:45_000]), tuple(ids[45_000:50_000]))),
    )
    state = State(themes, assignments, rules)
    items = Items(ids, unit(generator, ITEMS))
    engine = LeavesOut()

    tracemalloc.start()
    started = time.perf_counter()
    result = run(state, items, engine, Settings(bound=0.15))
    seconds = time.perf_counter() - started
    _, peak = tracemalloc.get_traced_memory()
    tracemalloc.stop()

    assert peak < PEAK_BYTES, f"peak memory was {peak / 1024 / 1024:.0f} MiB"
    assert seconds < SECONDS, f"the run took {seconds:.0f} s"
    # The run did real work: most items found a theme and the rest reached the engine.
    assert len(result.assigned) > ITEMS // 2
    assert len(result.assigned) + len(result.unassigned) == ITEMS
    (request,) = engine.requests
    # Constraints reach the engine one per rule, never as a product of pairs.
    assert len(request.cannot_link) <= 2
    assert len(request.must_link) <= 1
    # The chain is one block: its twenty thousand and one items ended in one place.
    placed = dict(result.assigned)
    assert len({placed.get(item) for item in ids[:20_001]}) == 1
    # No two sides of the many-sided rule share a theme.
    sided = [placed[item] for item in ids[30_000:40_000] if item in placed]
    assert len(sided) == len(set(sided))
    assert len(result.merge_suggestions) <= 1000


@pytest.mark.scale
def test_the_end_of_run_check_of_a_long_chain_is_linear(monkeypatch: pytest.MonkeyPatch) -> None:
    ids = [f"item-{number:06d}" for number in range(ITEMS)]
    rules: tuple[Rule, ...] = tuple(
        MustLink(f"chain-{number:06d}", (ids[number], ids[number + 1]))
        for number in range(ITEMS - 1)
    )
    items = Items(ids, unit(np.random.default_rng(6), ITEMS))
    listed = 0
    linked_by = RuleIndex.linked_by

    def counting(self: RuleIndex, item: str) -> tuple[str, ...]:
        nonlocal listed
        found = linked_by(self, item)
        listed += len(found)
        return found

    monkeypatch.setattr(RuleIndex, "linked_by", counting)
    started = time.perf_counter()
    result = run(State(rules=rules), items, LeavesOut(), Settings(bound=0.15))
    seconds = time.perf_counter() - started

    assert result.unassigned == tuple(ids)
    # Listing the block's rule ids once per item would be ten thousand million of them.
    assert listed <= 2 * (len(ids) + len(rules)), f"{listed} rule ids were listed"
    assert seconds < SECONDS, f"the run took {seconds:.0f} s"
