"""Scores the systems of an answers design: the checks, the judged measures and agreement."""

from __future__ import annotations

from collections import Counter
from collections.abc import Callable, Sequence
from dataclasses import dataclass
from pathlib import Path
from typing import Any

import numpy as np
from numpy.typing import NDArray

from . import baseline
from .agreement import agreement_figures, coded
from .answers import (
    CHECKED,
    HAND_FIELDS,
    JUDGED,
    OURS,
    PASSED,
    RAGAS,
    REASONS,
    Answer,
    Claim,
    Question,
    check_claim,
    read_answers,
    read_corpus,
    read_questions,
)
from .checks import fail
from .design import Design, System
from .files import Records, check_same_ids, input_path, read_records
from .judge import (
    CACHE,
    CANNOT_TELL,
    NOT_SUPPORTED,
    SUPPORTED,
    TEMPLATES,
    UNPARSED,
    VERDICTS,
    Judge,
    JudgeCache,
    check_identity,
    correctness_prompt,
    faithfulness_prompt,
    parse_verdict,
)
from .runner import figures_of, header, measure_entries
from .scoring import Block, Scored

RESULTS_FORMAT = 2
FAITHFULNESS, ANSWER_CORRECTNESS = JUDGED
AGREEMENT = "agreement"
KAPPA = "kappa"
_OUTCOMES = (SUPPORTED, NOT_SUPPORTED, CANNOT_TELL, UNPARSED)


def figure_names(measure: str) -> tuple[str, ...]:
    """The figures a measure of an answers design produces, in order."""
    if measure in JUDGED:
        return (measure, f"{measure}:{AGREEMENT}", f"{measure}:{KAPPA}")
    return (measure,)


@dataclass(frozen=True)
class _Checked:
    question: Question
    answer: Answer
    checks: tuple[str, ...]
    passing: tuple[Claim, ...]

    @property
    def covered(self) -> bool:
        """Answer correctness covers an answerable question the system did not refuse."""
        return self.question.answerable and not self.answer.refused


def _check(
    questions: Sequence[Question], answers: dict[str, Answer], corpus: dict[str, str]
) -> list[_Checked]:
    checked: list[_Checked] = []
    for question in questions:
        answer = answers[question.id]
        results = tuple(check_claim(c, corpus, answer.retrieved) for c in answer.claims)
        passing = tuple(c for c, r in zip(answer.claims, results, strict=True) if r == PASSED)
        checked.append(_Checked(question, answer, results, passing))
    return checked


def _faithfulness_prompts(entry: _Checked) -> list[str | None]:
    return [
        faithfulness_prompt(claim.text, [c.quote for c in claim.citations])
        if result == PASSED
        else None
        for claim, result in zip(entry.answer.claims, entry.checks, strict=True)
    ]


def _correctness_prompts(entry: _Checked) -> list[str] | None:
    # An answer with no claim left states no reference claim: 0 with no judge call.
    if not entry.covered or not entry.passing:
        return None
    texts = [claim.text for claim in entry.passing]
    return [correctness_prompt(reference, texts) for reference in entry.question.reference_claims]


@dataclass(frozen=True)
class _Hand:
    """One system's hand scores, keyed by answer id, measure and index."""

    name: str
    verdicts: dict[tuple[str, str, int], tuple[str, str]]


def _read_hand(records: Records, ids: set[str], judged: Sequence[str]) -> _Hand:
    verdicts: dict[tuple[str, str, int], tuple[str, str]] = {}
    for index, row in enumerate(records.rows):
        where = records.where(index)
        answer, measure, number, verdict = (row[field] for field in HAND_FIELDS)
        if not isinstance(answer, str) or answer not in ids:
            fail(where, f"answer {answer!r} is not an id of the reference")
        if measure not in judged:
            fail(where, f"measure must be one of the design's judged measures: {', '.join(judged)}")
        if isinstance(number, bool) or not isinstance(number, int) or number < 0:
            fail(where, "index must be a whole number of at least 0")
        if verdict not in VERDICTS:
            fail(where, f"verdict must be one of {', '.join(VERDICTS)}")
        key = (answer, measure, number)
        if key in verdicts:
            fail(where, f"repeats the hand score of answer {answer!r}, {measure} {number}")
        verdicts[key] = (verdict, row["id"])
    return _Hand(records.name, verdicts)


