"""Builds a results page in Markdown from a results document and nothing else."""

from __future__ import annotations

from collections.abc import Mapping, Sequence
from decimal import Decimal, localcontext
from typing import Any

from .errors import InputError
from .schema import validate_results

NOT_ESTABLISHED = "did not establish a difference"
EXCLUDES_ZERO = "the interval excludes zero"
# How the package's judged figures are calculated; a ragas figure is never published.
DEFINITIONS = {
    "faithfulness": "supported claims over judged claims, pooled over all answers",
    "answer_correctness": (
        "the mean over covered answers of stated reference claims over reference claims"
    ),
}
# Characters that could end a code span, a table cell or a line, or start a heading.
_MARKS = "\\`|#"
# Enough digits to round the longest number the schema lets through.
_PLACES = 2000


def format_figure(value: float | Decimal) -> str:
    """Three decimal places, half to even on the value as written, with no negative zero."""
    # A float stands for the text the runner writes for it, so both routes agree.
    number = value if isinstance(value, Decimal) else Decimal(repr(value))
    with localcontext() as context:
        context.prec = _PLACES
        text = f"{number:.3f}"
    return "0.000" if text == "-0.000" else text


def escape(text: str) -> str:
    """The text with every character that could break the page written as a \\u escape."""
    return "".join(
        f"\\u{ord(char):04x}" if char in _MARKS or not char.isprintable() else char for char in text
    )


def _code(text: str) -> str:
    return f"`{escape(text) or ' '}`"


def _cell(value: Any) -> str:
    if value is None:
        return "none"
    if isinstance(value, bool):
        return "yes" if value else "no"
    if isinstance(value, int):
        return str(value)
    if isinstance(value, float | Decimal):
        return format_figure(value)
    if isinstance(value, str):
        return _code(value)
    if isinstance(value, list):
        return ", ".join(_cell(entry) for entry in value)
    raise InputError(f"results file: cannot show a value of type {type(value).__name__}")


def _table(header: Sequence[str], rows: Sequence[Sequence[str]]) -> list[str]:
    lines = ["| " + " | ".join(header) + " |", "|" + " --- |" * len(header)]
    lines.extend("| " + " | ".join(row) + " |" for row in rows)
    return [*lines, ""]


def _measure_rows(measures: Sequence[Mapping[str, Any]], figure: str) -> list[list[str]]:
    rows: list[list[str]] = []
    for measure in measures:
        if measure[figure] is None:
            # An absent figure is not a number: no figure, no interval, only the reason.
            shown, low, high = f"absent: {_code(measure['reason'])}", "", ""
        else:
            shown = format_figure(measure[figure])
            low = format_figure(measure["interval"]["low"])
            high = format_figure(measure["interval"]["high"])
        rows.append(
            [_code(measure["name"]), shown, low, high, str(measure["n"]), _code(measure["status"])]
        )
    return rows


def _exact(value: Any) -> Decimal:
    return value if isinstance(value, Decimal) else Decimal(repr(value))


def _withheld(results: Mapping[str, Any], system: Mapping[str, Any]) -> dict[str, str]:
    """The judged measures this system may not show, each with the line that says so.

    A judged figure is shown only when its agreement with the hand scores is measured and at
    or above the design's minimum.
    """
    judge = results.get("judge")
    if not judge:
        return {}
    by_name = {measure["name"]: measure for measure in system["measures"]}
    lines: dict[str, str] = {}
    for measure, minimum in judge["minimum_agreement"].items():
        agreement = by_name[f"{measure}:agreement"]
        value = agreement["value"]
        if value is not None and _exact(value) >= _exact(minimum):
            continue
        found = f"absent ({_code(agreement['reason'])})" if value is None else format_figure(value)
        lines[measure] = (
            f"Not published: {_code(measure)}, agreement with the hand scores {found}, "
            f"minimum {format_figure(minimum)}."
        )
    return lines


def _definitions(
    results: Mapping[str, Any], system: Mapping[str, Any], withheld: Mapping[str, str]
) -> list[str]:
    """One line per published judged figure saying how it is calculated."""
    judge = results.get("judge")
    if not judge:
        return []
    by_name = {measure["name"]: measure for measure in system["measures"]}
    lines: list[str] = []
    for measure in judge["minimum_agreement"]:
        if measure in withheld or by_name[measure]["value"] is None:
            continue
        lines += [f"Definition of {_code(measure)}: {DEFINITIONS[measure]}.", ""]
    return lines


