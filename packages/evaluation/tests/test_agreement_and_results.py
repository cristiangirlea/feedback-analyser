"""Agreement with hand scores, and the answers results file through gate and page."""

from __future__ import annotations

import copy
import json
from collections.abc import Callable
from decimal import Decimal
from pathlib import Path
from typing import Any

import pytest

from answer_fixtures import (
    CHECKED,
    HAND,
    IDENTITY,
    answers_design,
    figure,
    judge,
    with_hand,
    write_answers_experiment,
)
from scorefiles import (
    InputError,
    ScriptedJudge,
    answer_schema,
    answers,
    build_page,
    cohen_kappa,
    raw_agreement,
    run_design,
    to_json,
)
from support import GATE_FIXTURES, run_cli, write_json
from test_page import BANNED

VALID = GATE_FIXTURES / "malformed_results" / "valid.json"
PASSES = GATE_FIXTURES / "passes" / "thresholds.json"


def _results(folder: Path, document: dict[str, Any] | None = None, **hand: Any) -> dict[str, Any]:
    path = write_answers_experiment(folder, document or with_hand(), hand=hand.get("rows", HAND))
    return run_design(path, judge(), folder / "cache")


def test_raw_agreement_and_kappa_by_hand() -> None:
    hand = ["supported", "not supported", "cannot tell"]
    judged = ["supported", "cannot tell", "unparsed"]
    # Unparsed counts as cannot tell: 2 of 3 agree. Chance: 1/9 + 0 + 2/9 = 1/3.
    assert raw_agreement(hand, judged) == pytest.approx(2 / 3)
    assert cohen_kappa(hand, judged) == pytest.approx(0.5)
    # Four items, hand S S N N, judge S N N N: observed 3/4, chance 1/2*1/4 + 1/2*3/4 = 1/2.
    assert cohen_kappa(
        ["supported"] * 2 + ["not supported"] * 2, ["supported"] + ["not supported"] * 3
    ) == pytest.approx(0.5)
    assert cohen_kappa(["supported"] * 3, ["supported"] * 3) != cohen_kappa(
        ["supported"] * 3, ["supported"] * 3
    )
    with pytest.raises(ValueError, match="same, non-empty items"):
        raw_agreement([], [])


def test_agreement_figures_in_the_results(tmp_path: Path) -> None:
    results = _results(tmp_path)
    for measure in ("faithfulness", "answer_correctness"):
        agreement = figure(results, f"{measure}:agreement")
        assert (agreement["value"], agreement["n"]) == (pytest.approx(2 / 3), 3)
        assert agreement["interval"]["low"] <= agreement["interval"]["high"]
        # With three items some resamples hold one verdict only, so kappa has no interval.
        kappa = figure(results, f"{measure}:kappa")
        assert kappa["status"] == "absent"
        assert kappa["reason"].startswith("kappa is undefined: the chance agreement is 1 on ")
        assert kappa["reason"].endswith(" of 200 resamples")
    items = results["systems"][0]["items"]
    assert [c["hand"] for c in items[0]["claims"]] == ["supported", "not supported", None]
    assert results["inputs"][-1]["role"] == "hand_scores"


def test_kappa_is_measured_on_enough_items(tmp_path: Path) -> None:
    # Twelve claims. Hand: 6 supported, 6 not. Judge: one of each group the other way round.
    # Observed 10/12, chance 1/2, kappa (5/6 - 1/2) / (1/2) = 2/3.
    hand_verdicts = ["supported"] * 6 + ["not supported"] * 6
    judge_verdicts = ["supported"] * 5 + ["not supported"] * 6 + ["supported"]
    reference = [
        {"id": f"k{n}", "question": "q?", "answerable": False, "reference_claims": []}
        for n in range(12)
    ]
    rows = [
        {
            "id": f"k{n}",
            "refused": False,
            "retrieved": ["c1"],
            "claims": [{"text": f"Claim {n:02d}.", "citations": [{"id": "c1", "quote": "late"}]}],
        }
        for n in range(12)
    ]
    hand = [
        {"id": f"h{n}", "answer": f"k{n}", "measure": "faithfulness", "index": 0, "verdict": v}
        for n, v in enumerate(hand_verdicts)
    ]
    document = answers_design(
        ["faithfulness"],
        systems=[
            {"name": "candidate", "predictions": "answers.jsonl", "hand_scores": "hand.jsonl"}
        ],
    )
    path = write_answers_experiment(tmp_path, document, rows, reference, hand)
    table = [(f"Claim {n:02d}.", v) for n, v in enumerate(judge_verdicts)]
    results = run_design(path, ScriptedJudge(IDENTITY, table), tmp_path / "cache")
    kappa = figure(results, "faithfulness:kappa")
    assert (kappa["status"], kappa["n"]) == ("measured", 12)
    assert kappa["value"] == pytest.approx(2 / 3)
    assert figure(results, "faithfulness:agreement")["value"] == pytest.approx(10 / 12)