def _ratio_block(name: str, numerators: list[int], denominators: list[int]) -> Block:
    top = np.array(numerators, dtype=np.float64)
    bottom = np.array(denominators, dtype=np.float64)
    return Block(
        (name,),
        len(bottom),
        lambda indices: np.atleast_1d(top[indices].sum() / bottom[indices].sum()),
    )


def _mean_block(name: str, values: list[float]) -> Block:
    data = np.array(values, dtype=np.float64)
    return Block((name,), len(data), lambda indices: np.atleast_1d(data[indices].mean()))


def _agreement_block(measure: str, pairs: list[tuple[str, str]]) -> Block:
    hand = coded([h for h, _ in pairs])
    judged = coded([j for _, j in pairs])

    def compute(indices: NDArray[np.int64]) -> NDArray[np.float64]:
        return agreement_figures(hand[indices], judged[indices])

    return Block(
        (f"{measure}:{AGREEMENT}", f"{measure}:{KAPPA}"),
        len(pairs),
        compute,
        undefined="kappa is undefined: the chance agreement is 1",
    )


def _add(blocks: list[Block], absent: dict[str, str], block: Block, reason: str) -> None:
    if block.n:
        blocks.append(block)
    else:
        absent.update(dict.fromkeys(block.names, reason))


def _check_counts(checked: Sequence[_Checked]) -> dict[str, Any]:
    reasons = Counter(result for entry in checked for result in entry.checks)
    return {
        "answers": len(checked),
        "refused": sum(entry.answer.refused for entry in checked),
        "answerable": sum(entry.question.answerable for entry in checked),
        "claims": sum(len(entry.checks) for entry in checked),
        "passing_claims": reasons[PASSED],
        **{reason: reasons[reason] for reason in REASONS},
        "answers_with_failing_claim": sum(
            any(result != PASSED for result in entry.checks) for entry in checked
        ),
    }


def _checked_blocks(
    checked: Sequence[_Checked], blocks: list[Block], absent: dict[str, str]
) -> None:
    with_claims = [entry for entry in checked if entry.checks]
    _add(
        blocks,
        absent,
        _ratio_block(
            "citation_validity",
            [len(entry.passing) for entry in with_claims],
            [len(entry.checks) for entry in with_claims],
        ),
        "no claim to check",
    )
    refused = [entry for entry in checked if entry.answer.refused]
    _add(
        blocks,
        absent,
        _mean_block("refusal_precision", [float(not e.question.answerable) for e in refused]),
        "no refused answer",
    )
    unanswerable = [entry for entry in checked if not entry.question.answerable]
    _add(
        blocks,
        absent,
        _mean_block("refusal_recall", [float(e.answer.refused) for e in unanswerable]),
        "no question that is not answerable",
    )


def _verdict_counts(prefix: str, verdicts: Sequence[str]) -> dict[str, int]:
    tally = Counter(verdicts)
    names = {SUPPORTED: "supported", NOT_SUPPORTED: "not_supported"}
    if prefix == ANSWER_CORRECTNESS:
        names = {SUPPORTED: "stated", NOT_SUPPORTED: "not_stated"}
    names |= {CANNOT_TELL: "cannot_tell", UNPARSED: "unparsed"}
    return {f"{prefix}_{names[outcome]}": tally[outcome] for outcome in _OUTCOMES}


Ask = Callable[[str, str], str]


