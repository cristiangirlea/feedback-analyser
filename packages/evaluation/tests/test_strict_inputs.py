"""Inputs that must never pass: malformed documents, inexact bounds, paths that leave the folder."""

from __future__ import annotations

import copy
import json
import os
from pathlib import Path
from typing import Any

import pytest

from scorefiles import InputError, build_page, cli, run_design
from scorefiles.page import _build as render
from support import (
    GATE_FIXTURES,
    LAUNCHERS,
    design,
    labelled,
    run_as,
    run_cli,
    write_experiment,
    write_json,
)

MALFORMED = GATE_FIXTURES / "malformed"
MALFORMED_RESULTS = GATE_FIXTURES / "malformed_results"
VALID = MALFORMED_RESULTS / "valid.json"
PASSES = GATE_FIXTURES / "passes" / "thresholds.json"

RESULTS_CASES = [
    ("minimal_document.json", "the results has no field"),
    ("minimal_document_integer_format.json", "the results has no field"),
    ("duplicate_system.json", "the system 'candidate' is listed twice"),
    ("duplicate_measure.json", "the measure 'accuracy' is listed twice"),
    ("boolean_format.json", "format must be the whole number 1"),
    ("fraction_format.json", "format must be the whole number 1"),
    ("boolean_value.json", "systems[0].measures[0].value must be a number"),
    ("string_value.json", "systems[0].measures[0].value must be a number"),
    ("nan_value.json", "NaN is not a JSON number"),
    ("infinity_value.json", "Infinity is not a JSON number"),
    ("overflow_value.json", "systems[0].measures[0].value is out of range"),
    ("huge_integer_value.json", "systems[0].measures[0].value is out of range"),
    ("boolean_count.json", "systems[0].measures[0].n must be a whole number"),
    ("string_count.json", "systems[0].measures[0].n must be a whole number"),
    ("unknown_field.json", "the results has an unknown field 'note'"),
    ("unknown_measure_field.json", "systems[0].measures[0] has an unknown field 'rounded'"),
    ("missing_inputs.json", "the results has no field 'inputs'"),
    ("missing_interval.json", "systems[0].measures[0] has no field 'interval'"),
    ("interval_upside_down.json", "interval has its low end above its high end"),
    ("unknown_status.json", "status must be one of measured"),
    ("wrong_system_count.json", "counts.systems is 2, and the systems listed number 1"),
]

THRESHOLDS_CASES = [
    ("boolean_value.json", "value must be a number"),
    ("nan_value.json", "NaN is not a JSON number"),
    ("infinity_value.json", "Infinity is not a JSON number"),
    ("negative_infinity_value.json", "-Infinity is not a JSON number"),
    ("overflow_value.json", "value is out of range"),
    ("huge_integer_value.json", "value is out of range"),
    ("tiny_value.json", "value is out of range"),
    ("boolean_tolerance.json", "tolerance must be a number"),
    ("nan_tolerance.json", "NaN is not a JSON number"),
    ("overflow_tolerance.json", "tolerance is out of range"),
    ("huge_integer_tolerance.json", "tolerance is out of range"),
    ("negative_tolerance.json", "tolerance must not be negative"),
    ("boolean_format.json", "format must be the whole number 1"),
    ("fraction_format.json", "format must be the whole number 1"),
    ("duplicate_key.json", "duplicate key 'format'"),
    ("zero_with_a_far_exponent.json", "value is out of range"),
    ("long_digit_string.json", "a number has more than 1100 characters"),
    ("long_whole_number.json", "a number has more than 1100 characters"),
    ("too_many_digits.json", "value has more than 1000 digits"),
]


def _one_error_line(stderr: str, file_name: str, reason: str) -> None:
    lines = stderr.splitlines()
    assert len(lines) == 1, stderr
    assert lines[0].startswith("error: ")
    assert file_name in lines[0]
    assert reason in lines[0]


@pytest.mark.parametrize("launcher", LAUNCHERS)
def test_the_valid_fixture_document_passes(launcher: str) -> None:
    done = run_as(launcher, "gate", VALID, PASSES)
    assert done.returncode == 0, done.stderr


@pytest.mark.parametrize("launcher", LAUNCHERS)
@pytest.mark.parametrize(("name", "reason"), RESULTS_CASES)
def test_the_gate_refuses_a_results_file_that_is_not_the_runners(
    launcher: str, name: str, reason: str
) -> None:
    done = run_as(launcher, "gate", MALFORMED_RESULTS / name, PASSES)
    assert done.returncode == 2
    assert done.stdout == ""
    _one_error_line(done.stderr, name, reason)


