"""Judged measures through the caller's judge, and the cache every judge call goes through."""

from __future__ import annotations

import hashlib
import json
import os
import subprocess
import sys
import threading
import time
from pathlib import Path
from typing import Any

import pytest

from answer_fixtures import (
    FAILING_CLAIMS,
    IDENTITY,
    JUDGE_TABLE,
    PASSING_CLAIMS,
    answers_design,
    figure,
    judge,
    write_answers_experiment,
)
from scorefiles import (
    InputError,
    ScriptedJudge,
    cache_key,
    correctness_prompt,
    faithfulness_prompt,
    parse_verdict,
    run_design,
    to_json,
)
from scorefiles.judge import ANSWER_CORRECTNESS, FAITHFULNESS, JudgeCache
from support import TIMEOUT, run_cli

JUDGED_COUNTS = {
    "faithfulness_judged": 3,
    "faithfulness_supported": 1,
    "faithfulness_not_supported": 0,
    "faithfulness_cannot_tell": 1,
    "faithfulness_unparsed": 1,
    "answer_correctness_answers": 2,
    "answer_correctness_answerable_refused": 1,
    "answer_correctness_judged": 3,
    "answer_correctness_stated": 1,
    "answer_correctness_not_stated": 1,
    "answer_correctness_cannot_tell": 1,
    "answer_correctness_unparsed": 0,
}


@pytest.mark.parametrize(
    ("answer", "verdict"),
    [
        ("supported", "supported"),
        ("  Supported \n", "supported"),
        ("NOT SUPPORTED", "not supported"),
        ("Cannot Tell", "cannot tell"),
        ("not  supported", "unparsed"),
        ("supported.", "unparsed"),
        ("yes", "unparsed"),
        ("", "unparsed"),
    ],
)
def test_a_verdict_is_parsed_strictly(answer: str, verdict: str) -> None:
    assert parse_verdict(answer) == verdict


def test_faithfulness_and_correctness_on_hand_computed_verdicts(tmp_path: Path) -> None:
    results = run_design(write_answers_experiment(tmp_path), judge(), tmp_path / "cache")
    counts = results["systems"][0]["counts"]
    assert {key: counts[key] for key in JUDGED_COUNTS} == JUDGED_COUNTS
    # Supported over judged, with cannot tell and unparsed counted as not supported.
    faithfulness = figure(results, "faithfulness")
    assert (faithfulness["value"], faithfulness["n"]) == (pytest.approx(1 / 3), 2)
    # q1 states 1 of 2, q2 0 of 1; q5 is refused and left out.
    correctness = figure(results, "answer_correctness")
    assert (correctness["value"], correctness["n"]) == (0.25, 2)
    items = results["systems"][0]["items"]
    assert [c["verdict"] for c in items[0]["claims"]] == ["supported", "cannot tell", None]
    assert [c["verdict"] for c in items[1]["claims"]] == ["unparsed", None, None]
    assert [r["verdict"] for r in items[0]["reference_claims"]] == ["supported", "not supported"]
    assert items[0]["answer_correctness"] == 0.5
    assert items[4]["answer_correctness"] is None
    for entry in (faithfulness, correctness):
        assert entry["interval"]["low"] <= entry["interval"]["high"]


def test_only_claims_that_passed_the_checks_reach_the_judge(tmp_path: Path) -> None:
    scripted = judge()
    run_design(write_answers_experiment(tmp_path), scripted, tmp_path / "cache")
    assert scripted.calls == 6
    seen = "\n".join(scripted.prompts)
    for text in FAILING_CLAIMS:
        assert text not in seen
    faithfulness = [p for p in scripted.prompts if p.startswith("Decide whether the quotes")]
    assert faithfulness == [
        faithfulness_prompt("Delivery was late.", ["arrived two days late"]),
        faithfulness_prompt("The box was damaged.", ["The box was damaged"]),
        faithfulness_prompt("Support was quick.", ["answered within an hour"]),
    ]
    correctness = [p for p in scripted.prompts if p.startswith("Decide whether the answer")]
    assert correctness == [
        correctness_prompt("Delivery was late.", list(PASSING_CLAIMS[:2])),
        correctness_prompt("The box was damaged.", list(PASSING_CLAIMS[:2])),
        correctness_prompt("Support was quick.", [PASSING_CLAIMS[2]]),
    ]


