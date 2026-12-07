from __future__ import annotations

from math import log2
from pathlib import Path

import pytest

from scorefiles import InputError, grouping_scores, run_design
from support import design, figures, labelled, write_experiment


def test_v_measure_homogeneity_completeness_and_purity_by_hand() -> None:
    # Reference a a b b; predicted groups g1 g1 g1 g2. Entropies in bits.
    # H(reference) = 1. Given the groups: g1 holds a,a,b (3 of 4 items), g2 holds b.
    #   H(reference | groups) = 3/4 * H(2/3, 1/3) + 1/4 * 0
    #   homogeneity = 1 - H(reference | groups) / H(reference)
    # H(groups) = H(3/4, 1/4). Given the reference: a is all in g1 (0), b is split 1 and 1 (1 bit).
    #   H(groups | reference) = 1/2 * 0 + 1/2 * 1 = 1/2
    #   completeness = 1 - (1/2) / H(3/4, 1/4)
    # V = 2 * homogeneity * completeness / (homogeneity + completeness)
    # Purity: the largest reference group in g1 has 2 items, in g2 has 1 -> (2 + 1) / 4.
    third = -(2 / 3) * log2(2 / 3) - (1 / 3) * log2(1 / 3)
    quarter = -(3 / 4) * log2(3 / 4) - (1 / 4) * log2(1 / 4)
    homogeneity = 1 - (3 / 4) * third
    completeness = 1 - 0.5 / quarter
    scores = grouping_scores(["a", "a", "b", "b"], ["g1", "g1", "g1", "g2"])
    assert homogeneity == pytest.approx(0.311278, abs=1e-6)
    assert completeness == pytest.approx(0.383689, abs=1e-6)
    assert scores.homogeneity == pytest.approx(homogeneity, abs=1e-12)
    assert scores.completeness == pytest.approx(completeness, abs=1e-12)
    assert scores.v_measure == pytest.approx(0.343712, abs=1e-6)
    assert scores.v_measure == pytest.approx(
        2 * homogeneity * completeness / (homogeneity + completeness), abs=1e-12
    )
    assert scores.purity == 0.75
    assert scores.unassigned_share == 0.0


def test_a_single_group_is_complete_and_not_homogeneous() -> None:
    # Everything in one group tells nothing about the reference: homogeneity 0, so V is 0.
    # One group cannot split a reference group: completeness 1. Purity = 2 of 3.
    scores = grouping_scores(["a", "a", "b"], ["g", "g", "g"])
    assert scores.homogeneity == pytest.approx(0.0, abs=1e-12)
    assert scores.completeness == 1.0
    assert scores.v_measure == pytest.approx(0.0, abs=1e-12)
    assert scores.purity == pytest.approx(2 / 3, abs=1e-12)


def test_unassigned_items_form_one_wrong_group_by_default() -> None:
    # Reference a a b b; groups g g none none. The two unassigned items share one group, so the
    # grouping is {a, a} and {b, b}: V = 1. Purity counts them as wrong: 2 of 4. Share: 2 of 4.
    scores = grouping_scores(["a", "a", "b", "b"], ["g", "g", None, None])
    assert scores.v_measure == pytest.approx(1.0, abs=1e-12)
    assert scores.purity == 0.5
    assert scores.unassigned_share == 0.5


def test_unassigned_items_as_singletons_by_hand() -> None:
    # The grouping is {a, a}, {b}, {b}: every group is pure, homogeneity 1.
    # H(groups) = H(1/2, 1/4, 1/4) = 3/2 bits; b is split 1 and 1, so
    # H(groups | reference) = 1/2 * 1 = 1/2; completeness = 1 - (1/2)/(3/2) = 2/3.
    # V = 2 * 1 * (2/3) / (1 + 2/3) = 4/5. Purity still counts them as wrong: 2 of 4.
    scores = grouping_scores(["a", "a", "b", "b"], ["g", "g", None, None], unassigned="singletons")
    assert scores.homogeneity == pytest.approx(1.0, abs=1e-12)
    assert scores.completeness == pytest.approx(2 / 3, abs=1e-12)
    assert scores.v_measure == pytest.approx(0.8, abs=1e-12)
    assert scores.purity == 0.5


def test_purity_with_one_unassigned_item_by_hand() -> None:
    # Groups: g1 holds a,a (2), g2 holds b,b (2), one b is unassigned (0) -> 4 of 5.
    scores = grouping_scores(["a", "a", "b", "b", "b"], ["g1", "g1", None, "g2", "g2"])
    assert scores.purity == 0.8
    # A count over a count: 1 of 5 is the float 0.2 itself, so a bound of 0.2 is met.
    assert scores.unassigned_share == 0.2


def test_everything_unassigned() -> None:
    scores = grouping_scores(["a", "b"], [None, None])
    assert scores.purity == 0.0
    assert scores.unassigned_share == 1.0


def test_runner_scores_groups_and_counts(tmp_path: Path) -> None:
    measures = ["v_measure", "purity", "unassigned_share"]
    path = write_experiment(
        tmp_path,
        design("grouping", measures),
        {
            "reference.jsonl": labelled(["a", "a", "b", "b", "b"], "group"),
            "a.jsonl": labelled(["g1", "g1", None, "g2", "g2"], "group"),
        },
    )
    results = run_design(path)
    # Groups {a, a}, {b}, {b, b} are all pure: homogeneity 1.
    # H(groups) = H(2/5, 1/5, 2/5) = 1.521928 bits; b is split 1 and 2, H(1/3, 2/3) = 0.918296,
    # so H(groups | reference) = 3/5 * 0.918296 = 0.550978; completeness = 1 - 0.362026 = 0.637974.
    # V = 2 * 0.637974 / 1.637974 = 0.778979.
    found = figures(results)
    assert found["v_measure"] == pytest.approx(0.778979, abs=1e-6)
    assert found["purity"] == 0.8
    assert found["unassigned_share"] == 0.2
    assert results["design"]["options"] == {"unassigned": "one_group"}
    assert results["systems"][0]["counts"] == {
        "items": 5,
        "unassigned": 1,
        "reference_groups": 2,
        "predicted_groups": 2,
    }
    assert results["systems"][0]["items"][2] == {"id": "i2", "reference": "b", "group": None}


def test_runner_refuses_a_group_that_is_not_text(tmp_path: Path) -> None:
    path = write_experiment(
        tmp_path,
        design("grouping", ["purity"]),
        {
            "reference.jsonl": labelled(["a", "b"], "group"),
            "a.jsonl": labelled(["g1", 4], "group"),
        },
    )
    with pytest.raises(InputError, match=r"a\.jsonl: id 'i1' needs a group"):
        run_design(path)
