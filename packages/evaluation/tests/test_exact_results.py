"""A results file is read as written, is complete, and agrees with itself."""

from __future__ import annotations

import copy
import json
import re
import secrets
from collections.abc import Callable
from decimal import Decimal
from pathlib import Path
from typing import Any

import pytest

from scorefiles import InputError, build_page, classification, grouping, retrieval, run_design
from scorefiles.checks import show
from scorefiles.schema import MEASURES
from support import (
    GATE_FIXTURES,
    LAUNCHERS,
    design,
    labelled,
    run_as,
    write_experiment,
    write_json,
)

VALID = GATE_FIXTURES / "malformed_results" / "valid.json"
PASSES = GATE_FIXTURES / "passes" / "thresholds.json"
EXACT = GATE_FIXTURES / "exact"
Edit = Callable[[dict[str, Any]], Any]


def _system(document: dict[str, Any]) -> dict[str, Any]:
    first: dict[str, Any] = document["systems"][0]
    return first


def _extra_input(document: dict[str, Any]) -> None:
    document["inputs"].append(copy.deepcopy(document["inputs"][1]))


def _drop_last_measure(document: dict[str, Any]) -> None:
    _system(document)["measures"].pop()


def _swap_measures(document: dict[str, Any]) -> None:
    measures = _system(document)["measures"]
    measures[0], measures[1] = measures[1], measures[0]


def _unnamed_system(document: dict[str, Any]) -> None:
    _system(document)["name"] = ""
    document["inputs"][1]["system"] = ""


def _flip_correct(document: dict[str, Any]) -> None:
    item = _system(document)["items"][0]
    item["correct"] = not item["correct"]