def _score_ours(
    design: Design,
    checked: Sequence[_Checked],
    ask: Ask | None,
    hand: _Hand | None,
) -> Scored:
    judged = [m for m in design.measures if m in JUDGED]
    blocks: list[Block] = []
    absent: dict[str, str] = {}
    _checked_blocks(checked, blocks, absent)
    counts = _check_counts(checked)
    items: list[dict[str, Any]] = []
    matched: dict[str, list[tuple[str, str]]] = {measure: [] for measure in judged}
    used: set[tuple[str, str, int]] = set()

    def verdict(measure: str, prompt: str) -> str:
        assert ask is not None
        return parse_verdict(ask(TEMPLATES[measure].version, prompt))

    def hand_of(answer: str, measure: str, index: int, judge_verdict: str | None) -> str | None:
        if hand is None or judge_verdict is None:
            return None
        found = hand.verdicts.get((answer, measure, index))
        if found is None:
            return None
        used.add((answer, measure, index))
        matched[measure].append((found[0], judge_verdict))
        return found[0]

    faithful_pairs: list[tuple[int, int]] = []
    faithful_verdicts: list[str] = []
    correctness_shares: list[float] = []
    correctness_verdicts: list[str] = []
    for entry in checked:
        identifier = entry.answer.id
        claims: list[dict[str, Any]] = []
        prompts = _faithfulness_prompts(entry) if FAITHFULNESS in judged else []
        for index, result in enumerate(entry.checks):
            found = None
            if prompts and prompts[index] is not None:
                found = verdict(FAITHFULNESS, prompts[index] or "")
                faithful_verdicts.append(found)
            claims.append(
                {
                    "check": result,
                    "verdict": found,
                    "hand": hand_of(identifier, FAITHFULNESS, index, found),
                }
            )
        judged_here = [c["verdict"] for c in claims if c["verdict"] is not None]
        if judged_here:
            faithful_pairs.append((judged_here.count(SUPPORTED), len(judged_here)))

        references: list[dict[str, Any]] = []
        share: float | None = None
        if ANSWER_CORRECTNESS in judged and entry.covered:
            questions = _correctness_prompts(entry)
            stated = 0
            for index, _ in enumerate(entry.question.reference_claims):
                found = None
                if questions is not None:
                    found = verdict(ANSWER_CORRECTNESS, questions[index])
                    correctness_verdicts.append(found)
                    stated += found == SUPPORTED
                references.append(
                    {
                        "verdict": found,
                        "hand": hand_of(identifier, ANSWER_CORRECTNESS, index, found),
                    }
                )
            share = stated / len(entry.question.reference_claims)
            correctness_shares.append(share)
        else:
            references = [{"verdict": None, "hand": None} for _ in entry.question.reference_claims]
        items.append(
            {
                "id": identifier,
                "answerable": entry.question.answerable,
                "refused": entry.answer.refused,
                "claims": claims,
                "reference_claims": references,
                "answer_correctness": share,
            }
        )

    if hand is not None:
        for key, (_, row_id) in hand.verdicts.items():
            if key not in used:
                answer, measure, index = key
                what = "claim" if measure == FAITHFULNESS else "reference claim"
                fail(
                    f"{hand.name}: id {row_id!r}",
                    f"answer {answer!r} has no judged {what} {index} for {measure}",
                )

    if FAITHFULNESS in judged:
        counts[f"{FAITHFULNESS}_judged"] = len(faithful_verdicts)
        counts.update(_verdict_counts(FAITHFULNESS, faithful_verdicts))
        _add(
            blocks,
            absent,
            _ratio_block(
                FAITHFULNESS, [s for s, _ in faithful_pairs], [n for _, n in faithful_pairs]
            ),
            "no claim passed the checks",
        )
    if ANSWER_CORRECTNESS in judged:
        counts[f"{ANSWER_CORRECTNESS}_answers"] = len(correctness_shares)
        counts[f"{ANSWER_CORRECTNESS}_answerable_refused"] = sum(
            entry.question.answerable and entry.answer.refused for entry in checked
        )
        counts[f"{ANSWER_CORRECTNESS}_judged"] = len(correctness_verdicts)
        counts.update(_verdict_counts(ANSWER_CORRECTNESS, correctness_verdicts))
        _add(
            blocks,
            absent,
            _mean_block(ANSWER_CORRECTNESS, correctness_shares),
            "no answer to an answerable question",
        )
    for measure in judged:
        reason = "no hand scores" if hand is None else "no hand score for this measure"
        _add(blocks, absent, _agreement_block(measure, matched[measure]), reason)

    return Scored(
        blocks=tuple(blocks),
        figures={measure: figure_names(measure) for measure in design.measures},
        counts=counts,
        items=items,
        absent=absent,
    )


