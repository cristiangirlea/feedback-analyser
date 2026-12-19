"""A small answers experiment whose counts and figures are worked out by hand.

Claims and their checks:
  q1 (answerable): 0 passes, 1 passes, 2 cites an id that is not in the corpus.
  q2 (answerable): 0 passes, 1 cites a comment that was not retrieved, 2 has no citation.
  q3 (not answerable): refused.
  q4 (not answerable): 0 quotes text its comment does not hold.
  q5 (answerable): refused.
So 7 claims, 3 passing, one of each failure reason, 3 answers with a failing claim.
Citation validity 3/7 over 3 answers; refusal precision 1/2 (q3 of q3, q5); recall 1/2 (q3 of
q3, q4).

The judge (JUDGE_TABLE):
  faithfulness: q1/0 supported, q1/1 cannot tell, q2/0 unparsed: 1/3 over 2 answers.
  answer correctness: q1 1 of 2 stated, q2 0 of 1 (cannot tell): mean 0.25 over 2 answers,
  q5 refused and excluded.
The hand scores (HAND) agree on 2 of 3 items for each measure, kappa 0.5 for each.
"""

from __future__ import annotations

from pathlib import Path
from typing import Any

from scorefiles import ScriptedJudge
from support import write_json, write_jsonl

IDENTITY = "judge-model 1.0 sha256:0f00"

CORPUS = [
    {"id": "c1", "text": "The parcel arrived two days late."},
    {"id": "c2", "text": "Support answered within an hour."},
    {"id": "c3", "text": "The box was damaged."},
    {"id": "c4", "text": "Prices went up again."},
]

REFERENCE = [
    {
        "id": "q1",
        "question": "What went wrong with delivery?",
        "answerable": True,
        "reference_claims": ["Delivery was late.", "The box was damaged."],
    },
    {
        "id": "q2",
        "question": "How was support?",
        "answerable": True,
        "reference_claims": ["Support was quick."],
    },
    {"id": "q3", "question": "What about the app?", "answerable": False, "reference_claims": []},
    {"id": "q4", "question": "Did prices fall?", "answerable": False, "reference_claims": []},
    {
        "id": "q5",
        "question": "What about prices?",
        "answerable": True,
        "reference_claims": ["Prices rose."],
    },
]


def claim(text: str, *citations: tuple[str, str]) -> dict[str, Any]:
    return {"text": text, "citations": [{"id": i, "quote": q} for i, q in citations]}


ANSWERS = [
    {
        "id": "q1",
        "refused": False,
        "retrieved": ["c1", "c3"],
        "claims": [
            claim("Delivery was late.", ("c1", "arrived two days late")),
            claim("The box was damaged.", ("c3", "The box was damaged")),
            claim("Refunds were slow.", ("c9", "refund")),
        ],
    },
    {
        "id": "q2",
        "refused": False,
        "retrieved": ["c2"],
        "claims": [
            claim("Support was quick.", ("c2", "answered within an hour")),
            claim("Support was rude.", ("c4", "Prices went up")),
            claim("Support was friendly."),
        ],
    },
    {"id": "q3", "refused": True, "retrieved": [], "claims": []},
    {
        "id": "q4",
        "refused": False,
        "retrieved": ["c4"],
        "claims": [claim("Prices fell.", ("c4", "Prices went down"))],
    },
    {"id": "q5", "refused": True, "retrieved": ["c4"], "claims": []},
]

FAILING_CLAIMS = (
    "Refunds were slow.",
    "Support was rude.",
    "Support was friendly.",
    "Prices fell.",
)
PASSING_CLAIMS = ("Delivery was late.", "The box was damaged.", "Support was quick.")

JUDGE_TABLE = [
    ('Claim: "Delivery was late."', " Supported\n"),
    ('Claim: "The box was damaged."', "cannot tell"),
    ('Claim: "Support was quick."', "yes"),
    ('Reference claim: "Delivery was late."', "supported"),
    ('Reference claim: "The box was damaged."', "Not Supported"),
    ('Reference claim: "Support was quick."', "CANNOT TELL"),
]

HAND = [
    {"id": "h1", "answer": "q1", "measure": "faithfulness", "index": 0, "verdict": "supported"},
    {"id": "h2", "answer": "q1", "measure": "faithfulness", "index": 1, "verdict": "not supported"},
    {"id": "h3", "answer": "q2", "measure": "faithfulness", "index": 0, "verdict": "cannot tell"},
    {
        "id": "h4",
        "answer": "q1",
        "measure": "answer_correctness",
        "index": 0,
        "verdict": "supported",
    },
    {
        "id": "h5",
        "answer": "q1",
        "measure": "answer_correctness",
        "index": 1,
        "verdict": "not supported",
    },
    {
        "id": "h6",
        "answer": "q2",
        "measure": "answer_correctness",
        "index": 0,
        "verdict": "supported",
    },
]

CHECKED = ["citation_validity", "refusal_precision", "refusal_recall"]
JUDGED = ["faithfulness", "answer_correctness"]


def judge() -> ScriptedJudge:
    """A fresh judge for the fixture; any prompt it has no answer for raises."""
    return ScriptedJudge(IDENTITY, JUDGE_TABLE)


def answers_design(
    measures: list[str] | None = None,
    systems: list[dict[str, Any]] | None = None,
    minimum: dict[str, Any] | None = None,
    **extra: Any,
) -> dict[str, Any]:
    chosen = measures if measures is not None else [*CHECKED, *JUDGED]
    document: dict[str, Any] = {
        "format": 1,
        "name": "answers case",
        "task": "answers",
        "reference": "reference.jsonl",
        "corpus": "corpus.jsonl",
        "systems": systems
        if systems is not None
        else [{"name": "candidate", "predictions": "answers.jsonl"}],
        "measures": chosen,
        "bootstrap": {"seed": 5, "repeats": 200},
    }
    judged = [m for m in chosen if m in JUDGED]
    if judged:
        minimums = minimum or {"faithfulness": 0.6, "answer_correctness": 0.7}
        document["judge"] = {
            "identity": IDENTITY,
            "minimum_agreement": {m: minimums[m] for m in judged},
        }
    return {**document, **extra}


def write_answers_experiment(
    folder: Path,
    document: dict[str, Any] | None = None,
    answers: list[dict[str, Any]] | None = None,
    reference: list[dict[str, Any]] | None = None,
    hand: list[dict[str, Any]] | None = None,
) -> Path:
    write_jsonl(folder / "corpus.jsonl", CORPUS)
    write_jsonl(folder / "reference.jsonl", reference if reference is not None else REFERENCE)
    write_jsonl(folder / "answers.jsonl", answers if answers is not None else ANSWERS)
    if hand is not None:
        write_jsonl(folder / "hand.jsonl", hand)
    return write_json(folder / "design.json", document or answers_design())


def with_hand(**extra: Any) -> dict[str, Any]:
    return answers_design(
        systems=[
            {"name": "candidate", "predictions": "answers.jsonl", "hand_scores": "hand.jsonl"}
        ],
        **extra,
    )


def figure(results: dict[str, Any], name: str, system: int = 0) -> dict[str, Any]:
    entries = {m["name"]: m for m in results["systems"][system]["measures"]}
    found: dict[str, Any] = entries[name]
    return found