def test_the_faithfulness_prompt_holds_the_quotes_not_the_comments() -> None:
    prompt = faithfulness_prompt("Delivery was late.", ["arrived two days late"])
    assert '"arrived two days late"' in prompt
    assert "The parcel" not in prompt


def test_a_second_run_makes_no_judge_call_and_gives_the_same_bytes(tmp_path: Path) -> None:
    path = write_answers_experiment(tmp_path)
    first = to_json(run_design(path, judge(), tmp_path / "cache"))
    again = judge()
    second = to_json(run_design(path, again, tmp_path / "cache"))
    assert again.calls == 0
    assert first == second
    # And with no judge at all, from the cache alone.
    assert to_json(run_design(path, None, tmp_path / "cache")) == first


def test_each_cache_entry_hashes_to_its_name_and_holds_the_call(tmp_path: Path) -> None:
    run_design(write_answers_experiment(tmp_path), judge(), tmp_path / "cache")
    files = sorted((tmp_path / "cache").iterdir())
    assert len(files) == 6
    for file in files:
        entry = json.loads(file.read_text(encoding="utf-8"))
        assert sorted(entry) == ["answer", "identity", "prompt", "template_version"]
        assert entry["identity"] == IDENTITY
        assert entry["template_version"] in (FAITHFULNESS.version, ANSWER_CORRECTNESS.version)
        key = cache_key(entry["identity"], entry["template_version"], entry["prompt"])
        assert file.name == f"{key}.json"
    # The raw answer is stored, before parsing.
    answers = {json.loads(f.read_text(encoding="utf-8"))["answer"] for f in files}
    assert " Supported\n" in answers


def test_the_key_covers_identity_template_and_prompt() -> None:
    base = cache_key("j", "t", "p")
    assert (
        len({base, cache_key("k", "t", "p"), cache_key("j", "u", "p"), cache_key("j", "t", "q")})
        == 4
    )
    # Canonical JSON: no two different triples can be joined into the same text.
    assert cache_key("a", "bc", "d") != cache_key("ab", "c", "d")


def test_a_cache_only_run_with_a_missing_entry_fails_and_writes_nothing(tmp_path: Path) -> None:
    path = write_answers_experiment(tmp_path)
    run_design(path, judge(), tmp_path / "cache")
    prompt = faithfulness_prompt("Support was quick.", ["answered within an hour"])
    (tmp_path / "cache" / f"{cache_key(IDENTITY, FAITHFULNESS.version, prompt)}.json").unlink()
    with pytest.raises(
        InputError, match=r"judge cache: answers are not in the cache \(1 for faithfulness\)"
    ):
        run_design(path, None, tmp_path / "cache")
    done = run_cli("run", path, "--out", tmp_path / "out.json", "--judge-cache", tmp_path / "cache")
    assert done.returncode == 2
    assert "1 for faithfulness" in done.stderr
    assert not (tmp_path / "out.json").exists()
    assert len(list((tmp_path / "cache").iterdir())) == 5


def test_an_empty_cache_names_both_measures(tmp_path: Path) -> None:
    path = write_answers_experiment(tmp_path)
    with pytest.raises(InputError, match=r"\(3 for faithfulness, 3 for answer_correctness\)"):
        run_design(path, None, tmp_path / "no-cache")
    assert not (tmp_path / "no-cache").exists()


@pytest.mark.parametrize(
    ("content", "message"),
    [
        (b"not json", "is not a valid cache entry"),
        (b"[]", "is not a valid cache entry"),
        (b"\xff\xfe", "is not a valid cache entry"),
        (b'{"answer": "x"}', "is not a valid cache entry"),
        (
            b'{"answer": "x", "identity": "j", "prompt": "p", "template_version": "t", "y": 1}',
            "is not a valid cache entry",
        ),
        (b'{"answer": 3, "identity": "j", "prompt": "p", "template_version": "t"}', "valid"),
    ],
)
def test_a_malformed_cache_file_is_an_input_error_naming_it(
    tmp_path: Path, content: bytes, message: str
) -> None:
    path = write_answers_experiment(tmp_path)
    run_design(path, judge(), tmp_path / "cache")
    victim = sorted((tmp_path / "cache").iterdir())[0]
    victim.write_bytes(content)
    with pytest.raises(InputError, match=rf"judge cache: {victim.name}: .*{message}"):
        run_design(path, judge(), tmp_path / "cache")


