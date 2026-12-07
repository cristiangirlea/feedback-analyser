"""Groups vectors into themes that keep their identity from run to run."""

from importlib.metadata import version

from .edits import (
    add_rule,
    merge_themes,
    move_items,
    remove_rule,
    set_theme_state,
    split_theme,
)
from .engine import (
    CannotLinkConstraint,
    Engine,
    EngineRequest,
    EngineResult,
    MustLinkConstraint,
)
from .errors import (
    EngineResultError,
    InputError,
    MissingExtraError,
    RuleConflictError,
    SearchBudgetError,
    StateFormatError,
    ThemesError,
)
from .items import Items
from .keywords import Keyword, class_keywords, theme_keywords, tokenise
from .layer import (
    MERGE_SUGGESTION_CAP,
    MergeSuggestion,
    RunResult,
    Settings,
    SplitSuggestion,
    regroup,
    run,
)
from .own import BoundEngine
from .plain import KMeansEngine
from .rules import CannotLink, ItemsInTheme, MustLink, Rule, ThemesAreOne
from .standard import BertopicEngine
from .state import FORMAT_VERSION, State, Theme, ThemeState, VectorSum

__version__ = version("stable-themes")

__all__ = [
    "FORMAT_VERSION",
    "MERGE_SUGGESTION_CAP",
    "BertopicEngine",
    "BoundEngine",
    "CannotLink",
    "CannotLinkConstraint",
    "Engine",
    "EngineRequest",
    "EngineResult",
    "EngineResultError",
    "InputError",
    "Items",
    "ItemsInTheme",
    "KMeansEngine",
    "Keyword",
    "MergeSuggestion",
    "MissingExtraError",
    "MustLink",
    "MustLinkConstraint",
    "Rule",
    "RuleConflictError",
    "RunResult",
    "SearchBudgetError",
    "Settings",
    "SplitSuggestion",
    "State",
    "StateFormatError",
    "Theme",
    "ThemeState",
    "ThemesAreOne",
    "ThemesError",
    "VectorSum",
    "__version__",
    "add_rule",
    "class_keywords",
    "merge_themes",
    "move_items",
    "regroup",
    "remove_rule",
    "run",
    "set_theme_state",
    "split_theme",
    "theme_keywords",
    "tokenise",
]