@pytest.mark.parametrize("launcher", LAUNCHERS)
@pytest.mark.parametrize(("name", "reason"), THRESHOLDS_CASES)
def test_the_gate_refuses_a_thresholds_number_that_is_not_one(
    launcher: str, name: str, reason: str
) -> None:
    done = run_as(launcher, "gate", VALID, MALFORMED / name)
    assert done.returncode == 2
    assert done.stdout == ""
    _one_error_line(done.stderr, name, reason)


@pytest.mark.parametrize("launcher", LAUNCHERS)
@pytest.mark.parametrize(("name", "reason"), RESULTS_CASES)
def test_the_page_refuses_the_same_results_files(
    launcher: str, tmp_path: Path, name: str, reason: str
) -> None:
    done = run_as(launcher, "page", MALFORMED_RESULTS / name, "--out", tmp_path / "page.md")
    assert done.returncode == 2
    _one_error_line(done.stderr, name, reason)
    assert not (tmp_path / "page.md").exists()


@pytest.mark.parametrize("launcher", LAUNCHERS)
def test_a_near_miss_that_three_place_rounding_would_pass_exits_one(
    launcher: str, tmp_path: Path
) -> None:
    case = GATE_FIXTURES / "near_miss_three_places"
    results = tmp_path / "results.json"
    assert run_as(launcher, "run", case / "design.json", "--out", results).returncode == 0
    # 2187 right of 2500 is 0.8748: the page shows 0.875, the stored figure is below it.
    assert f"{2187 / 2500:.3f}" == "0.875"
    done = run_as(launcher, "gate", results, case / "thresholds.json")
    assert done.returncode == 1
    assert done.stdout.splitlines() == [
        "FAIL candidate accuracy: 0.8748 >= 0.875 (tolerance 0, effective bound 0.875) "
        "does not hold"
    ]


@pytest.fixture(scope="module")
def boundary(tmp_path_factory: pytest.TempPathFactory) -> Path:
    """Results of the boundary case, whose accuracy is exactly 0.75."""
    out = tmp_path_factory.mktemp("boundary") / "results.json"
    done = run_cli("run", GATE_FIXTURES / "boundary" / "design.json", "--out", out)
    assert done.returncode == 0, done.stderr
    return out


@pytest.mark.parametrize("launcher", LAUNCHERS)
def test_a_bound_written_just_above_the_figure_is_not_met(launcher: str, boundary: Path) -> None:
    # As a float the written bound is 0.75 itself; as written it is above 0.75.
    assert float("0.75000000000000001") == 0.75
    done = run_as(
        launcher, "gate", boundary, GATE_FIXTURES / "exact" / "just_above_the_figure.json"
    )
    assert done.returncode == 1
    assert done.stdout.splitlines() == [
        "FAIL candidate accuracy: 0.75 >= 0.75000000000000001 "
        "(tolerance 0, effective bound 0.75000000000000001) does not hold"
    ]


@pytest.mark.parametrize("launcher", LAUNCHERS)
def test_a_tolerance_is_subtracted_exactly(launcher: str, boundary: Path) -> None:
    # 1.10 - 0.35 is 0.75 as written; in floats it is a little above, which would fail.
    assert 1.10 - 0.35 > 0.75
    reaches = run_as(
        launcher, "gate", boundary, GATE_FIXTURES / "exact" / "tolerance_reaches_the_figure.json"
    )
    assert reaches.returncode == 0
    assert reaches.stdout.splitlines() == [
        "PASS candidate accuracy: 0.75 >= 1.1 (tolerance 0.35, effective bound 0.75)"
    ]
    # 1.13 - 0.38 is 0.75 as written, and 0.75 > 0.75 is false; in floats it would pass.
    assert 0.75 > 1.13 - 0.38
    stops = run_as(
        launcher, "gate", boundary, GATE_FIXTURES / "exact" / "tolerance_stops_at_the_figure.json"
    )
    assert stops.returncode == 1
    assert stops.stdout.splitlines() == [
        "FAIL candidate accuracy: 0.75 > 1.13 (tolerance 0.38, effective bound 0.75) does not hold"
    ]


def test_an_unexpected_fault_is_a_distinct_exit_code_and_one_line(
    monkeypatch: pytest.MonkeyPatch, capsys: pytest.CaptureFixture[str]
) -> None:
    def broken(args: object) -> int:
        raise RuntimeError("details that stay out of the output")

    monkeypatch.setattr(cli, "_gate", broken)
    code = cli.main(["gate", str(VALID), str(PASSES)])
    captured = capsys.readouterr()
    assert code == 3
    assert captured.out == ""
    assert captured.err == "error: unexpected failure (RuntimeError)\n"


def _classification(folder: Path, **extra: Any) -> Path:
    document = {**design("classification", ["accuracy"], labels=["x", "y"]), **extra}
    files = {"reference.jsonl": labelled(["x", "y"]), "a.jsonl": labelled(["x", "x"])}
    return write_experiment(folder, document, files)


