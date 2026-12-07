from __future__ import annotations

from fractions import Fraction
from pathlib import Path
from typing import Any, cast

import numpy as np
import pytest

from scorefiles import mean_interval, paired_mean_difference, run_design
from scorefiles.bootstrap import _draw, interval, resamples
from support import design, labelled, write_experiment

VALUES = [1.0, 0.0, 1.0, 1.0, 0.0, 1.0, 0.0, 1.0]
# Worked out apart from the package (one raw PCG64 value at a time, exact fractions) for
# seed 7; they hold wherever numpy keeps the raw stream of PCG64.
PINNED_FIRST_RESAMPLE = [3, 5, 2, 2, 5, 4, 0, 5]
# The paired interval of B minus VALUES: its low end is -121/320.
PINNED_PAIRED_INTERVAL = (-0.378125, 0.625)
PINNED_INTERVAL = (0.25, 0.875)


def test_the_first_resample_is_pinned_by_seed() -> None:
    # Pinned: a change of generator, of integer width or of platform would move these indices.
    first = next(iter(resamples(8, seed=7, repeats=1)))
    assert first.dtype == np.int64
    assert first.tolist() == PINNED_FIRST_RESAMPLE
    # Those items of VALUES are 1 1 1 1 1 0 1 1, so the first resampled mean is 7/8.
    assert sum(VALUES[index] for index in PINNED_FIRST_RESAMPLE) / 8 == 0.875


def test_an_interval_is_pinned_by_seed() -> None:
    assert mean_interval(VALUES, seed=7, repeats=200) == pytest.approx(PINNED_INTERVAL, abs=1e-12)


def test_the_same_seed_gives_the_same_interval_and_another_seed_does_not() -> None:
    values = [float(index % 3 == 0) for index in range(40)]
    assert mean_interval(values, 11, 300) == mean_interval(values, 11, 300)
    # Intervals of a coarse measure can coincide, so the seeds are told apart by their resamples.
    first, other = (next(iter(resamples(40, seed, 1))).tolist() for seed in (11, 12))
    assert first != other


def test_an_interval_of_equal_values_has_no_width() -> None:
    # Every resample of equal values has the same mean, so both ends are that value.
    assert mean_interval([0.25] * 6, seed=1, repeats=50) == (0.25, 0.25)


def test_a_paired_difference_of_a_constant_shift_has_no_width() -> None:
    # Each item differs by 1/4, so every resample's difference of means is exactly 1/4.
    system = [0.5, 0.75, 1.0, 0.25]
    baseline = [0.25, 0.5, 0.75, 0.0]
    difference, (low, high) = paired_mean_difference(system, baseline, seed=5, repeats=100)
    assert difference == 0.25
    assert (low, high) == (0.25, 0.25)


def test_a_paired_difference_uses_the_same_resamples_for_both_systems() -> None:
    # Unpaired resampling would give a system minus itself an interval with width.
    difference, span = paired_mean_difference(VALUES, VALUES, seed=5, repeats=100)
    assert difference == 0.0
    assert span == (0.0, 0.0)


def test_paired_difference_needs_the_same_items() -> None:
    with pytest.raises(ValueError, match="same items"):
        paired_mean_difference([1.0], [1.0, 0.0], seed=1, repeats=10)


def test_runner_intervals_match_the_library_function(tmp_path: Path) -> None:
    reference = ["x", "y", "x", "x", "y", "x", "y", "x"]
    right = ["x", "x", "x", "x", "x", "x", "x", "x"]
    left = ["x", "y", "x", "y", "y", "y", "y", "x"]
    document = design(
        "classification",
        ["accuracy"],
        labels=["x", "y"],
        systems=[
            {"name": "a", "predictions": "a.jsonl"},
            {"name": "b", "predictions": "b.jsonl"},
        ],
        comparisons=[{"system": "b", "baseline": "a"}],
        bootstrap={"seed": 7, "repeats": 200},
    )
    files = {
        "reference.jsonl": labelled(reference),
        "a.jsonl": labelled(right),
        "b.jsonl": labelled(left),
    }
    results = run_design(write_experiment(tmp_path, document, files))
    # System a is right exactly where VALUES is 1, so its accuracy interval is the pinned one.
    measure = results["systems"][0]["measures"][0]
    assert measure["value"] == 0.625
    assert (measure["interval"]["low"], measure["interval"]["high"]) == pytest.approx(
        PINNED_INTERVAL, abs=1e-12
    )
    # b is right on 6 of 8 and a on 5 of 8: the difference is 1/8.
    compared = results["comparisons"][0]["measures"][0]
    assert compared["difference"] == 0.125
    assert (compared["interval"]["low"], compared["interval"]["high"]) == pytest.approx(
        PINNED_PAIRED_INTERVAL, abs=1e-12
    )
    assert compared["interval_includes_zero"] is True


