"""Answers: the records, the checks that need no model, and the design's answer options."""

from __future__ import annotations

import re
from collections.abc import Collection, Mapping
from dataclasses import dataclass
from decimal import Decimal
from typing import Any, NoReturn

from .checks import as_decimal, as_object, as_text, fail
from .files import Records, relative_input
from .scoring import Scored, TaskKind

CHECKED = ("citation_validity", "refusal_precision", "refusal_recall")
JUDGED = ("faithfulness", "answer_correctness")
MEASURES = (*CHECKED, *JUDGED)
OURS = "scorefiles"
RAGAS = "ragas"
SCORERS = (OURS, RAGAS)
PASSED = "passed"
# In the order they are tried; a claim is reported with the first that fails.
NO_CITATION = "no_citation"
INVENTED_CITATION = "invented_citation"
NOT_RETRIEVED = "not_retrieved"
QUOTE_NOT_FOUND = "quote_not_found"
REASONS = (NO_CITATION, INVENTED_CITATION, NOT_RETRIEVED, QUOTE_NOT_FOUND)
REFERENCE_FIELDS = ("question", "answerable", "reference_claims")
ANSWER_FIELDS = ("refused", "retrieved", "claims")
CORPUS_FIELDS = ("text",)
HAND_FIELDS = ("answer", "measure", "index", "verdict")


@dataclass(frozen=True)
class Citation:
    id: str
    quote: str


@dataclass(frozen=True)
class Claim:
    text: str
    citations: tuple[Citation, ...]


@dataclass(frozen=True)
class Answer:
    id: str
    refused: bool
    retrieved: tuple[str, ...]
    claims: tuple[Claim, ...]


@dataclass(frozen=True)
class Question:
    id: str
    question: str
    answerable: bool
    reference_claims: tuple[str, ...]


def check_claim(claim: Claim, corpus: Mapping[str, str], retrieved: Collection[str]) -> str:
    """`passed`, or the first reason the claim fails, tried in the order of REASONS.

    A quote must be an exact substring of the cited comment: code points, no normalisation,
    no case folding; an empty quote fails.
    """
    if not claim.citations:
        return NO_CITATION
    if any(citation.id not in corpus for citation in claim.citations):
        return INVENTED_CITATION
    if any(citation.id not in retrieved for citation in claim.citations):
        return NOT_RETRIEVED
    for citation in claim.citations:
        if not citation.quote or citation.quote not in corpus[citation.id]:
            return QUOTE_NOT_FOUND
    return PASSED


def _ids(value: Any, where: str, what: str) -> tuple[str, ...]:
    if not isinstance(value, list) or not all(isinstance(i, str) and i for i in value):
        fail(where, f"{what} must be a list of ids")
    if len(set(value)) != len(value):
        twice = next(i for n, i in enumerate(value) if i in value[:n])
        fail(where, f"{what} names the id {twice!r} twice")
    return tuple(value)


def _flag(value: Any, where: str, what: str) -> bool:
    if not isinstance(value, bool):
        fail(where, f"{what} must be true or false")
    return value


def read_corpus(records: Records) -> dict[str, str]:
    corpus: dict[str, str] = {}
    for index, row in enumerate(records.rows):
        if not isinstance(row["text"], str):
            fail(records.where(index), "text must be a string")
        corpus[row["id"]] = row["text"]
    return corpus


def read_questions(records: Records) -> list[Question]:
    questions: list[Question] = []
    for index, row in enumerate(records.rows):
        where = records.where(index)
        answerable = _flag(row["answerable"], where, "answerable")
        claims = row["reference_claims"]
        if not isinstance(claims, list) or not all(isinstance(c, str) and c for c in claims):
            fail(where, "reference_claims must be a list of non-empty strings")
        if answerable and not claims:
            fail(where, "an answerable question needs at least one reference claim")
        if not answerable and claims:
            fail(where, "a question that is not answerable has no reference claims")
        question = row["question"]
        if not isinstance(question, str) or not question:
            fail(where, "question must be a non-empty string")
        questions.append(Question(row["id"], question, answerable, tuple(claims)))
    return questions


def _bad(where: str, message: str) -> NoReturn:
    fail(where, message)


def _claim(value: Any, where: str, number: int) -> Claim:
    here = f"claim {number}"
    if not isinstance(value, dict) or sorted(value) != ["citations", "text"]:
        _bad(where, f"{here} must be an object with exactly text and citations")
    text = value["text"]
    if not isinstance(text, str) or not text:
        _bad(where, f"{here} has no text that is a non-empty string")
    citations: list[Citation] = []
    if not isinstance(value["citations"], list):
        _bad(where, f"{here}: citations must be a list")
    for cited in value["citations"]:
        if not isinstance(cited, dict) or sorted(cited) != ["id", "quote"]:
            _bad(where, f"{here}: a citation must be an object with exactly id and quote")
        if not isinstance(cited["id"], str) or not cited["id"]:
            _bad(where, f"{here}: a citation's id must be a non-empty string")
        if not isinstance(cited["quote"], str):
            _bad(where, f"{here}: a citation's quote must be a string")
        citations.append(Citation(cited["id"], cited["quote"]))
    return Claim(text, tuple(citations))


