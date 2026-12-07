from __future__ import annotations

import json
import re
from pathlib import Path
from typing import Any

import pytest

from scorefiles import InputError, build_page, format_figure, run_design
from scorefiles.page import escape
from support import GATE_FIXTURES, design, labelled, run_cli, write_experiment

SPAN = re.compile(r"`([^`]*)`")
NUMBER = re.compile(r"-?\d+(?:\.\d+)?")
BANNED = [
    "better",
    "worse",
    "best",
    "worst",
    "higher",
    "lower",
    "superior",
    "inferior",
    "outperform",
    "outperforms",
    "beats",
    "wins",
    "loses",
    "ahead",
    "behind",
    "strong",
    "weak",
    "good",
    "bad",
    "excellent",
    "poor",
    "significant",
    "significantly",
    "improved",
    "improvement",
    "impressive",
    "robust",
    "accurate",
    "leading",
    "top",
    "first",
    "second",
    "rank",
    "ranking",
]


def _walk(node: Any) -> list[Any]:
    if isinstance(node, dict):
        return [*node.keys(), *(leaf for value in node.values() for leaf in _walk(value))]
    if isinstance(node, list):
        return [leaf for value in node for leaf in _walk(value)]
    return [node]


def _two_systems(folder: Path) -> dict[str, Any]:
    reference = ["x", "y", "x", "x", "y", "x", "y", "x", "y", "y"]
    document = design(
        "classification",
        ["macro_f1", "accuracy", "precision", "recall"],
        name="two systems",
        labels=["x", "y"],
        unknown_label="wrong",
        systems=[
            {"name": "a", "predictions": "a.jsonl"},
            {"name": "b", "predictions": "b.jsonl"},
            {"name": "c", "predictions": "c.jsonl"},
        ],
        comparisons=[
            {"system": "b", "baseline": "a"},
            {"system": "c", "baseline": "a"},
            {"system": "c", "baseline": "b"},
        ],
        bootstrap={"seed": 11, "repeats": 300},
    )
    files = {
        "reference.jsonl": labelled(reference),
        # a is wrong on every item, b is wrong once, c is right on every item.
        "a.jsonl": labelled(["y" if label == "x" else "other" for label in reference]),
        "b.jsonl": labelled(["y", *reference[1:]]),
        "c.jsonl": labelled(reference),
    }
    return run_design(write_experiment(folder, document, files))


def test_every_figure_and_string_on_the_page_is_in_the_data(tmp_path: Path) -> None:
    results = _two_systems(tmp_path)
    page = build_page(results)
    leaves = _walk(results)
    strings = {leaf for leaf in leaves if isinstance(leaf, str)}
    whole = {str(leaf) for leaf in leaves if isinstance(leaf, int) and not isinstance(leaf, bool)}
    rounded = {format_figure(leaf) for leaf in leaves if isinstance(leaf, float)}

    spans = SPAN.findall(page)
    assert len(spans) > 40
    for span in spans:
        assert span in {escape(text) for text in strings}, span
    numbers = NUMBER.findall(SPAN.sub("", page))
    assert len(numbers) > 60
    for number in numbers:
        assert number in whole or number in rounded, number


def test_each_measure_row_holds_its_figure_interval_count_and_status(tmp_path: Path) -> None:
    results = _two_systems(tmp_path)
    page = build_page(results)
    sections = page.split("\n## ")
    for system in results["systems"]:
        section = next(part for part in sections if part.startswith(f"System `{system['name']}`"))
        for measure in system["measures"]:
            row = (
                f"| `{measure['name']}` | {format_figure(measure['value'])} "
                f"| {format_figure(measure['interval']['low'])} "
                f"| {format_figure(measure['interval']['high'])} | {measure['n']} | `measured` |"
            )
            assert row in section
    for field in ("seed", "repeats"):
        assert f"| {field.capitalize()} | {results['bootstrap'][field]} |" in page
    for entry in results["inputs"]:
        assert f"`{entry['sha256']}`" in page
    assert f"`{results['design']['sha256']}`" in page
    assert "| `y` | none | 5 |" in page


def test_a_difference_whose_interval_includes_zero_is_not_established(tmp_path: Path) -> None:
    results = _two_systems(tmp_path)
    page = build_page(results)
    by_pair = {(c["system"], c["baseline"]): c for c in results["comparisons"]}
    # c is right on every item and a on none: every resample differs by 1, so zero is outside.
    accuracy = next(m for m in by_pair[("c", "a")]["measures"] if m["name"] == "accuracy")
    assert accuracy["interval"] == {"low": 1.0, "high": 1.0}
    assert not accuracy["interval_includes_zero"]
    assert (
        "| `accuracy` | 1.000 | 1.000 | 1.000 | 10 | `measured` | the interval excludes zero |"
        in page
    )
    # c is right on every item and b on all but one: a resample without that item has a
    # difference of 0, and more than a fortieth of them have none, so the low end is 0.
    close = next(
        m
        for c in results["comparisons"]
        if (c["system"], c["baseline"]) == ("c", "b")
        for m in c["measures"]
        if m["name"] == "accuracy"
    )
    assert close["interval"]["low"] == 0.0
    assert close["interval"]["high"] > 0.0
    assert close["interval_includes_zero"] is True
    rows = [m for c in results["comparisons"] for m in c["measures"]]
    # The page must be tried on both wordings, so the data must hold a case of each.
    assert any(m["interval_includes_zero"] for m in rows)
    assert any(not m["interval_includes_zero"] for m in rows)
    assert page.count("did not establish a difference") == sum(
        m["interval_includes_zero"] for m in rows
    )
    assert page.count("the interval excludes zero") == sum(
        not m["interval_includes_zero"] for m in rows
    )
    assert "no difference" not in page


