"""Small synthetic vectors for the tests: tight clusters on the unit sphere, seeded."""

import numpy as np
from numpy.typing import NDArray

from stable_themes import Items, Settings

DIMENSIONS = 16
SETTINGS = Settings(bound=0.15)


def direction(*weights: tuple[int, float]) -> NDArray[np.float64]:
    """A unit vector with the given weights on the given axes."""
    vector = np.zeros(DIMENSIONS)
    for axis, weight in weights:
        vector[axis] = weight
    return np.asarray(vector / np.linalg.norm(vector), dtype=np.float64)


def cluster(
    prefix: str, centre: NDArray[np.float64], count: int, seed: int, spread: float = 0.01
) -> tuple[list[str], NDArray[np.float64]]:
    """`count` points around `centre`, with ids `<prefix>-000` onwards."""
    generator = np.random.default_rng(seed)
    points = centre + spread * generator.standard_normal((count, DIMENSIONS))
    points /= np.linalg.norm(points, axis=1, keepdims=True)
    return [f"{prefix}-{number:03d}" for number in range(count)], points


def gather(*clusters: tuple[list[str], NDArray[np.float64]]) -> Items:
    ids = [item for names, _ in clusters for item in names]
    return Items(ids, np.vstack([points for _, points in clusters]))


def pick(items: Items, ids: list[str]) -> Items:
    return Items(ids, items.rows(ids))


# Axis-aligned centres are far apart; NEAR lies within the bound of AXIS[0].
AXIS = [direction((axis, 1.0)) for axis in range(DIMENSIONS)]
NEAR = direction((0, 1.0), (1, 0.5))


def join(*parts: Items) -> Items:
    ids = [item for part in parts for item in part.ids]
    return Items(ids, np.vstack([part.vectors for part in parts]))


def spot(name: str, centre: NDArray[np.float64]) -> Items:
    """One item exactly at `centre`."""
    return Items([name], centre[None, :])
