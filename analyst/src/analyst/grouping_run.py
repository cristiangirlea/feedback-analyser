"""The worker side of `themes.group`: one run of the themes package's stable layer.

Only a worker imports this module, so the service process never loads numpy or the package.
"""

from __future__ import annotations

from collections.abc import Callable

import numpy as np
from stable_themes import (
    BertopicEngine,
    BoundEngine,
    CannotLink,
    Engine,
    EngineRequest,
    EngineResult,
    Items,
    ItemsInTheme,
    KMeansEngine,
    MissingExtraError,
    MustLink,
    Rule,
    RuleConflictError,
    SearchBudgetError,
    Settings,
    State,
    Theme,
    ThemeState,
    theme_keywords,
)
from stable_themes import run as layer_run

from analyst.grouping import KEYWORDS, GroupingInputError, JsonObject, decode_vector, validate

# Stands in for the members of a theme that the request does not name; segment ids are digits.
STAND_IN = "~member~"


class AssignOnly:
    """Groups nothing: the layer alone places items in existing themes."""

    def group(self, request: EngineRequest) -> EngineResult:
        return EngineResult((), request.ids)


def make_engine(name: str) -> Engine:
    """The package's engine the request names; the standard one raises without its extra."""
    factories: dict[str, Callable[[], Engine]] = {
        "plain": KMeansEngine,
        "standard": BertopicEngine,
        "own": BoundEngine,
    }
    return factories[name]()


def _list(value: object) -> list[object]:
    if not isinstance(value, list):
        raise GroupingInputError("a list")
    return value


def _strings(value: object) -> tuple[str, ...]:
    return tuple(str(item) for item in _list(value))


def _entries(value: object) -> list[JsonObject]:
    return [entry for entry in _list(value) if isinstance(entry, dict)]


def _rule(entry: JsonObject) -> Rule:
    rule_id = str(entry["id"])
    if entry["kind"] == "must_link":
        return MustLink(rule_id, _strings(entry["items"]))
    if entry["kind"] == "cannot_link":
        return CannotLink(rule_id, tuple(_strings(group) for group in _list(entry["groups"])))
    return ItemsInTheme(rule_id, str(entry["theme"]), _strings(entry["items"]))


def _theme(entry: JsonObject, known: list[str], dimensions: int) -> tuple[Theme, list[str]]:
    """A theme of the state, and the member ids it is given.

    The layer reads a theme's sum only for its direction, so the unit centre stands for the
    members the request does not name: one stand-in member when none is named. A theme with no
    centre has a sum of zero, which one member cannot make, so a lone member gets a stand-in.
    """
    label = str(entry["id"])
    members = list(known)
    centre = entry["centre"]
    total = np.zeros(dimensions, dtype=np.float64)
    if centre is not None:
        unit = np.asarray(decode_vector(centre, dimensions), dtype=np.float64)
        members = members or [f"{STAND_IN}{label}"]
        total = unit / np.linalg.norm(unit) * len(members)
    elif len(members) == 1:
        members.append(f"{STAND_IN}{label}")
    state = ThemeState(str(entry["status"]))
    return Theme(label, state, tuple(total.tolist()), len(members)), members


def run(payload: JsonObject) -> JsonObject:
    """Run a request; it is validated again here, as every task's input is."""
    checked = validate(payload)
    dimensions = int(str(checked["dimensions"]))
    segments = _entries(checked["segments"])
    known: dict[str, list[str]] = {}
    for pair in _list(checked["assignments"]):
        item, theme_id = _strings(pair)
        known.setdefault(theme_id, []).append(item)
    themes: list[Theme] = []
    assignments: dict[str, str] = {}
    for entry in _entries(checked["themes"]):
        made, members = _theme(entry, known.get(str(entry["id"]), []), dimensions)
        themes.append(made)
        assignments.update(dict.fromkeys(members, made.id))
    ids = [str(entry["id"]) for entry in segments]
    vectors = np.asarray(
        [decode_vector(entry["vector"], dimensions) for entry in segments], dtype=np.float32
    )
    try:
        rules = tuple(_rule(entry) for entry in _entries(checked["rules"]))
        state = State(tuple(themes), assignments, rules)
        assign = checked["mode"] == "assign"
        engine = AssignOnly() if assign else make_engine(str(checked["engine"]))
        settings = Settings(
            bound=float(str(checked["bound"])), min_group_size=int(str(checked["min_group_size"]))
        )
        result = layer_run(
            state, Items(ids, vectors), engine, settings, groups=int(str(checked["groups"]))
        )
    except RuleConflictError as error:
        return {
            "outcome": "rule_conflict",
            "rule": error.rule_id,
            "conflicts_with": list(error.conflicts_with),
        }
    except SearchBudgetError as error:
        return {"outcome": "search_budget", "rule": error.rule_id}
    except MissingExtraError as error:
        return {"outcome": "engine_unavailable", "extra": error.extra}
    created = set(result.new_themes)
    new_members: dict[str, list[str]] = {}
    for item, theme_id in result.assigned:
        if theme_id in created:
            new_members.setdefault(theme_id, []).append(item)
    keywords = theme_keywords(
        {item: label for label, items in new_members.items() for item in items},
        {str(entry["id"]): str(entry.get("text", "")) for entry in segments},
        top=KEYWORDS,
    )
    by_id = {made.id: made for made in result.state.themes}
    return {
        "outcome": "grouped",
        "assigned": [[item, label] for item, label in result.assigned if label not in created],
        "unassigned": list(result.unassigned),
        "new_themes": [
            {
                "id": label,
                "members": new_members[label],
                "centre": list(by_id[label].centre),
                "keywords": [
                    {"term": keyword.term, "weight": keyword.weight}
                    for keyword in keywords.get(label, ())
                ],
            }
            for label in sorted(created)
        ],
        "merge_suggestions": [
            {"themes": list(suggestion.themes), "distance": suggestion.distance}
            for suggestion in result.merge_suggestions
        ],
        "split_suggestions": [
            {"theme": suggestion.theme, "parts": [list(part) for part in suggestion.parts]}
            for suggestion in result.split_suggestions
        ],
    }
