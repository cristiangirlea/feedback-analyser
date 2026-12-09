"""The judge the caller supplies, the prompts the package owns, and the cache of every call."""

from __future__ import annotations

import contextlib
import hashlib
import json
import os
import tempfile
import time
from collections.abc import Callable, Mapping, Sequence
from dataclasses import dataclass
from pathlib import Path
from typing import Protocol, runtime_checkable

from .checks import fail
from .files import parse_json

SUPPORTED = "supported"
NOT_SUPPORTED = "not supported"
CANNOT_TELL = "cannot tell"
VERDICTS = (SUPPORTED, NOT_SUPPORTED, CANNOT_TELL)
UNPARSED = "unparsed"
CACHE = "judge cache"
_ENTRY_FIELDS = ("answer", "identity", "prompt", "template_version")


@runtime_checkable
class Judge(Protocol):
    """A model the caller wraps: one identity string and one call from prompt to answer."""

    @property
    def identity(self) -> str:
        """The model's name and version or hash, and anything else that changes its answers."""
        ...

    def __call__(self, prompt: str) -> str: ...


@dataclass(frozen=True)
class Template:
    """A prompt the package owns; its version is part of every cache key."""

    measure: str
    version: str


FAITHFULNESS = Template("faithfulness", "faithfulness-1")
ANSWER_CORRECTNESS = Template("answer_correctness", "answer-correctness-1")
TEMPLATES = {template.measure: template for template in (FAITHFULNESS, ANSWER_CORRECTNESS)}

_ANSWER_WITH = (
    "Answer with exactly one of these, and nothing else: supported, not supported, cannot tell."
)


def _quoted(text: str) -> str:
    # JSON quoting keeps a quote's own line breaks and quotation marks unambiguous.
    return json.dumps(text, ensure_ascii=False)


def faithfulness_prompt(claim: str, quotes: Sequence[str]) -> str:
    """The prompt for one claim and the quotes it cites, never the whole comments."""
    lines = [
        "Decide whether the quotes below support the claim.",
        "supported: the quotes state the claim.",
        "not supported: the quotes do not state the claim, or contradict it.",
        "cannot tell: the quotes are not enough to decide.",
        "",
        f"Claim: {_quoted(claim)}",
        "Quotes:",
        *(f"{number}. {_quoted(quote)}" for number, quote in enumerate(quotes, 1)),
        "",
        _ANSWER_WITH,
    ]
    return "\n".join(lines)


def correctness_prompt(reference_claim: str, claims: Sequence[str]) -> str:
    """The prompt for one reference claim against the claims of an answer."""
    lines = [
        "Decide whether the answer below states the reference claim.",
        "supported: the answer states the reference claim.",
        "not supported: the answer does not state it, or contradicts it.",
        "cannot tell: the answer is not enough to decide.",
        "",
        f"Reference claim: {_quoted(reference_claim)}",
        "Answer claims:",
        *(f"{number}. {_quoted(claim)}" for number, claim in enumerate(claims, 1)),
        "",
        _ANSWER_WITH,
    ]
    return "\n".join(lines)


def parse_verdict(answer: str) -> str:
    """One of the three verdicts after trimming whitespace and case, else `unparsed`."""
    text = answer.strip().lower()
    return text if text in VERDICTS else UNPARSED


class ScriptedJudge:
    """A judge for tests and examples: answers from a table and counts its calls.

    The answer is that of the first key found in the prompt, else the default; with
    neither, the call raises LookupError.
    """

    def __init__(
        self,
        identity: str,
        table: Mapping[str, str] | Sequence[tuple[str, str]],
        default: str | None = None,
    ) -> None:
        self._identity = identity
        self._table = list(table.items() if isinstance(table, Mapping) else table)
        self._default = default
        self.prompts: list[str] = []

    @property
    def identity(self) -> str:
        return self._identity

    @property
    def calls(self) -> int:
        return len(self.prompts)

    def __call__(self, prompt: str) -> str:
        self.prompts.append(prompt)
        for key, answer in self._table:
            if key in prompt:
                return answer
        if self._default is None:
            raise LookupError("the scripted judge has no answer for this prompt")
        return self._default


def cache_key(identity: str, template_version: str, prompt: str) -> str:
    """SHA-256 of a canonical JSON of the three things that decide a judge's answer."""
    canonical = json.dumps(
        {"identity": identity, "prompt": prompt, "template_version": template_version},
        sort_keys=True,
        separators=(",", ":"),
        ensure_ascii=True,
    )
    return hashlib.sha256(canonical.encode("ascii")).hexdigest()


