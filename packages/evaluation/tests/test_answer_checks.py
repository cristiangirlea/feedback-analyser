"""The checks that need no model: citations, quotes and refusals."""

from __future__ import annotations

import copy
from pathlib import Path
from typing import Any

import pytest

from answer_fixtures import (
    ANSWERS,
    CHECKED,
    CORPUS,
    IDENTITY,
    REFERENCE,
    answers_design,
    claim,
    figure,
    write_answers_experiment,
)
from scorefiles import InputError, ScriptedJudge, check_claim, run_design
from scorefiles.answers import Citation, Claim

TEXTS = {row["id"]: row["text"] for row in CORPUS}


def _claim(*citations: tuple[str, str]) -> Claim:
    return Claim("a claim", tuple(Citation(i, q) for i, q in citations))


@pytest.mark.parametrize(
    ("citations", "retrieved", "expected"),
    [
        pytest.param((), {"c1"}, "no_citation", id="no citation"),
        pytest.param((("c9", "late"),), {"c1"}, "invented_citation", id="invented"),
        pytest.param((("c1", "late"),), {"c2"}, "not_retrieved", id="not retrieved"),
        pytest.param((("c1", "arrived three days"),), {"c1"}, "quote_not_found", id="altered"),
        pytest.param((("c1", "Late."),), {"c1"}, "quote_not_found", id="case is not folded"),
        pytest.param((("c1", "two  days"),), {"c1"}, "quote_not_found", id="spaces count"),
        pytest.param((("c1", ""),), {"c1"}, "quote_not_found", id="empty quote"),
        pytest.param((("c1", "The parcel arrived two days late."),), {"c1"}, "passed", id="whole"),
        pytest.param((("c1", "late"), ("c3", "box")), {"c1", "c3"}, "passed", id="two pass"),
        pytest.param(
            (("c1", "late"), ("c3", "lid")), {"c1", "c3"}, "quote_not_found", id="one fails"
        ),
    ],
)
def test_each_failure_reason(
    citations: tuple[tuple[str, str], ...], retrieved: set[str], expected: str
) -> None:
    assert check_claim(_claim(*citations), TEXTS, retrieved) == expected


@pytest.mark.parametrize(
    ("citations", "retrieved", "expected"),
    [
        # Invented and not retrieved: invented is tried first.
        pytest.param((("c9", "x"),), set(), "invented_citation", id="invented before retrieved"),
        pytest.param(
            (("c1", "nowhere"), ("c9", "x")), {"c1"}, "invented_citation", id="any citation"
        ),
        # Not retrieved and a bad quote: not retrieved is tried first.
        pytest.param((("c2", "nowhere"),), {"c1"}, "not_retrieved", id="retrieved before quote"),
        pytest.param(
            (("c1", "nowhere"), ("c2", "Support")), {"c1"}, "not_retrieved", id="across citations"
        ),
    ],
)
def test_a_claim_that_fails_twice_names_the_first_reason(
    citations: tuple[tuple[str, str], ...], retrieved: set[str], expected: str
) -> None:
    assert check_claim(_claim(*citations), TEXTS, retrieved) == expected


def test_a_quote_is_matched_by_code_point(tmp_path: Path) -> None:
    corpus = {"c1": "café was cold"}
    # The same word written with a combining accent is a different string of code points.
    assert check_claim(_claim(("c1", "café")), corpus, {"c1"}) == "quote_not_found"
    assert check_claim(_claim(("c1", "café")), corpus, {"c1"}) == "passed"


