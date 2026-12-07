"""The threshold command, judged by its exit code through the command line."""

from __future__ import annotations

import json
from pathlib import Path
from typing import Any

import pytest

from support import GATE_FIXTURES, run_cli, write_json

MALFORMED = GATE_FIXTURES / "malformed"


@pytest.fixture(scope="module")
def results(tmp_path_factory: pytest.TempPathFactory) -> dict[str, Path]:
    """Score each fixture case once, through the command line."""
    folder = tmp_path_factory.mktemp("results")
    written: dict[str, Path] = {}
    for case in ("passes", "near_miss", "boundary"):
        written[case] = folder / f"{case}.json"
        done = run_cli("run", GATE_FIXTURES / case / "design.json", "--out", written[case])
        assert done.returncode == 0, done.stderr
    return written


def _gate(results_file: Path, thresholds: Path) -> tuple[int, list[str]]:
    done = run_cli("gate", results_file, thresholds)
    return done.returncode, done.stdout.splitlines()


def _thresholds(folder: Path, *entries: dict[str, Any]) -> Path:
    return write_json(folder / "thresholds.json", {"format": 1, "thresholds": list(entries)})


def test_a_case_that_meets_its_thresholds_exits_zero(results: dict[str, Path]) -> None:
    code, lines = _gate(results["passes"], GATE_FIXTURES / "passes" / "thresholds.json")
    assert code == 0
    # 7 of 8 right is 0.875; one line per threshold, each with its reason.
    assert lines[0] == "PASS candidate accuracy: 0.875 >= 0.8 (tolerance 0, effective bound 0.8)"
    assert lines[1].startswith("PASS candidate macro_f1: 0.86")
    assert len(lines) == 2


def test_a_small_miss_exits_one(results: dict[str, Path]) -> None:
    # 0.875 against 0.88: rounded to two places the figure would pass, unrounded it does not.
    assert round(0.875, 2) == 0.88
    code, lines = _gate(results["near_miss"], GATE_FIXTURES / "near_miss" / "thresholds.json")
    assert code == 1
    assert lines == [
        "FAIL candidate accuracy: 0.875 >= 0.88 (tolerance 0, effective bound 0.88) does not hold"
    ]


def test_a_figure_exactly_at_the_threshold_meets_it(results: dict[str, Path]) -> None:
    code, lines = _gate(results["boundary"], GATE_FIXTURES / "boundary" / "thresholds.json")
    assert code == 0
    assert lines == ["PASS candidate accuracy: 0.75 >= 0.75 (tolerance 0, effective bound 0.75)"]


@pytest.mark.parametrize(
    ("comparison", "value", "code"),
    [(">", 0.75, 1), ("<=", 0.75, 0), ("<", 0.75, 1), ("<", 0.76, 0), (">", 0.74, 0)],
)
def test_each_comparison_at_the_boundary(
    results: dict[str, Path], tmp_path: Path, comparison: str, value: float, code: int
) -> None:
    entry = {"measure": "accuracy", "comparison": comparison, "value": value}
    assert _gate(results["boundary"], _thresholds(tmp_path, entry))[0] == code


def test_a_tolerance_is_printed_with_the_bound_it_gives(
    results: dict[str, Path], tmp_path: Path
) -> None:
    entry = {"measure": "accuracy", "comparison": ">=", "value": 0.88, "tolerance": 0.005}
    code, lines = _gate(results["near_miss"], _thresholds(tmp_path, entry))
    assert code == 0
    assert lines == [
        "PASS candidate accuracy: 0.875 >= 0.88 (tolerance 0.005, effective bound 0.875)"
    ]
    entry["tolerance"] = 0.004
    code, lines = _gate(results["near_miss"], _thresholds(tmp_path, entry))
    assert code == 1
    assert lines == [
        "FAIL candidate accuracy: 0.875 >= 0.88 (tolerance 0.004, effective bound 0.876) "
        "does not hold"
    ]
    # For an upper bound the tolerance is added.
    upper = {"measure": "accuracy", "comparison": "<=", "value": 0.87, "tolerance": 0.005}
    code, lines = _gate(results["near_miss"], _thresholds(tmp_path, upper))
    assert code == 0
    assert lines == [
        "PASS candidate accuracy: 0.875 <= 0.87 (tolerance 0.005, effective bound 0.875)"
    ]


