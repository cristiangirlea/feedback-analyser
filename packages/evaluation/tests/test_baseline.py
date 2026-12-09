"""The baseline column: Ragas' judged measures through the caller's judge and the same cache."""

from __future__ import annotations

import asyncio
import json
import os
from importlib.util import find_spec
from pathlib import Path
from typing import Any

import pytest

from answer_fixtures import IDENTITY, answers_design, figure, write_answers_experiment
from scorefiles import InputError, ScriptedJudge, run_design, to_json
from support import run_cli

STATEMENTS = json.dumps({"statements": ["A statement."]})
TRUE_POSITIVE = json.dumps(
    {"TP": [{"statement": "A statement.", "reason": "r"}], "FP": [], "FN": []}
)


def _verdict(value: int) -> str:
    entry = {"statement": "A statement.", "reason": "r", "verdict": value}
    return json.dumps({"statements": [entry]})


# Keys found in Ragas' own prompts. Faithfulness: q1's contexts hold the parcel comment and get
# verdict 1; q2's do not and get 0. Correctness: every statement is a true positive.
RAGAS_TABLE = [
    ("Break down each sentence", STATEMENTS),
    ("TP (true positive)", TRUE_POSITIVE),
    ('"context": "The parcel', _verdict(1)),
    ("faithfulness of a series of statements", _verdict(0)),
]

SYSTEMS = [
    {"name": "candidate", "predictions": "answers.jsonl"},
    {"name": "baseline", "predictions": "answers.jsonl", "scorer": "ragas"},
]


def _ragas_judge() -> ScriptedJudge:
    from answer_fixtures import JUDGE_TABLE

    return ScriptedJudge(IDENTITY, [*JUDGE_TABLE, *RAGAS_TABLE])


def _need_ragas() -> None:
    # With this set a missing extra fails the marked tests instead of skipping them.
    # Looked up, not imported: the adapter imports it with its import warnings silenced.
    if find_spec("ragas") is not None:
        return
    if os.environ.get("EVALUATION_REQUIRE_EXTRA") == "1":
        pytest.fail("the baseline extra is not installed and EVALUATION_REQUIRE_EXTRA=1")
    pytest.skip("the baseline extra is not installed")


@pytest.mark.skipif(find_spec("ragas") is not None, reason="the baseline extra is installed")
def test_the_ragas_scorer_without_the_extra_is_an_input_error_naming_it(tmp_path: Path) -> None:
    path = write_answers_experiment(tmp_path, answers_design(systems=SYSTEMS))
    scripted = _ragas_judge()
    with pytest.raises(InputError, match="needs the optional extra 'baseline'"):
        run_design(path, scripted, tmp_path / "cache")
    # Refused before any judge call or cache write.
    assert scripted.calls == 0
    assert not (tmp_path / "cache").exists()
    done = run_cli("run", path, "--out", tmp_path / "out.json", "--judge-cache", tmp_path / "c")
    assert done.returncode == 2
    assert "scorefiles[baseline]" in done.stderr


def test_the_package_imports_without_the_extra() -> None:
    import scorefiles.baseline

    assert scorefiles.baseline.EXTRA == "baseline"
    assert scorefiles.baseline.ANSWER_CORRECTNESS_WEIGHTS == (1.0, 0.0)


def _run_both(folder: Path) -> tuple[dict[str, Any], ScriptedJudge]:
    path = write_answers_experiment(folder, answers_design(systems=SYSTEMS))
    scripted = _ragas_judge()
    return run_design(path, scripted, folder / "cache"), scripted


@pytest.mark.baseline
def test_the_baseline_column_scores_the_same_answers(tmp_path: Path) -> None:
    _need_ragas()
    results, scripted = _run_both(tmp_path)
    assert scripted.calls > 0
    system = results["systems"][1]
    assert system["name"] == "baseline"
    assert system["scorer"] == {
        "name": "ragas",
        "version": "0.4.4",
        "template": "ragas-0.4.4",
        "answer_correctness_weights": [1.0, 0.0],
        "contexts": "retrieved",
    }
    # q1's contexts support its statement, q2's do not; q4 has no claim left and is not scored.
    faithfulness = figure(results, "faithfulness", 1)
    assert (faithfulness["value"], faithfulness["n"]) == (0.5, 2)
    correctness = figure(results, "answer_correctness", 1)
    assert (correctness["value"], correctness["n"]) == (1.0, 2)
    assert system["counts"]["answer_correctness_answerable_refused"] == 1
    assert [item["faithfulness"] for item in system["items"]] == [1.0, 0.0, None, None, None]
    checked = figure(results, "citation_validity", 1)
    assert (checked["status"], checked["reason"]) == (
        "absent",
        "the ragas scorer scores judged measures only",
    )
    # Our column is unchanged beside it.
    assert figure(results, "answer_correctness", 0)["value"] == 0.25