def test_the_counts_of_the_fixture(tmp_path: Path) -> None:
    results = run_design(write_answers_experiment(tmp_path, answers_design(CHECKED)))
    counts = results["systems"][0]["counts"]
    assert counts == {
        "answers": 5,
        "refused": 2,
        "answerable": 3,
        "claims": 7,
        "passing_claims": 3,
        "no_citation": 1,
        "invented_citation": 1,
        "not_retrieved": 1,
        "quote_not_found": 1,
        "answers_with_failing_claim": 3,
    }
    assert [c["check"] for c in results["systems"][0]["items"][0]["claims"]] == [
        "passed",
        "passed",
        "invented_citation",
    ]
    validity = figure(results, "citation_validity")
    assert (validity["value"], validity["n"]) == (pytest.approx(3 / 7), 3)
    assert figure(results, "refusal_precision")["value"] == 0.5
    assert figure(results, "refusal_precision")["n"] == 2
    assert figure(results, "refusal_recall")["value"] == 0.5
    assert figure(results, "refusal_recall")["n"] == 2


def test_refusal_precision_and_recall_by_hand(tmp_path: Path) -> None:
    # Seven questions: four not answerable. Refused: two of those and one answerable.
    reference = [
        {"id": f"r{n}", "question": "q?", "answerable": n < 3, "reference_claims": ["x"] * (n < 3)}
        for n in range(7)
    ]
    refused = {"r0", "r3", "r4"}
    answers = [
        {"id": row["id"], "refused": row["id"] in refused, "retrieved": [], "claims": []}
        for row in reference
    ]
    path = write_answers_experiment(
        tmp_path, answers_design(["refusal_precision", "refusal_recall"]), answers, reference
    )
    results = run_design(path)
    # Precision: of 3 refused, 2 not answerable. Recall: of 4 not answerable, 2 refused.
    assert figure(results, "refusal_precision")["value"] == pytest.approx(2 / 3)
    assert figure(results, "refusal_precision")["n"] == 3
    assert figure(results, "refusal_recall")["value"] == pytest.approx(2 / 4)
    assert figure(results, "refusal_recall")["n"] == 4


def test_a_zero_denominator_is_absent_with_its_reason_never_zero(tmp_path: Path) -> None:
    reference = [row for row in REFERENCE if row["answerable"] and row["id"] != "q5"]
    answers = [row for row in ANSWERS if row["id"] in ("q1", "q2")]
    path = write_answers_experiment(tmp_path, answers_design(CHECKED), answers, reference)
    results = run_design(path)
    for name, reason in [
        ("refusal_precision", "no refused answer"),
        ("refusal_recall", "no question that is not answerable"),
    ]:
        entry = figure(results, name)
        assert entry == {
            "name": name,
            "value": None,
            "interval": None,
            "n": 0,
            "status": "absent",
            "reason": reason,
        }
    assert figure(results, "citation_validity")["status"] == "measured"


def test_no_claim_at_all_leaves_citation_validity_absent(tmp_path: Path) -> None:
    answers = [{**row, "refused": True, "claims": []} for row in ANSWERS]
    path = write_answers_experiment(tmp_path, answers_design(CHECKED), answers)
    entry = figure(run_design(path), "citation_validity")
    assert (entry["status"], entry["reason"]) == ("absent", "no claim to check")


def test_an_invented_citation_and_an_altered_quote_need_no_judge_call(tmp_path: Path) -> None:
    answers = copy.deepcopy(ANSWERS)
    answers[0]["claims"] = [claim("Refunds were slow.", ("c9", "refund"))]
    answers[1]["claims"] = [claim("Support was quick.", ("c2", "answered within a day"))]
    answers[3]["claims"] = []
    path = write_answers_experiment(tmp_path, answers_design(), answers)
    judge = ScriptedJudge(IDENTITY, {})
    results = run_design(path, judge, tmp_path / "cache")
    counts = results["systems"][0]["counts"]
    assert (counts["invented_citation"], counts["quote_not_found"]) == (1, 1)
    assert (counts["passing_claims"], counts["faithfulness_judged"]) == (0, 0)
    assert judge.calls == 0
    assert figure(results, "faithfulness")["reason"] == "no claim passed the checks"
    # Covered answers with no claim left state nothing: 0 without a judge call.
    assert figure(results, "answer_correctness")["value"] == 0.0


