"""The baseline column: Ragas' judged measures through the caller's judge and the same cache."""

from __future__ import annotations

import copy
import json
import os
import sys
import threading
import warnings
from collections.abc import Iterator
from importlib import import_module
from importlib.util import find_spec
from pathlib import Path
from typing import Any

import pytest

from answer_fixtures import (
    ANSWERS,
    IDENTITY,
    REFERENCE,
    answers_design,
    figure,
    write_answers_experiment,
)
from scorefiles import InputError, ScriptedJudge, run_design, to_json
from support import run_bounded, run_cli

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


BASELINE_ONLY = [{"name": "baseline", "predictions": "answers.jsonl", "scorer": "ragas"}]
NO_STATEMENTS = json.dumps({"statements": []})
# Host settings that make LangChain add a tracer to any callback list it builds itself.
TRACING = {
    "LANGSMITH_TRACING": "true",
    "LANGCHAIN_TRACING_V2": "true",
    "LANGSMITH_API_KEY": "fake-key-for-tests",
    "LANGSMITH_ENDPOINT": "http://127.0.0.1:9",
}


def _correctness_only(folder: Path, answers: Any = None, reference: Any = None) -> Path:
    document = answers_design(["answer_correctness"], systems=BASELINE_ONLY)
    return write_answers_experiment(folder, document, answers, reference)


@pytest.mark.baseline
def test_a_covered_answer_with_no_passing_claim_scores_0_with_no_judge_call(
    tmp_path: Path,
) -> None:
    _need_ragas()
    answers: list[dict[str, Any]] = copy.deepcopy(ANSWERS)
    # q2's one passing claim now quotes text its comment does not hold: no claim is left.
    answers[1]["claims"][0]["citations"][0]["quote"] = "not in the comment"
    scripted = _ragas_judge()
    results = run_design(_correctness_only(tmp_path, answers), scripted, tmp_path / "c")
    correctness = figure(results, "answer_correctness")
    assert (correctness["value"], correctness["n"]) == (0.5, 2)
    assert [item["answer_correctness"] for item in results["systems"][0]["items"]] == [
        1.0,
        0.0,
        None,
        None,
        None,
    ]
    assert not any("How was support?" in prompt for prompt in scripted.prompts)


@pytest.mark.parametrize(
    ("emptied", "unscored", "scored"),
    [
        # q1's answer and reference read the same, so both sides come back empty.
        ('"answer": "Delivery was late. The box was damaged."', 0, 1),
        # q2's reference gains a claim, so only its answer's side comes back empty.
        ('"answer": "Support was quick."', 1, 0),
        # Only q2's reference side comes back empty; its answer has a statement.
        ('"answer": "Support was quick. Support was kind."', 1, 0),
    ],
    ids=["both sides", "answer side", "reference side"],
)
@pytest.mark.baseline
def test_an_empty_statement_extraction_is_unscored_never_1(
    tmp_path: Path, emptied: str, unscored: int, scored: int
) -> None:
    _need_ragas()
    reference = copy.deepcopy(REFERENCE)
    reference[1]["reference_claims"] = ["Support was quick.", "Support was kind."]
    table = [(emptied, NO_STATEMENTS), *RAGAS_TABLE]
    path = _correctness_only(tmp_path, reference=reference)
    results = run_design(path, ScriptedJudge(IDENTITY, table), tmp_path / "c")
    items = results["systems"][0]["items"]
    assert items[unscored]["answer_correctness"] is None
    assert items[scored]["answer_correctness"] == 1.0
    counts = results["systems"][0]["counts"]
    assert (counts["answer_correctness_answers"], counts["answer_correctness_unscored"]) == (2, 1)
    assert figure(results, "answer_correctness")["n"] == 1


def _ragas(name: str) -> Any:
    # Imported like the adapter does, so a test run alone does not fail on Ragas' import warnings.
    with warnings.catch_warnings():
        warnings.simplefilter("ignore")
        return import_module(name)


def _analytics() -> Any:
    return _ragas("ragas._analytics")


def _ragas_state() -> tuple[object, ...]:
    """Everything of Ragas' analytics a call could change: settings, names and caches."""
    analytics = _analytics()
    prompts = _ragas("ragas.prompt.pydantic_prompt")
    utils = _ragas("ragas.utils")
    return (
        dict(os.environ),
        analytics.user_data_dir,
        analytics.do_not_track,
        analytics.get_userid,
        analytics.track,
        prompts.track,
        prompts.fix_output_format_prompt,
        # A call to any of these shows in its hit or miss count.
        analytics.do_not_track.cache_info(),
        analytics._usage_event_debugging.cache_info(),
        analytics.get_userid.cache_info(),
        utils.get_debug_mode.cache_info(),
    )


def _clear_analytics_caches() -> None:
    analytics = _analytics()
    analytics.do_not_track.cache_clear()
    analytics._usage_event_debugging.cache_clear()
    analytics.get_userid.cache_clear()


@pytest.fixture
def tracking_host(tmp_path: Path, monkeypatch: pytest.MonkeyPatch) -> Iterator[list[object]]:
    """A host where Ragas would send usage events; yields the list of events sent."""
    _need_ragas()
    analytics = _analytics()
    for variable in ("RAGAS_DO_NOT_TRACK", "__RAGAS_DEBUG_TRACKING"):
        monkeypatch.delenv(variable, raising=False)
    _clear_analytics_caches()
    sent: list[object] = []
    monkeypatch.setattr(analytics.requests, "post", lambda *args, **kwargs: sent.append(kwargs))
    # A user id made by mistake lands here, never in the real user folder.
    monkeypatch.setattr(analytics, "user_data_dir", lambda **kwargs: str(tmp_path / "ragas-user"))
    yield sent
    # Later tests read the host's own settings again, not the ones cached here.
    _clear_analytics_caches()


