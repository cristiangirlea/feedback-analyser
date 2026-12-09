"""The results document, checked field by field before anything reads a figure from it."""

from __future__ import annotations

import re
from collections import Counter
from decimal import Decimal
from typing import Any

from .checks import (
    as_choice,
    as_decimal,
    as_filled,
    as_flag,
    as_int,
    as_list,
    as_object,
    as_seed,
    as_string,
    fail,
)

RESULTS_FORMAT = 1
ANSWERS_FORMAT = 2
PACKAGE = "scorefiles"
STATUSES = ("measured",)
METHOD = "percentile"
LEVEL = Decimal("0.95")
BIT_GENERATOR = "PCG64"
# The names a design may use, as the task modules define them; kept here so that reading a
# results file loads no scoring library.
MEASURES: dict[str, tuple[str, ...]] = {
    "classification": ("macro_f1", "accuracy", "precision", "recall"),
    "grouping": ("v_measure", "homogeneity", "completeness", "purity", "unassigned_share"),
    "retrieval": ("hit_rate", "mrr", "ndcg", "no_answer_returned_share"),
}
_NO_ANSWER = "no_answer_returned_share"
_FLAG = "interval_includes_zero"
_COUNTS: dict[str, tuple[str, ...]] = {
    "classification": ("items", "correct", "outside_label_set"),
    "grouping": ("items", "unassigned", "reference_groups", "predicted_groups"),
    "retrieval": ("queries", "answerable", "no_answer", "no_answer_returned", "empty_lists"),
}
_HASH = re.compile(r"[0-9a-f]{64}")


def _unique(names: list[str], name: str, what: str) -> None:
    seen: set[str] = set()
    for entry in names:
        if entry in seen:
            fail(name, f"{what} {entry!r} is listed twice")
        seen.add(entry)


def _strings(value: Any, name: str, what: str) -> list[str]:
    return [as_filled(entry, name, f"an entry of {what}") for entry in as_list(value, name, what)]


def _hash(value: Any, name: str, what: str) -> None:
    if not _HASH.fullmatch(as_string(value, name, what)):
        fail(name, f"{what} must be 64 lower-case hexadecimal digits")


def _same(stated: Any, counted: int, name: str, what: str, of: str) -> None:
    if stated != counted:
        fail(name, f"{what} is {stated}, and {of} number {counted}")


def _interval(value: Any, name: str, where: str) -> tuple[Decimal, Decimal]:
    fields = as_object(value, name, f"{where}.interval", ("low", "high"))
    low = as_decimal(fields["low"], name, f"{where}.interval.low")
    high = as_decimal(fields["high"], name, f"{where}.interval.high")
    # Compared as written, before any rounding to a float could make the ends meet.
    if low > high:
        fail(name, f"{where}.interval has its low end above its high end")
    return low, high


def _measures(
    value: Any, name: str, where: str, figure: str, flagged: bool, sizes: dict[str, int]
) -> None:
    if not isinstance(value, list):
        fail(name, f"{where}.measures must be a list")
    extra = (_FLAG,) if flagged else ()
    names: list[str] = []
    for index, entry in enumerate(value):
        here = f"{where}.measures[{index}]"
        fields = as_object(entry, name, here, ("name", figure, "interval", "n", "status", *extra))
        names.append(as_string(fields["name"], name, f"{here}.name"))
        as_decimal(fields[figure], name, f"{here}.{figure}")
        low, high = _interval(fields["interval"], name, here)
        as_int(fields["n"], name, f"{here}.n", 1)
        as_choice(fields["status"], name, f"{here}.status", STATUSES)
        # The flag is a copy of what the interval says; a copy that disagrees is refused.
        if flagged and as_flag(fields[_FLAG], name, f"{here}.{_FLAG}") != (low <= 0 <= high):
            fail(name, f"{here}.{_FLAG} contradicts the interval")
    _unique(names, name, f"{where}: the measure")
    if names != list(sizes):
        fail(name, f"{where}.measures are not the measures of the design, in its order")
    for index, entry in enumerate(value):
        _same(entry["n"], sizes[entry["name"]], name, f"{where}.measures[{index}].n", "its items")