B = [1.0, 1.0, 1.0, 0.0, 1.0, 0.0, 1.0, 1.0]


def _reference_resample(stream: np.random.PCG64, n: int) -> list[int]:
    """One raw value at a time in whole-number arithmetic: the rule the package must follow."""
    indices: list[int] = []
    while len(indices) < n:
        raw = int(stream.random_raw())
        if raw >= 2**64 % n:
            indices.append(raw % n)
    return indices


def _reference_percentile(values: list[Fraction], fraction: Fraction) -> Fraction:
    ordered = sorted(values)
    position = (len(ordered) - 1) * fraction
    lower = int(position)
    upper = min(lower + 1, len(ordered) - 1)
    return ordered[lower] + (ordered[upper] - ordered[lower]) * (position - lower)


@pytest.mark.parametrize(("n", "seed"), [(8, 7), (3, 1), (1, 5), (1000, 2), (7, 2**70)])
def test_resamples_follow_the_raw_stream_with_rejection(n: int, seed: int) -> None:
    stream = np.random.PCG64(seed)
    expected = [_reference_resample(stream, n) for _ in range(5)]
    assert [draw.tolist() for draw in resamples(n, seed, 5)] == expected


def test_raw_values_under_the_bound_are_skipped() -> None:
    class Stream:
        """Hands out chosen raw values in the sizes asked for."""

        def __init__(self, values: list[int]) -> None:
            self.values = values

        def random_raw(self, size: int) -> np.ndarray[Any, np.dtype[np.uint64]]:
            taken, self.values = self.values[:size], self.values[size:]
            return np.array(taken, dtype=np.uint64)

    # For n = 3 the bound is 2**64 mod 3 = 1, so the raw value 0 is skipped: without that,
    # index 0 would come up for one raw value more than indices 1 and 2.
    assert 2**64 % 3 == 1
    stream = Stream([0, 4, 5, 0, 7, 2**64 - 1, 9])
    assert _draw(cast(Any, stream), 3).tolist() == [4 % 3, 5 % 3, 7 % 3]
    assert stream.values == [2**64 - 1, 9]
    assert _draw(cast(Any, stream), 1).tolist() == [0]


def test_the_intervals_are_the_ones_worked_out_apart_from_the_package() -> None:
    stream = np.random.PCG64(7)
    means: list[Fraction] = []
    differences: list[Fraction] = []
    for _ in range(200):
        indices = _reference_resample(stream, 8)
        means.append(Fraction(sum(int(VALUES[i]) for i in indices), 8))
        differences.append(Fraction(sum(int(B[i]) - int(VALUES[i]) for i in indices), 8))
    low, high = Fraction(25, 1000), Fraction(975, 1000)
    assert _reference_percentile(means, low) == Fraction(1, 4)
    assert _reference_percentile(means, high) == Fraction(7, 8)
    assert _reference_percentile(differences, low) == Fraction(-121, 320)
    assert _reference_percentile(differences, high) == Fraction(5, 8)
    assert PINNED_INTERVAL == (1 / 4, 7 / 8)
    assert PINNED_PAIRED_INTERVAL == (-121 / 320, 5 / 8)


def test_the_paired_interval_is_pinned_by_seed() -> None:
    # B is right on 6 of 8 and VALUES on 5 of 8: the difference is 1/8.
    difference, span = paired_mean_difference(B, VALUES, seed=7, repeats=200)
    assert difference == 0.125
    assert span == pytest.approx(PINNED_PAIRED_INTERVAL, abs=1e-12)


def test_percentiles_interpolate_between_neighbours() -> None:
    # Five values: position 4 * 0.025 = 0.1 between 1 and 2, and 4 * 0.975 = 3.9 between 4 and 5.
    low, high = interval(np.array([5.0, 1.0, 4.0, 2.0, 3.0]))
    assert (low, high) == pytest.approx((1.1, 4.9), abs=1e-12)
    assert interval(np.array([2.0])) == (2.0, 2.0)