def _sample(entry: _Checked, corpus: dict[str, str]) -> baseline.Sample:
    return baseline.Sample(
        question=entry.question.question,
        response=" ".join(claim.text for claim in entry.passing),
        contexts=tuple(corpus[identifier] for identifier in entry.answer.retrieved),
        reference=" ".join(entry.question.reference_claims),
    )


def _in_scope(measure: str, entry: _Checked) -> bool:
    if measure == FAITHFULNESS:
        return not entry.answer.refused and bool(entry.passing)
    return entry.covered


def _score_ragas(
    design: Design,
    system: System,
    checked: Sequence[_Checked],
    corpus: dict[str, str],
    ask: Ask,
) -> Scored:
    judged = [m for m in design.measures if m in JUDGED]
    blocks: list[Block] = []
    absent: dict[str, str] = {}
    for measure in CHECKED:
        absent[measure] = "the ragas scorer scores judged measures only"
    counts: dict[str, Any] = {
        "answers": len(checked),
        "refused": sum(entry.answer.refused for entry in checked),
        "answerable": sum(entry.question.answerable for entry in checked),
    }
    scores: dict[str, list[float | None]] = {}
    for measure in judged:
        scope = [entry for entry in checked if _in_scope(measure, entry)]
        # A covered answer with no claim left states no reference claim: 0 with no judge call,
        # as the package's own measure scores it.
        sent = [entry for entry in scope if entry.passing]
        result = baseline.score(
            measure,
            [_sample(entry, corpus) for entry in sent],
            lambda prompt: ask(baseline.TEMPLATE, prompt),
        )
        if result.missing:
            fail(
                CACHE,
                f"at least {result.missing} answers for the ragas {measure} of system "
                f"{system.name!r} are not in the cache; a run with a judge fills it",
            )
        by_id: dict[str, float | None] = {entry.answer.id: 0.0 for entry in scope}
        by_id.update(
            {entry.answer.id: value for entry, value in zip(sent, result.values, strict=True)}
        )
        scores[measure] = [by_id.get(entry.answer.id) for entry in checked]
        scored = [value for value in (by_id[e.answer.id] for e in scope) if value is not None]
        counts[f"{measure}_answers"] = len(scope)
        counts[f"{measure}_unscored"] = len(scope) - len(scored)
        if measure == ANSWER_CORRECTNESS:
            counts[f"{measure}_answerable_refused"] = sum(
                entry.question.answerable and entry.answer.refused for entry in checked
            )
        _add(blocks, absent, _mean_block(measure, scored), "no answer scored")
        for name in figure_names(measure)[1:]:
            absent[name] = "the ragas scorer gives no verdict per claim"
    items = [
        {
            "id": entry.answer.id,
            "answerable": entry.question.answerable,
            "refused": entry.answer.refused,
            "passing_claims": len(entry.passing),
            **{measure: scores.get(measure, [None] * len(checked))[n] for measure in JUDGED},
        }
        for n, entry in enumerate(checked)
    ]
    return Scored(
        blocks=tuple(blocks),
        figures={measure: figure_names(measure) for measure in design.measures},
        counts=counts,
        items=items,
        absent=absent,
    )


def scorer_entry(name: str) -> dict[str, Any]:
    if name == OURS:
        return {"name": OURS}
    return {
        "name": RAGAS,
        "version": baseline.RAGAS_VERSION,
        "template": baseline.TEMPLATE,
        "answer_correctness_weights": list(baseline.ANSWER_CORRECTNESS_WEIGHTS),
        "contexts": baseline.CONTEXTS,
    }


def _input(role: str, path: str, records: Records, system: str | None) -> dict[str, Any]:
    entry: dict[str, Any] = {"role": role}
    if system is not None:
        entry["system"] = system
    entry.update({"path": path, "sha256": records.sha256, "records": len(records.rows)})
    return entry