def test_without_hand_scores_agreement_is_absent(tmp_path: Path) -> None:
    path = write_answers_experiment(tmp_path)
    results = run_design(path, judge(), tmp_path / "cache")
    entry = figure(results, "faithfulness:agreement")
    assert (entry["status"], entry["reason"]) == ("absent", "no hand scores")


def test_an_undefined_kappa_is_absent_with_its_reason(tmp_path: Path) -> None:
    rows = [{**HAND[0]}]
    results = _results(tmp_path, rows=rows)
    assert figure(results, "faithfulness:agreement")["value"] == 1.0
    kappa = figure(results, "faithfulness:kappa")
    assert (kappa["status"], kappa["reason"]) == (
        "absent",
        "kappa is undefined: the chance agreement is 1",
    )
    assert figure(results, "answer_correctness:agreement")["reason"] == (
        "no hand score for this measure"
    )


@pytest.mark.parametrize(
    ("row", "message"),
    [
        ({"answer": "q1", "measure": "faithfulness", "index": 2}, "no judged claim 2"),
        (
            {"answer": "q5", "measure": "answer_correctness", "index": 0},
            "no judged reference claim 0",
        ),
        ({"answer": "q9"}, "answer 'q9' is not an id of the reference"),
        ({"measure": "citation_validity"}, "measure must be one of the design's judged measures"),
        ({"index": -1}, "index must be a whole number"),
        ({"index": True}, "index must be a whole number"),
        ({"verdict": "Supported"}, "verdict must be one of"),
    ],
)
def test_a_hand_score_with_no_matching_judged_item_is_an_input_error(
    tmp_path: Path, row: dict[str, Any], message: str
) -> None:
    rows = [*HAND, {**HAND[0], "id": "bad", **row}]
    with pytest.raises(InputError, match=rf"hand\.jsonl: id 'bad'.*{message}"):
        _results(tmp_path, rows=rows)


def test_a_repeated_hand_score_is_an_input_error(tmp_path: Path) -> None:
    with pytest.raises(InputError, match="repeats the hand score"):
        _results(tmp_path, rows=[*HAND, {**HAND[0], "id": "again"}])


def _write(folder: Path, results: dict[str, Any]) -> Path:
    path = folder / "results.json"
    path.write_bytes(to_json(results).encode("utf-8"))
    return path


def _page(folder: Path, results: dict[str, Any]) -> str:
    path = _write(folder, results)
    done = run_cli("page", path, "--out", folder / "page.md")
    assert done.returncode == 0, done.stderr
    return (folder / "page.md").read_text(encoding="utf-8")


def test_the_page_omits_a_figure_under_its_minimum_and_shows_one_at_it(tmp_path: Path) -> None:
    results = _results(tmp_path)
    page = _page(tmp_path, results)
    # Faithfulness: agreement 0.667, minimum 0.6, shown. Correctness: minimum 0.7, withheld.
    assert "| `faithfulness` | 0.333 |" in page
    assert "| `answer_correctness` |" not in page
    assert (
        "Not published: `answer_correctness`, agreement with the hand scores 0.667, "
        "minimum 0.700." in page
    )
    assert "`answer_correctness_stated`" not in page
    assert "`faithfulness_supported`" in page
    assert "| `answer_correctness:agreement` | 0.667 |" in page
    words = {w.strip(".,:;()`|").lower() for w in page.split()}
    assert not words & set(BANNED)


