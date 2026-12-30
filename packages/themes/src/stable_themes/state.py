"""The state a caller stores between runs: themes, assignments, rules and a format version."""

import hashlib
import json
import math
from collections import Counter
from collections.abc import Collection, Iterable, Iterator, Mapping, Sequence
from dataclasses import dataclass, field
from enum import StrEnum
from typing import Any, overload

import numpy as np
from numpy.typing import NDArray

from ._checks import name, real, whole
from .errors import InputError, StateFormatError
from .rules import ItemsInTheme, Rule, ThemesAreOne, rule_from_json, rule_to_json

FORMAT_VERSION = 1
# A sum of n unit vectors is at most n long; rounding may add this much per member.
CENTRE_TOLERANCE = 1e-9

_STATE_KEYS = {"assignments", "format_version", "rules", "themes"}
_THEME_KEYS = {"id", "member_count", "merged_into", "state", "vector_sum"}


class ThemeState(StrEnum):
    PROPOSED = "proposed"
    ACTIVE = "active"
    MERGED = "merged"
    ARCHIVED = "archived"


def possible_sum(vector_sum: Iterable[float], member_count: int) -> bool:
    """Whether a vector can be the sum of this many unit vectors.

    None: exactly zero. One: of length one. More: at most that many long.
    """
    components = tuple(vector_sum)
    # hypot scales its arguments, so tiny and huge components are safe.
    length = math.hypot(*components)
    if not math.isfinite(length):
        return False
    if member_count == 0:
        return not any(components)
    if member_count == 1:
        return abs(length - 1.0) <= CENTRE_TOLERANCE
    return length <= member_count * (1.0 + CENTRE_TOLERANCE) + CENTRE_TOLERANCE


class VectorSum(Sequence[float]):
    """A theme's vector sum: reads and compares like a tuple of floats, held as 64-bit floats.

    A tuple of floats takes four times the memory, which counts with many themes.
    """

    __slots__ = ("_values",)

    def __init__(self, values: NDArray[np.float64]) -> None:
        held = np.array(values, dtype=np.float64)
        held.setflags(write=False)
        self._values = held

    @property
    def array(self) -> NDArray[np.float64]:
        """The components as a read-only array, not a copy."""
        return self._values

    def __array__(self, dtype: Any = None, copy: bool | None = None) -> NDArray[Any]:
        if dtype is None or np.dtype(dtype) == np.float64:
            return self._values.copy() if copy else self._values
        return self._values.astype(dtype)

    def __len__(self) -> int:
        return int(self._values.size)

    @overload
    def __getitem__(self, index: int) -> float: ...
    @overload
    def __getitem__(self, index: slice) -> tuple[float, ...]: ...
    def __getitem__(self, index: int | slice) -> float | tuple[float, ...]:
        if isinstance(index, slice):
            return tuple(self._values[index].tolist())
        return float(self._values[index])

    def __iter__(self) -> Iterator[float]:
        return iter(self._values.tolist())

    def __eq__(self, other: object) -> bool:
        if isinstance(other, VectorSum):
            return bool(self._values.tolist() == other._values.tolist())
        if isinstance(other, tuple):
            return bool(tuple(self._values.tolist()) == other)
        return NotImplemented

    def __hash__(self) -> int:
        # Equal to a tuple of the same floats, so it hashes like one.
        return hash(tuple(self._values.tolist()))

    def __repr__(self) -> str:
        return repr(tuple(self._values.tolist()))