# One edit of the valid fixture each, with the reason the document is then refused.
EDITS: list[tuple[str, Edit, str]] = [
    (
        "prediction input without its system",
        lambda d: d["inputs"][1].pop("system"),
        "inputs[1] has no field 'system'",
    ),
    (
        "no item entries",
        lambda d: _system(d).update(items=[]),
        "systems[0].counts.confusion does not match the items",
    ),
    (
        "one item entry fewer",
        lambda d: _system(d)["items"].pop(),
        "systems[0].counts.confusion does not match the items",
    ),
    (
        "an item id twice",
        lambda d: _system(d)["items"][1].update(id=_system(d)["items"][0]["id"]),
        "systems[0]: the item id 'item-1' is listed twice",
    ),
    (
        "stated item count",
        lambda d: d["counts"].update(items=9),
        "counts.items is 9, and the item entries of a system number 8",
    ),
    (
        "a system's item count",
        lambda d: _system(d)["counts"].update(items=9),
        "systems[0].counts.items is 9, and its item entries number 8",
    ),
    (
        "reference record count",
        lambda d: d["inputs"][0].update(records=7),
        "inputs[0].records is 7, and the items number 8",
    ),
    (
        "prediction record count",
        lambda d: d["inputs"][1].update(records=9),
        "inputs[1].records is 9, and the items number 8",
    ),
    (
        "input of another system",
        lambda d: d["inputs"][1].update(system="other"),
        "inputs[1].system is not the system at that place in systems",
    ),
    (
        "reference input with a system",
        lambda d: d["inputs"][0].update(system="candidate"),
        "inputs[0] has an unknown field 'system'",
    ),
    ("an input too many", _extra_input, "the number of inputs is 3"),
    (
        "an input too few",
        lambda d: d["inputs"].pop(),
        "the number of inputs is 1, and the reference and systems number 2",
    ),
    (
        "roles the wrong way round",
        lambda d: d["inputs"][0].update(role="predictions"),
        "inputs[0].role must be one of reference",
    ),
    (
        "input hash that is not one",
        lambda d: d["inputs"][0].update(sha256="abc"),
        "inputs[0].sha256 must be 64 lower-case hexadecimal digits",
    ),
    (
        "design hash that is not one",
        lambda d: d["design"].update(sha256="A" * 64),
        "design.sha256 must be 64 lower-case hexadecimal digits",
    ),
    (
        "count of correct items",
        lambda d: _system(d)["counts"].update(correct=3),
        "systems[0].counts.correct is 3, and the correct items number 7",
    ),
    (
        "count outside the label set",
        lambda d: _system(d)["counts"].update(outside_label_set=1),
        "systems[0].counts.outside_label_set is 1",
    ),
    (
        "a confusion count",
        lambda d: _system(d)["counts"]["confusion"][0].update(count=5),
        "systems[0].counts.confusion does not match the items",
    ),
    (
        "a confusion cell twice",
        lambda d: _system(d)["counts"]["confusion"].append(_system(d)["counts"]["confusion"][0]),
        "repeats a pair of labels",
    ),
    ("an item's correct flag", _flip_correct, "systems[0].items[0].correct contradicts its two"),
    (
        "an item's reference label",
        lambda d: _system(d)["items"][0].update(reference="mixed"),
        "systems[0].items[0].reference must be one of neg, neu, pos",
    ),
    (
        "a measure's item count",
        lambda d: _system(d)["measures"][0].update(n=7),
        "systems[0].measures[0].n is 7, and its items number 8",
    ),
    ("a measure missing", _drop_last_measure, "are not the measures of the design, in its order"),
    ("measures out of order", _swap_measures, "are not the measures of the design, in its order"),
    (
        "a design measure of another task",
        lambda d: d["design"].update(measures=["purity"]),
        "an entry of design.measures must be one of macro_f1, accuracy, precision, recall",
    ),
    (
        "fewer design measures",
        lambda d: d["design"].update(measures=["accuracy"]),
        "are not the measures of the design, in its order",
    ),
    (
        "a label twice",
        lambda d: d["design"]["options"].update(labels=["neg", "neg", "pos"]),
        "the label 'neg' is listed twice",
    ),
    (
        "an unknown option value",
        lambda d: d["design"]["options"].update(unknown_label="ignore"),
        "design.options.unknown_label must be one of error, wrong",
    ),
    (
        "another interval method",
        lambda d: d["bootstrap"].update(method="normal"),
        "bootstrap.method must be one of percentile",
    ),
    (
        "another interval level",
        lambda d: d["bootstrap"].update(level=0.9),
        "bootstrap.level must be 0.95",
    ),
    (
        "another bit generator",
        lambda d: d["bootstrap"].update(bit_generator="MT19937"),
        "bootstrap.bit_generator must be one of PCG64",
    ),
    (
        "another package",
        lambda d: d["package"].update(name="other"),
        "package.name must be one of scorefiles",
    ),
    (
        "an empty item id",
        lambda d: _system(d)["items"][0].update(id=""),
        "systems[0].items[0].id must be a non-empty string",
    ),
    (
        "an empty reference path",
        lambda d: d["inputs"][0].update(path=""),
        "inputs[0].path must be a non-empty string",
    ),
    (
        "an empty predictions path",
        lambda d: d["inputs"][1].update(path=""),
        "inputs[1].path must be a non-empty string",
    ),
    (
        "an empty design name",
        lambda d: d["design"].update(name=""),
        "design.name must be a non-empty string",
    ),
    (
        "an empty design file name",
        lambda d: d["design"].update(path=""),
        "design.path must be a non-empty string",
    ),
    ("an empty system name", _unnamed_system, "systems[0].name must be a non-empty string"),
    (
        "an empty label",
        lambda d: d["design"]["options"].update(labels=["neg", "neu", ""]),
        "an entry of design.options.labels must be a non-empty string",
    ),
    (
        "an empty predicted label",
        lambda d: _system(d)["items"][2].update(predicted=""),
        "systems[0].items[2].predicted must be a non-empty string",
    ),
    (
        "an empty package version",
        lambda d: d["package"].update(version=""),
        "package.version must be a non-empty string",
    ),
    (
        "a seed at the first value past the range",
        lambda d: d["bootstrap"].update(seed=2**64),
        "bootstrap.seed must be a whole number from 0 to 18446744073709551615",
    ),
]


def _edited(folder: Path, edit: Edit) -> Path:
    document = json.loads(VALID.read_text(encoding="utf-8"))
    edit(document)
    return write_json(folder / "edited.json", document)