def test_a_figure_exactly_at_the_minimum_is_shown(tmp_path: Path) -> None:
    # The agreement is 2/3, written as 0.6666666666666666: the same number as a minimum is met.
    at = with_hand(minimum={"faithfulness": 0.6, "answer_correctness": 0.6666666666666666})
    page = _page(tmp_path, _results(tmp_path, at))
    assert "| `answer_correctness` | 0.250 |" in page
    over = with_hand(minimum={"faithfulness": 0.6, "answer_correctness": 0.6666666666666667})
    page = _page(tmp_path, _results(tmp_path, over))
    assert "| `answer_correctness` |" not in page


def test_with_no_hand_scores_no_judged_figure_is_published(tmp_path: Path) -> None:
    path = write_answers_experiment(tmp_path)
    page = _page(tmp_path, run_design(path, judge(), tmp_path / "cache"))
    assert "| `faithfulness` |" not in page
    assert (
        "Not published: `faithfulness`, agreement with the hand scores absent "
        "(`no hand scores`), minimum 0.600." in page
    )
    assert "| `citation_validity` | 0.429 |" in page
    assert "| `refusal_precision` | 0.500 |" in page


def test_an_absent_figure_shows_its_reason_and_fails_the_gate(tmp_path: Path) -> None:
    from answer_fixtures import ANSWERS, REFERENCE

    reference = [r for r in REFERENCE if r["answerable"] and r["id"] != "q5"]
    rows = [a for a in ANSWERS if a["id"] in ("q1", "q2")]
    results = run_design(
        write_answers_experiment(tmp_path, answers_design(CHECKED), rows, reference)
    )
    page = _page(tmp_path, results)
    assert "| `refusal_precision` | absent: `no refused answer` |  |  | 0 | `absent` |" in page
    thresholds = write_json(
        tmp_path / "thresholds.json",
        {
            "format": 1,
            "thresholds": [
                {"measure": "citation_validity", "comparison": ">=", "value": 0.5},
                {"measure": "refusal_precision", "comparison": ">=", "value": 0},
            ],
        },
    )
    done = run_cli("gate", tmp_path / "results.json", thresholds)
    assert done.returncode == 1, done.stderr
    assert done.stdout.splitlines() == [
        "PASS candidate citation_validity: 0.5 >= 0.5 (tolerance 0, effective bound 0.5)",
        "FAIL candidate refusal_precision: the figure is absent, 'no refused answer'",
    ]


def test_an_old_results_file_still_passes_gate_and_page(tmp_path: Path) -> None:
    done = run_cli("gate", VALID, PASSES)
    assert done.returncode == 0, done.stderr
    assert run_cli("page", VALID, "--out", tmp_path / "page.md").returncode == 0
    assert json.loads(VALID.read_text(encoding="utf-8"))["format"] == 1


def test_the_other_tasks_still_write_format_1(tmp_path: Path) -> None:
    from support import design, labelled, write_experiment

    path = write_experiment(
        tmp_path,
        design("classification", ["accuracy"], labels=["x", "y"]),
        {"reference.jsonl": labelled(["x", "y"]), "a.jsonl": labelled(["x", "x"])},
    )
    assert run_design(path)["format"] == 1


def test_the_schema_constants_are_the_kinds(tmp_path: Path) -> None:
    assert answer_schema.MEASURES == answers.MEASURES
    assert answer_schema.JUDGED == answers.JUDGED
    assert answer_schema.REASONS == answers.REASONS
    assert (answer_schema.OURS, answer_schema.RAGAS, answer_schema.PASSED) == (
        answers.OURS,
        answers.RAGAS,
        answers.PASSED,
    )


