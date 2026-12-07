from __future__ import annotations

from math import log2
from pathlib import Path
from typing import Any, cast

import pytest

from scorefiles import InputError, hit_at_k, ndcg_at_k, reciprocal_rank_at_k, run_design
from scorefiles.retrieval import MAX_GRADE
from support import design, figures, run_cli, write_experiment

MEASURES = ["hit_rate", "mrr", "ndcg", "no_answer_returned_share"]


def test_hit_and_reciprocal_rank_by_hand() -> None:
    # The relevant id is second of three: a hit, reciprocal rank 1/2.
    assert hit_at_k(["d1", "d2", "d3"], {"d2": 1}, 3) == 1.0
    assert reciprocal_rank_at_k(["d1", "d2", "d3"], {"d2": 1}, 3) == 0.5
    # The relevant id is fourth and k is 3: outside the cut, so no hit and rank 0.
    assert hit_at_k(["d7", "d8", "d9", "d6"], {"d6": 1}, 3) == 0.0
    assert reciprocal_rank_at_k(["d7", "d8", "d9", "d6"], {"d6": 1}, 3) == 0.0
    # Two relevant ids: the first one found sets the rank, here third -> 1/3.
    assert reciprocal_rank_at_k(["x", "y", "d2", "d1"], {"d1": 1, "d2": 1}, 10) == 1 / 3


def test_an_empty_list_scores_zero() -> None:
    assert hit_at_k([], {"d1": 1}, 3) == 0.0
    assert reciprocal_rank_at_k([], {"d1": 1}, 3) == 0.0
    assert ndcg_at_k([], {"d1": 1}, 3) == 0.0


def test_ndcg_binary_by_hand() -> None:
    # One relevant id at rank 2: DCG = 1/log2(3); ideal puts it first: 1/log2(2) = 1.
    assert ndcg_at_k(["d1", "d2", "d3"], {"d2": 1}, 3) == pytest.approx(0.630930, abs=1e-6)
    assert ndcg_at_k(["d1", "d2", "d3"], {"d2": 1}, 3) == pytest.approx(1 / log2(3), abs=1e-12)
    # Relevant at ranks 1 and 3: DCG = 1 + 1/log2(4) = 1.5; ideal ranks 1 and 2: 1 + 1/log2(3)
    # = 1.630930; NDCG = 1.5 / 1.630930 = 0.919721.
    assert ndcg_at_k(["d1", "d2", "d3"], {"d1": 1, "d3": 1}, 3) == pytest.approx(0.919721, abs=1e-6)


def test_ndcg_graded_by_hand() -> None:
    # Grades d1 3, d2 1, d3 2; ranked d2 d1 d4 d3 with k 3, so d3 is outside the cut.
    # DCG = 1/log2(2) + 3/log2(3) + 0/log2(4) = 1 + 1.892789 = 2.892789
    # Ideal order 3, 2, 1: 3/1 + 2/log2(3) + 1/log2(4) = 3 + 1.261860 + 0.5 = 4.761860
    # NDCG = 2.892789 / 4.761860 = 0.607491
    grades = {"d1": 3, "d2": 1, "d3": 2}
    assert ndcg_at_k(["d2", "d1", "d4", "d3"], grades, 3) == pytest.approx(0.607491, abs=1e-6)


def test_k_larger_than_the_list() -> None:
    # One id returned, k 10, two relevant: DCG = 1; ideal = 1 + 1/log2(3) = 1.630930 -> 0.613147.
    assert ndcg_at_k(["d1"], {"d1": 1, "d2": 1}, 10) == pytest.approx(0.613147, abs=1e-6)
    assert hit_at_k(["d1"], {"d1": 1, "d2": 1}, 10) == 1.0
    assert reciprocal_rank_at_k(["d1"], {"d1": 1, "d2": 1}, 10) == 1.0


def test_the_ideal_ranking_is_cut_at_k() -> None:
    # Three relevant ids and k 1: the ideal list holds one, so one relevant id first scores 1.
    assert ndcg_at_k(["d2", "x"], {"d1": 1, "d2": 1, "d3": 1}, 1) == 1.0