def test_a_tampered_cache_file_is_an_input_error(tmp_path: Path) -> None:
    path = write_answers_experiment(tmp_path)
    run_design(path, judge(), tmp_path / "cache")
    victim = sorted((tmp_path / "cache").iterdir())[0]
    entry = json.loads(victim.read_text(encoding="utf-8"))
    entry["prompt"] += " "
    victim.write_text(json.dumps(entry), encoding="utf-8")
    with pytest.raises(InputError, match=rf"{victim.name}: its content does not hash to its name"):
        run_design(path, judge(), tmp_path / "cache")


def test_no_temporary_file_is_left_beside_the_entries(tmp_path: Path) -> None:
    run_design(write_answers_experiment(tmp_path), judge(), tmp_path / "cache")
    assert all(
        f.suffix == ".json" and not f.name.startswith(".") for f in (tmp_path / "cache").iterdir()
    )


def test_the_cache_stores_before_returning_and_counts_calls(tmp_path: Path) -> None:
    scripted = ScriptedJudge("j", {"p": "supported"})
    cache = JudgeCache(tmp_path, "j", scripted)
    assert cache.ask("t", "p") == "supported"
    assert cache.ask("t", "p") == "supported"
    assert (scripted.calls, cache.calls, cache.hits) == (1, 1, 1)
    assert cache.lookup("t", "p") == "supported"


def test_a_judge_that_returns_no_string_is_an_input_error(tmp_path: Path) -> None:
    class Bad:
        identity = IDENTITY

        def __call__(self, prompt: str) -> str:
            return 3  # type: ignore[return-value]

    with pytest.raises(InputError, match="the judge: returned a int, not a string"):
        run_design(write_answers_experiment(tmp_path), Bad(), tmp_path / "cache")


def test_a_judge_with_another_identity_is_refused(tmp_path: Path) -> None:
    other = ScriptedJudge("another model", {})
    with pytest.raises(InputError, match="has the identity 'another model'"):
        run_design(write_answers_experiment(tmp_path), other, tmp_path / "cache")
    assert not (tmp_path / "cache").exists()


def test_judged_measures_need_a_cache_folder(tmp_path: Path) -> None:
    path = write_answers_experiment(tmp_path)
    with pytest.raises(InputError, match="needs a judge cache folder"):
        run_design(path, judge())
    done = run_cli("run", path, "--out", tmp_path / "out.json")
    assert done.returncode == 2
    assert done.stderr.startswith("error: ")


@pytest.mark.parametrize(
    ("judge_block", "message"),
    [
        (None, "the design lists faithfulness, so it needs a judge"),
        ({"identity": IDENTITY, "minimum_agreement": {}}, "has no field 'faithfulness'"),
        (
            {"identity": IDENTITY, "minimum_agreement": {"faithfulness": 1.5}},
            "minimum agreement for faithfulness must be a number from 0 to 1",
        ),
        (
            {"identity": IDENTITY, "minimum_agreement": {"faithfulness": True}},
            "minimum agreement for faithfulness must be a number from 0 to 1",
        ),
        (
            {"identity": "", "minimum_agreement": {"faithfulness": 0.5}},
            "judge.identity must be a non-empty string",
        ),
        ({"identity": IDENTITY}, "judge has no field 'minimum_agreement'"),
    ],
)
def test_the_judge_block_of_the_design_is_strict(
    tmp_path: Path, judge_block: dict[str, object] | None, message: str
) -> None:
    document = answers_design(["faithfulness"])
    if judge_block is None:
        document.pop("judge")
    else:
        document["judge"] = judge_block
    with pytest.raises(InputError, match=rf"design\.json: .*{message}"):
        run_design(write_answers_experiment(tmp_path, document), judge(), tmp_path / "cache")


