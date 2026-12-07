"""The typed errors the package raises."""

from collections.abc import Iterable


class ThemesError(Exception):
    """Base class of every error the package raises on purpose."""


class InputError(ThemesError, ValueError):
    """The caller passed something the package cannot work with."""


class StateFormatError(ThemesError, ValueError):
    """A stored state is malformed, inconsistent or of an unknown format version."""


class EngineResultError(ThemesError):
    """An engine returned something that is not a grouping of the items it was given."""


class RuleConflictError(ThemesError):
    """A rule cannot be kept. `rule_id` names it; `conflicts_with` names the rules in its way."""

    def __init__(self, rule_id: str, reason: str, conflicts_with: Iterable[str] = ()) -> None:
        self.rule_id = rule_id
        self.reason = reason
        self.conflicts_with = tuple(sorted(set(conflicts_with) - {rule_id}))
        message = f"rule {rule_id!r} cannot be kept: {reason}"
        if self.conflicts_with:
            others = ", ".join(repr(other) for other in self.conflicts_with)
            message = f"{message} (conflicts with {others})"
        super().__init__(message)


class SearchBudgetError(ThemesError):
    """No grouping was found within the search budget. This does not say none exists.

    `rule_id` names the rule the search stopped on; `budget` is the number of steps allowed.
    """

    def __init__(self, rule_id: str, budget: int) -> None:
        self.rule_id = rule_id
        self.budget = budget
        super().__init__(
            f"no grouping was found within the search budget of {budget} steps; "
            f"the search stopped on rule {rule_id!r}"
        )


class MissingExtraError(ThemesError, ImportError):
    """An engine needs an optional extra that is not installed. `extra` names it."""

    def __init__(self, extra: str) -> None:
        self.extra = extra
        super().__init__(
            f"this engine needs the {extra!r} extra: pip install 'stable-themes[{extra}]'"
        )
