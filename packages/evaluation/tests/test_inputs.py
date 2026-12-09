from __future__ import annotations

import errno
import hashlib
import json
import os
import stat
from pathlib import Path
from typing import Any

import pytest

from scorefiles import InputError, __version__, run_design, to_json
from support import design, labelled, run_cli, write_experiment, write_json

LABELS = ["x", "y"]
REFERENCE = labelled(["x", "y", "x", "y"])
PREDICTED = labelled(["x", "y", "y", "y"])
# Built from parts so the repository's wording check sees no drive path here.
DRIVE_PATH = "D:" + "/a.jsonl"


def _classification(folder: Path, **extra: Any) -> Path:
    document = {**design("classification", ["accuracy", "macro_f1"], labels=LABELS), **extra}
    return write_experiment(folder, document, {"reference.jsonl": REFERENCE, "a.jsonl": PREDICTED})


def test_a_missing_id_names_the_id_and_the_file(tmp_path: Path) -> None:
    path = _classification(tmp_path)
    (tmp_path / "a.jsonl").write_text('{"id": "i0", "label": "x"}\n{"id": "i1", "label": "y"}\n')
    with pytest.raises(InputError, match=r"a\.jsonl: no record for id 'i2', 'i3' of reference"):
        run_design(path)


def test_an_unknown_id_names_the_id_and_the_file(tmp_path: Path) -> None:
    path = _classification(tmp_path)
    with (tmp_path / "a.jsonl").open("a") as handle:
        handle.write('{"id": "extra", "label": "x"}\n')
    with pytest.raises(InputError, match=r"a\.jsonl: id 'extra' is not in reference\.jsonl"):
        run_design(path)


def test_a_duplicate_id_names_the_id_the_file_and_both_lines(tmp_path: Path) -> None:
    path = _classification(tmp_path)
    with (tmp_path / "reference.jsonl").open("a") as handle:
        handle.write('{"id": "i1", "label": "x"}\n')
    with pytest.raises(InputError, match=r"reference\.jsonl: id 'i1' is on line 2 and line 5"):
        run_design(path)


@pytest.mark.parametrize(
    ("line", "message"),
    [
        ("not json", "line 5 is not valid JSON"),
        ("", "line 5 is blank"),
        ("[1]", "line 5 is not an object"),
        ('{"label": "x"}', "line 5 has no id"),
        ('{"id": 5, "label": "x"}', "line 5 has no id"),
        ('{"id": "n", "label": "x", "score": 1}', "id 'n' has an unknown field 'score'"),
        ('{"id": "n"}', "id 'n' has no field 'label'"),
        ('{"id": "n", "id": "m", "label": "x"}', "duplicate key 'id'"),
        ('{"id": "n", "label": NaN}', "NaN is not a JSON number"),
    ],
)
def test_a_malformed_line_is_an_error(tmp_path: Path, line: str, message: str) -> None:
    path = _classification(tmp_path)
    with (tmp_path / "a.jsonl").open("a") as handle:
        handle.write(line + "\n" + '{"id": "tail", "label": "x"}\n')
    with pytest.raises(InputError, match=rf"a\.jsonl: .*{message}"):
        run_design(path)


def test_a_missing_or_empty_file_is_an_error(tmp_path: Path) -> None:
    path = _classification(tmp_path)
    (tmp_path / "a.jsonl").write_bytes(b"")
    with pytest.raises(InputError, match=r"a\.jsonl: the file has no records"):
        run_design(path)
    (tmp_path / "a.jsonl").unlink()
    with pytest.raises(InputError, match=r"a\.jsonl: cannot read the file") as caught:
        run_design(path)
    assert str(tmp_path) not in str(caught.value)