SAMPLE_QUESTION = ("What went wrong?", "Delivery was late.", ("late",), "Late.")


@pytest.mark.parametrize("raises", [False, True], ids=["scores", "raises"])
@pytest.mark.baseline
def test_a_baseline_call_changes_no_ragas_state_and_sends_no_event(
    tmp_path: Path, tracking_host: list[object], raises: bool
) -> None:
    before = _ragas_state()
    scripted = _ragas_judge()

    def judge(prompt: str) -> str:
        if raises and "faithfulness of a series of statements" in prompt:
            raise RuntimeError("the judge failed")
        return scripted(prompt)

    from scorefiles import baseline

    sample = baseline.Sample(*SAMPLE_QUESTION)
    if raises:
        with pytest.raises(RuntimeError, match="the judge failed"):
            baseline.score("faithfulness", [sample], judge)
    else:
        assert baseline.score("faithfulness", [sample], judge).values == [0.0]
    # Both prompts reached the judge, so a usage event had its chance to be built.
    assert scripted.calls == (1 if raises else 2)
    assert _ragas_state() == before
    assert tracking_host == []
    assert not (tmp_path / "ragas-user").exists()


@pytest.mark.baseline
def test_a_repaired_judge_response_scores_and_sends_no_event(
    tmp_path: Path, tracking_host: list[object]
) -> None:
    before = _ragas_state()
    # First in the table: the repair prompt quotes the statement prompt it repairs.
    repair = ("did not satisfy the constraints", json.dumps({"text": STATEMENTS}))
    scripted = ScriptedJudge(
        IDENTITY, [repair, ("Break down each sentence", "not json"), *RAGAS_TABLE]
    )
    from scorefiles import baseline

    sample = baseline.Sample(*SAMPLE_QUESTION)
    assert baseline.score("faithfulness", [sample], scripted).values == [0.0]
    # The statements came from the repair, so a usage event had its chance to be built.
    assert sum(repair[0] in prompt for prompt in scripted.prompts) == 1
    assert scripted.calls == 3
    assert _ragas_state() == before
    assert tracking_host == []
    assert not (tmp_path / "ragas-user").exists()


@pytest.mark.baseline
def test_overlapping_baseline_calls_change_no_ragas_state(
    tmp_path: Path, tracking_host: list[object]
) -> None:
    before = _ragas_state()
    from scorefiles import baseline

    # Both calls are inside Ragas at once before either goes on.
    both_inside = threading.Barrier(2, timeout=30)
    results: dict[str, object] = {}

    def call(name: str, measure: str) -> None:
        scripted = _ragas_judge()

        def judge(prompt: str) -> str:
            if scripted.calls == 0:
                both_inside.wait()
            return scripted(prompt)

        try:
            results[name] = baseline.score(measure, [baseline.Sample(*SAMPLE_QUESTION)], judge)
        except BaseException as err:
            results[name] = err

    threads = [
        threading.Thread(target=call, args=("a", "faithfulness"), daemon=True),
        threading.Thread(target=call, args=("b", "answer_correctness"), daemon=True),
    ]
    for thread in threads:
        thread.start()
    for thread in threads:
        thread.join(timeout=60)
    assert not any(thread.is_alive() for thread in threads)
    assert [type(results[name]).__name__ for name in ("a", "b")] == ["Scores", "Scores"]
    assert _ragas_state() == before
    assert tracking_host == []
    assert not (tmp_path / "ragas-user").exists()


def _chain_handlers(monkeypatch: pytest.MonkeyPatch) -> list[int]:
    from langchain_core.callbacks.manager import CallbackManager

    seen: list[int] = []
    start = CallbackManager.on_chain_start

    def counted(self: Any, *args: Any, **kwargs: Any) -> Any:
        seen.append(len(self.handlers) + len(self.inheritable_handlers))
        return start(self, *args, **kwargs)

    monkeypatch.setattr(CallbackManager, "on_chain_start", counted)
    return seen


@pytest.mark.baseline
def test_the_baseline_gives_ragas_no_callback_handler_under_host_tracing(
    tmp_path: Path, monkeypatch: pytest.MonkeyPatch
) -> None:
    _need_ragas()
    for variable, value in TRACING.items():
        monkeypatch.setenv(variable, value)
    seen = _chain_handlers(monkeypatch)
    results, _ = _run_both(tmp_path)
    assert figure(results, "faithfulness", 1)["value"] == 0.5
    assert seen
    assert sum(seen) == 0


@pytest.mark.baseline
def test_the_baseline_runs_from_inside_an_event_loop(tmp_path: Path) -> None:
    _need_ragas()
    # In its own process with a time limit, so a run that waits on its own loop fails.
    script = Path(__file__).with_name("baseline_in_loop.py")
    done = run_bounded([sys.executable, str(script), str(tmp_path)], env={**os.environ, **TRACING})
    assert done.returncode == 0, done.stderr
    report = json.loads(done.stdout.strip().splitlines()[-1])
    assert report["faithfulness"] == 0.5
    assert report["chains"] > 0
    assert report["handlers"] == 0
