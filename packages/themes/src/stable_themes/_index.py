"""Checks a rule set against a state and answers what the rules say about an item."""

from collections.abc import Mapping, Sequence

from .errors import RuleConflictError, StateFormatError
from .rules import CannotLink, ItemsInTheme, MustLink, Rule, ThemesAreOne
from .state import Theme, resolve_theme

# What fixes a block to a theme: the theme, the pin rule if a rule did it, and an example item.
_Anchor = tuple[str, str | None, str]


class RuleIndex:
    """Built once per call; building it raises RuleConflictError when a rule cannot be kept.

    Rules are read in order of id within each kind, so the rule an error names does not
    depend on the order the rules were stored in. The work is linear in the number of
    items the rules name: nothing is expanded into pairs.
    """

    def __init__(
        self,
        rules: Sequence[Rule],
        themes: Mapping[str, Theme],
        assignments: Mapping[str, str],
    ) -> None:
        self._themes = themes
        self._assignments = assignments
        self._parent: dict[str, str] = {}
        self._size: dict[str, int] = {}
        self._anchors: dict[str, _Anchor] = {}
        self._pins: dict[str, tuple[str, str]] = {}
        self._links: list[tuple[str, str]] = []
        self._block: dict[str, str] = {}
        self._linked_by: dict[str, list[str]] = {}
        self.cannot: list[CannotLink] = []
        self.sides: dict[str, list[tuple[int, int]]] = {}
        ordered = sorted(rules, key=lambda rule: rule.id)
        for rule in ordered:
            if isinstance(rule, ThemesAreOne):
                self._check_merge(rule)
        for rule in ordered:
            if isinstance(rule, ItemsInTheme):
                self._add_pin(rule)
        for rule in ordered:
            # The items of a merge stay together exactly as the items of a must-link do.
            if isinstance(rule, MustLink | ThemesAreOne) and len(rule.items) > 1:
                self._add_link(rule.id, rule.items)
        self._name_blocks()
        for rule in ordered:
            if isinstance(rule, CannotLink):
                self._add_cannot(rule)

    def root(self, item: str) -> str:
        """The name of the block of linked items that holds this item: its smallest id."""
        return self._block.get(item, item)

    def anchor(self, item: str) -> str | None:
        """The theme the rules fix this item to, or None when they leave it free."""
        found = self._anchor(item)
        return None if found is None else found[0]

    def has_links(self, item: str) -> bool:
        """Whether a rule ties this item to another. Costs nothing per rule, unlike linked_by."""
        return item in self._block

    def linked_by(self, item: str) -> tuple[str, ...]:
        """The ids of the rules that tie this item's block together, sorted."""
        return tuple(self._linked_by.get(self.root(item), ()))

    def anchor_rules(self, item: str) -> tuple[str, ...]:
        """The rules behind this item's anchor: the pin if there is one, else its links."""
        found = self._anchor(item)
        if found is not None and found[1] is not None:
            return (found[1],)
        return self.linked_by(item)

    def _theme(self, rule_id: str, theme_id: str) -> str:
        try:
            return resolve_theme(self._themes, theme_id)
        except StateFormatError as err:
            raise RuleConflictError(rule_id, str(err)) from err

    def _own_anchor(self, item: str) -> _Anchor | None:
        if item in self._pins:
            theme, rule_id = self._pins[item]
            return theme, rule_id, item
        if item in self._assignments:
            return resolve_theme(self._themes, self._assignments[item]), None, item
        return None

    def _anchor(self, item: str) -> _Anchor | None:
        if item in self._block:
            return self._anchors.get(self._block[item])
        return self._own_anchor(item)

    def _check_merge(self, rule: ThemesAreOne) -> None:
        if self._theme(rule.id, rule.into) != self._theme(rule.id, rule.merged):
            reason = f"themes {rule.into!r} and {rule.merged!r} are not one in this state"
            raise RuleConflictError(rule.id, reason)

    def _add_pin(self, rule: ItemsInTheme) -> None:
        target = self._theme(rule.id, rule.theme)
        for item in rule.items:
            earlier = self._pins.get(item)
            if earlier is not None and earlier[0] != target:
                reason = f"item {item!r} is already fixed to theme {earlier[0]!r}"
                raise RuleConflictError(rule.id, reason, [earlier[1]])
            if item in self._assignments:
                current = resolve_theme(self._themes, self._assignments[item])
                if current != target:
                    reason = f"item {item!r} is assigned to theme {current!r}, not {target!r}"
                    raise RuleConflictError(rule.id, reason)
            self._pins[item] = (target, rule.id)

    def _find(self, item: str) -> str:
        top = item
        while self._parent[top] != top:
            top = self._parent[top]
        # Path compression: everything on the way now points at the top.
        while self._parent[item] != top:
            self._parent[item], item = top, self._parent[item]
        return top

    def _enter(self, item: str) -> None:
        if item in self._parent:
            return
        self._parent[item] = item
        self._size[item] = 1
        own = self._own_anchor(item)
        if own is not None:
            self._anchors[item] = own

    def _add_link(self, rule_id: str, items: tuple[str, ...]) -> None:
        for item in items:
            self._enter(item)
        top = self._find(items[0])
        for item in items[1:]:
            top = self._union(top, self._find(item), rule_id)
        self._links.append((rule_id, items[0]))

    def _union(self, left: str, right: str, rule_id: str) -> str:
        if left == right:
            return left
        one = self._anchors.get(left)
        other = self._anchors.get(right)
        if one is not None and other is not None and one[0] != other[0]:
            reason = (
                f"item {one[2]!r} belongs to theme {one[0]!r} "
                f"and item {other[2]!r} to theme {other[0]!r}"
            )
            # Only on this error path: the earlier rules that built the two blocks.
            blockers = {rid for rid, first in self._links if self._find(first) in (left, right)}
            blockers |= {pin for pin in (one[1], other[1]) if pin is not None}
            raise RuleConflictError(rule_id, reason, blockers)
        # Union by size keeps the trees shallow whatever order the ids come in.
        keep, drop = (left, right) if self._size[left] >= self._size[right] else (right, left)
        self._parent[drop] = keep
        self._size[keep] += self._size.pop(drop)
        anchor = one if one is not None else other
        self._anchors.pop(drop, None)
        if anchor is not None:
            self._anchors[keep] = anchor
        return keep

    def _name_blocks(self) -> None:
        """Once, at the end: each block is named after its smallest id."""
        smallest: dict[str, str] = {}
        for item in self._parent:
            top = self._find(item)
            if top not in smallest or item < smallest[top]:
                smallest[top] = item
        self._block = {item: smallest[self._find(item)] for item in self._parent}
        self._anchors = {smallest[top]: anchor for top, anchor in self._anchors.items()}
        for rule_id, first in self._links:
            self._linked_by.setdefault(self._block[first], []).append(rule_id)
        for names in self._linked_by.values():
            names.sort()

    def _add_cannot(self, rule: CannotLink) -> None:
        number = len(self.cannot)
        self.cannot.append(rule)
        # One pass over the items: where each block and each theme was first seen.
        blocks: dict[str, tuple[int, str]] = {}
        themes: dict[str, tuple[int, str, str | None]] = {}
        for side, group in enumerate(rule.groups):
            for item in group:
                self.sides.setdefault(item, []).append((number, side))
                block = self.root(item)
                seen = blocks.setdefault(block, (side, item))
                if seen[0] != side:
                    reason = f"items {seen[1]!r} and {item!r} must be together"
                    raise RuleConflictError(rule.id, reason, self._linked_by.get(block, ()))
                found = self._anchor(item)
                if found is None:
                    continue
                held = themes.setdefault(found[0], (side, item, found[1]))
                if held[0] != side:
                    reason = f"items {held[1]!r} and {item!r} are both in theme {found[0]!r}"
                    pins = [pin for pin in (held[2], found[1]) if pin is not None]
                    raise RuleConflictError(rule.id, reason, pins)