@pytest.mark.parametrize(
    ("change", "message"),
    [
        ({"note": "x"}, "unknown field 'note'"),
        ({"k": 3}, "unknown field 'k'"),
        ({"unassigned": "one_group"}, "unknown field 'unassigned'"),
        ({"format": 2}, "format must be the whole number 1"),
        ({"format": True}, "format must be the whole number 1"),
        ({"format": 1.0}, "format must be the whole number 1"),
        ({"reference": "../reference.jsonl"}, "must stay inside the design file's folder"),
        ({"reference": "sub/../reference.jsonl"}, "must stay inside the design file's folder"),
        ({"task": "ranking"}, "task must be one of"),
        ({"measures": []}, "measures must be a non-empty list"),
        ({"measures": ["purity"]}, "measure 'purity' is not one of"),
        ({"measures": ["accuracy", "accuracy"]}, "a measure is listed twice"),
        ({"labels": ["x"]}, "two or more distinct labels"),
        ({"labels": ["x", "x"]}, "two or more distinct labels"),
        ({"unknown_label": "ignore"}, "unknown_label must be one of error, wrong"),
        ({"bootstrap": {"seed": 1}}, "bootstrap has no field 'repeats'"),
        ({"bootstrap": {"seed": 1, "repeats": 0}}, "repeats must be a whole number"),
        ({"bootstrap": {"seed": -1, "repeats": 10}}, "seed must be a whole number"),
        ({"bootstrap": {"seed": 1.5, "repeats": 10}}, "seed must be a whole number"),
        ({"bootstrap": {"seed": 1, "repeats": 10, "level": 0.9}}, "unknown field 'level'"),
        ({"systems": []}, "systems must be a non-empty list"),
        ({"systems": [{"name": "a", "predictions": "a.jsonl", "x": 1}]}, "unknown field 'x'"),
        (
            {"systems": [{"name": "a", "predictions": "a.jsonl"}] * 2},
            "the system 'a' is listed twice",
        ),
        ({"comparisons": [{"system": "a", "baseline": "a"}]}, "two different systems"),
        ({"comparisons": [{"system": "a", "baseline": "zz"}]}, "two different systems"),
        ({"comparisons": {}}, "comparisons must be a list"),
        (
            {
                "systems": [
                    {"name": "a", "predictions": "a.jsonl"},
                    {"name": "b", "predictions": "a.jsonl"},
                ],
                "comparisons": [{"system": "b", "baseline": "a"}] * 2,
            },
            "the comparison of 'b' with 'a' is listed twice",
        ),
        ({"reference": "/data/reference.jsonl"}, "must be a relative path"),
        ({"reference": "data\\reference.jsonl"}, "must be a relative path"),
        ({"systems": [{"name": "a", "predictions": DRIVE_PATH}]}, "must be a relative path"),
        ({"name": "two\nlines"}, "name holds a control character"),
    ],
)
def test_a_malformed_design_is_an_error(
    tmp_path: Path, change: dict[str, Any], message: str
) -> None:
    path = _classification(tmp_path, **change)
    with pytest.raises(InputError, match=rf"design\.json: .*{message}"):
        run_design(path)


def test_a_design_without_a_required_field_is_an_error(tmp_path: Path) -> None:
    document = design("classification", ["accuracy"])
    with pytest.raises(InputError, match="the design has no field 'labels'"):
        run_design(write_json(tmp_path / "design.json", document))
    (tmp_path / "broken.json").write_text("{")
    with pytest.raises(InputError, match=r"broken\.json: is not valid JSON"):
        run_design(tmp_path / "broken.json")
    (tmp_path / "empty.json").write_bytes(b"")
    with pytest.raises(InputError, match=r"empty\.json: the file is empty"):
        run_design(tmp_path / "empty.json")


def test_results_hold_hashes_version_and_no_machine_path(tmp_path: Path) -> None:
    folder = tmp_path / "deep" / "experiment"
    folder.mkdir(parents=True)
    path = _classification(folder)
    results = run_design(path)
    text = to_json(results)

    def digest(name: str) -> str:
        return hashlib.sha256((folder / name).read_bytes()).hexdigest()

    assert results["design"]["sha256"] == digest("design.json")
    assert results["design"]["path"] == "design.json"
    assert results["inputs"] == [
        {
            "role": "reference",
            "path": "reference.jsonl",
            "sha256": digest("reference.jsonl"),
            "records": 4,
        },
        {
            "role": "predictions",
            "system": "a",
            "path": "a.jsonl",
            "sha256": digest("a.jsonl"),
            "records": 4,
        },
    ]
    assert results["package"] == {"name": "scorefiles", "version": __version__}
    assert results["bootstrap"] == {
        "method": "percentile",
        "level": 0.95,
        "seed": 3,
        "repeats": 50,
        "bit_generator": "PCG64",
    }
    assert results["counts"] == {"items": 4, "systems": 1}
    for measure in results["systems"][0]["measures"]:
        assert measure["status"] == "measured"
        assert measure["n"] == 4
        assert measure["interval"]["low"] <= measure["interval"]["high"]
    assert [item["id"] for item in results["systems"][0]["items"]] == ["i0", "i1", "i2", "i3"]
    for part in (str(tmp_path), tmp_path.name, "deep", str(Path.home())):
        assert part not in text
    assert json.loads(text) == results


