"""The results document of an answers design (format 2), checked before anything reads it."""

from __future__ import annotations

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
    as_string,
    fail,
)
from .judge import CANNOT_TELL, NOT_SUPPORTED, SUPPORTED, UNPARSED, VERDICTS

FORMAT = 2
TASK = "answers"
# The names the answers kind defines; kept here so that reading a results file loads no
# scoring library. A test holds them equal.
CHECKED = ("citation_validity", "refusal_precision", "refusal_recall")
JUDGED = ("faithfulness", "answer_correctness")
MEASURES = (*CHECKED, *JUDGED)
OURS = "scorefiles"
RAGAS = "ragas"
PASSED = "passed"
REASONS = ("no_citation", "invented_citation", "not_retrieved", "quote_not_found")
OUTCOMES = (SUPPORTED, NOT_SUPPORTED, CANNOT_TELL, UNPARSED)
STATUSES = ("measured", "absent")
CONTEXTS = "retrieved"
_TOP = (
    "format",
    "package",
    "design",
    "bootstrap",
    "judge",
    "inputs",
    "counts",
    "systems",
    "comparisons",
)


def figure_names(measures: list[str]) -> list[str]:
    names: list[str] = []
    for measure in measures:
        names.append(measure)
        if measure in JUDGED:
            names += [f"{measure}:agreement", f"{measure}:kappa"]
    return names


def _measures(value: Any, name: str, where: str, sizes: dict[str, int], fixed: set[str]) -> None:
    """Each figure measured on its stated items, or absent with a reason and no figure.

    A figure in `fixed` may only be absent; any other is absent exactly when it has no items,
    except kappa, which is also absent when it is undefined.
    """
    if not isinstance(value, list):
        fail(name, f"{where}.measures must be a list")
    names: list[str] = []
    for index, entry in enumerate(value):
        here = f"{where}.measures[{index}]"
        if not isinstance(entry, dict):
            fail(name, f"{here} must be an object")
        status = as_choice(entry.get("status"), name, f"{here}.status", STATUSES)
        figure = as_string(entry.get("name"), name, f"{here}.name")
        names.append(figure)
        if status == "absent":
            fields = as_object(
                entry, name, here, ("name", "value", "interval", "n", "status", "reason")
            )
            if fields["value"] is not None or fields["interval"] is not None:
                fail(name, f"{here} is absent and still has a value or an interval")
            if as_int(fields["n"], name, f"{here}.n", 0) != 0:
                fail(name, f"{here} is absent, so its n must be 0")
            as_filled(fields["reason"], name, f"{here}.reason")
            undefined = figure.endswith(":kappa")
            if figure in sizes and figure not in fixed and not undefined and sizes[figure]:
                fail(name, f"{here} is absent and has {sizes[figure]} items")
            continue
        fields = as_object(entry, name, here, ("name", "value", "interval", "n", "status"))
        if figure in fixed:
            fail(name, f"{here} cannot be measured by this scorer")
        as_decimal(fields["value"], name, f"{here}.value")
        interval = as_object(fields["interval"], name, f"{here}.interval", ("low", "high"))
        low = as_decimal(interval["low"], name, f"{here}.interval.low")
        high = as_decimal(interval["high"], name, f"{here}.interval.high")
        if low > high:
            fail(name, f"{here}.interval has its low end above its high end")
        n = as_int(fields["n"], name, f"{here}.n", 1)
        if figure in sizes and n != sizes[figure]:
            fail(name, f"{here}.n is {n}, and its items number {sizes[figure]}")
    if len(set(names)) != len(names):
        fail(name, f"{where}: a measure is listed twice")
    if names != list(sizes):
        fail(name, f"{where}.measures are not the measures of the design, in its order")


def _unit(value: Any, name: str, what: str) -> None:
    number = as_decimal(value, name, what)
    if not Decimal(0) <= number <= Decimal(1):
        fail(name, f"{what} must be from 0 to 1")


def _verdicts(prefix: str, verdicts: list[str]) -> dict[str, int]:
    tally = Counter(verdicts)
    words = (
        ("stated", "not_stated")
        if prefix == "answer_correctness"
        else ("supported", "not_supported")
    )
    names = (*words, "cannot_tell", "unparsed")
    return {f"{prefix}_{word}": tally[o] for word, o in zip(names, OUTCOMES, strict=True)}