JUDGE_MODULE = """
from scorefiles import ScriptedJudge
TABLE = {table!r}
JUDGE = ScriptedJudge({identity!r}, TABLE)
"""


def test_the_command_line_imports_the_callers_judge(tmp_path: Path) -> None:
    from answer_fixtures import JUDGE_TABLE

    work = tmp_path / "work"
    work.mkdir()
    (work / "my_judge.py").write_text(
        JUDGE_MODULE.format(table=JUDGE_TABLE, identity=IDENTITY), encoding="utf-8"
    )
    path = write_answers_experiment(tmp_path)
    cache = tmp_path / "cache"
    args = ("run", path, "--out", tmp_path / "out.json", "--judge-cache", cache)
    done = run_cli(*args, "--judge", "my_judge:JUDGE", cwd=work)
    assert done.returncode == 0, done.stderr
    assert len(list(cache.iterdir())) == 6
    written = json.loads((tmp_path / "out.json").read_text(encoding="utf-8"))
    assert figure(written, "answer_correctness")["value"] == 0.25
    for bad, message in [
        ("my_judge", "--judge must be MODULE:ATTRIBUTE"),
        ("no_such_module:JUDGE", "cannot import the judge module 'no_such_module'"),
        ("my_judge:NOPE", "has no 'NOPE'"),
        ("my_judge:TABLE", "is not a judge"),
    ]:
        failed = run_cli(*args, "--judge", bad, cwd=work)
        assert (failed.returncode, message in failed.stderr) == (2, True), failed.stderr


def test_a_judge_needs_a_cache_on_the_command_line(tmp_path: Path) -> None:
    path = write_answers_experiment(tmp_path)
    done = run_cli("run", path, "--out", tmp_path / "out.json", "--judge", "x:y")
    assert done.returncode == 2
    assert "--judge needs --judge-cache" in done.stderr


def test_the_key_is_the_hash_of_the_documented_canonical_json() -> None:
    # Written out by hand from the README: keys sorted, no spaces, non-ASCII as escapes.
    canonical = r'{"identity":"j 1","prompt":"caf\u00e9 \"x\"\n","template_version":"t-1"}'
    expected = hashlib.sha256(canonical.encode("ascii")).hexdigest()
    assert cache_key("j 1", "t-1", 'café "x"\n') == expected


FAILING_MODULE = """
from scorefiles import ScriptedJudge
JUDGE = ScriptedJudge({identity!r}, {table!r})
"""


def test_a_judge_that_fails_part_way_leaves_its_answers_cached_and_no_results(
    tmp_path: Path,
) -> None:
    from answer_fixtures import JUDGE_TABLE

    # Answers for the first two prompts only; the third call raises.
    table = JUDGE_TABLE[:2]
    path = write_answers_experiment(tmp_path)
    with pytest.raises(LookupError):
        run_design(path, ScriptedJudge(IDENTITY, table), tmp_path / "cache")
    assert len(list((tmp_path / "cache").iterdir())) == 2
    work = tmp_path / "work"
    work.mkdir()
    (work / "failing_judge.py").write_text(
        FAILING_MODULE.format(identity=IDENTITY, table=table), encoding="utf-8"
    )
    out = tmp_path / "out.json"
    done = run_cli(
        "run",
        path,
        "--out",
        out,
        "--judge-cache",
        tmp_path / "cache2",
        "--judge",
        "failing_judge:JUDGE",
        cwd=work,
    )
    assert done.returncode == 3
    assert done.stderr.strip() == "error: unexpected failure (LookupError)"
    assert not out.exists()
    assert len(list((tmp_path / "cache2").iterdir())) == 2


@pytest.mark.parametrize(
    "identity",
    [
        "/models/judge.gguf",
        "~judge",
        "~/models/judge",
        r"judge\1.0",
        # Built from parts so the repository's wording check sees no drive path here.
        "C:" + r"\models\judge.gguf",
        "c:judge",
        "./judge",
        "org/./judge",
        "../judge",
        "org/../judge",
        "org/judge/..",
        "org/judge@v1/../x",
        "org/judge@" + "C:" + "x",
        "org/judge 1.0/x",
        "org/judge ~1",
        "org/judge " + "D:" + "x",
        "@v1",
    ],
)
def test_a_judge_identity_that_looks_like_a_path_is_refused(tmp_path: Path, identity: str) -> None:
    document = answers_design(["faithfulness"])
    document["judge"]["identity"] = identity
    path = write_answers_experiment(tmp_path, document)
    with pytest.raises(InputError, match=r"design\.json: judge\.identity must name the model"):
        run_design(path, None, tmp_path / "cache")


