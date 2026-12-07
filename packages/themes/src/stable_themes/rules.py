"""A person's edits, stored as rules that every later run obeys."""

from collections.abc import Iterable, Mapping
from dataclasses import dataclass

from ._checks import name
from .errors import InputError, RuleConflictError, StateFormatError


def _names(rule_id: str, values: Iterable[str], what: str) -> tuple[str, ...]:
    cleaned = tuple(values)
    for value in cleaned:
        name(value, f"rule {rule_id!r}: each of its {what}")
    if len(set(cleaned)) != len(cleaned):
        raise InputError(f"rule {rule_id!r}: {what} must not repeat")
    return tuple(sorted(cleaned))


@dataclass(frozen=True)
class MustLink:
    """These items belong together: they always share one theme."""

    id: str
    items: tuple[str, ...]

    def __post_init__(self) -> None:
        name(self.id, "a rule id")
        object.__setattr__(self, "items", _names(self.id, self.items, "items"))
        if len(self.items) < 2:
            raise InputError(f"rule {self.id!r}: a must-link needs at least two items")


@dataclass(frozen=True)
class CannotLink:
    """These items do not belong with those: no two groups ever share a theme."""

    id: str
    groups: tuple[tuple[str, ...], ...]

    def __post_init__(self) -> None:
        name(self.id, "a rule id")
        groups = tuple(sorted(_names(self.id, group, "items") for group in self.groups))
        object.__setattr__(self, "groups", groups)
        if len(groups) < 2 or any(not group for group in groups):
            raise InputError(f"rule {self.id!r}: a cannot-link needs two or more non-empty groups")
        seen: set[str] = set()
        for group in groups:
            for item in group:
                if item in seen:
                    reason = f"item {item!r} is on more than one side"
                    raise RuleConflictError(self.id, reason)
                seen.add(item)


@dataclass(frozen=True)
class ThemesAreOne:
    """These two themes are one: `merged` was merged into `into`.

    `items` are the items the two themes held when they were merged. They stay together
    like the items of a must-link.
    """

    id: str
    into: str
    merged: str
    items: tuple[str, ...] = ()

    def __post_init__(self) -> None:
        name(self.id, "a rule id")
        _names(self.id, (self.into,), "themes")
        _names(self.id, (self.merged,), "themes")
        if self.into == self.merged:
            raise InputError(f"rule {self.id!r}: a theme cannot be merged into itself")
        object.__setattr__(self, "items", _names(self.id, self.items, "items"))


@dataclass(frozen=True)
class ItemsInTheme:
    """These items belong to that theme."""

    id: str
    theme: str
    items: tuple[str, ...]

    def __post_init__(self) -> None:
        name(self.id, "a rule id")
        _names(self.id, (self.theme,), "themes")
        object.__setattr__(self, "items", _names(self.id, self.items, "items"))
        if not self.items:
            raise InputError(f"rule {self.id!r}: at least one item is needed")


Rule = MustLink | CannotLink | ThemesAreOne | ItemsInTheme

_KEYS = {
    "must_link": {"id", "items", "kind"},
    "cannot_link": {"groups", "id", "kind"},
    "themes_are_one": {"id", "into", "items", "kind", "merged"},
    "items_in_theme": {"id", "items", "kind", "theme"},
}


def rule_to_json(rule: Rule) -> dict[str, object]:
    match rule:
        case MustLink():
            return {"id": rule.id, "items": list(rule.items), "kind": "must_link"}
        case CannotLink():
            groups = [list(group) for group in rule.groups]
            return {"groups": groups, "id": rule.id, "kind": "cannot_link"}
        case ThemesAreOne():
            return {
                "id": rule.id,
                "into": rule.into,
                "items": list(rule.items),
                "kind": "themes_are_one",
                "merged": rule.merged,
            }
        case ItemsInTheme():
            return {
                "id": rule.id,
                "items": list(rule.items),
                "kind": "items_in_theme",
                "theme": rule.theme,
            }


def _strings(value: object) -> tuple[str, ...]:
    if not isinstance(value, list) or not all(isinstance(entry, str) for entry in value):
        raise StateFormatError("a rule holds something that is not a list of strings")
    return tuple(value)


def _string(data: Mapping[str, object], key: str) -> str:
    value = data.get(key)
    if not isinstance(value, str):
        raise StateFormatError(f"a rule has no text field {key!r}")
    return value


def rule_from_json(data: object) -> Rule:
    if not isinstance(data, dict):
        raise StateFormatError("a rule is not an object")
    kind = data.get("kind")
    if not isinstance(kind, str) or kind not in _KEYS:
        raise StateFormatError(f"unknown rule kind {kind!r}")
    if set(data) != _KEYS[kind]:
        raise StateFormatError(f"a {kind} rule must have exactly the keys {sorted(_KEYS[kind])}")
    try:
        if kind == "must_link":
            return MustLink(_string(data, "id"), _strings(data["items"]))
        if kind == "cannot_link":
            groups = data["groups"]
            if not isinstance(groups, list):
                raise StateFormatError("a cannot-link rule has no list of groups")
            return CannotLink(_string(data, "id"), tuple(_strings(group) for group in groups))
        if kind == "themes_are_one":
            return ThemesAreOne(
                _string(data, "id"),
                _string(data, "into"),
                _string(data, "merged"),
                _strings(data["items"]),
            )
        return ItemsInTheme(_string(data, "id"), _string(data, "theme"), _strings(data["items"]))
    except (InputError, RuleConflictError) as err:
        raise StateFormatError(str(err)) from err