def test_tied_grades_score_the_same_in_either_order() -> None:
    # Two ids of grade 2 and one of grade 1: swapping the tied pair changes nothing, and the
    # ideal ranking is the same whichever tied id comes first.
    grades = {"d1": 2, "d2": 2, "d3": 1}
    assert ndcg_at_k(["d1", "d2", "d3"], grades, 3) == 1.0
    assert ndcg_at_k(["d2", "d1", "d3"], grades, 3) == 1.0
    # Tied pair behind the lower grade: DCG = 1 + 2/log2(3) + 2/2 = 3.261860;
    # ideal = 2 + 2/log2(3) + 1/2 = 3.761860; NDCG = 0.867087, in either order of the pair.
    assert ndcg_at_k(["d3", "d1", "d2"], grades, 3) == pytest.approx(0.867087, abs=1e-6)
    assert ndcg_at_k(["d3", "d2", "d1"], grades, 3) == ndcg_at_k(["d3", "d1", "d2"], grades, 3)


def test_ndcg_needs_a_relevant_id() -> None:
    with pytest.raises(ValueError, match="no ideal ranking"):
        ndcg_at_k(["d1"], {}, 3)


def _experiment(folder: Path, reference: list[Any], ranked: list[Any], **options: Any) -> Path:
    rows = [{"id": f"q{i}", "relevant": value} for i, value in enumerate(reference)]
    lists = [{"id": f"q{i}", "ranked": value} for i, value in enumerate(ranked)]
    settings = {"k": 3, "relevance": "binary", **options}
    return write_experiment(
        folder,
        design("retrieval", MEASURES, **settings),
        {"reference.jsonl": rows, "a.jsonl": lists},
    )


def test_runner_averages_over_queries_by_hand(tmp_path: Path) -> None:
    # Four queries with an answer, k 3:
    #   q0 relevant second of three -> hit 1, RR 1/2, NDCG 1/log2(3)
    #   q1 nothing relevant returned -> 0, 0, 0
    #   q2 relevant fourth, outside the cut -> 0, 0, 0
    #   q3 empty list -> 0, 0, 0
    # hit rate = 1/4; MRR = (1/2)/4 = 1/8; NDCG = (1/log2(3))/4 = 0.157732
    # Three queries with no answer: lists of 1, 0 and 2 ids -> 2 of 3 returned something.
    path = _experiment(
        tmp_path,
        [["d2"], ["d9"], ["d6"], ["d1"], [], [], []],
        [["d1", "d2", "d3"], ["d4", "d5"], ["d7", "d8", "d9", "d6"], [], ["x"], [], ["y", "z"]],
    )
    results = run_design(path)
    found = figures(results)
    assert list(found) == ["hit_rate@3", "mrr@3", "ndcg@3", "no_answer_returned_share"]
    assert found["hit_rate@3"] == 0.25
    assert found["mrr@3"] == 0.125
    assert found["ndcg@3"] == pytest.approx(0.157732, abs=1e-6)
    assert found["no_answer_returned_share"] == 2 / 3
    system = results["systems"][0]
    assert {m["name"]: m["n"] for m in system["measures"]} == {
        "hit_rate@3": 4,
        "mrr@3": 4,
        "ndcg@3": 4,
        "no_answer_returned_share": 3,
    }
    assert system["counts"] == {
        "queries": 7,
        "answerable": 4,
        "no_answer": 3,
        "no_answer_returned": 2,
        "empty_lists": 2,
    }
    assert system["items"][0] == {
        "id": "q0",
        "answerable": True,
        "returned": 3,
        "hit": True,
        "reciprocal_rank": 0.5,
        "ndcg": pytest.approx(1 / log2(3), abs=1e-12),
    }
    assert system["items"][5] == {
        "id": "q5",
        "answerable": False,
        "returned": 0,
        "returned_something": False,
    }


def test_runner_scores_graded_relevance(tmp_path: Path) -> None:
    path = _experiment(
        tmp_path,
        [{"d1": 3, "d2": 1, "d3": 2}, {}],
        [["d2", "d1", "d4", "d3"], []],
        relevance="graded",
    )
    found = figures(run_design(path))
    # The one query with an answer is the graded case worked out above; the other has none.
    assert found["ndcg@3"] == pytest.approx(0.607491, abs=1e-6)
    assert found["hit_rate@3"] == 1.0
    assert found["mrr@3"] == 1.0
    assert found["no_answer_returned_share"] == 0.0