def _refused(launcher: str, results: Path, folder: Path, reason: str) -> None:
    """Both commands exit 2 with one line that names the file and the reason."""
    page = folder / "page.md"
    for done in (
        run_as(launcher, "gate", results, PASSES),
        run_as(launcher, "page", results, "--out", page),
    ):
        assert done.returncode == 2, done.stdout + done.stderr
        assert done.stdout == ""
        lines = done.stderr.splitlines()
        assert len(lines) == 1, done.stderr
        assert lines[0].startswith("error: ")
        assert results.name in lines[0]
        assert reason in lines[0]
    assert not page.exists()


def test_the_unedited_fixture_is_accepted_by_both_commands(tmp_path: Path) -> None:
    results = _edited(tmp_path, lambda d: None)
    assert run_as("module", "gate", results, PASSES).returncode == 0
    assert run_as("module", "page", results, "--out", tmp_path / "page.md").returncode == 0


@pytest.mark.parametrize("launcher", LAUNCHERS)
@pytest.mark.parametrize(
    ("edit", "reason"), [case[1:] for case in EDITS], ids=[c[0] for c in EDITS]
)
def test_one_edit_of_the_valid_fixture_is_refused_by_both_commands(
    launcher: str, tmp_path: Path, edit: Edit, reason: str
) -> None:
    _refused(launcher, _edited(tmp_path, edit), tmp_path, reason)


def _rewritten(folder: Path, pattern: str, replacement: str) -> Path:
    """The valid fixture with one piece of its text replaced, digits and all."""
    text, count = re.subn(pattern, replacement, VALID.read_text(encoding="utf-8"), count=1)
    assert count == 1
    path = folder / "rewritten.json"
    path.write_bytes(text.encode("utf-8"))
    return path


ACCURACY_INTERVAL = r'"low": 0\.625,\s+"high": 1\.0'
ACCURACY_VALUE = r'"name": "accuracy",\s+"value": 0\.875'


@pytest.mark.parametrize("launcher", LAUNCHERS)
def test_an_interval_inverted_only_in_its_written_digits_is_refused(
    launcher: str, tmp_path: Path
) -> None:
    # As floats both ends are 0.75; as written the low end is above the high end.
    assert float("0.75000000000000001") == 0.75
    results = _rewritten(tmp_path, ACCURACY_INTERVAL, '"low": 0.75000000000000001, "high": 0.75')
    _refused(launcher, results, tmp_path, "interval has its low end above its high end")


@pytest.mark.parametrize("launcher", LAUNCHERS)
@pytest.mark.parametrize(
    ("written", "reason"),
    [
        ("0e-999999999999999999", "systems[0].measures[0].value is out of range"),
        ("1e-401", "systems[0].measures[0].value is out of range"),
        ("0." + "3" * 1001, "systems[0].measures[0].value has more than 1000 digits"),
        ("0." + "3" * 5000, "a number has more than 1100 characters"),
        ("1" * 1200, "a number has more than 1100 characters"),
    ],
    ids=["zero with a far exponent", "below the range", "too many digits", "long text", "long int"],
)
def test_a_number_beyond_the_bounds_in_a_results_file_is_refused(
    launcher: str, tmp_path: Path, written: str, reason: str
) -> None:
    results = _rewritten(tmp_path, ACCURACY_VALUE, f'"name": "accuracy", "value": {written}')
    _refused(launcher, results, tmp_path, reason)


@pytest.mark.parametrize("launcher", LAUNCHERS)
def test_a_strict_bound_equal_to_the_written_figure_is_not_met(launcher: str) -> None:
    # 0.7 - 0.0333333333333334 is 0.6666666666666666 as written, the figure's own digits.
    assert Decimal("0.7") - Decimal("0.0333333333333334") == Decimal("0.6666666666666666")
    done = run_as(launcher, "gate", VALID, EXACT / "strict_bound_equals_the_figure.json")
    assert done.returncode == 1
    assert done.stdout.splitlines() == [
        "FAIL candidate precision:neg: 0.6666666666666666 > 0.7 "
        "(tolerance 0.0333333333333334, effective bound 0.6666666666666666) does not hold"
    ]