@pytest.mark.parametrize(
    ("change", "message"),
    [
        (
            lambda a: a[2].update(claims=[claim("x", ("c1", "late"))]),
            "a refused answer has no claims",
        ),
        (lambda a: a[0].update(retrieved=["c1", "c1"]), "retrieved names the id 'c1' twice"),
        (
            lambda a: a[0].update(retrieved=["c7"]),
            "retrieved names 'c7', which is not in the corpus",
        ),
        (lambda a: a[0].update(refused="no"), "refused must be true or false"),
        (lambda a: a[0].update(claims=[{"text": "x"}]), "claim 0 must be an object"),
        (lambda a: a[0].update(claims=[{"text": "", "citations": []}]), "claim 0 has no text"),
        (
            lambda a: a[0].update(claims=[{"text": "x", "citations": [{"id": "c1"}]}]),
            "a citation must be an object with exactly id and quote",
        ),
        (
            lambda a: a[0].update(claims=[{"text": "x", "citations": [{"id": "c1", "quote": 3}]}]),
            "a citation's quote must be a string",
        ),
    ],
)
def test_a_malformed_answer_names_the_file_and_id(
    tmp_path: Path, change: Any, message: str
) -> None:
    answers = copy.deepcopy(ANSWERS)
    change(answers)
    path = write_answers_experiment(tmp_path, answers_design(CHECKED), answers)
    with pytest.raises(InputError, match=r"answers\.jsonl: id 'q\d': .*" + message):
        run_design(path)


@pytest.mark.parametrize(
    ("row", "message"),
    [
        ({"answerable": True, "reference_claims": []}, "needs at least one reference claim"),
        ({"answerable": False, "reference_claims": ["x"]}, "has no reference claims"),
        ({"question": ""}, "question must be a non-empty string"),
    ],
)
def test_a_malformed_reference_names_the_file_and_id(
    tmp_path: Path, row: dict[str, Any], message: str
) -> None:
    reference = copy.deepcopy(REFERENCE)
    reference[2].update(row)
    path = write_answers_experiment(tmp_path, answers_design(CHECKED), reference=reference)
    with pytest.raises(InputError, match=r"reference\.jsonl: id 'q3': .*" + message):
        run_design(path)


def test_every_answer_needs_a_reference_line_and_the_other_way_round(tmp_path: Path) -> None:
    path = write_answers_experiment(tmp_path, answers_design(CHECKED), ANSWERS[:4])
    with pytest.raises(InputError, match=r"answers\.jsonl: no record for id 'q5'"):
        run_design(path)
    extra = [*ANSWERS, {"id": "q6", "refused": True, "retrieved": [], "claims": []}]
    path = write_answers_experiment(tmp_path, answers_design(CHECKED), extra)
    with pytest.raises(InputError, match=r"answers\.jsonl: id 'q6' is not in reference"):
        run_design(path)


@pytest.mark.parametrize(
    ("extra", "message"),
    [
        (
            {
                "systems": [
                    {"name": "candidate", "predictions": "answers.jsonl"},
                    {"name": "other", "predictions": "answers.jsonl"},
                ],
                "comparisons": [{"system": "candidate", "baseline": "other"}],
            },
            "comparisons are not",
        ),
        ({"corpus": "../corpus.jsonl"}, "corpus must stay inside"),
        ({"labels": ["x"]}, "unknown field 'labels'"),
    ],
)
def test_the_design_of_answers_is_strict(
    tmp_path: Path, extra: dict[str, Any], message: str
) -> None:
    path = write_answers_experiment(tmp_path, answers_design(CHECKED, **extra))
    with pytest.raises(InputError, match=message):
        run_design(path)


def test_a_design_without_judged_measures_takes_no_judge(tmp_path: Path) -> None:
    document = answers_design(CHECKED, judge={"identity": "x", "minimum_agreement": {}})
    with pytest.raises(InputError, match="takes no judge"):
        run_design(write_answers_experiment(tmp_path, document))
    path = write_answers_experiment(tmp_path, answers_design(CHECKED))
    with pytest.raises(InputError, match="takes no judge"):
        run_design(path, ScriptedJudge(IDENTITY, {}), tmp_path / "cache")