def test_a_measure_with_no_query_to_score_is_an_error(tmp_path: Path) -> None:
    path = _experiment(tmp_path, [["d1"]], [["d1"]])
    with pytest.raises(InputError, match="'no_answer_returned_share' has no item to score"):
        run_design(path)


@pytest.mark.parametrize(
    ("reference", "ranked", "options", "message"),
    [
        ([["d1"]], [["d1", "d1"]], {}, r"a\.jsonl: id 'q0': ranked names the id 'd1' twice"),
        ([["d1"]], ["d1"], {}, r"a\.jsonl: id 'q0': ranked must be a list of ids"),
        ([{"d1": 1}], [["d1"]], {}, r"reference\.jsonl: id 'q0': relevant must be a list"),
        ([["d1"]], [["d1"]], {"relevance": "graded"}, r"reference\.jsonl: id 'q0': relevant must"),
        ([{"d1": 0}], [["d1"]], {"relevance": "graded"}, r"the grade of 'd1' must be a whole"),
        ([{"d1": True}], [["d1"]], {"relevance": "graded"}, r"the grade of 'd1' must be a whole"),
    ],
)
def test_malformed_records_name_the_id_and_the_file(
    tmp_path: Path, reference: list[Any], ranked: list[Any], options: dict[str, Any], message: str
) -> None:
    path = _experiment(tmp_path, reference, ranked, **options)
    with pytest.raises(InputError, match=message):
        run_design(path)


def test_a_repeated_id_in_a_ranked_list_is_refused_by_name() -> None:
    # Counted twice, d1 would earn 1 + 1/log2(3) against an ideal of 1: a figure above 1.
    for score in (ndcg_at_k, hit_at_k, reciprocal_rank_at_k):
        with pytest.raises(ValueError, match="the id 'd1' is ranked twice"):
            score(["d1", "d1"], {"d1": 1}, 2)
    with pytest.raises(ValueError, match="the id 'd2' is ranked twice"):
        ndcg_at_k(["d1", "d2", "d3", "d2"], {"d1": 1}, 2)


def test_a_grade_must_be_a_whole_number_within_the_bound() -> None:
    assert MAX_GRADE == 1_000_000
    # One id of the largest grade, ranked first: DCG and the ideal are the same, so 1.
    assert ndcg_at_k(["d1"], {"d1": MAX_GRADE}, 3) == 1.0
    for grade in (MAX_GRADE + 1, 10**309, 0, -1, True, 1.5):
        with pytest.raises(ValueError, match="the grade of 'd1' must be a whole number from 1 to"):
            ndcg_at_k(["d1"], {"d1": cast(int, grade)}, 3)


def test_the_runner_names_the_query_and_the_repeated_id(tmp_path: Path) -> None:
    path = _experiment(tmp_path, [["d1"], ["d1"]], [["d1"], ["d7", "d3", "d7"]])
    with pytest.raises(InputError, match="id 'q1': ranked names the id 'd7' twice") as caught:
        run_design(path)
    assert str(caught.value).startswith("a.jsonl: ")
    path = _experiment(tmp_path, [["d1", "d4", "d4"]], [["d1"]])
    with pytest.raises(InputError, match="id 'q0': relevant names the id 'd4' twice"):
        run_design(path)


def test_the_runner_refuses_a_grade_beyond_the_bound(tmp_path: Path) -> None:
    for grade in (MAX_GRADE + 1, 10**309):
        path = _experiment(tmp_path, [{"d1": grade}], [["d1"]], relevance="graded")
        with pytest.raises(InputError, match="id 'q0': the grade of 'd1' must be a whole number"):
            run_design(path)
    done = run_cli("run", path, "--out", tmp_path / "results.json")
    assert done.returncode == 2
    assert "Traceback" not in done.stderr
    path = _experiment(tmp_path, [{"d1": MAX_GRADE}, {}], [["d1"], []], relevance="graded")
    measures = {m["name"]: m["value"] for m in run_design(path)["systems"][0]["measures"]}
    assert measures["ndcg@3"] == 1.0