def _thresholds(folder: Path, text: str) -> Path:
    path = folder / "thresholds.json"
    path.write_bytes(('{"format": 1, "thresholds": [' + text + "]}\n").encode("utf-8"))
    return path


@pytest.mark.parametrize("launcher", LAUNCHERS)
def test_the_same_bound_is_met_when_the_comparison_is_not_strict(
    launcher: str, tmp_path: Path
) -> None:
    entry = (
        '{"measure": "precision:neg", "comparison": ">=", "value": 0.7, '
        '"tolerance": 0.0333333333333334}'
    )
    done = run_as(launcher, "gate", VALID, _thresholds(tmp_path, entry))
    assert done.returncode == 0
    # One digit more on the bound and the figure, as written, is below it.
    above = entry.replace("0.0333333333333334", "0.03333333333333339")
    assert run_as(launcher, "gate", VALID, _thresholds(tmp_path, above)).returncode == 1


def test_the_figure_is_printed_and_compared_as_it_is_written(tmp_path: Path) -> None:
    results = _rewritten(
        tmp_path, ACCURACY_VALUE, '"name": "accuracy", "value": 8.7500000000000000001e-1'
    )
    entry = '{"measure": "accuracy", "comparison": "%s", "value": 0.875}'
    done = run_as("module", "gate", results, _thresholds(tmp_path, entry % "<="))
    # A float would read the figure as 0.875 and let it pass.
    assert float("8.7500000000000000001e-1") == 0.875
    assert done.returncode == 1
    assert done.stdout.splitlines() == [
        "FAIL candidate accuracy: 8.7500000000000000001e-1 <= 0.875 "
        "(tolerance 0, effective bound 0.875) does not hold"
    ]
    assert run_as("module", "gate", results, _thresholds(tmp_path, entry % ">")).returncode == 0


@pytest.mark.parametrize(
    ("written", "shown"),
    [
        ("1e-300", "1e-300"),
        ("0.0000001", "1e-7"),
        ("0.000001", "0.000001"),
        ("0.8750", "0.875"),
        ("0", "0"),
        ("0.000", "0"),
        ("-0.5", "-0.5"),
        ("12.50", "12.5"),
        ("1200", "1200"),
        ("5e6", "5000000"),
        ("5e7", "5e7"),
        ("1.25e308", "1.25e308"),
        ("-1.5E-400", "-1.5e-400"),
    ],
)
def test_a_shown_number_never_writes_an_exponent_out(written: str, shown: str) -> None:
    assert show(Decimal(written)) == shown


@pytest.mark.parametrize("launcher", LAUNCHERS)
def test_a_bound_with_a_far_exponent_is_printed_with_its_exponent(
    launcher: str, tmp_path: Path
) -> None:
    entries = (
        '{"measure": "accuracy", "comparison": ">=", "value": 1e-300, "tolerance": 1e-310}, '
        '{"measure": "accuracy", "comparison": "<=", "value": 1e308}'
    )
    done = run_as(launcher, "gate", VALID, _thresholds(tmp_path, entries))
    assert done.returncode == 0, done.stderr
    lines = done.stdout.splitlines()
    assert lines == [
        "PASS candidate accuracy: 0.875 >= 1e-300 "
        "(tolerance 1e-310, effective bound 9.999999999e-301)",
        "PASS candidate accuracy: 0.875 <= 1e308 (tolerance 0, effective bound 1e308)",
    ]


def test_the_page_rounds_the_written_value(tmp_path: Path) -> None:
    # Written as 0.8745, half to even gives 0.874; the nearest float is a little below
    # 0.8745 either way, and one more written digit tips it up.
    below = _rewritten(tmp_path, ACCURACY_VALUE, '"name": "accuracy", "value": 0.8745')
    assert run_as("module", "page", below, "--out", tmp_path / "a.md").returncode == 0
    assert "| `accuracy` | 0.874 |" in (tmp_path / "a.md").read_text(encoding="utf-8")
    above = _rewritten(
        tmp_path, ACCURACY_VALUE, '"name": "accuracy", "value": 0.87450000000000000001'
    )
    assert float("0.87450000000000000001") == 0.8745
    assert run_as("module", "page", above, "--out", tmp_path / "b.md").returncode == 0
    assert "| `accuracy` | 0.875 |" in (tmp_path / "b.md").read_text(encoding="utf-8")