def _missing_from_cache(
    cache: JudgeCache, plans: Sequence[Sequence[_Checked]], judged: Sequence[str]
) -> None:
    """A cache-only run fails before scoring when any of our judge calls is not cached."""
    gaps: list[str] = []
    for measure in judged:
        prompts: set[str] = set()
        for checked in plans:
            for entry in checked:
                if measure == FAITHFULNESS:
                    prompts.update(p for p in _faithfulness_prompts(entry) if p is not None)
                else:
                    prompts.update(_correctness_prompts(entry) or [])
        missing = cache.missing(TEMPLATES[measure].version, sorted(prompts))
        if missing:
            gaps.append(f"{missing} for {measure}")
    if gaps:
        fail(
            CACHE,
            f"answers are not in the cache ({', '.join(gaps)}); a run with a judge fills it",
        )


def run_answers(design: Design, judge: Judge | None, cache_folder: Path | None) -> dict[str, Any]:
    """Score every system of an answers design; raises InputError for any unusable input."""
    source = design.file_name
    judged = [m for m in design.measures if m in JUDGED]
    settings: dict[str, Any] | None = design.options["judge"]
    if judged and cache_folder is None:
        fail(source, f"the design lists {', '.join(judged)}, so the run needs a judge cache folder")
    if judge is not None:
        if settings is None:
            fail(source, "the design lists no judged measure, so it takes no judge")
        check_identity(judge, settings["identity"])
    if any(system.scorer == RAGAS for system in design.systems):
        baseline.require()

    reference = read_records(
        input_path(design.base, design.reference, source),
        design.reference,
        design.kind.reference_fields,
    )
    questions = read_questions(reference)
    corpus_path: str = design.options["corpus"]
    corpus_records = read_records(
        input_path(design.base, corpus_path, source), corpus_path, ("text",)
    )
    corpus = read_corpus(corpus_records)
    inputs = [
        _input("reference", design.reference, reference, None),
        _input("corpus", corpus_path, corpus_records, None),
    ]
    ids = {question.id for question in questions}
    plans: list[list[_Checked]] = []
    hands: list[_Hand | None] = []
    for system in design.systems:
        predictions = read_records(
            input_path(design.base, system.predictions, source),
            system.predictions,
            design.kind.prediction_fields,
        )
        check_same_ids(reference, predictions)
        plans.append(_check(questions, read_answers(predictions, corpus), corpus))
        inputs.append(_input("predictions", system.predictions, predictions, system.name))
        hand = None
        if system.hand_scores is not None:
            records = read_records(
                input_path(design.base, system.hand_scores, source), system.hand_scores, HAND_FIELDS
            )
            hand = _read_hand(records, ids, judged)
            inputs.append(_input("hand_scores", system.hand_scores, records, system.name))
        hands.append(hand)

    ask: Ask | None = None
    if judged and settings is not None and cache_folder is not None:
        cache = JudgeCache(cache_folder, settings["identity"], judge)
        ours = [
            plan
            for plan, system in zip(plans, design.systems, strict=True)
            if system.scorer == OURS
        ]
        if judge is None:
            _missing_from_cache(cache, ours, judged)
        ask = cache.ask

    systems: list[dict[str, Any]] = []
    for system, checked, hand in zip(design.systems, plans, hands, strict=True):
        if system.scorer == RAGAS:
            assert ask is not None
            scored = _score_ragas(design, system, checked, corpus, ask)
        else:
            scored = _score_ours(design, checked, ask, hand)
        systems.append(
            {
                "name": system.name,
                "scorer": scorer_entry(system.scorer),
                "measures": measure_entries(figures_of(design, system.name, scored)),
                "counts": scored.counts,
                "items": scored.items,
            }
        )

    judge_entry = None
    if settings is not None:
        judge_entry = {
            "identity": settings["identity"],
            "templates": {measure: TEMPLATES[measure].version for measure in judged},
            "minimum_agreement": settings["minimum_agreement"],
        }
    return {
        **header(design, RESULTS_FORMAT, {}),
        "judge": judge_entry,
        "inputs": inputs,
        "counts": {"items": len(questions), "systems": len(systems)},
        "systems": systems,
        "comparisons": [],
    }