# Windows refuses for a moment to rename onto, or open, an entry another process is renaming
# or reading, so both are retried there.
_TRIES = 100 if os.name == "nt" else 1
_PAUSE = 0.02


def _retried[T](step: Callable[[], T]) -> T:
    for attempt in range(_TRIES):
        try:
            return step()
        except PermissionError:
            if attempt == _TRIES - 1:
                raise
            time.sleep(_PAUSE)
    raise AssertionError("unreachable")


class MissingAnswer(Exception):
    """A cache-only run asked for a call that is not in the cache."""


class JudgeCache:
    """Every judge call goes through here: read from the folder, or asked and then stored.

    Without a judge the cache is read only, and a missing entry raises MissingAnswer.
    """

    def __init__(self, folder: Path, identity: str, judge: Judge | None) -> None:
        self.folder = folder
        self.identity = identity
        self.judge = judge
        self.calls = 0
        self.hits = 0

    def _path(self, key: str) -> Path:
        return self.folder / f"{key}.json"

    def lookup(self, template_version: str, prompt: str) -> str | None:
        """The stored answer, None when there is none; a bad entry raises InputError."""
        key = cache_key(self.identity, template_version, prompt)
        path = self._path(key)
        if not path.exists():
            return None
        name = f"{CACHE}: {path.name}"
        try:
            data = _retried(path.read_bytes)
        except OSError as err:
            fail(name, f"cannot read the file ({err.strerror or type(err).__name__})")
        try:
            entry = parse_json(data.decode("utf-8"))
        except (UnicodeDecodeError, ValueError, RecursionError):
            fail(name, "is not a valid cache entry")
        if (
            not isinstance(entry, dict)
            or sorted(entry) != list(_ENTRY_FIELDS)
            or not all(isinstance(entry[field], str) for field in _ENTRY_FIELDS)
        ):
            fail(name, "is not a valid cache entry")
        if cache_key(entry["identity"], entry["template_version"], entry["prompt"]) != key:
            fail(name, "its content does not hash to its name")
        answer: str = entry["answer"]
        return answer

    def missing(self, template_version: str, prompts: Sequence[str]) -> int:
        """How many of these prompts have no entry; bad entries raise InputError."""
        return sum(1 for prompt in prompts if self.lookup(template_version, prompt) is None)

    def ask(self, template_version: str, prompt: str) -> str:
        """The cached answer, or the judge's answer stored first."""
        stored = self.lookup(template_version, prompt)
        if stored is not None:
            self.hits += 1
            return stored
        if self.judge is None:
            raise MissingAnswer(template_version)
        answer = self.judge(prompt)
        self.calls += 1
        if not isinstance(answer, str):
            fail("the judge", f"returned a {type(answer).__name__}, not a string")
        return self._store(template_version, prompt, answer)

    def _store(self, template_version: str, prompt: str, answer: str) -> str:
        """Store the answer and return it; of two runs storing one key, the last one wins."""
        key = cache_key(self.identity, template_version, prompt)
        entry = {
            "answer": answer,
            "identity": self.identity,
            "prompt": prompt,
            "template_version": template_version,
        }
        data = (json.dumps(entry, indent=2, sort_keys=True, ensure_ascii=True) + "\n").encode()
        path = self._path(key)
        temporary = ""
        try:
            self.folder.mkdir(parents=True, exist_ok=True)
            # Written in full beside its final name first, so no reader sees half a file.
            handle, temporary = tempfile.mkstemp(dir=path.parent, prefix=".", suffix=".tmp")
            with os.fdopen(handle, "wb") as stream:
                stream.write(data)
                stream.flush()
                os.fsync(stream.fileno())
            _retried(lambda: os.replace(temporary, path))
            temporary = ""
        except OSError as err:
            fail(CACHE, f"cannot write an entry ({err.strerror or type(err).__name__})")
        finally:
            if temporary:
                with contextlib.suppress(OSError):
                    os.unlink(temporary)
        return answer


def check_identity(judge: Judge, stated: str) -> None:
    """The judge given must be the one the design names, or its cache keys would differ."""
    identity = getattr(judge, "identity", None)
    if not isinstance(identity, str) or not identity:
        fail("the judge", "has no identity that is a non-empty string")
    if not callable(judge):
        fail("the judge", "cannot be called with a prompt")
    if identity != stated:
        fail("the judge", f"has the identity {identity!r}, and the design names {stated!r}")