FOUR_NAMES = ["a", "b minus c", "a minus b", "c"]


@pytest.mark.parametrize("launcher", LAUNCHERS)
def test_two_pairs_whose_joined_names_read_the_same_stay_two_comparisons(
    launcher: str, tmp_path: Path
) -> None:
    boundary = GATE_FIXTURES / "boundary"
    for name in ("reference.jsonl", "predictions.jsonl"):
        (tmp_path / name).write_bytes((boundary / name).read_bytes())
    document = json.loads((boundary / "design.json").read_text(encoding="utf-8"))
    document["systems"] = [
        {"name": name, "predictions": "predictions.jsonl"} for name in FOUR_NAMES
    ]
    document["comparisons"] = [
        {"system": "a", "baseline": "b minus c"},
        {"system": "a minus b", "baseline": "c"},
    ]
    results = tmp_path / "results.json"
    ran = run_as(launcher, "run", write_json(tmp_path / "design.json", document), "--out", results)
    assert ran.returncode == 0, ran.stderr
    written = json.loads(results.read_text(encoding="utf-8"))
    assert [(c["system"], c["baseline"]) for c in written["comparisons"]] == [
        ("a", "b minus c"),
        ("a minus b", "c"),
    ]
    entry = '{"measure": "accuracy", "comparison": ">=", "value": 0.75, "system": "a minus b"}'
    gate = run_as(launcher, "gate", results, _thresholds(tmp_path, entry))
    assert gate.returncode == 0, gate.stderr
    page = run_as(launcher, "page", results, "--out", tmp_path / "page.md")
    assert page.returncode == 0, page.stderr
    text = (tmp_path / "page.md").read_text(encoding="utf-8")
    assert "## Difference: `a` minus `b minus c`\n" in text
    assert "## Difference: `a minus b` minus `c`\n" in text


def test_a_pair_twice_or_a_system_against_itself_is_refused_in_results(tmp_path: Path) -> None:
    document = design(
        "classification",
        ["accuracy"],
        labels=["x", "y"],
        systems=[
            {"name": "a", "predictions": "a.jsonl"},
            {"name": "b", "predictions": "a.jsonl"},
        ],
        comparisons=[{"system": "b", "baseline": "a"}, {"system": "a", "baseline": "b"}],
    )
    files = {"reference.jsonl": labelled(["x", "y"]), "a.jsonl": labelled(["x", "x"])}
    results = run_design(write_experiment(tmp_path, document, files))
    # The two directions of one pair are two comparisons.
    assert "## Difference: `a` minus `b`\n" in build_page(results)
    same = copy.deepcopy(results)
    same["comparisons"][1] = copy.deepcopy(same["comparisons"][0])
    with pytest.raises(InputError, match=r"comparisons\[1\] repeats the comparison of 'b' with"):
        build_page(same)
    results["comparisons"][0]["baseline"] = "b"
    with pytest.raises(InputError, match=r"comparisons\[0\] compares a system with itself"):
        build_page(results)


def test_the_schema_names_the_measures_the_task_modules_define() -> None:
    assert MEASURES == {
        "classification": classification.MEASURES,
        "grouping": grouping.MEASURES,
        "retrieval": retrieval.MEASURES,
    }


def _grouping_results(folder: Path) -> dict[str, Any]:
    path = write_experiment(
        folder,
        design("grouping", ["purity", "unassigned_share"]),
        {
            "reference.jsonl": labelled(["a", "a", "b", "b"], "group"),
            "a.jsonl": labelled(["g", "g", None, "h"], "group"),
        },
    )
    return run_design(path)


def _retrieval_results(folder: Path) -> dict[str, Any]:
    document = design(
        "retrieval", ["hit_rate", "no_answer_returned_share"], k=2, relevance="binary"
    )
    reference = [{"id": f"q{i}", "relevant": value} for i, value in enumerate([["d1"], [], []])]
    ranked = [{"id": f"q{i}", "ranked": value} for i, value in enumerate([["d1"], ["d5"], []])]
    files = {"reference.jsonl": reference, "a.jsonl": ranked}
    return run_design(write_experiment(folder, document, files))