def test_identical_systems_did_not_establish_a_difference(tmp_path: Path) -> None:
    document = design(
        "classification",
        ["accuracy"],
        labels=["x", "y"],
        systems=[
            {"name": "a", "predictions": "a.jsonl"},
            {"name": "b", "predictions": "a.jsonl"},
        ],
        comparisons=[{"system": "b", "baseline": "a"}],
    )
    files = {"reference.jsonl": labelled(["x", "y", "x"]), "a.jsonl": labelled(["x", "x", "x"])}
    results = run_design(write_experiment(tmp_path, document, files))
    measure = results["comparisons"][0]["measures"][0]
    # The same predictions twice: every resample's difference is 0, an interval from 0 to 0.
    assert (measure["difference"], measure["interval"]) == (0.0, {"low": 0.0, "high": 0.0})
    assert measure["interval_includes_zero"] is True
    page = build_page(results)
    assert "| 0.000 | 0.000 | 0.000 | 3 | `measured` | did not establish a difference |" in page
    assert "excludes zero" not in page


def test_the_page_has_no_adjectives_or_ranking_words(tmp_path: Path) -> None:
    page = build_page(_two_systems(tmp_path))
    words = set(re.findall(r"[a-z-]+", SPAN.sub("", page).lower()))
    assert not words & set(BANNED)
    assert "rounded to three decimal places, half to even" in page


def test_rounding_is_fixed() -> None:
    # 0.0625 and 0.1875 are exact in binary, so the tie rule is what decides: half to even.
    assert format_figure(0.0625) == "0.062"
    assert format_figure(0.1875) == "0.188"
    assert format_figure(2 / 3) == "0.667"
    assert format_figure(-0.0001) == "0.000"
    assert format_figure(-0.25) == "-0.250"
    assert format_figure(1.0) == "1.000"


def test_the_page_command_builds_from_fixture_results_alone(tmp_path: Path) -> None:
    results_file = tmp_path / "results.json"
    done = run_cli("run", GATE_FIXTURES / "passes" / "design.json", "--out", results_file)
    assert done.returncode == 0, done.stderr
    # Built in another folder with only the results file: no input file is read again.
    alone = tmp_path / "alone"
    alone.mkdir()
    (alone / "results.json").write_bytes(results_file.read_bytes())
    built = run_cli("page", "results.json", "--out", "page.md", cwd=alone)
    assert built.returncode == 0, built.stderr
    page = (alone / "page.md").read_bytes().decode("utf-8")
    assert b"\r" not in (alone / "page.md").read_bytes()
    assert page == build_page(json.loads(results_file.read_text(encoding="utf-8")))
    assert page.startswith("# Results: `passes`\n")
    assert "| `accuracy` | 0.875 |" in page
    assert str(tmp_path) not in page


def test_the_page_shows_grouping_and_retrieval_results(tmp_path: Path) -> None:
    grouping = tmp_path / "grouping"
    grouping.mkdir()
    path = write_experiment(
        grouping,
        design("grouping", ["v_measure", "purity", "unassigned_share"]),
        {
            "reference.jsonl": labelled(["a", "a", "b", "b"], "group"),
            "a.jsonl": labelled(["g", "g", None, "h"], "group"),
        },
    )
    page = build_page(run_design(path))
    assert "| `unassigned_share` | 0.250 |" in page
    assert "| `unassigned` | `one_group` |" in page
    assert "| `unassigned` | 1 |" in page

    retrieval = tmp_path / "retrieval"
    retrieval.mkdir()
    path = write_experiment(
        retrieval,
        design("retrieval", ["hit_rate", "no_answer_returned_share"], k=2, relevance="binary"),
        {
            "reference.jsonl": [{"id": "q0", "relevant": ["d1"]}, {"id": "q1", "relevant": []}],
            "a.jsonl": [{"id": "q0", "ranked": ["d1"]}, {"id": "q1", "ranked": ["d5"]}],
        },
    )
    page = build_page(run_design(path))
    assert "| `hit_rate@2` | 1.000 | 1.000 | 1.000 | 1 | `measured` |" in page
    assert "| `k` | 2 |" in page


@pytest.mark.parametrize("document", [{}, {"format": 2}, {"format": 1}, {"format": 1, "design": 4}])
def test_a_document_that_is_not_results_is_refused(document: dict[str, Any]) -> None:
    with pytest.raises(InputError, match="results file"):
        build_page(document)


def test_the_page_command_exits_two_for_a_file_that_is_not_results(tmp_path: Path) -> None:
    thresholds = GATE_FIXTURES / "passes" / "thresholds.json"
    done = run_cli("page", thresholds, "--out", tmp_path / "page.md")
    assert done.returncode == 2
    assert not (tmp_path / "page.md").exists()
