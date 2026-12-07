"""One scripted history: a first run, a merge, a split, a move and three later runs.

Every later batch brings three items that only the rules can place: each is far from, or
nearer to another theme than, the theme its rule ties it to.

Run as a script it prints the result of every step as JSON, for the cross-process test.
"""

import sys
from dataclasses import dataclass, replace

from stable_themes import (
    Items,
    KMeansEngine,
    MustLink,
    RunResult,
    State,
    add_rule,
    merge_themes,
    move_items,
    run,
    split_theme,
)
from synthetic import AXIS, NEAR, SETTINGS, cluster, direction, gather, join, pick, spot

# Two halves of one theme, close enough that a first run finds them as one group.
HALF_ONE = direction((2, 1.0))
HALF_TWO = direction((2, 1.0), (3, 0.25))


@dataclass(frozen=True)
class History:
    first: RunResult
    edited: State
    later: tuple[RunResult, ...]
    theme_a: str
    theme_near: str
    theme_c: str
    theme_r: str
    part_one: str
    part_two: str
    moved: str


def first_items() -> Items:
    return gather(
        cluster("a", AXIS[0], 12, seed=1),
        cluster("n", NEAR, 12, seed=2),
        cluster("c1", HALF_ONE, 8, seed=3),
        cluster("c2", HALF_TWO, 8, seed=4),
        cluster("r", AXIS[5], 12, seed=5),
    )


def later_items(step: int) -> Items:
    """New data for a later run: more of every old cluster and one cluster never seen."""
    fresh = gather(
        cluster(f"a{step}", AXIS[0], 5, seed=10 * step + 1),
        cluster(f"n{step}", NEAR, 5, seed=10 * step + 2),
        cluster(f"c1x{step}", HALF_ONE, 5, seed=10 * step + 3),
        cluster(f"c2x{step}", HALF_TWO, 5, seed=10 * step + 4),
        cluster(f"r{step}", AXIS[5], 5, seed=10 * step + 5),
        cluster(f"new{step}", AXIS[7 + step], 9, seed=10 * step + 6),
    )
    return join(
        fresh,
        # Tied to an item of the merged theme, but far from every theme.
        spot(f"kin-merge-{step}", AXIS[11 + step]),
        # Tied to an item of the second part, but lying on the first part.
        spot(f"kin-split-{step}", HALF_ONE),
        # Tied to the moved item, but lying on the theme it was moved out of.
        spot(f"kin-move-{step}", AXIS[5]),
    )


def play(*, obey_rules: bool = True) -> History:
    """The history. With `obey_rules` off, each later run is given no rules at all."""
    items = first_items()
    first = run(State(), items, KMeansEngine(), SETTINGS, groups=4)
    where = first.state.assignments
    theme_a, theme_near = where["a-000"], where["n-000"]
    theme_c, theme_r = where["c1-000"], where["r-000"]
    state = merge_themes(first.state, "merge-1", into=theme_a, merged=theme_near)
    part_one = [item for item in items.ids if item.startswith("c1-")]
    part_two = [item for item in items.ids if item.startswith("c2-")]
    state, (one, two) = split_theme(
        state, "split-1", theme=theme_c, parts=[pick(items, part_one), pick(items, part_two)]
    )
    state = move_items(state, "move-1", theme=one, items=pick(items, ["r-000"]))
    for step in (1, 2, 3):
        state = add_rule(state, MustLink(f"kin-merge-{step}", ("n-000", f"kin-merge-{step}")))
        state = add_rule(state, MustLink(f"kin-split-{step}", ("c2-000", f"kin-split-{step}")))
        state = add_rule(state, MustLink(f"kin-move-{step}", ("r-000", f"kin-move-{step}")))
    edited = state
    later: list[RunResult] = []
    for step in (1, 2, 3):
        given = state if obey_rules else replace(state, rules=())
        result = run(given, later_items(step), KMeansEngine(), SETTINGS, groups=1)
        later.append(result)
        state = result.state
    return History(
        first=first,
        edited=edited,
        later=tuple(later),
        theme_a=theme_a,
        theme_near=theme_near,
        theme_c=theme_c,
        theme_r=theme_r,
        part_one=one,
        part_two=two,
        moved="r-000",
    )


def transcript() -> str:
    history = play()
    return "\n".join(result.to_json() for result in (history.first, *history.later)) + "\n"


if __name__ == "__main__":
    sys.stdout.write(transcript())