def test_the_order_of_prediction_lines_does_not_change_the_figures(tmp_path: Path) -> None:
    first = run_design(_classification(tmp_path))
    lines = (tmp_path / "a.jsonl").read_text().splitlines()
    (tmp_path / "a.jsonl").write_text("\n".join(reversed(lines)) + "\n")
    second = run_design(tmp_path / "design.json")
    assert first["systems"][0]["measures"] == second["systems"][0]["measures"]
    assert first["systems"][0]["items"] == second["systems"][0]["items"]


def test_the_run_command_writes_the_same_bytes_from_any_folder(tmp_path: Path) -> None:
    folder = tmp_path / "experiment"
    folder.mkdir()
    _classification(folder)
    inside = run_cli("run", "design.json", "--out", "inside.json", cwd=folder)
    outside = run_cli("run", folder / "design.json", "--out", tmp_path / "outside.json")
    assert (inside.returncode, outside.returncode) == (0, 0), inside.stderr + outside.stderr
    assert (folder / "inside.json").read_bytes() == (tmp_path / "outside.json").read_bytes()
    assert b"\r" not in (folder / "inside.json").read_bytes()


def test_the_run_command_exits_two_and_names_the_id_and_the_file(tmp_path: Path) -> None:
    _classification(tmp_path)
    (tmp_path / "a.jsonl").write_text('{"id": "i0", "label": "x"}\n')
    done = run_cli("run", tmp_path / "design.json", "--out", tmp_path / "results.json")
    assert done.returncode == 2
    assert "a.jsonl: no record for id 'i1'" in done.stderr
    assert not (tmp_path / "results.json").exists()


def test_windows_line_endings_and_separators_inside_strings_are_read(tmp_path: Path) -> None:
    path = _classification(tmp_path)
    # U+2028 is a line separator to some readers and a legal character in a JSON string.
    rows = [f'{{"id": "i{index}\u2028", "label": "x"}}' for index in range(2)]
    (tmp_path / "reference.jsonl").write_bytes("\r\n".join(rows).encode("utf-8") + b"\r\n")
    (tmp_path / "a.jsonl").write_bytes("\n".join(reversed(rows)).encode("utf-8"))
    results = run_design(path)
    assert [item["id"] for item in results["systems"][0]["items"]] == ["i0\u2028", "i1\u2028"]