def _options(value: Any, name: str, task: str) -> dict[str, Any]:
    where = "design.options"
    if task == "classification":
        fields = as_object(value, name, where, ("labels", "unknown_label"))
        labels = _strings(fields["labels"], name, f"{where}.labels")
        _unique(labels, name, "the label")
        as_choice(fields["unknown_label"], name, f"{where}.unknown_label", ("error", "wrong"))
    elif task == "grouping":
        fields = as_object(value, name, where, ("unassigned",))
        as_choice(fields["unassigned"], name, f"{where}.unassigned", ("one_group", "singletons"))
    else:
        fields = as_object(value, name, where, ("k", "relevance"))
        as_int(fields["k"], name, f"{where}.k", 1)
        as_choice(fields["relevance"], name, f"{where}.relevance", ("binary", "graded"))
    return fields


def _figure_names(task: str, measures: list[str], options: dict[str, Any]) -> list[str]:
    """The names the runner gives the figures of these measures."""
    names: list[str] = []
    for measure in measures:
        if task == "classification" and measure in ("precision", "recall"):
            names.extend(f"{measure}:{label}" for label in options["labels"])
        elif task == "retrieval" and measure != _NO_ANSWER:
            names.append(f"{measure}@{options['k']}")
        else:
            names.append(measure)
    return names


def _classification(
    counts: dict[str, Any], items: list[Any], options: dict[str, Any], name: str, where: str
) -> None:
    labels: list[str] = options["labels"]
    tally: Counter[tuple[str, str | None]] = Counter()
    for index, entry in enumerate(items):
        here = f"{where}.items[{index}]"
        fields = as_object(entry, name, here, ("id", "reference", "predicted", "correct"))
        reference = as_choice(fields["reference"], name, f"{here}.reference", tuple(labels))
        predicted = as_filled(fields["predicted"], name, f"{here}.predicted")
        if as_flag(fields["correct"], name, f"{here}.correct") != (reference == predicted):
            fail(name, f"{here}.correct contradicts its two labels")
        tally[(reference, predicted if predicted in labels else None)] += 1
    if not isinstance(counts["confusion"], list):
        fail(name, f"{where}.counts.confusion must be a list")
    cells: Counter[tuple[str, str | None]] = Counter()
    for index, entry in enumerate(counts["confusion"]):
        here = f"{where}.counts.confusion[{index}]"
        cell = as_object(entry, name, here, ("reference", "predicted", "count"))
        reference = as_choice(cell["reference"], name, f"{here}.reference", tuple(labels))
        predicted = cell["predicted"]
        if predicted is not None:
            as_choice(predicted, name, f"{here}.predicted", tuple(labels))
        if (reference, predicted) in cells:
            fail(name, f"{here} repeats a pair of labels")
        cells[(reference, predicted)] = as_int(cell["count"], name, f"{here}.count", 0)
    # A cell left out counts as 0 here, so both tallies must agree pair by pair.
    if +cells != +tally:
        fail(name, f"{where}.counts.confusion does not match the items")
    correct = sum(1 for entry in items if entry["correct"])
    outside = sum(count for (_, predicted), count in tally.items() if predicted is None)
    _same(counts["correct"], correct, name, f"{where}.counts.correct", "the correct items")
    _same(
        counts["outside_label_set"],
        outside,
        name,
        f"{where}.counts.outside_label_set",
        "the items with a label outside the set",
    )


def _grouping(counts: dict[str, Any], items: list[Any], name: str, where: str) -> None:
    references: set[str] = set()
    groups: list[str | None] = []
    for index, entry in enumerate(items):
        here = f"{where}.items[{index}]"
        fields = as_object(entry, name, here, ("id", "reference", "group"))
        references.add(as_filled(fields["reference"], name, f"{here}.reference"))
        if fields["group"] is not None:
            as_filled(fields["group"], name, f"{here}.group")
        groups.append(fields["group"])
    assigned = {group for group in groups if group is not None}
    unassigned = sum(1 for group in groups if group is None)
    counted = (
        ("unassigned", unassigned, "the unassigned items"),
        ("reference_groups", len(references), "the reference groups"),
        ("predicted_groups", len(assigned), "the predicted groups"),
    )
    for key, number, of in counted:
        _same(counts[key], number, name, f"{where}.counts.{key}", of)


