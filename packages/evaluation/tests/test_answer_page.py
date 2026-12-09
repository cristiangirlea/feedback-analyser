"""The format 2 strings on the page, and a baseline system read without the extra."""

from __future__ import annotations

import copy
import json
from pathlib import Path
from typing import Any

import pytest

from answer_fixtures import HAND, judge, with_hand, write_answers_experiment
from scorefiles import InputError, build_page, run_design, to_json

RAGAS_SCORER = {
    "name": "ragas",
    "version": "0.4.4",
    "template": "ragas-0.4.4",
    "answer_correctness_weights": [1.0, 0.0],
    "contexts": "retrieved",
}
JUDGED_ONLY = "the ragas scorer scores judged measures only"
NO_VERDICT = "the ragas scorer gives no verdict per claim"


def _results(folder: Path) -> dict[str, Any]:
    path = write_answers_experiment(folder, with_hand(), hand=HAND)
    loaded: dict[str, Any] = json.loads(to_json(run_design(path, judge(), folder / "cache")))
    return loaded


def _absent(name: str, reason: str) -> dict[str, Any]:
    return {
        "name": name,
        "value": None,
        "interval": None,
        "n": 0,
        "status": "absent",
        "reason": reason,
    }


def _with_baseline(document: dict[str, Any]) -> dict[str, Any]:
    """Add a ragas system built by hand: nothing scored, every figure absent."""
    ours = document["systems"][0]
    items = [
        {
            "id": item["id"],
            "answerable": item["answerable"],
            "refused": item["refused"],
            "passing_claims": sum(c["check"] == "passed" for c in item["claims"]),
            "faithfulness": None,
            "answer_correctness": None,
        }
        for item in ours["items"]
    ]
    measures = []
    for entry in ours["measures"]:
        name = entry["name"]
        judged = name in ("faithfulness", "answer_correctness")
        reason = "no answer scored" if judged else NO_VERDICT if ":" in name else JUDGED_ONLY
        measures.append(_absent(name, reason))
    counts = {
        "answers": 5,
        "refused": 2,
        "answerable": 3,
        "faithfulness_answers": 2,
        "faithfulness_unscored": 2,
        "answer_correctness_answers": 2,
        "answer_correctness_unscored": 2,
        "answer_correctness_answerable_refused": 1,
    }
    system = {
        "name": "baseline",
        "scorer": RAGAS_SCORER,
        "measures": measures,
        "counts": counts,
        "items": items,
    }
    document["systems"].append(system)
    document["counts"]["systems"] = 2
    predictions = copy.deepcopy(document["inputs"][2])
    predictions["system"] = "baseline"
    document["inputs"].append(predictions)
    return document


def test_a_hand_built_baseline_system_is_read_and_shown(tmp_path: Path) -> None:
    page = build_page(_with_baseline(_results(tmp_path)))
    assert "## System `baseline`" in page
    assert f"| `citation_validity` | absent: `{JUDGED_ONLY}` |" in page


@pytest.mark.parametrize(
    ("figure", "message"),
    [
        ("citation_validity", "cannot be measured by this scorer"),
        ("faithfulness:agreement", "cannot be measured by this scorer"),
        # Measured on two answers while its items score none.
        ("faithfulness", "n is 2, and its items number 0"),
    ],
)
def test_a_baseline_system_cannot_measure_what_ragas_does_not_score(
    tmp_path: Path, figure: str, message: str
) -> None:
    document = _with_baseline(_results(tmp_path))
    entry = next(m for m in document["systems"][1]["measures"] if m["name"] == figure)
    entry.update(value=0.5, interval={"low": 0.5, "high": 0.5}, n=2, status="measured")
    del entry["reason"]
    with pytest.raises(InputError, match=message):
        build_page(document)


def test_a_baseline_score_outside_its_scope_is_refused(tmp_path: Path) -> None:
    document = _with_baseline(_results(tmp_path))
    # q3 is refused, so faithfulness does not cover it.
    document["systems"][1]["items"][2]["faithfulness"] = 1.0
    with pytest.raises(InputError, match="outside its scope"):
        build_page(document)


def test_format_2_strings_are_escaped_on_the_page(tmp_path: Path) -> None:
    document = _with_baseline(_results(tmp_path))
    marks = "a`b|c#d\ne"
    document["judge"]["identity"] = marks
    document["judge"]["templates"]["faithfulness"] = marks
    document["systems"][1]["scorer"]["version"] = marks
    document["systems"][1]["measures"][0]["reason"] = marks
    page = build_page(document)
    escaped = "a\\u0060b\\u007cc\\u0023d\\u000ae"
    assert page.count(f"`{escaped}`") == 4
    assert marks not in page
    assert "c#d" not in page
