"""Reading input files: strict JSON, JSON Lines joined by id, hashes."""

from __future__ import annotations

import hashlib
import json
from dataclasses import dataclass
from pathlib import Path, PurePosixPath, PureWindowsPath
from typing import Any

from .checks import MAX_NUMBER_CHARACTERS, Written, fail

MAX_NAMED_IDS = 5


def _reject_constant(token: str) -> Any:
    raise ValueError(f"{token} is not a JSON number")


def _unique_keys(pairs: list[tuple[str, Any]]) -> dict[str, Any]:
    out: dict[str, Any] = {}
    for key, value in pairs:
        if key in out:
            raise ValueError(f"duplicate key {key!r}")
        out[key] = value
    return out


def _whole(text: str) -> int:
    if len(text) > MAX_NUMBER_CHARACTERS:
        raise ValueError(f"a number has more than {MAX_NUMBER_CHARACTERS} characters")
    return int(text)


def parse_json(text: str, exact_numbers: bool = False, exact_fractions: bool = False) -> Any:
    """Parse JSON, refusing NaN, Infinity and repeated keys.

    With exact_numbers a number with a fraction or an exponent keeps its written value, and a
    whole number is held to the same length; exact_fractions does the first only.
    """
    return json.loads(
        text,
        parse_float=Written if exact_numbers or exact_fractions else None,
        parse_int=_whole if exact_numbers else None,
        parse_constant=_reject_constant,
        object_pairs_hook=_unique_keys,
    )


def read_bytes(path: Path, name: str) -> tuple[str, str]:
    """Return the text and the SHA-256 of one read, so both describe the same bytes."""
    try:
        data = path.read_bytes()
    except OSError as err:
        # Only the reason is kept: the system's message can hold an absolute path.
        fail(name, f"cannot read the file ({err.strerror or type(err).__name__})")
    try:
        text = data.decode("utf-8")
    except UnicodeDecodeError:
        fail(name, "is not UTF-8 text")
    return text, hashlib.sha256(data).hexdigest()


def read_json(
    path: Path, name: str, exact_numbers: bool = False, exact_fractions: bool = False
) -> tuple[Any, str]:
    """Parse a JSON file; with exact_numbers or exact_fractions no number is rounded to a float."""
    text, digest = read_bytes(path, name)
    if not text.strip():
        fail(name, "the file is empty")
    try:
        return parse_json(text, exact_numbers, exact_fractions), digest
    except (ValueError, RecursionError, ArithmeticError) as err:
        fail(name, f"is not valid JSON ({err or type(err).__name__})")


def relative_input(value: str, source: str, what: str) -> str:
    """Accept only a relative path below the design's folder, so no machine path is recorded."""
    windows = PureWindowsPath(value)
    if "\\" in value or PurePosixPath(value).is_absolute() or windows.drive or windows.root:
        fail(source, f"{what} must be a relative path with forward slashes, found {value!r}")
    if ".." in PurePosixPath(value).parts:
        fail(source, f"{what} must stay inside the design file's folder, found {value!r}")
    return value


def input_path(base: Path, relative: str, source: str) -> Path:
    """The file to read, refused when a symbolic link takes it out of the design's folder."""
    try:
        resolved = (base / relative).resolve()
        inside = resolved.is_relative_to(base.resolve())
    except (OSError, RuntimeError):
        inside = False
    if not inside:
        fail(source, f"{relative} resolves outside the design file's folder")
    return resolved


@dataclass(frozen=True)
class Records:
    """The records of one JSON Lines file, in file order."""

    name: str
    sha256: str
    rows: list[dict[str, Any]]

    def where(self, index: int) -> str:
        return f"{self.name}: id {self.rows[index]['id']!r}"


def read_records(path: Path, name: str, fields: tuple[str, ...]) -> Records:
    """Read a JSON Lines file whose records hold exactly `id` and the given fields."""
    text, digest = read_bytes(path, name)
    wanted = {"id", *fields}
    rows: list[dict[str, Any]] = []
    first_line: dict[str, int] = {}
    # Split on the line feed only: other separators are legal inside a JSON string.
    lines = text.split("\n")
    if lines[-1] == "":
        lines.pop()
    for number, raw in enumerate(lines, 1):
        line = raw.removesuffix("\r")
        if not line.strip():
            fail(name, f"line {number} is blank")
        try:
            row = parse_json(line)
        except (ValueError, RecursionError) as err:
            fail(name, f"line {number} is not valid JSON ({err})")
        if not isinstance(row, dict):
            fail(name, f"line {number} is not an object")
        identifier = row.get("id")
        if not isinstance(identifier, str) or not identifier:
            fail(name, f"line {number} has no id that is a non-empty string")
        if identifier in first_line:
            fail(name, f"id {identifier!r} is on line {first_line[identifier]} and line {number}")
        first_line[identifier] = number
        unknown = sorted(key for key in row if key not in wanted)
        if unknown:
            fail(name, f"id {identifier!r} has an unknown field {unknown[0]!r}")
        missing = [key for key in fields if key not in row]
        if missing:
            fail(name, f"id {identifier!r} has no field {missing[0]!r}")
        rows.append(row)
    if not rows:
        fail(name, "the file has no records")
    return Records(name=name, sha256=digest, rows=rows)


def _named(ids: list[str]) -> str:
    shown = ", ".join(repr(identifier) for identifier in ids[:MAX_NAMED_IDS])
    extra = len(ids) - MAX_NAMED_IDS
    return f"{shown} and {extra} more" if extra > 0 else shown


def check_same_ids(reference: Records, predictions: Records) -> None:
    """Every id must be in both files; nothing is dropped."""
    reference_ids = {row["id"] for row in reference.rows}
    prediction_ids = {row["id"] for row in predictions.rows}
    missing = [row["id"] for row in reference.rows if row["id"] not in prediction_ids]
    if missing:
        fail(predictions.name, f"no record for id {_named(missing)} of {reference.name}")
    unknown = [row["id"] for row in predictions.rows if row["id"] not in reference_ids]
    if unknown:
        fail(predictions.name, f"id {_named(unknown)} is not in {reference.name}")