@pytest.mark.parametrize(
    ("edit", "reason"),
    [
        (
            lambda d: _system(d)["counts"].update(unassigned=2),
            "counts.unassigned is 2, and the unassigned items number 1",
        ),
        (
            lambda d: _system(d)["counts"].update(reference_groups=3),
            "counts.reference_groups is 3, and the reference groups number 2",
        ),
        (
            lambda d: _system(d)["counts"].update(predicted_groups=1),
            "counts.predicted_groups is 1, and the predicted groups number 2",
        ),
        (
            lambda d: _system(d)["items"].pop(),
            "counts.predicted_groups is 2, and the predicted groups number 1",
        ),
        (
            lambda d: _system(d)["items"][0].update(reference=""),
            "items[0].reference must be a non-empty string",
        ),
        (
            lambda d: _system(d)["items"][3].update(group=""),
            "items[3].group must be a non-empty string",
        ),
        (
            lambda d: d["design"]["options"].update(unassigned="drop"),
            "design.options.unassigned must be one of one_group, singletons",
        ),
    ],
)
def test_a_grouping_document_must_agree_with_itself(
    tmp_path: Path, edit: Edit, reason: str
) -> None:
    results = _grouping_results(tmp_path)
    assert build_page(results)
    edit(results)
    with pytest.raises(InputError) as caught:
        build_page(results)
    assert reason in str(caught.value)


@pytest.mark.parametrize(
    ("edit", "reason"),
    [
        (
            lambda d: _system(d)["counts"].update(answerable=2, no_answer=1),
            "counts.answerable is 2, and the queries with an answer number 1",
        ),
        (
            lambda d: _system(d)["counts"].update(no_answer_returned=2),
            "counts.no_answer_returned is 2",
        ),
        (lambda d: _system(d)["counts"].update(empty_lists=0), "counts.empty_lists is 0"),
        (
            lambda d: _system(d)["counts"].update(queries=4),
            "counts.queries is 4, and its item entries number 3",
        ),
        (
            lambda d: _system(d)["measures"][0].update(n=3),
            "measures[0].n is 3, and its items number 1",
        ),
        (
            lambda d: _system(d)["measures"][1].update(n=1),
            "measures[1].n is 1, and its items number 2",
        ),
        (
            lambda d: _system(d)["items"][2].update(returned_something=True),
            "items[2].returned_something contradicts returned",
        ),
        (
            lambda d: _system(d)["measures"][0].update(name="hit_rate@3"),
            "are not the measures of the design, in its order",
        ),
        (lambda d: d["design"]["options"].update(k=0), "design.options.k must be a whole number"),
    ],
)
def test_a_retrieval_document_must_agree_with_itself(
    tmp_path: Path, edit: Edit, reason: str
) -> None:
    results = _retrieval_results(tmp_path)
    assert build_page(results)
    edit(results)
    with pytest.raises(InputError) as caught:
        build_page(results)
    assert reason in str(caught.value)


def test_every_system_must_hold_the_same_items_in_the_same_order(tmp_path: Path) -> None:
    document = design(
        "classification",
        ["accuracy"],
        labels=["x", "y"],
        systems=[
            {"name": "a", "predictions": "a.jsonl"},
            {"name": "b", "predictions": "a.jsonl"},
        ],
    )
    files = {"reference.jsonl": labelled(["x", "y"]), "a.jsonl": labelled(["x", "x"])}
    results = run_design(write_experiment(tmp_path, document, files))
    results["systems"][1]["items"].reverse()
    with pytest.raises(InputError, match=r"systems\[1\]\.items are not the items of the first"):
        build_page(results)


MAX_SEED = 2**64 - 1
SEED = r'"seed": 7'