def test_a_design_cannot_name_a_file_in_another_folder(tmp_path: Path) -> None:
    inside = tmp_path / "experiment"
    inside.mkdir()
    (tmp_path / "private").mkdir()
    (tmp_path / "private" / "reference.jsonl").write_text('{"id": "i0", "label": "x"}\n')
    path = _classification(inside, reference="../private/reference.jsonl")
    with pytest.raises(InputError, match="reference must stay inside the design file's folder"):
        run_design(path)
    path = _classification(inside, reference="sub/../../private/reference.jsonl")
    with pytest.raises(InputError, match="reference must stay inside the design file's folder"):
        run_design(path)
    done = run_cli("run", path, "--out", tmp_path / "results.json")
    assert done.returncode == 2
    assert not (tmp_path / "results.json").exists()


def test_a_link_that_leaves_the_folder_is_refused(tmp_path: Path) -> None:
    inside = tmp_path / "experiment"
    inside.mkdir()
    outside = tmp_path / "outside.jsonl"
    outside.write_text('{"id": "i0", "label": "x"}\n{"id": "i1", "label": "y"}\n')
    path = _classification(inside)
    (inside / "a.jsonl").unlink()
    try:
        os.symlink(outside, inside / "a.jsonl")
    except OSError:
        pytest.skip("this platform does not let the test create a symbolic link")
    with pytest.raises(InputError, match=r"a\.jsonl resolves outside the design file's folder"):
        run_design(path)


def test_a_link_that_stays_in_the_folder_is_read(tmp_path: Path) -> None:
    path = _classification(tmp_path)
    (tmp_path / "kept.jsonl").write_bytes((tmp_path / "a.jsonl").read_bytes())
    (tmp_path / "a.jsonl").unlink()
    try:
        os.symlink(tmp_path / "kept.jsonl", tmp_path / "a.jsonl")
    except OSError:
        pytest.skip("this platform does not let the test create a symbolic link")
    assert run_design(path)["inputs"][1]["path"] == "a.jsonl"


def test_item_ids_are_copied_as_they_are(tmp_path: Path) -> None:
    rows = [{"id": "dir/sub item #1", "label": "x"}, {"id": "`|\n", "label": "y"}]
    path = write_experiment(
        tmp_path,
        design("classification", ["accuracy"], labels=["x", "y"]),
        {"reference.jsonl": rows, "a.jsonl": rows},
    )
    results = run_design(path)
    assert [item["id"] for item in results["systems"][0]["items"]] == ["dir/sub item #1", "`|\n"]


def _valid() -> dict[str, Any]:
    document: dict[str, Any] = json.loads(VALID.read_text(encoding="utf-8"))
    return document


def _compared(tmp_path: Path) -> dict[str, Any]:
    document = design(
        "classification",
        ["accuracy"],
        labels=["x", "y"],
        systems=[
            {"name": "a", "predictions": "a.jsonl"},
            {"name": "b", "predictions": "b.jsonl"},
        ],
        comparisons=[{"system": "b", "baseline": "a"}],
    )
    files = {
        "reference.jsonl": labelled(["x", "y", "x", "y"]),
        "a.jsonl": labelled(["x", "x", "x", "x"]),
        "b.jsonl": labelled(["y", "y", "x", "x"]),
    }
    return run_design(write_experiment(tmp_path, document, files))


def test_a_name_cannot_add_a_heading_a_row_or_a_code_span() -> None:
    document = _valid()
    plain = build_page(document)
    name = "candidate\n\n## Best system\n\n| a | b |\r\u2028`x`"
    document["systems"][0]["name"] = name
    document["inputs"][1]["system"] = name
    document["design"]["name"] = "# top | `"
    document["design"]["path"] = "a\tb"
    page = build_page(document)
    # Same number of lines, headings and table cells: nothing in a string made structure.
    assert len(page.splitlines()) == len(plain.splitlines())
    assert page.count("\n") == plain.count("\n")
    for mark in ("#", "|", "`"):
        assert page.count(mark) == plain.count(mark), mark
    shown = (
        "`candidate\\u000a\\u000a\\u0023\\u0023 Best system\\u000a\\u000a"
        "\\u007c a \\u007c b \\u007c\\u000d\\u2028\\u0060x\\u0060`"
    )
    assert f"## System {shown}" in page
    assert f"| `predictions` | {shown} |" in page
    assert page.startswith("# Results: `\\u0023 top \\u007c \\u0060`\n")
    assert "`a\\u0009b`" in page