def _retrieval(counts: dict[str, Any], items: list[Any], name: str, where: str) -> None:
    answerable = returned = empty = 0
    for index, entry in enumerate(items):
        here = f"{where}.items[{index}]"
        if not isinstance(entry, dict):
            fail(name, f"{here} must be an object")
        scored = as_flag(entry.get("answerable"), name, f"{here}.answerable")
        extra = ("hit", "reciprocal_rank", "ndcg") if scored else ("returned_something",)
        fields = as_object(entry, name, here, ("id", "answerable", "returned", *extra))
        size = as_int(fields["returned"], name, f"{here}.returned", 0)
        empty += size == 0
        if scored:
            answerable += 1
            as_flag(fields["hit"], name, f"{here}.hit")
            as_decimal(fields["reciprocal_rank"], name, f"{here}.reciprocal_rank")
            as_decimal(fields["ndcg"], name, f"{here}.ndcg")
        else:
            flag = as_flag(fields["returned_something"], name, f"{here}.returned_something")
            if flag != (size > 0):
                fail(name, f"{here}.returned_something contradicts returned")
            returned += flag
    counted = (
        ("answerable", answerable, "the queries with an answer"),
        ("no_answer", len(items) - answerable, "the queries with no answer"),
        ("no_answer_returned", returned, "the queries with no answer that returned something"),
        ("empty_lists", empty, "the empty lists"),
    )
    for key, number, of in counted:
        _same(counts[key], number, name, f"{where}.counts.{key}", of)


def _system(
    entry: Any, name: str, here: str, task: str, options: dict[str, Any], figures: list[str]
) -> tuple[str, list[Any], dict[str, int]]:
    """Check one system; return its name, what identifies its items, and each figure's size."""
    fields = as_object(entry, name, here, ("name", "measures", "counts", "items"))
    system = as_filled(fields["name"], name, f"{here}.name")
    confusion = ("confusion",) if task == "classification" else ()
    counts = as_object(fields["counts"], name, f"{here}.counts", (*_COUNTS[task], *confusion))
    for key in _COUNTS[task]:
        as_int(counts[key], name, f"{here}.counts.{key}", 0)
    items = fields["items"]
    if not isinstance(items, list):
        fail(name, f"{here}.items must be a list")
    if task == "classification":
        _classification(counts, items, options, name, here)
    elif task == "grouping":
        _grouping(counts, items, name, here)
    else:
        _retrieval(counts, items, name, here)
    ids = [as_filled(item["id"], name, f"{here}.items[{i}].id") for i, item in enumerate(items)]
    _unique(ids, name, f"{here}: the item id")
    total = _COUNTS[task][0]
    _same(counts[total], len(items), name, f"{here}.counts.{total}", "its item entries")
    sizes = dict.fromkeys(figures, len(items))
    if task == "retrieval":
        sizes = {
            figure: counts["no_answer"] if figure == _NO_ANSWER else counts["answerable"]
            for figure in figures
        }
    _measures(fields["measures"], name, here, "value", False, sizes)
    # The reference decides the ids, their order and which queries have an answer.
    shared = [(item["id"], item.get("answerable"), item.get("reference")) for item in items]
    return system, shared, sizes


def _inputs(value: Any, name: str, systems: list[str], items: int) -> None:
    entries = as_list(value, name, "inputs")
    _same(len(entries), 1 + len(systems), name, "the number of inputs", "the reference and systems")
    for index, entry in enumerate(entries):
        here = f"inputs[{index}]"
        # The first input is the reference; each one after it is a system's predictions.
        own = () if index == 0 else ("system",)
        fields = as_object(entry, name, here, ("role", "path", "sha256", "records", *own))
        role = "reference" if index == 0 else "predictions"
        as_choice(fields["role"], name, f"{here}.role", (role,))
        if index and as_string(fields["system"], name, f"{here}.system") != systems[index - 1]:
            fail(name, f"{here}.system is not the system at that place in systems")
        as_filled(fields["path"], name, f"{here}.path")
        _hash(fields["sha256"], name, f"{here}.sha256")
        as_int(fields["records"], name, f"{here}.records", 0)
        _same(fields["records"], items, name, f"{here}.records", "the items")