def _seeded(folder: Path, seed: int) -> Path:
    """The boundary fixture's experiment with another seed."""
    boundary = GATE_FIXTURES / "boundary"
    for name in ("reference.jsonl", "predictions.jsonl"):
        (folder / name).write_bytes((boundary / name).read_bytes())
    document = json.loads((boundary / "design.json").read_text(encoding="utf-8"))
    document["bootstrap"]["seed"] = seed
    return write_json(folder / "design.json", document)


@pytest.mark.parametrize("launcher", LAUNCHERS)
@pytest.mark.parametrize(
    ("seed", "reason"),
    [
        (10**1100, "bootstrap seed has more than 1000 digits"),
        (10**309, "bootstrap seed is out of range"),
        (MAX_SEED + 1, f"bootstrap seed must be a whole number from 0 to {MAX_SEED}"),
        (-1, f"bootstrap seed must be a whole number from 0 to {MAX_SEED}"),
    ],
    ids=["1 and 1100 zeros", "1 and 309 zeros", "one past the range", "negative"],
)
def test_a_design_with_a_seed_outside_the_range_writes_nothing(
    launcher: str, tmp_path: Path, seed: int, reason: str
) -> None:
    results = tmp_path / "results.json"
    done = run_as(launcher, "run", _seeded(tmp_path, seed), "--out", results)
    assert done.returncode == 2
    lines = done.stderr.splitlines()
    assert len(lines) == 1, done.stderr
    assert lines[0].startswith("error: design.json: ")
    assert reason in lines[0]
    assert not results.exists()


@pytest.mark.parametrize("launcher", LAUNCHERS)
def test_the_largest_seed_runs_and_its_results_are_read(launcher: str, tmp_path: Path) -> None:
    results = tmp_path / "results.json"
    ran = run_as(launcher, "run", _seeded(tmp_path, MAX_SEED), "--out", results)
    assert ran.returncode == 0, ran.stderr
    assert json.loads(results.read_text(encoding="utf-8"))["bootstrap"]["seed"] == MAX_SEED
    thresholds = GATE_FIXTURES / "boundary" / "thresholds.json"
    assert run_as(launcher, "gate", results, thresholds).returncode == 0
    page = run_as(launcher, "page", results, "--out", tmp_path / "page.md")
    assert page.returncode == 0, page.stderr
    assert f"| Seed | {MAX_SEED} |" in (tmp_path / "page.md").read_text(encoding="utf-8")


@pytest.mark.parametrize("launcher", LAUNCHERS)
@pytest.mark.parametrize(
    ("field", "written", "reason"),
    [
        (SEED, '"seed": 1' + "0" * 309, "bootstrap.seed is out of range"),
        (SEED, '"seed": 1' + "0" * 1000, "bootstrap.seed has more than 1000 digits"),
        (SEED, '"seed": 1' + "0" * 1100, "a number has more than 1100 characters"),
        (r'"repeats": 200', '"repeats": 1' + "0" * 309, "bootstrap.repeats is out of range"),
        (r'"records": 8', '"records": 1' + "0" * 309, "inputs[0].records is out of range"),
        (r'"n": 8', '"n": 1' + "0" * 309, "systems[0].measures[0].n is out of range"),
    ],
    ids=["seed power", "seed digits", "seed characters", "repeats", "records", "item count"],
)
def test_a_whole_number_beyond_the_bounds_in_a_results_file_is_refused(
    launcher: str, tmp_path: Path, field: str, written: str, reason: str
) -> None:
    _refused(launcher, _rewritten(tmp_path, field, written), tmp_path, reason)


def test_an_item_id_that_holds_the_marker_gets_a_new_nonce(
    monkeypatch: pytest.MonkeyPatch,
) -> None:
    from scorefiles import runner

    known, fresh = "0" * 32, "1" * 32
    drawn = iter([known, fresh])
    monkeypatch.setattr(secrets, "token_hex", lambda size: next(drawn))
    item = f'prefix"{known}:0'
    document = {"items": [{"id": item}], "minimum": Decimal("0.75000000000000001")}
    text = runner.to_json(document)
    assert json.loads(text) == {"items": [{"id": item}], "minimum": 0.75}
    assert '"minimum": 0.75000000000000001' in text
    # The first nonce was seen in the id and replaced, never written in place of a number.
    assert next(drawn, None) is None