@dataclass(frozen=True)
class Theme:
    """One theme. `vector_sum` is the sum of its members' unit vectors.

    The sum and the count are what is stored, so members can join and leave without
    rounding a mean back and forth. `centre` is their quotient.
    """

    id: str
    state: ThemeState
    vector_sum: Sequence[float]
    member_count: int
    merged_into: str | None = None

    def __post_init__(self) -> None:
        name(self.id, "a theme id")
        if not isinstance(self.state, ThemeState):
            raise InputError(f"theme {self.id!r}: the state must be a ThemeState")
        held = self.vector_sum
        # A sum that is one already was checked when it was made, or is checked below.
        if not isinstance(held, VectorSum) or not bool(np.isfinite(held.array).all()):
            what = f"theme {self.id!r}: a component of the vector sum"
            held = VectorSum(np.asarray([real(v, what) for v in held], dtype=np.float64))
        object.__setattr__(self, "vector_sum", held)
        whole(self.member_count, f"theme {self.id!r}: the member count", minimum=0)
        if self.merged_into is not None:
            name(self.merged_into, f"theme {self.id!r}: merged_into")

    @property
    def centre(self) -> tuple[float, ...]:
        """The mean of the members' unit vectors; all zeros for a theme with no members."""
        if not self.member_count:
            return (0.0,) * len(self.vector_sum)
        return tuple(value / self.member_count for value in self.vector_sum)

    @property
    def is_open(self) -> bool:
        """Proposed or active: the states in which a theme may hold new items."""
        return self.state in (ThemeState.PROPOSED, ThemeState.ACTIVE)

    @property
    def takes_items(self) -> bool:
        """Whether a run may assign to it by distance: open, with members and a direction.

        Members that cancel leave a sum of zero, which points nowhere.
        """
        return self.is_open and self.member_count > 0 and any(self.vector_sum)


def canonical_json(value: object) -> str:
    # Sorted keys and fixed separators make the text a function of the value alone.
    return json.dumps(value, sort_keys=True, separators=(",", ":"), allow_nan=False)


def theme_id(members: Iterable[str], taken: Collection[str]) -> str:
    """An id derived from the sorted member ids; a taken id is hashed once more."""
    payload = canonical_json(sorted(members))
    candidate = "th_" + hashlib.sha256(payload.encode("utf-8")).hexdigest()[:24]
    while candidate in taken:
        again = (payload + candidate).encode("utf-8")
        candidate = "th_" + hashlib.sha256(again).hexdigest()[:24]
    return candidate