def _comparisons(value: Any, name: str, systems: list[str], sizes: dict[str, int]) -> None:
    if not isinstance(value, list):
        fail(name, "comparisons must be a list")
    pairs: set[tuple[str, str]] = set()
    for index, entry in enumerate(value):
        here = f"comparisons[{index}]"
        fields = as_object(entry, name, here, ("system", "baseline", "measures"))
        for side in ("system", "baseline"):
            if as_string(fields[side], name, f"{here}.{side}") not in systems:
                fail(name, f"{here}.{side} is not a system of the results")
        # Keyed on the two names apart: joined, two different pairs could read the same.
        pair = (fields["system"], fields["baseline"])
        if pair[0] == pair[1]:
            fail(name, f"{here} compares a system with itself")
        if pair in pairs:
            fail(name, f"{here} repeats the comparison of {pair[0]!r} with {pair[1]!r}")
        pairs.add(pair)
        _measures(fields["measures"], name, here, "difference", True, sizes)


def _header(
    top: dict[str, Any], name: str, tasks: tuple[str, ...], measures_of: dict[str, tuple[str, ...]]
) -> list[str]:
    """Check the package, design and bootstrap fields; return the design's measures."""
    package = as_object(top["package"], name, "package", ("name", "version"))
    as_choice(package["name"], name, "package.name", (PACKAGE,))
    as_filled(package["version"], name, "package.version")

    design = as_object(
        top["design"], name, "design", ("name", "path", "sha256", "task", "measures", "options")
    )
    as_filled(design["name"], name, "design.name")
    as_filled(design["path"], name, "design.path")
    _hash(design["sha256"], name, "design.sha256")
    task = as_choice(design["task"], name, "design.task", tasks)
    measures = _strings(design["measures"], name, "design.measures")
    for measure in measures:
        as_choice(measure, name, "an entry of design.measures", measures_of[task])
    _unique(measures, name, "the design's measure")

    boot = as_object(
        top["bootstrap"], name, "bootstrap", ("method", "level", "seed", "repeats", "bit_generator")
    )
    as_choice(boot["method"], name, "bootstrap.method", (METHOD,))
    if as_decimal(boot["level"], name, "bootstrap.level") != LEVEL:
        fail(name, f"bootstrap.level must be {LEVEL}")
    as_seed(boot["seed"], name, "bootstrap.seed")
    as_int(boot["repeats"], name, "bootstrap.repeats", 1)
    as_choice(boot["bit_generator"], name, "bootstrap.bit_generator", (BIT_GENERATOR,))
    return measures


def validate_results(data: Any, name: str) -> dict[str, Any]:
    """Return the document when it has the runner's exact shape; raise InputError otherwise.

    Format 1 holds classification, grouping and retrieval; format 2 holds answers.
    """
    version = data.get("format") if isinstance(data, dict) else None
    if type(version) is int and version == ANSWERS_FORMAT:
        # Imported here: format 1 documents never need the answers reader.
        from .answer_schema import validate_answers

        return validate_answers(data, name, _header)
    top = as_object(
        data,
        name,
        "the results",
        ("format", "package", "design", "bootstrap", "inputs", "counts", "systems", "comparisons"),
    )
    if type(top["format"]) is not int or top["format"] != RESULTS_FORMAT:
        fail(name, f"format must be the whole number {RESULTS_FORMAT} or {ANSWERS_FORMAT}")
    measures = _header(top, name, tuple(MEASURES), MEASURES)
    task = top["design"]["task"]
    options = _options(top["design"]["options"], name, task)
    figures = _figure_names(task, measures, options)

    names: list[str] = []
    first: tuple[list[Any], dict[str, int]] | None = None
    for index, entry in enumerate(as_list(top["systems"], name, "systems")):
        here = f"systems[{index}]"
        system, shared, sizes = _system(entry, name, here, task, options, figures)
        names.append(system)
        first = first or (shared, sizes)
        if shared != first[0]:
            fail(name, f"{here}.items are not the items of the first system, in its order")
    _unique(names, name, "the system")
    assert first is not None

    counts = as_object(top["counts"], name, "counts", ("items", "systems"))
    as_int(counts["items"], name, "counts.items", 0)
    as_int(counts["systems"], name, "counts.systems", 1)
    _same(counts["items"], len(first[0]), name, "counts.items", "the item entries of a system")
    _same(counts["systems"], len(names), name, "counts.systems", "the systems listed")
    _inputs(top["inputs"], name, names, len(first[0]))
    _comparisons(top["comparisons"], name, names, first[1])
    return top