def _ours(
    items: list[Any], name: str, here: str, judged: list[str]
) -> tuple[dict[str, int], dict[str, int], bool]:
    """Check our items; return the counts they give, each figure's size, and any hand score."""
    fields_of = ("id", "answerable", "refused", "claims", "reference_claims", "answer_correctness")
    reasons: Counter[str] = Counter()
    failing = with_claims = refused = answerable = 0
    faithful: list[str] = []
    correct: list[str] = []
    covered = correctness_answers = faithful_answers = 0
    agreed: Counter[str] = Counter()
    for index, entry in enumerate(items):
        where = f"{here}.items[{index}]"
        item = as_object(entry, name, where, fields_of)
        as_filled(item["id"], name, f"{where}.id")
        is_answerable = as_flag(item["answerable"], name, f"{where}.answerable")
        is_refused = as_flag(item["refused"], name, f"{where}.refused")
        answerable += is_answerable
        refused += is_refused
        if not isinstance(item["claims"], list):
            fail(name, f"{where}.claims must be a list")
        if is_refused and item["claims"]:
            fail(name, f"{where} is refused and has claims")
        passed_here = 0
        judged_here = 0
        for number, claim in enumerate(item["claims"]):
            at = f"{where}.claims[{number}]"
            fields = as_object(claim, name, at, ("check", "verdict", "hand"))
            check = as_choice(fields["check"], name, f"{at}.check", (PASSED, *REASONS))
            reasons[check] += 1
            passed_here += check == PASSED
            expected = check == PASSED and "faithfulness" in judged
            if (fields["verdict"] is not None) != expected:
                fail(name, f"{at}.verdict must be given exactly for a passing, judged claim")
            if fields["verdict"] is not None:
                faithful.append(as_choice(fields["verdict"], name, f"{at}.verdict", OUTCOMES))
                judged_here += 1
            if fields["hand"] is not None:
                if fields["verdict"] is None:
                    fail(name, f"{at}.hand is given for a claim the judge did not see")
                as_choice(fields["hand"], name, f"{at}.hand", VERDICTS)
                agreed["faithfulness"] += 1
        with_claims += bool(item["claims"])
        failing += passed_here < len(item["claims"])
        faithful_answers += judged_here > 0
        references = item["reference_claims"]
        if not isinstance(references, list) or bool(references) != is_answerable:
            fail(
                name, f"{where}.reference_claims must be a list, empty exactly when not answerable"
            )
        is_covered = "answer_correctness" in judged and is_answerable and not is_refused
        covered += is_answerable and not is_refused
        asked = is_covered and passed_here > 0
        for number, reference in enumerate(references):
            at = f"{where}.reference_claims[{number}]"
            fields = as_object(reference, name, at, ("verdict", "hand"))
            if (fields["verdict"] is not None) != asked:
                fail(name, f"{at}.verdict must be given exactly when the judge was asked")
            if fields["verdict"] is not None:
                correct.append(as_choice(fields["verdict"], name, f"{at}.verdict", OUTCOMES))
            if fields["hand"] is not None:
                if fields["verdict"] is None:
                    fail(name, f"{at}.hand is given for a reference claim the judge did not see")
                as_choice(fields["hand"], name, f"{at}.hand", VERDICTS)
                agreed["answer_correctness"] += 1
        if (item["answer_correctness"] is not None) != is_covered:
            fail(name, f"{where}.answer_correctness must be given exactly for a covered answer")
        if item["answer_correctness"] is not None:
            _unit(item["answer_correctness"], name, f"{where}.answer_correctness")
            correctness_answers += 1
    counts: dict[str, int] = {
        "answers": len(items),
        "refused": refused,
        "answerable": answerable,
        "claims": sum(reasons.values()),
        "passing_claims": reasons[PASSED],
        **{reason: reasons[reason] for reason in REASONS},
        "answers_with_failing_claim": failing,
    }
    sizes = {
        "citation_validity": with_claims,
        "refusal_precision": refused,
        "refusal_recall": len(items) - answerable,
    }
    if "faithfulness" in judged:
        counts["faithfulness_judged"] = len(faithful)
        counts.update(_verdicts("faithfulness", faithful))
        sizes["faithfulness"] = faithful_answers
    if "answer_correctness" in judged:
        counts["answer_correctness_answers"] = correctness_answers
        counts["answer_correctness_answerable_refused"] = answerable - covered
        counts["answer_correctness_judged"] = len(correct)
        counts.update(_verdicts("answer_correctness", correct))
        sizes["answer_correctness"] = correctness_answers
    for measure in judged:
        sizes[f"{measure}:agreement"] = sizes[f"{measure}:kappa"] = agreed[measure]
    return counts, sizes, bool(agreed)