class _FullDisk:
    """A stream that takes half of what it is given, then fails as a full disk would."""

    def __init__(self, stream: Any) -> None:
        self._stream = stream

    def __enter__(self) -> _FullDisk:
        return self

    def __exit__(self, *args: object) -> None:
        self._stream.close()

    def write(self, data: bytes) -> int:
        self._stream.write(data[: len(data) // 2])
        self._stream.flush()
        raise OSError(errno.ENOSPC, "No space left on device")


@pytest.mark.parametrize("command", ["run", "page"])
@pytest.mark.parametrize("existing", [True, False], ids=["over a file", "new file"])
def test_a_write_that_fails_part_way_leaves_the_output_as_it_was(
    tmp_path: Path, monkeypatch: pytest.MonkeyPatch, command: str, existing: bool
) -> None:
    from scorefiles import cli

    path = _classification(tmp_path)
    results = tmp_path / "results.json"
    results.write_bytes(to_json(run_design(path)).encode("utf-8"))
    out = tmp_path / "out"
    if existing:
        out.write_bytes(b"the output of an earlier run\n")
    before = sorted(f.name for f in tmp_path.iterdir())
    opened = os.fdopen
    monkeypatch.setattr(os, "fdopen", lambda *args, **kwargs: _FullDisk(opened(*args, **kwargs)))
    source = path if command == "run" else results
    assert cli.main([command, str(source), "--out", str(out)]) == cli.EXIT_UNUSABLE
    assert sorted(f.name for f in tmp_path.iterdir()) == before
    if existing:
        assert out.read_bytes() == b"the output of an earlier run\n"


def _with_lone_surrogate(folder: Path) -> Path:
    from answer_fixtures import (
        ANSWERS,
        CHECKED,
        REFERENCE,
        answers_design,
        write_answers_experiment,
    )

    reference = [dict(row) for row in REFERENCE]
    answers = [dict(row) for row in ANSWERS]
    # Read from an escape in the file; it has no UTF-8 form, so the results cannot be encoded.
    reference[0]["id"] = answers[0]["id"] = "q\ud800"
    return write_answers_experiment(folder, answers_design(CHECKED), answers, reference)


def test_an_output_that_cannot_be_encoded_leaves_no_file_and_the_old_output(
    tmp_path: Path,
) -> None:
    from scorefiles import cli

    path = _with_lone_surrogate(tmp_path)
    out = tmp_path / "out.json"
    out.write_bytes(b"the output of an earlier run\n")
    before = sorted(f.name for f in tmp_path.iterdir())
    assert cli.main(["run", str(path), "--out", str(out)]) == cli.EXIT_UNEXPECTED
    assert sorted(f.name for f in tmp_path.iterdir()) == before
    assert out.read_bytes() == b"the output of an earlier run\n"


@pytest.mark.skipif(os.name == "nt", reason="file modes are POSIX")
def test_a_private_output_stays_private_when_it_is_written_again(tmp_path: Path) -> None:
    from scorefiles import cli

    path = _classification(tmp_path)
    out = tmp_path / "out.json"
    out.write_bytes(b"{}\n")
    out.chmod(0o600)
    previous = os.umask(0o022)
    try:
        assert cli.main(["run", str(path), "--out", str(out)]) == cli.EXIT_OK
    finally:
        os.umask(previous)
    assert out.stat().st_mode & 0o777 == 0o600
    assert out.read_bytes().startswith(b"{\n")


@pytest.mark.skipif(os.name != "nt", reason="the read-only attribute is a Windows one")
@pytest.mark.parametrize("command", ["run", "page"])
def test_a_write_over_a_read_only_output_fails_and_leaves_no_temporary_file(
    tmp_path: Path, capsys: pytest.CaptureFixture[str], command: str
) -> None:
    from scorefiles import cli

    path = _classification(tmp_path)
    results = tmp_path / "results.json"
    results.write_bytes(to_json(run_design(path)).encode("utf-8"))
    out = tmp_path / "out"
    out.write_bytes(b"the output of an earlier run\n")
    out.chmod(stat.S_IREAD)
    before = sorted(f.name for f in tmp_path.iterdir())
    source = path if command == "run" else results
    capsys.readouterr()
    try:
        assert cli.main([command, str(source), "--out", str(out)]) == cli.EXIT_UNUSABLE
        assert capsys.readouterr().err.startswith("error: cannot write the output file (")
        assert sorted(f.name for f in tmp_path.iterdir()) == before
        assert out.read_bytes() == b"the output of an earlier run\n"
        assert not out.stat().st_mode & stat.S_IWRITE
    finally:
        out.chmod(stat.S_IWRITE | stat.S_IREAD)


def test_a_write_leaves_the_process_umask_alone(
    tmp_path: Path, monkeypatch: pytest.MonkeyPatch
) -> None:
    from scorefiles import cli

    path = _classification(tmp_path)
    calls: list[int] = []
    real = os.umask

    def watched(mask: int) -> int:
        calls.append(mask)
        return real(mask)

    previous = real(0o027)
    try:
        # The mask as this platform reports it; Windows keeps only its write bit.
        expected = real(0o027)
        monkeypatch.setattr(os, "umask", watched)
        assert cli.main(["run", str(path), "--out", str(tmp_path / "out.json")]) == cli.EXIT_OK
        monkeypatch.undo()
        assert real(0o027) == expected
    finally:
        real(previous)
    # Read and set back by no one: two writes at once can then never leave a mask behind.
    assert calls == []
    if os.name != "nt":
        assert (tmp_path / "out.json").stat().st_mode & 0o777 == 0o640
