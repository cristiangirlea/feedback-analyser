"""Builds a results page in Markdown from a results document and nothing else."""

from __future__ import annotations

from collections.abc import Mapping, Sequence
from decimal import Decimal, localcontext
from typing import Any

from .errors import InputError
from .schema import validate_results

NOT_ESTABLISHED = "did not establish a difference"
EXCLUDES_ZERO = "the interval excludes zero"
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
    return [
        [
            _code(measure["name"]),
            format_figure(measure[figure]),
            format_figure(measure["interval"]["low"]),
            format_figure(measure["interval"]["high"]),
            str(measure["n"]),
            _code(measure["status"]),
        ]
        for measure in measures
    ]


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
        lines += _table(
            ["Measure", "Figure", "Interval low", "Interval high", "Items", "Status"],
            _measure_rows(system["measures"], "value"),
        )
        counts = system["counts"]
        scalars = [[_code(k), _cell(v)] for k, v in counts.items() if not isinstance(v, list)]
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