def test_one_miss_among_passes_exits_one_with_a_line_each(
    results: dict[str, Path], tmp_path: Path
) -> None:
    met = {"measure": "accuracy", "comparison": ">=", "value": 0.5}
    missed = {"measure": "recall:pos", "comparison": ">=", "value": 0.9}
    code, lines = _gate(results["passes"], _thresholds(tmp_path, met, missed))
    assert code == 1
    assert [line.split()[0] for line in lines] == ["PASS", "FAIL"]


@pytest.mark.parametrize(
    ("name", "code", "reason"),
    [
        ("every_measure_unknown.json", 1, "the measure is not in the results"),
        ("one_measure_absent.json", 1, "FAIL candidate coverage: the measure is not in the"),
        ("unknown_system.json", 1, "FAIL other accuracy: the system is not in the results"),
        ("empty_file.json", 2, "empty_file.json: the file is empty"),
        ("empty_list.json", 2, "thresholds must be a non-empty list"),
        ("not_json.json", 2, "not_json.json: is not valid JSON"),
        ("bare_list.json", 2, "the thresholds file must be an object"),
        ("unknown_field.json", 2, "a threshold has an unknown field 'skip'"),
        ("bad_comparison.json", 2, "comparison must be one of"),
        ("value_not_a_number.json", 2, "value must be a number"),
        ("negative_tolerance.json", 2, "tolerance must not be negative"),
    ],
)
def test_malformed_and_unknown_thresholds_never_pass(
    results: dict[str, Path], name: str, code: int, reason: str
) -> None:
    done = run_cli("gate", results["passes"], MALFORMED / name)
    assert done.returncode == code
    assert reason in (done.stdout if code == 1 else done.stderr)
    assert "PASS" not in done.stdout or code == 1


def test_every_unknown_measure_gets_its_own_failing_line(results: dict[str, Path]) -> None:
    code, lines = _gate(results["passes"], MALFORMED / "every_measure_unknown.json")
    assert code == 1
    assert len(lines) == 2
    assert all(line.startswith("FAIL") for line in lines)


def test_a_missing_thresholds_file_or_argument_never_passes(results: dict[str, Path]) -> None:
    assert run_cli("gate", results["passes"], MALFORMED / "absent.json").returncode == 2
    # The thresholds path is a required argument: there is no default file.
    assert run_cli("gate", results["passes"]).returncode == 2


def test_the_command_has_no_way_to_skip_or_soften(results: dict[str, Path]) -> None:
    thresholds = GATE_FIXTURES / "near_miss" / "thresholds.json"
    for flag in ("--skip", "--force", "--warn-only", "--tolerance=1", "--no-fail"):
        assert run_cli("gate", results["near_miss"], thresholds, flag).returncode == 2
    help_text = run_cli("gate", "--help").stdout
    assert [line for line in help_text.splitlines() if line.strip().startswith("-")] == [
        "  -h, --help  show this help message and exit"
    ]


def test_results_that_are_not_results_never_pass(results: dict[str, Path], tmp_path: Path) -> None:
    thresholds = GATE_FIXTURES / "passes" / "thresholds.json"
    # A thresholds file given as the results file is not a results document.
    assert run_cli("gate", thresholds, thresholds).returncode == 2
    document = json.loads(results["passes"].read_text(encoding="utf-8"))
    document["systems"][0]["measures"][0]["value"] = "0.875"
    done = run_cli("gate", write_json(tmp_path / "results.json", document), thresholds)
    assert done.returncode == 2
    assert "systems[0].measures[0].value must be a number" in done.stderr
    document["systems"] = []
    assert run_cli("gate", write_json(tmp_path / "none.json", document), thresholds).returncode == 2


def test_several_systems_need_a_named_system(results: dict[str, Path], tmp_path: Path) -> None:
    document = json.loads(results["passes"].read_text(encoding="utf-8"))
    document["systems"].append({**document["systems"][0], "name": "second"})
    document["counts"]["systems"] = 2
    document["inputs"].append({**document["inputs"][1], "system": "second"})
    two = write_json(tmp_path / "two.json", document)
    entry: dict[str, Any] = {"measure": "accuracy", "comparison": ">=", "value": 0.8}
    code, lines = _gate(two, _thresholds(tmp_path, entry))
    assert code == 1
    assert lines == ["FAIL accuracy: names no system and the results hold 2"]
    entry["system"] = "second"
    assert _gate(two, _thresholds(tmp_path, entry))[0] == 0
