"""What a task kind hands to the runner."""

from __future__ import annotations

from collections.abc import Callable
from dataclasses import dataclass
from typing import Any

import numpy as np
from numpy.typing import NDArray

from .files import Records


@dataclass(frozen=True)
class Block:
    """Figures computed together over one set of items, for any resample of those items."""

    names: tuple[str, ...]
    n: int
    compute: Callable[[NDArray[np.int64]], NDArray[np.float64]]


@dataclass(frozen=True)
class Scored:
    blocks: tuple[Block, ...]
    # Maps a measure of the design to the figures it produces.
    figures: dict[str, tuple[str, ...]]
    counts: dict[str, Any]
    items: list[dict[str, Any]]


@dataclass(frozen=True)
class TaskKind:
    """One kind of experiment; a new kind is one more entry in the registry."""

    measures: tuple[str, ...]
    required_options: tuple[str, ...]
    optional_options: tuple[str, ...]
    reference_fields: tuple[str, ...]
    prediction_fields: tuple[str, ...]
    options: Callable[[dict[str, Any], str], dict[str, Any]]
    score: Callable[[dict[str, Any], Records, Records], Scored]
