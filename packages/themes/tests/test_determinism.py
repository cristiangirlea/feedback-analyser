"""The same input gives the same output, byte for byte."""

import os
import subprocess
import sys
from pathlib import Path

import numpy as np

from scenario import first_items, transcript
from stable_themes import Items, KMeansEngine, State, run
from synthetic import SETTINGS


def test_same_output_twice_in_one_process() -> None:
    assert transcript() == transcript()


def test_same_output_in_two_processes() -> None:
    script = Path(__file__).with_name("scenario.py")
    outputs = []
    for hash_seed in ("1", "2"):
        # Different hash seeds would show any dependence on set or dict order.
        environment = {**os.environ, "PYTHONHASHSEED": hash_seed}
        done = subprocess.run(
            [sys.executable, str(script)], capture_output=True, check=True, env=environment
        )
        outputs.append(done.stdout)
    assert outputs[0] == outputs[1]
    assert outputs[0].decode("utf-8") == transcript()


def test_input_order_does_not_change_the_output() -> None:
    given = first_items()
    order = np.random.default_rng(7).permutation(len(given))
    # The same rows both times, so only their order differs.
    items = Items(given.ids, given.vectors)
    shuffled = Items([given.ids[n] for n in order], given.vectors[order])
    straight = run(State(), items, KMeansEngine(), SETTINGS, groups=4)
    mixed = run(State(), shuffled, KMeansEngine(), SETTINGS, groups=4)
    assert straight.to_json() == mixed.to_json()


def test_new_theme_ids_come_from_the_members() -> None:
    items = first_items()
    result = run(State(), items, KMeansEngine(), SETTINGS, groups=4)
    again = run(State(), items, KMeansEngine(seed=99), SETTINGS, groups=4)
    assert result.new_themes == again.new_themes
    assert all(name.startswith("th_") for name in result.new_themes)
