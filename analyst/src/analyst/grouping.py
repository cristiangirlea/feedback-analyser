"""The `themes.group` task's contract: its input, checked with the standard library only.

The run itself is in grouping_run, which only a worker imports.
"""

from __future__ import annotations

import base64
import binascii
import math
import re
import struct
from collections import Counter
from typing import Final

JsonObject = dict[str, object]

TASK: Final = "themes.group"
MODES: Final = ("assign", "group")
ENGINES: Final = ("plain", "standard", "own")
OPEN_STATUSES: Final = ("proposed", "active")
STATUSES: Final = (*OPEN_STATUSES, "archived")

# Bounds of one request. The protocol's body limit is far smaller; these hold whatever it is.
MAX_DIMENSIONS: Final = 4096
MAX_SEGMENTS: Final = 2000
MAX_THEMES: Final = 2000
MAX_RULES: Final = 1000
MAX_RULE_ITEMS: Final = 20000
MAX_ASSIGNMENTS: Final = 20000
MAX_TEXT_CHARS: Final = 8192
MAX_GROUPS: Final = 1000
MAX_MIN_GROUP_SIZE: Final = 1000
KEYWORDS: Final = 10
# The themes package's tolerance for a unit vector; a segment's vector is refused past it.
UNIT_TOLERANCE: Final = 1e-3

_ID = re.compile(r"[1-9][0-9]{0,18}")
_RULE_ID = re.compile(r"[a-z][a-z0-9_/-]{0,63}")
_KEYS: Final = {
    "mode",
    "engine",
    "bound",
    "min_group_size",
    "groups",
    "dimensions",
    "segments",
    "themes",
    "assignments",
    "rules",
}
_RULE_KEYS: Final = {
    "must_link": {"id", "kind", "items"},
    "cannot_link": {"id", "kind", "groups"},
    "items_in_theme": {"id", "kind", "theme", "items"},
}


class GroupingInputError(ValueError):
    """The input does not match the task's contract. The message names no value."""


def _fail(what: str) -> GroupingInputError:
    return GroupingInputError(what)


def _whole(value: object, low: int, high: int, what: str) -> int:
    if type(value) is not int or not low <= value <= high:
        raise _fail(what)
    return value


def _ids(value: object, what: str, high: int) -> list[str]:
    if not isinstance(value, list) or not 1 <= len(value) <= high:
        raise _fail(what)
    found: list[str] = []
    for item in value:
        if not isinstance(item, str) or _ID.fullmatch(item) is None:
            raise _fail(what)
        found.append(item)
    if len(set(found)) != len(found):
        raise _fail(what)
    return found