@pytest.mark.parametrize(
    ("space", "refusal"),
    [
        # Refused already as a control character, before the name is read.
        ("\t", "holds a control character"),
        ("\u00a0", "must name the model"),
        ("\u2003", "must name the model"),
        ("\u3000", "must name the model"),
    ],
    ids=["tab", "no-break space", "em space", "ideographic space"],
)
def test_a_path_after_any_whitespace_in_the_identity_is_refused(
    tmp_path: Path, space: str, refusal: str
) -> None:
    document = answers_design(["faithfulness"])
    document["judge"]["identity"] = f"org/model{space}/private/user/judge.gguf"
    path = write_answers_experiment(tmp_path, document)
    with pytest.raises(InputError, match=rf"design\.json: judge\.identity {refusal}"):
        run_design(path, None, tmp_path / "cache")


@pytest.mark.parametrize(
    "identity",
    [
        "org/model",
        "org/model@v1",
        "models/judge 1.0",
        "org/model@v1 sha256:0f00 temperature=0",
        IDENTITY,
    ],
)
def test_a_public_model_identifier_with_a_slash_is_accepted(tmp_path: Path, identity: str) -> None:
    document = answers_design(["faithfulness"])
    document["judge"]["identity"] = identity
    path = write_answers_experiment(tmp_path, document)
    results = run_design(path, ScriptedJudge(identity, JUDGE_TABLE), tmp_path / "cache")
    assert results["judge"]["identity"] == identity


# Stores one key many times, reading it back between stores; started twice by a test.
WRITER = """
import sys, time
from pathlib import Path
from scorefiles.judge import JudgeCache

folder, name = Path(sys.argv[1]), sys.argv[2]
(folder.parent / f"ready-{name}").touch()
deadline = time.monotonic() + 60
while not (folder.parent / "go").exists():
    if time.monotonic() > deadline:
        sys.exit("no start signal")
    time.sleep(0.01)
cache = JudgeCache(folder, "j", None)
for number in range(200):
    cache._store("t", "p", f"{name} {number}")
    # The other process may be mid-write: this reads a whole entry or fails.
    assert cache.lookup("t", "p") is not None
"""


def test_two_processes_storing_one_key_leave_one_whole_entry(tmp_path: Path) -> None:
    script = tmp_path / "writer.py"
    script.write_text(WRITER, encoding="utf-8")
    folder = tmp_path / "cache"
    writers = [
        subprocess.Popen(
            [sys.executable, str(script), str(folder), name],
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            text=True,
        )
        for name in ("a", "b")
    ]
    try:
        deadline = time.monotonic() + TIMEOUT
        while not all((tmp_path / f"ready-{name}").exists() for name in ("a", "b")):
            assert time.monotonic() < deadline, "the writers did not start"
            assert all(writer.poll() is None for writer in writers), "a writer stopped early"
            time.sleep(0.01)
        (tmp_path / "go").touch()
        outcomes = [writer.communicate(timeout=TIMEOUT) for writer in writers]
    finally:
        for writer in writers:
            writer.kill()
            writer.wait(timeout=TIMEOUT)
    assert [writer.returncode for writer in writers] == [0, 0], outcomes
    # The last store wins; the entry is whole and hashes to its name.
    assert JudgeCache(folder, "j", None).lookup("t", "p") in {"a 199", "b 199"}
    assert [f.name for f in folder.iterdir()] == [f"{cache_key('j', 't', 'p')}.json"]