def test_an_answers_results_file_is_read_back_whole(tmp_path: Path) -> None:
    results = _results(tmp_path)
    assert results["format"] == 2
    assert results["judge"] == {
        "identity": IDENTITY,
        "templates": {
            "faithfulness": "faithfulness-1",
            "answer_correctness": "answer-correctness-1",
        },
        "minimum_agreement": {"faithfulness": Decimal("0.6"), "answer_correctness": Decimal("0.7")},
    }
    assert [entry["role"] for entry in results["inputs"]] == [
        "reference",
        "corpus",
        "predictions",
        "hand_scores",
    ]
    path = _write(tmp_path, results)
    thresholds = write_json(
        tmp_path / "t.json",
        {
            "format": 1,
            "thresholds": [{"measure": "faithfulness:agreement", "comparison": ">=", "value": 0.6}],
        },
    )
    done = run_cli("gate", path, thresholds)
    assert done.returncode == 0, done.stdout + done.stderr


Edit = Callable[[dict[str, Any]], Any]


def _system(document: dict[str, Any]) -> dict[str, Any]:
    first: dict[str, Any] = document["systems"][0]
    return first


def _measure(document: dict[str, Any], name: str) -> dict[str, Any]:
    found: dict[str, Any] = next(m for m in _system(document)["measures"] if m["name"] == name)
    return found


EDITS: list[tuple[str, Edit, str]] = [
    ("count", lambda d: _system(d)["counts"].update(claims=8), "counts.claims is 8"),
    ("extra count", lambda d: _system(d)["counts"].update(more=1), "unknown field 'more'"),
    ("check", lambda d: _system(d)["items"][0]["claims"][2].update(check="fine"), "check must be"),
    (
        "verdict on a failing claim",
        lambda d: _system(d)["items"][0]["claims"][2].update(verdict="supported"),
        "verdict must be given exactly",
    ),
    (
        "hand without verdict",
        lambda d: _system(d)["items"][0]["claims"][2].update(hand="supported"),
        "hand is given for a claim the judge did not see",
    ),
    (
        "absent with a value",
        lambda d: _measure(d, "faithfulness").update(status="absent", reason="x"),
        "absent and still has a value",
    ),
    ("n", lambda d: _measure(d, "faithfulness").update(n=3), "n is 3, and its items number 2"),
    ("judge", lambda d: d.update(judge=None), "judge has no field|judge must be an object"),
    ("comparisons", lambda d: d.update(comparisons=[{}]), "comparisons must be an empty list"),
    ("options", lambda d: d["design"].update(options={"k": 1}), "design.options must be"),
    ("inputs", lambda d: d["inputs"].pop(), "the number of inputs is 3"),
    ("task", lambda d: d["design"].update(task="retrieval"), "design.task must be one of answers"),
    (
        "status",
        lambda d: _measure(d, "faithfulness").update(status="guessed"),
        "status must be one of measured, absent",
    ),
    (
        "scorer",
        lambda d: _system(d).update(scorer={"name": "other"}),
        "scorer.name must be one of",
    ),
    (
        "passing claims",
        lambda d: _system(d)["counts"].update(passing_claims=4),
        "counts.passing_claims is 4",
    ),
    (
        "answerable refused",
        lambda d: _system(d)["counts"].update(answer_correctness_answerable_refused=0),
        "counts.answer_correctness_answerable_refused is 0",
    ),
    (
        "refused with claims",
        lambda d: _system(d)["items"][0].update(refused=True),
        "is refused and has claims",
    ),
]


@pytest.mark.parametrize(("label", "edit", "message"), EDITS, ids=[e[0] for e in EDITS])
def test_an_edited_answers_results_file_is_refused(
    tmp_path: Path, label: str, edit: Edit, message: str
) -> None:
    results = json.loads(to_json(_results(tmp_path)))
    build_page(copy.deepcopy(results))
    edit(results)
    with pytest.raises(InputError, match=message):
        build_page(results)


def test_the_ragas_scorer_needs_judged_measures(tmp_path: Path) -> None:
    document = answers_design(
        CHECKED, systems=[{"name": "b", "predictions": "answers.jsonl", "scorer": "ragas"}]
    )
    with pytest.raises(InputError, match="scores judged measures only"):
        run_design(write_answers_experiment(tmp_path, document))