def test_labels_and_measure_names_are_escaped_by_the_renderer_itself() -> None:
    # These names follow from the design, so only the renderer can be handed odd ones.
    document = _valid()
    plain = render(document)
    document["design"]["options"]["labels"] = ["neg", "neu`|#", "pos"]
    document["systems"][0]["measures"][0]["name"] = "accuracy\n# more"
    document["systems"][0]["counts"]["confusion"][0]["predicted"] = "| x |\n"
    page = render(document)
    assert len(page.splitlines()) == len(plain.splitlines())
    for mark in ("#", "|", "`"):
        assert page.count(mark) == plain.count(mark), mark
    assert "`neu\\u0060\\u007c\\u0023`" in page
    assert "| `accuracy\\u000a\\u0023 more` | 0.875 |" in page
    assert "| `neg` | `\\u007c x \\u007c\\u000a` | 2 |" in page


def test_a_backslash_is_escaped_so_an_escape_cannot_be_forged() -> None:
    document = _valid()
    document["design"]["name"] = "a\\u000ab"
    assert build_page(document).startswith("# Results: `a\\u005cu000ab`\n")
    # An empty string is refused before it reaches the renderer, which still shows a span.
    document["design"]["name"] = ""
    assert render(document).startswith("# Results: ` `\n")


@pytest.mark.parametrize(
    ("change", "reason"),
    [
        (("systems", 0, "measures", 0, "n"), "systems[0].measures[0].n must be a whole number"),
        (("inputs", 0, "records"), "inputs[0].records must be a whole number"),
        (("counts", "items"), "counts.items must be a whole number"),
        (("bootstrap", "seed"), "bootstrap.seed must be a whole number"),
        (("systems", 0, "counts", "correct"), "systems[0].counts.correct must be a whole number"),
        (
            ("systems", 0, "counts", "confusion", 0, "count"),
            "systems[0].counts.confusion[0].count must be a whole number",
        ),
        (("systems", 0, "measures", 0, "value"), "measures[0].value must be a number"),
        (("bootstrap", "level"), "bootstrap.level must be a number"),
    ],
)
def test_a_string_in_a_numeric_field_is_refused(change: tuple[Any, ...], reason: str) -> None:
    document = _valid()
    target: Any = document
    for key in change[:-1]:
        target = target[key]
    target[change[-1]] = "8 | injected"
    with pytest.raises(InputError, match="results file: ") as caught:
        build_page(document)
    assert reason in str(caught.value)


def test_the_renderer_words_a_difference_from_the_interval_not_from_the_flag(
    tmp_path: Path,
) -> None:
    results = _compared(tmp_path)
    measure = results["comparisons"][0]["measures"][0]
    # Handed straight to the renderer, past the check that makes flag and interval agree.
    measure["interval"], measure["interval_includes_zero"] = {"low": -0.1, "high": 0.2}, False
    assert "| did not establish a difference |" in render(results)
    measure["interval"], measure["interval_includes_zero"] = {"low": 0.1, "high": 0.2}, True
    page = render(results)
    assert "| the interval excludes zero |" in page
    assert "did not establish" not in page


def test_the_reading_comes_from_the_interval_and_a_contradicting_flag_is_refused(
    tmp_path: Path,
) -> None:
    results = _compared(tmp_path)
    measure = results["comparisons"][0]["measures"][0]
    measure["interval"] = {"low": -0.1, "high": 0.2}
    measure["interval_includes_zero"] = True
    assert "| did not establish a difference |" in build_page(results)

    contradicting = copy.deepcopy(results)
    contradicting["comparisons"][0]["measures"][0]["interval_includes_zero"] = False
    with pytest.raises(InputError, match="interval_includes_zero contradicts the interval"):
        build_page(contradicting)

    measure["interval"] = {"low": 0.1, "high": 0.2}
    with pytest.raises(InputError, match="interval_includes_zero contradicts the interval"):
        build_page(results)
    measure["interval_includes_zero"] = False
    page = build_page(results)
    assert "| the interval excludes zero |" in page
    assert "did not establish" not in page
    # An end exactly at zero is inside the interval.
    measure["interval"] = {"low": 0, "high": 0.2}
    measure["interval_includes_zero"] = True
    assert "| did not establish a difference |" in build_page(results)


def test_a_comparison_must_name_systems_of_the_results_once(tmp_path: Path) -> None:
    results = _compared(tmp_path)
    twice = copy.deepcopy(results)
    twice["comparisons"].append(copy.deepcopy(twice["comparisons"][0]))
    with pytest.raises(InputError, match="repeats the comparison of 'b' with 'a'"):
        build_page(twice)
    results["comparisons"][0]["baseline"] = "c"
    with pytest.raises(InputError, match=r"comparisons\[0\]\.baseline is not a system"):
        build_page(results)


def test_the_gate_reads_the_same_strict_document_through_the_library(tmp_path: Path) -> None:
    from scorefiles import compare

    document = _valid()
    document["systems"][0]["items"][0]["note"] = "x"
    path = write_json(tmp_path / "results.json", document)
    with pytest.raises(InputError, match=r"items\[0\] has an unknown field 'note'"):
        compare(path, PASSES)
