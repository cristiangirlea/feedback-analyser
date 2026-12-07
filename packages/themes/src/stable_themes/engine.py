"""The interface between the stable layer and a grouping engine."""

from dataclasses import dataclass
from typing import Protocol

from ._numeric import Matrix


@dataclass(frozen=True)
class MustLinkConstraint:
    """Items the engine must keep in one group. `rule_ids` names the rules behind it."""

    rule_ids: tuple[str, ...]
    items: tuple[str, ...]


@dataclass(frozen=True)
class CannotLinkConstraint:
    """Sets of items that must stay apart: no group may hold items of two of the sets.

    One constraint per rule, with two or more sets. It is never spelt out as pairs.
    """

    rule_id: str
    groups: tuple[tuple[str, ...], ...]


@dataclass(frozen=True, eq=False)
class EngineRequest:
    """What an engine is given. Ids are sorted; row n of `vectors` belongs to `ids[n]`."""

    ids: tuple[str, ...]
    vectors: Matrix
    groups: int | None
    bound: float
    must_link: tuple[MustLinkConstraint, ...] = ()
    cannot_link: tuple[CannotLinkConstraint, ...] = ()


@dataclass(frozen=True)
class EngineResult:
    """Groups of ids, and the ids the engine put in no group. Every id appears once."""

    groups: tuple[tuple[str, ...], ...]
    left_out: tuple[str, ...] = ()


class Engine(Protocol):
    """Turns unassigned items into groups. It never sees or returns a theme id."""

    def group(self, request: EngineRequest) -> EngineResult: ...