def test_hand_scores_need_our_scorer_and_judged_measures(tmp_path: Path) -> None:
    document = answers_design(
        CHECKED, systems=[{"name": "b", "predictions": "answers.jsonl", "hand_scores": "h.jsonl"}]
    )
    with pytest.raises(InputError, match="cannot take hand scores"):
        run_design(write_answers_experiment(tmp_path, document))


def test_a_scripted_judge_with_no_answer_raises() -> None:
    scripted = ScriptedJudge("j", [("a", "supported")], default=None)
    assert scripted("xay") == "supported"
    with pytest.raises(LookupError):
        scripted("b")
    assert ScriptedJudge("j", {}, default="cannot tell")("b") == "cannot tell"
    assert scripted.calls == 2


def _three_of_four(folder: Path, minimum: str) -> dict[str, Any]:
    """Four claims, all judged supported; the hand scores agree on three of them.

    The design holds the minimum exactly as the text given.
    """
    reference = [
        {"id": f"m{n}", "question": "q?", "answerable": False, "reference_claims": []}
        for n in range(4)
    ]
    rows = [
        {
            "id": f"m{n}",
            "refused": False,
            "retrieved": ["c1"],
            "claims": [{"text": f"Claim {n}.", "citations": [{"id": "c1", "quote": "late"}]}],
        }
        for n in range(4)
    ]
    verdicts = ["supported", "supported", "supported", "not supported"]
    hand = [
        {"id": f"h{n}", "answer": f"m{n}", "measure": "faithfulness", "index": 0, "verdict": v}
        for n, v in enumerate(verdicts)
    ]
    document = answers_design(
        ["faithfulness"],
        systems=[
            {"name": "candidate", "predictions": "answers.jsonl", "hand_scores": "hand.jsonl"}
        ],
        minimum={"faithfulness": "MINIMUM"},
    )
    path = write_answers_experiment(folder, document, rows, reference, hand)
    path.write_bytes(path.read_bytes().replace(b'"MINIMUM"', minimum.encode("ascii")))
    table = [(f"Claim {n}.", "supported") for n in range(4)]
    return run_design(path, ScriptedJudge(IDENTITY, table), folder / "cache")


def test_a_minimum_keeps_its_written_decimal_to_the_page(tmp_path: Path) -> None:
    results = _three_of_four(tmp_path, "0.75000000000000001")
    assert figure(results, "faithfulness:agreement")["value"] == 0.75
    written = _write(tmp_path, results).read_text(encoding="utf-8")
    assert '"faithfulness": 0.75000000000000001' in written
    page = _page(tmp_path, results)
    assert "| `faithfulness` |" not in page
    assert (
        "Not published: `faithfulness`, agreement with the hand scores 0.750, minimum 0.750."
        in page
    )
    assert "Definition of `faithfulness`" not in page
    (tmp_path / "at").mkdir()
    at = _page(tmp_path, _three_of_four(tmp_path / "at", "0.75"))
    assert "| `faithfulness` | 1.000 |" in at


def test_each_published_judged_figure_has_its_definition_beside_it(tmp_path: Path) -> None:
    both = with_hand(minimum={"faithfulness": 0.6, "answer_correctness": 0.6})
    page = _page(tmp_path, _results(tmp_path, both))
    faithfulness = (
        "Definition of `faithfulness`: supported claims over judged claims, pooled over all "
        "answers."
    )
    correctness = (
        "Definition of `answer_correctness`: the mean over covered answers of stated "
        "reference claims over reference claims."
    )
    assert faithfulness in page
    assert correctness in page
    # Beside its figure: after the system's figure table, before its counts.
    assert page.index("| `answer_correctness` | 0.250 |") < page.index(faithfulness)
    assert page.index(correctness) < page.index("| Count | Value |")
    words = {w.strip(".,:;()`|").lower() for w in page.split()}
    assert not words & set(BANNED)
    # A withheld figure gets no definition.
    withheld = _page(tmp_path, _results(tmp_path))
    assert faithfulness in withheld
    assert "Definition of `answer_correctness`" not in withheld