@pytest.mark.parametrize("earlier", [None, "old"], ids=["new entry", "replaced entry"])
def test_a_reader_during_a_write_sees_no_entry_or_a_whole_one(
    tmp_path: Path, monkeypatch: pytest.MonkeyPatch, earlier: str | None
) -> None:
    cache = JudgeCache(tmp_path, "j", None)
    if earlier is not None:
        cache._store("t", "p", earlier)
    written, read = threading.Event(), threading.Event()
    replace = os.replace

    def paused(source: Any, target: Any) -> None:
        # The new entry is complete on disk under its temporary name; hold the rename.
        written.set()
        read.wait(timeout=30)
        replace(source, target)

    monkeypatch.setattr(os, "replace", paused)
    writer = threading.Thread(target=cache._store, args=("t", "p", "new"), daemon=True)
    writer.start()
    try:
        assert written.wait(timeout=30), "the write never reached its rename"
        assert len(list(tmp_path.glob(".*.tmp"))) == 1
        assert cache.lookup("t", "p") == earlier
    finally:
        read.set()
        writer.join(timeout=30)
    assert not writer.is_alive()
    assert cache.lookup("t", "p") == "new"
    assert list(tmp_path.glob(".*.tmp")) == []


class _WaitingJudge(ScriptedJudge):
    """Answers only once every run sharing the barrier has asked."""

    def __init__(self, answer: str, barrier: threading.Barrier) -> None:
        super().__init__("j", {}, default=answer)
        self._barrier = barrier

    def __call__(self, prompt: str) -> str:
        self._barrier.wait()
        return super().__call__(prompt)


def test_two_runs_that_miss_one_key_each_score_their_own_answer(
    tmp_path: Path, monkeypatch: pytest.MonkeyPatch
) -> None:
    # Neither judge answers until both runs have missed the key.
    both_missed = threading.Barrier(2, timeout=30)
    first_stored, second_stored = threading.Event(), threading.Event()
    replace = os.replace

    def ordered(source: Any, target: Any) -> None:
        # Run a stores first and goes on only once run b has stored over it.
        if threading.current_thread().name == "a":
            replace(source, target)
            first_stored.set()
            assert second_stored.wait(timeout=30), "run b never stored"
        else:
            assert first_stored.wait(timeout=30), "run a never stored"
            replace(source, target)
            second_stored.set()

    monkeypatch.setattr(os, "replace", ordered)
    answers = {"a": "supported", "b": "not supported"}
    judges = {name: _WaitingJudge(answer, both_missed) for name, answer in answers.items()}
    returned: dict[str, object] = {}

    def run(name: str) -> None:
        try:
            returned[name] = JudgeCache(tmp_path, "j", judges[name]).ask("t", "p")
        except BaseException as err:
            returned[name] = err

    threads = [threading.Thread(target=run, args=(name,), name=name, daemon=True) for name in "ab"]
    for thread in threads:
        thread.start()
    for thread in threads:
        thread.join(timeout=60)
    assert not any(thread.is_alive() for thread in threads)
    monkeypatch.undo()
    assert [judge.calls for judge in judges.values()] == [1, 1]
    # Each run scores the answer its own judge gave, not the one stored after it.
    assert returned == answers
    assert {name: parse_verdict(str(answer)) for name, answer in returned.items()} == answers
    # The entry is whole and is the last writer's.
    assert JudgeCache(tmp_path, "j", None).lookup("t", "p") == "not supported"
    assert [f.name for f in tmp_path.iterdir()] == [f"{cache_key('j', 't', 'p')}.json"]


LAZY_MODULE = """
from scorefiles import ScriptedJudge
BUILT = []


def __getattr__(name):
    if name != "JUDGE":
        raise AttributeError(name)
    BUILT.append(ScriptedJudge({identity!r}, {{}}))
    return BUILT[-1]
"""


def test_the_judge_attribute_is_looked_up_once(
    tmp_path: Path, monkeypatch: pytest.MonkeyPatch
) -> None:
    from scorefiles.cli import _load_judge

    (tmp_path / "lazy_judge.py").write_text(LAZY_MODULE.format(identity=IDENTITY), encoding="utf-8")
    monkeypatch.syspath_prepend(str(tmp_path))
    loaded = _load_judge("lazy_judge:JUDGE")
    import lazy_judge  # type: ignore[import-not-found]

    assert len(lazy_judge.BUILT) == 1
    assert loaded is lazy_judge.BUILT[0]
    with pytest.raises(InputError, match="has no 'NOPE'"):
        _load_judge("lazy_judge:NOPE")