def read_answers(records: Records, corpus: Mapping[str, str]) -> dict[str, Answer]:
    """The answers by id; every retrieved id must be a comment of the corpus."""
    answers: dict[str, Answer] = {}
    for index, row in enumerate(records.rows):
        where = records.where(index)
        refused = _flag(row["refused"], where, "refused")
        retrieved = _ids(row["retrieved"], where, "retrieved")
        unknown = [identifier for identifier in retrieved if identifier not in corpus]
        if unknown:
            fail(where, f"retrieved names {unknown[0]!r}, which is not in the corpus")
        if not isinstance(row["claims"], list):
            fail(where, "claims must be a list")
        claims = tuple(_claim(value, where, n) for n, value in enumerate(row["claims"]))
        if refused and claims:
            fail(where, "a refused answer has no claims")
        answers[row["id"]] = Answer(row["id"], refused, retrieved, claims)
    return answers


def _minimum(value: Any, source: str, measure: str) -> Decimal | int:
    """The minimum as written in the design, so the page compares against that exact number."""
    what = f"the minimum agreement for {measure}"
    if isinstance(value, bool) or not isinstance(value, int | Decimal):
        fail(source, f"{what} must be a number from 0 to 1")
    if not 0 <= as_decimal(value, source, what) <= 1:
        fail(source, f"{what} must be a number from 0 to 1")
    return value


# An optional `@version`, then words for the version, hash or settings: no path characters.
_SUFFIX = re.compile(r"[A-Za-z0-9._:+=-]+")
_DRIVE = re.compile(r"[A-Za-z]:")
_SPACE = re.compile(r"\s+")


def _machine_path(name: str) -> bool:
    """A model name that can be read as a place on one machine, not a public identifier."""
    return (
        name.startswith(("/", "~"))
        or "\\" in name
        or _DRIVE.match(name) is not None
        or any(segment in (".", "..") for segment in name.split("/"))
    )


def _identity(value: Any, source: str) -> str:
    """A judge identity that names a model, never a place on one machine."""
    what = "judge.identity"
    identity = as_text(value, source, what)
    # Any whitespace ends the name, so no whitespace can carry a path inside it.
    name, *more = _SPACE.split(identity, maxsplit=1)
    rest = more[0] if more else ""
    name, at, version = name.partition("@")
    suffix = [version] if at else []
    suffix += rest.split()
    # A path would be copied into the results file and the page.
    if (
        not name
        or _machine_path(name)
        or not all(_SUFFIX.fullmatch(word) and not _DRIVE.match(word) for word in suffix)
    ):
        fail(
            source,
            f"{what} must name the model and its version or file hash, not a path, "
            f"found {identity!r}",
        )
    return identity


def _options(data: dict[str, Any], source: str) -> dict[str, Any]:
    judged = [measure for measure in data["measures"] if measure in JUDGED]
    if data.get("comparisons"):
        fail(
            source,
            "comparisons are not available for answers: each system's figures cover "
            "its own answers",
        )
    corpus = relative_input(as_text(data["corpus"], source, "corpus"), source, "corpus")
    judge: dict[str, Any] | None = None
    if judged:
        if "judge" not in data:
            fail(source, f"the design lists {', '.join(judged)}, so it needs a judge")
        fields = as_object(data["judge"], source, "judge", ("identity", "minimum_agreement"))
        minimums = as_object(fields["minimum_agreement"], source, "judge.minimum_agreement", judged)
        judge = {
            "identity": _identity(fields["identity"], source),
            "minimum_agreement": {m: _minimum(minimums[m], source, m) for m in judged},
        }
    elif "judge" in data:
        fail(source, "the design lists no judged measure, so it takes no judge")
    for entry in data["systems"]:
        name = entry["name"]
        scorer = entry.get("scorer", OURS)
        if scorer == RAGAS and not judged:
            fail(
                source,
                f"the system {name!r} is scored by ragas, which scores judged "
                "measures only, and the design lists none",
            )
        if "hand_scores" in entry and (scorer == RAGAS or not judged):
            fail(
                source,
                f"the system {name!r} cannot take hand scores: only judged measures "
                "scored by scorefiles have a verdict per claim",
            )
    return {"corpus": corpus, "judge": judge}


def _not_here(options: dict[str, Any], reference: Records, predictions: Records) -> Scored:
    raise RuntimeError("answers are scored by the answer runner")


KIND = TaskKind(
    measures=MEASURES,
    required_options=("corpus",),
    optional_options=("judge",),
    reference_fields=REFERENCE_FIELDS,
    prediction_fields=ANSWER_FIELDS,
    options=_options,
    score=_not_here,
    system_fields=("hand_scores", "scorer"),
)