def decode_vector(value: object, dimensions: int, unit: bool = False) -> tuple[float, ...]:
    """A base64 string of little-endian 32-bit floats: finite, of the width, not all zero.

    With `unit`, also of length one within the themes package's tolerance.
    """
    if not isinstance(value, str) or len(value) > 4 * ((dimensions * 4 + 2) // 3):
        raise _fail("a vector")
    try:
        raw = base64.b64decode(value, validate=True)
    except (binascii.Error, ValueError):
        raise _fail("a vector") from None
    if len(raw) != dimensions * 4:
        raise _fail("a vector")
    numbers = struct.unpack(f"<{dimensions}f", raw)
    if not all(math.isfinite(number) for number in numbers) or not any(numbers):
        raise _fail("a vector")
    if unit and abs(math.hypot(*numbers) - 1.0) > UNIT_TOLERANCE:
        raise _fail("a vector")
    return numbers


def _segments(value: object, dimensions: int, mode: str) -> list[JsonObject]:
    if not isinstance(value, list) or not 1 <= len(value) <= MAX_SEGMENTS:
        raise _fail("segments")
    keys = {"id", "vector", "text"} if mode == "group" else {"id", "vector"}
    checked: list[JsonObject] = []
    for entry in value:
        if not isinstance(entry, dict) or set(entry) != keys:
            raise _fail("a segment")
        _ids([entry["id"]], "a segment id", 1)
        decode_vector(entry["vector"], dimensions, unit=True)
        if mode == "group":
            text = entry["text"]
            if not isinstance(text, str) or len(text) > MAX_TEXT_CHARS:
                raise _fail("a segment text")
        checked.append(dict(entry))
    if len({str(entry["id"]) for entry in checked}) != len(checked):
        raise _fail("segment ids")
    return checked


def _themes(value: object, dimensions: int) -> list[JsonObject]:
    if not isinstance(value, list) or len(value) > MAX_THEMES:
        raise _fail("themes")
    checked: list[JsonObject] = []
    for entry in value:
        if not isinstance(entry, dict) or set(entry) - {"member_count"} != {
            "id",
            "status",
            "centre",
        }:
            raise _fail("a theme")
        _ids([entry["id"]], "a theme id", 1)
        if entry["status"] not in STATUSES:
            raise _fail("a theme status")
        count = None
        if "member_count" in entry:
            count = _whole(entry["member_count"], 0, 2**63 - 1, "member count")
        if entry["centre"] is not None:
            vector = decode_vector(entry["centre"], dimensions, unit=count == 1)
            if count == 0 or (count is not None and math.hypot(*vector) > 1 + UNIT_TOLERANCE):
                raise _fail("member count")
        checked.append(dict(entry))
    if len({str(entry["id"]) for entry in checked}) != len(checked):
        raise _fail("theme ids")
    return checked


def _rules(value: object, themes: set[str]) -> list[JsonObject]:
    if not isinstance(value, list) or len(value) > MAX_RULES:
        raise _fail("rules")
    checked: list[JsonObject] = []
    named = 0
    for entry in value:
        if not isinstance(entry, dict):
            raise _fail("a rule")
        kind = entry.get("kind")
        if not isinstance(kind, str) or kind not in _RULE_KEYS or set(entry) != _RULE_KEYS[kind]:
            raise _fail("a rule")
        rule_id = entry["id"]
        if not isinstance(rule_id, str) or _RULE_ID.fullmatch(rule_id) is None:
            raise _fail("a rule id")
        if kind == "cannot_link":
            groups = entry["groups"]
            if not isinstance(groups, list) or not 2 <= len(groups) <= MAX_RULE_ITEMS:
                raise _fail("a rule")
            for group in groups:
                named += len(_ids(group, "a rule's items", MAX_RULE_ITEMS))
        else:
            items = _ids(entry["items"], "a rule's items", MAX_RULE_ITEMS)
            if kind == "must_link" and len(items) < 2:
                raise _fail("a rule")
            named += len(items)
        if kind == "items_in_theme" and (
            not isinstance(entry["theme"], str) or entry["theme"] not in themes
        ):
            raise _fail("a rule's theme")
        if named > MAX_RULE_ITEMS:
            raise _fail("rules")
        checked.append(dict(entry))
    if len({str(entry["id"]) for entry in checked}) != len(checked):
        raise _fail("rule ids")
    return checked


def _assignments(value: object, segments: set[str], themes: set[str]) -> list[list[str]]:
    if not isinstance(value, list) or len(value) > MAX_ASSIGNMENTS:
        raise _fail("assignments")
    checked: list[list[str]] = []
    for pair in value:
        if not isinstance(pair, list) or len(pair) != 2:
            raise _fail("an assignment")
        item = _ids([pair[0]], "an assignment", 1)[0]
        theme = _ids([pair[1]], "an assignment", 1)[0]
        # An assigned item is kept as it is; one the run is asked to place has no theme yet.
        if item in segments or theme not in themes:
            raise _fail("an assignment")
        checked.append([item, theme])
    if len({pair[0] for pair in checked}) != len(checked):
        raise _fail("assignments")
    return checked


def validate(payload: JsonObject) -> JsonObject:
    """The normalised input, or GroupingInputError for anything past the contract or bounds."""
    if set(payload) != _KEYS:
        raise _fail("keys")
    mode, engine = payload["mode"], payload["engine"]
    if mode not in MODES or engine not in ENGINES:
        raise _fail("mode or engine")
    bound = payload["bound"]
    if isinstance(bound, bool) or not isinstance(bound, int | float):
        raise _fail("bound")
    # The comparison is false for NaN and the infinities too.
    if not 0.0 < bound < 2.0:
        raise _fail("bound")
    dimensions = _whole(payload["dimensions"], 1, MAX_DIMENSIONS, "dimensions")
    segments = _segments(payload["segments"], dimensions, str(mode))
    themes = _themes(payload["themes"], dimensions)
    theme_ids = {str(entry["id"]) for entry in themes}
    segment_ids = {str(entry["id"]) for entry in segments}
    assignments = _assignments(payload["assignments"], segment_ids, theme_ids)
    counts = Counter(pair[1] for pair in assignments)
    for entry in themes:
        if "member_count" in entry and counts[str(entry["id"])] > int(str(entry["member_count"])):
            raise _fail("member count")
    return {
        "mode": mode,
        "engine": engine,
        "bound": float(bound),
        "min_group_size": _whole(
            payload["min_group_size"], 1, MAX_MIN_GROUP_SIZE, "minimum group size"
        ),
        "groups": _whole(payload["groups"], 1, MAX_GROUPS, "groups"),
        "dimensions": dimensions,
        "segments": segments,
        "themes": themes,
        "assignments": assignments,
        "rules": _rules(payload["rules"], theme_ids),
    }