@pytest.mark.baseline
def test_the_baseline_goes_through_the_cache(tmp_path: Path) -> None:
    _need_ragas()
    first, _ = _run_both(tmp_path)
    entries = [json.loads(f.read_text(encoding="utf-8")) for f in (tmp_path / "cache").iterdir()]
    assert {e["template_version"] for e in entries} == {
        "faithfulness-1",
        "answer-correctness-1",
        "ragas-0.4.4",
    }
    path = tmp_path / "design.json"
    again = _ragas_judge()
    assert to_json(run_design(path, again, tmp_path / "cache")) == to_json(first)
    assert again.calls == 0
    assert to_json(run_design(path, None, tmp_path / "cache")) == to_json(first)


@pytest.mark.baseline
def test_a_cache_only_baseline_run_with_a_missing_entry_fails(tmp_path: Path) -> None:
    _need_ragas()
    _run_both(tmp_path)
    for file in (tmp_path / "cache").iterdir():
        if json.loads(file.read_text(encoding="utf-8"))["template_version"] == "ragas-0.4.4":
            file.unlink()
    with pytest.raises(InputError, match="ragas faithfulness of system 'baseline'"):
        run_design(tmp_path / "design.json", None, tmp_path / "cache")


@pytest.mark.baseline
def test_the_baseline_writes_nothing_outside_the_cache(
    tmp_path: Path, monkeypatch: pytest.MonkeyPatch
) -> None:
    _need_ragas()
    home = tmp_path / "home"
    home.mkdir()
    for variable in ("HOME", "XDG_DATA_HOME", "XDG_CACHE_HOME", "XDG_CONFIG_HOME"):
        monkeypatch.setenv(variable, str(home))
    (tmp_path / "run").mkdir()
    _run_both(tmp_path / "run")
    assert list(home.iterdir()) == []
    assert os.environ["RAGAS_DO_NOT_TRACK"] == "true"


@pytest.mark.baseline
def test_an_answer_ragas_cannot_parse_is_left_unscored(tmp_path: Path) -> None:
    _need_ragas()
    from answer_fixtures import JUDGE_TABLE

    table = [*JUDGE_TABLE, ("Break down each sentence", "not json"), *RAGAS_TABLE]
    path = write_answers_experiment(tmp_path, answers_design(systems=SYSTEMS))
    results = run_design(path, ScriptedJudge(IDENTITY, table, default="not json"), tmp_path / "c")
    counts = results["systems"][1]["counts"]
    assert (counts["faithfulness_answers"], counts["faithfulness_unscored"]) == (2, 2)
    assert figure(results, "faithfulness", 1)["reason"] == "no answer scored"


@pytest.mark.baseline
def test_the_page_and_gate_treat_the_baseline_like_any_system(tmp_path: Path) -> None:
    _need_ragas()
    results, _ = _run_both(tmp_path)
    path = tmp_path / "results.json"
    path.write_bytes(to_json(results).encode("utf-8"))
    assert run_cli("page", path, "--out", tmp_path / "page.md").returncode == 0
    page = (tmp_path / "page.md").read_text(encoding="utf-8")
    assert "## System `baseline`" in page
    assert "| `answer\\u005fcorrectness\\u005fweights` |" not in page
    assert "| `answer_correctness_weights` | 1.000, 0.000 |" in page
    assert (
        "Not published: `faithfulness`, agreement with the hand scores absent "
        "(`the ragas scorer gives no verdict per claim`), minimum 0.600." in page
    )
    thresholds = tmp_path / "t.json"
    rule = {"measure": "faithfulness", "comparison": ">=", "value": 0.5, "system": "baseline"}
    thresholds.write_text(json.dumps({"format": 1, "thresholds": [rule]}), encoding="utf-8")
    done = run_cli("gate", path, thresholds)
    assert (done.returncode, done.stdout.startswith("PASS baseline faithfulness")) == (0, True)


@pytest.mark.baseline
def test_the_baseline_runs_from_inside_an_event_loop(tmp_path: Path) -> None:
    _need_ragas()
    path = write_answers_experiment(tmp_path, answers_design(systems=SYSTEMS))

    async def inside() -> dict[str, Any]:
        return run_design(path, _ragas_judge(), tmp_path / "cache")

    results = asyncio.run(inside())
    assert figure(results, "faithfulness", 1)["value"] == 0.5