def _build(results: Mapping[str, Any]) -> str:
    design, boot, package = results["design"], results["bootstrap"], results["package"]
    lines = [
        f"# Results: {_code(design['name'])}",
        "",
        "Every figure on this page is read from the results file. Figures are rounded to three "
        "decimal places, half to even; the results file holds them unrounded. Counts, the seed "
        "and hashes are shown as stored. The status column says how a figure was obtained. "
        "A character that could break a table is written as an escape.",
        "",
        "## Run",
        "",
    ]
    run_rows = [
        ["Package", f"{_code(package['name'])} {_code(package['version'])}"],
        ["Task", _code(design["task"])],
        ["Design file", _code(design["path"])],
        ["Design file " + _code("sha256"), _code(design["sha256"])],
        ["Items", str(results["counts"]["items"])],
        ["Systems", str(results["counts"]["systems"])],
        ["Interval method", f"{_code(boot['method'])} bootstrap over items"],
        ["Interval level", format_figure(boot["level"])],
        ["Repeats", str(boot["repeats"])],
        ["Seed", str(boot["seed"])],
        ["Bit generator", _code(boot["bit_generator"])],
    ]
    run_rows.extend([_code(key), _cell(value)] for key, value in design["options"].items())
    judge = results.get("judge")
    if judge:
        run_rows.append(["Judge identity", _code(judge["identity"])])
        for measure, version in judge["templates"].items():
            run_rows.append([f"Prompt template, {_code(measure)}", _code(version)])
        for measure, minimum in judge["minimum_agreement"].items():
            run_rows.append([f"Minimum agreement, {_code(measure)}", format_figure(minimum)])
    lines += _table(["Field", "Value"], run_rows)

    lines += ["## Input files", ""]
    lines += _table(
        ["Role", "System", "Path", "Records", _code("sha256")],
        [
            [
                _code(entry["role"]),
                _code(entry["system"]) if "system" in entry else "",
                _code(entry["path"]),
                str(entry["records"]),
                _code(entry["sha256"]),
            ]
            for entry in results["inputs"]
        ],
    )

    for system in results["systems"]:
        lines += [f"## System {_code(system['name'])}", ""]
        if "scorer" in system:
            lines += _table(
                ["Scorer", "Value"],
                [[_code(key), _cell(value)] for key, value in system["scorer"].items()],
            )
        withheld = _withheld(results, system)
        lines += _table(
            ["Measure", "Figure", "Interval low", "Interval high", "Items", "Status"],
            _measure_rows([m for m in system["measures"] if m["name"] not in withheld], "value"),
        )
        lines += _definitions(results, system, withheld)
        for line in withheld.values():
            lines += [line, ""]
        counts = system["counts"]
        # A withheld figure's counts would give the figure back, so they are withheld too.
        scalars = [
            [_code(k), _cell(v)]
            for k, v in counts.items()
            if not isinstance(v, list) and not any(k.startswith(f"{m}_") for m in withheld)
        ]
        lines += _table(["Count", "Value"], scalars)
        if "confusion" in counts:
            lines += _table(
                ["Reference", "Predicted", "Count"],
                [
                    [_cell(cell["reference"]), _cell(cell["predicted"]), str(cell["count"])]
                    for cell in counts["confusion"]
                ],
            )

    for comparison in results["comparisons"]:
        lines += [
            f"## Difference: {_code(comparison['system'])} minus {_code(comparison['baseline'])}",
            "",
            "Paired bootstrap on the same items.",
            "",
        ]
        rows = _measure_rows(comparison["measures"], "difference")
        for row, measure in zip(rows, comparison["measures"], strict=True):
            # Read from the interval itself, not from the stored copy of this answer.
            span = measure["interval"]
            row.append(NOT_ESTABLISHED if span["low"] <= 0 <= span["high"] else EXCLUDES_ZERO)
        lines += _table(
            [
                "Measure",
                "Difference",
                "Interval low",
                "Interval high",
                "Items",
                "Status",
                "Reading",
            ],
            rows,
        )
    return "\n".join(lines).rstrip("\n") + "\n"


def build_page(results: Any, source: str = "results file") -> str:
    """Return the Markdown page for a results document; raises InputError when it is not one."""
    return _build(validate_results(results, source))