def _ragas(
    items: list[Any], name: str, here: str, judged: list[str]
) -> tuple[dict[str, int], dict[str, int]]:
    fields_of = ("id", "answerable", "refused", "passing_claims", *JUDGED)
    counts: dict[str, int] = {"answers": len(items), "refused": 0, "answerable": 0}
    in_scope: Counter[str] = Counter()
    scored: Counter[str] = Counter()
    refused_answerable = 0
    for index, entry in enumerate(items):
        where = f"{here}.items[{index}]"
        item = as_object(entry, name, where, fields_of)
        as_filled(item["id"], name, f"{where}.id")
        is_answerable = as_flag(item["answerable"], name, f"{where}.answerable")
        is_refused = as_flag(item["refused"], name, f"{where}.refused")
        passing = as_int(item["passing_claims"], name, f"{where}.passing_claims", 0)
        if is_refused and passing:
            fail(name, f"{where} is refused and has passing claims")
        counts["answerable"] += is_answerable
        counts["refused"] += is_refused
        refused_answerable += is_answerable and is_refused
        scope = {
            "faithfulness": not is_refused and passing > 0,
            "answer_correctness": is_answerable and not is_refused,
        }
        for measure in JUDGED:
            listed = measure in judged
            in_scope[measure] += listed and scope[measure]
            if item[measure] is not None:
                if not (listed and scope[measure]):
                    fail(name, f"{where}.{measure} is given for an answer outside its scope")
                _unit(item[measure], name, f"{where}.{measure}")
                scored[measure] += 1
    sizes: dict[str, int] = {}
    for measure in judged:
        counts[f"{measure}_answers"] = in_scope[measure]
        counts[f"{measure}_unscored"] = in_scope[measure] - scored[measure]
        if measure == "answer_correctness":
            counts[f"{measure}_answerable_refused"] = refused_answerable
        sizes[measure] = scored[measure]
    return counts, sizes


def _scorer(value: Any, name: str, here: str) -> str:
    if not isinstance(value, dict):
        fail(name, f"{here}.scorer must be an object")
    scorer = as_choice(value.get("name"), name, f"{here}.scorer.name", (OURS, RAGAS))
    if scorer == OURS:
        as_object(value, name, f"{here}.scorer", ("name",))
        return scorer
    fields = as_object(
        value,
        name,
        f"{here}.scorer",
        ("name", "version", "template", "answer_correctness_weights", "contexts"),
    )
    as_filled(fields["version"], name, f"{here}.scorer.version")
    as_filled(fields["template"], name, f"{here}.scorer.template")
    weights = fields["answer_correctness_weights"]
    if not isinstance(weights, list) or len(weights) != 2:
        fail(name, f"{here}.scorer.answer_correctness_weights must be a list of two numbers")
    for weight in weights:
        as_decimal(weight, name, f"{here}.scorer.answer_correctness_weights")
    as_choice(fields["contexts"], name, f"{here}.scorer.contexts", (CONTEXTS,))
    return scorer


def _judge(value: Any, name: str, judged: list[str]) -> None:
    if not judged:
        if value is not None:
            fail(name, "judge must be null when the design lists no judged measure")
        return
    fields = as_object(value, name, "judge", ("identity", "templates", "minimum_agreement"))
    as_filled(fields["identity"], name, "judge.identity")
    templates = as_object(fields["templates"], name, "judge.templates", judged)
    for measure in judged:
        as_filled(templates[measure], name, f"judge.templates.{measure}")
    minimums = as_object(fields["minimum_agreement"], name, "judge.minimum_agreement", judged)
    for measure in judged:
        _unit(minimums[measure], name, f"judge.minimum_agreement.{measure}")