@dataclass(frozen=True)
class State:
    """A plain value: treat it as immutable. Themes and rules are kept sorted by id."""

    themes: tuple[Theme, ...] = ()
    assignments: Mapping[str, str] = field(default_factory=dict)
    rules: tuple[Rule, ...] = ()
    format_version: int = FORMAT_VERSION

    def __post_init__(self) -> None:
        for item, theme in self.assignments.items():
            name(item, "an item id")
            name(theme, f"the theme of item {item!r}")
        object.__setattr__(self, "themes", tuple(sorted(self.themes, key=lambda t: t.id)))
        object.__setattr__(self, "rules", tuple(sorted(self.rules, key=lambda r: r.id)))
        object.__setattr__(self, "assignments", dict(sorted(self.assignments.items())))

    def theme(self, theme_id: str) -> Theme:
        for theme in self.themes:
            if theme.id == theme_id:
                return theme
        raise InputError(f"theme {theme_id!r} is not in the state")

    def resolve(self, theme_id: str) -> str:
        """The theme an id stands for now, following merges."""
        return resolve_theme({theme.id: theme for theme in self.themes}, theme_id)

    def validate(self, *, partial: bool = False) -> None:
        """Raise StateFormatError unless the state is consistent with itself.

        Whatever passes here and is written by `to_json` is read back by `from_json`.
        """
        if type(self.format_version) is not int or self.format_version != FORMAT_VERSION:
            raise StateFormatError(f"unknown state format version {self.format_version!r}")
        themes = {theme.id: theme for theme in self.themes}
        if len(themes) != len(self.themes):
            raise StateFormatError("two themes share an id")
        if len({rule.id for rule in self.rules}) != len(self.rules):
            raise StateFormatError("two rules share an id")
        dimensions = {len(theme.vector_sum) for theme in self.themes}
        if len(dimensions) > 1 or 0 in dimensions:
            raise StateFormatError("theme vectors must share one dimension of at least one")
        counts = Counter(self.assignments.values())
        for label in counts:
            if label not in themes:
                raise StateFormatError(f"an item is assigned to unknown theme {label!r}")
        for theme in self.themes:
            if (theme.state is ThemeState.MERGED) != (theme.merged_into is not None):
                raise StateFormatError(f"theme {theme.id!r}: merged state and target disagree")
            resolve_theme(themes, theme.id)
            known = counts.get(theme.id, 0)
            if theme.member_count < known or (not partial and theme.member_count != known):
                raise StateFormatError(
                    f"theme {theme.id!r} says {theme.member_count} members, "
                    f"the assignments hold {counts.get(theme.id, 0)}"
                )
            if theme.state is ThemeState.MERGED and theme.member_count:
                raise StateFormatError(f"merged theme {theme.id!r} still has members")
            if not possible_sum(theme.vector_sum, theme.member_count):
                raise StateFormatError(
                    f"theme {theme.id!r}: its vector sum is not one that "
                    f"{theme.member_count} unit vectors can make"
                )
        for rule in self.rules:
            named: tuple[str, ...] = ()
            if isinstance(rule, ThemesAreOne):
                named = (rule.into, rule.merged)
            elif isinstance(rule, ItemsInTheme):
                named = (rule.theme,)
            for label in named:
                if label not in themes:
                    raise StateFormatError(f"rule {rule.id!r} names unknown theme {label!r}")

    def to_data(self) -> dict[str, object]:
        """The state as plain lists and dicts, ready for JSON."""
        return {
            "assignments": dict(self.assignments),
            "format_version": self.format_version,
            "rules": [rule_to_json(rule) for rule in self.rules],
            "themes": [
                {
                    "id": theme.id,
                    "member_count": theme.member_count,
                    "merged_into": theme.merged_into,
                    "state": theme.state.value,
                    "vector_sum": list(theme.vector_sum),
                }
                for theme in self.themes
            ],
        }

    def to_json(self) -> str:
        """Deterministic JSON: the same state always gives the same text."""
        return canonical_json(self.to_data())

    @classmethod
    def from_json(cls, text: str) -> "State":
        """Read a state strictly: unknown keys, repeated keys and wrong types are refused."""
        try:
            data = json.loads(text, object_pairs_hook=_no_repeats, parse_constant=_no_constant)
        except ValueError as err:
            raise StateFormatError(f"the state is not strict JSON: {err}") from err
        if not isinstance(data, dict) or set(data) != _STATE_KEYS:
            raise StateFormatError(f"the state must have exactly the keys {sorted(_STATE_KEYS)}")
        version = data["format_version"]
        if type(version) is not int or version != FORMAT_VERSION:
            raise StateFormatError(f"unknown state format version {version!r}")
        assignments, themes, rules = data["assignments"], data["themes"], data["rules"]
        if not isinstance(assignments, dict):
            raise StateFormatError("assignments must map item ids to theme ids")
        if not isinstance(themes, list) or not isinstance(rules, list):
            raise StateFormatError("themes and rules must be lists")
        try:
            state = cls(
                themes=tuple(_theme_from_json(entry) for entry in themes),
                assignments=assignments,
                rules=tuple(rule_from_json(entry) for entry in rules),
            )
        except InputError as err:
            raise StateFormatError(str(err)) from err
        state.validate()
        return state


def _no_repeats(pairs: list[tuple[str, object]]) -> dict[str, object]:
    found: dict[str, object] = {}
    for key, value in pairs:
        if key in found:
            raise ValueError(f"key {key!r} appears twice")
        found[key] = value
    return found


def _no_constant(text: str) -> float:
    raise ValueError(f"{text} is not a number a state may hold")


def _theme_from_json(data: object) -> Theme:
    if not isinstance(data, dict) or set(data) != _THEME_KEYS:
        raise StateFormatError(f"a theme must have exactly the keys {sorted(_THEME_KEYS)}")
    label = data["state"]
    if not isinstance(label, str) or label not in set(ThemeState):
        raise StateFormatError(f"unknown theme state {label!r}")
    vector_sum = data["vector_sum"]
    if not isinstance(vector_sum, list):
        raise StateFormatError("a theme's vector sum must be a list of numbers")
    return Theme(
        data["id"], ThemeState(label), tuple(vector_sum), data["member_count"], data["merged_into"]
    )


def resolve_theme(themes: Mapping[str, Theme], theme_id: str) -> str:
    seen: set[str] = set()
    current = theme_id
    while True:
        theme = themes.get(current)
        if theme is None:
            raise StateFormatError(f"theme {current!r} is not in the state")
        if theme.merged_into is None:
            return current
        if current in seen:
            raise StateFormatError(f"theme {theme_id!r} is merged into itself")
        seen.add(current)
        current = theme.merged_into