def _inputs(value: Any, name: str, systems: list[tuple[str, bool]], items: int) -> None:
    """The reference, the corpus, then each system's predictions and its hand scores if any."""
    expected: list[tuple[str, str | None]] = [("reference", None), ("corpus", None)]
    for holder, hand in systems:
        expected.append(("predictions", holder))
        if hand:
            expected.append(("hand_scores", holder))
    entries = as_list(value, name, "inputs")
    if len(entries) != len(expected):
        fail(
            name,
            f"the number of inputs is {len(entries)}, and the design's files give {len(expected)}",
        )
    for index, (entry, (role, system)) in enumerate(zip(entries, expected, strict=True)):
        here = f"inputs[{index}]"
        own = () if system is None else ("system",)
        fields = as_object(entry, name, here, ("role", "path", "sha256", "records", *own))
        as_choice(fields["role"], name, f"{here}.role", (role,))
        if system is not None and fields["system"] != system:
            fail(name, f"{here}.system is not the system it belongs to")
        as_filled(fields["path"], name, f"{here}.path")
        digest = as_string(fields["sha256"], name, f"{here}.sha256")
        if len(digest) != 64 or any(c not in "0123456789abcdef" for c in digest):
            fail(name, f"{here}.sha256 must be 64 lower-case hexadecimal digits")
        records = as_int(fields["records"], name, f"{here}.records", 1)
        if role in ("reference", "predictions") and records != items:
            fail(name, f"{here}.records is {records}, and the items number {items}")


def validate_answers(top: dict[str, Any], name: str, header: Any) -> dict[str, Any]:
    """Check a format 2 document; `header` checks the fields every results document shares."""
    as_object(top, name, "the results", _TOP)
    measures = header(top, name, (TASK,), {TASK: MEASURES})
    if top["design"]["options"] != {}:
        fail(name, "design.options must be an empty object for answers")
    judged = [measure for measure in measures if measure in JUDGED]
    _judge(top["judge"], name, judged)
    figures = figure_names(measures)

    names: list[str] = []
    shared: list[Any] | None = None
    files: list[tuple[str, bool]] = []
    for index, entry in enumerate(as_list(top["systems"], name, "systems")):
        here = f"systems[{index}]"
        fields = as_object(entry, name, here, ("name", "scorer", "measures", "counts", "items"))
        system = as_filled(fields["name"], name, f"{here}.name")
        if system in names:
            fail(name, f"the system {system!r} is listed twice")
        names.append(system)
        scorer = _scorer(fields["scorer"], name, here)
        items = fields["items"]
        if not isinstance(items, list):
            fail(name, f"{here}.items must be a list")
        hand = False
        if scorer == OURS:
            counts, sizes, hand = _ours(items, name, here, judged)
            fixed: set[str] = set()
        else:
            if not judged:
                fail(name, f"{here} is scored by ragas, and the design lists no judged measure")
            counts, sizes = _ragas(items, name, here, judged)
            fixed = {f for f in figures if f not in JUDGED}
            sizes = {figure: sizes.get(figure, 0) for figure in figures}
        files.append((system, hand))
        stated = as_object(fields["counts"], name, f"{here}.counts", list(counts))
        for key, number in counts.items():
            if as_int(stated[key], name, f"{here}.counts.{key}", 0) != number:
                fail(name, f"{here}.counts.{key} is {stated[key]}, and its items give {number}")
        _measures(fields["measures"], name, here, {f: sizes[f] for f in figures}, fixed)
        ids = [(item["id"], item["answerable"]) for item in items]
        if len({identifier for identifier, _ in ids}) != len(ids):
            fail(name, f"{here}: an item id is listed twice")
        shared = shared if shared is not None else ids
        if ids != shared:
            fail(name, f"{here}.items are not the items of the first system, in its order")
    assert shared is not None

    counts = as_object(top["counts"], name, "counts", ("items", "systems"))
    if as_int(counts["items"], name, "counts.items", 1) != len(shared):
        fail(name, f"counts.items is {counts['items']}, and a system's items number {len(shared)}")
    if as_int(counts["systems"], name, "counts.systems", 1) != len(names):
        fail(
            name,
            f"counts.systems is {counts['systems']}, and the systems listed number {len(names)}",
        )
    _inputs(top["inputs"], name, files, len(shared))
    if top["comparisons"] != []:
        fail(name, "comparisons must be an empty list for answers")
    return top
