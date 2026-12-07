"""The engines side by side on synthetic mixtures, as a table of figures.

Run as a script: `python tests/compare_engines.py`. The standard engine is included when
its extra is installed. The plain engine is told the true number of clusters.
"""

import sys
import time
from contextlib import suppress

import numpy as np
from numpy.typing import NDArray

from measure_engine import BOUND, mixture, noise_grouped, recovered
from stable_themes import (
    BertopicEngine,
    BoundEngine,
    Engine,
    EngineRequest,
    EngineResult,
    KMeansEngine,
    MissingExtraError,
)

# Items, dimensions and clusters of each mixture; a fifth of the items is noise.
CASES = ((3000, 384, 30), (3000, 24, 30))


def outside(request: EngineRequest, result: EngineResult) -> int:
    """How many grouped items lie outside the bound of the centre of their group."""
    row = {item: n for n, item in enumerate(request.ids)}
    vectors: NDArray[np.float64] = np.asarray(request.vectors, dtype=np.float64)
    count = 0
    for group in result.groups:
        members = vectors[[row[item] for item in group]]
        centre = members.sum(axis=0)
        distances = 1.0 - members @ (centre / np.linalg.norm(centre))
        count += int((distances > request.bound + 1e-9).sum())
    return count


def engines() -> list[tuple[str, Engine]]:
    found: list[tuple[str, Engine]] = [("plain", KMeansEngine()), ("own", BoundEngine())]
    with suppress(MissingExtraError):
        found.insert(1, ("standard", BertopicEngine()))
    return found


def main() -> int:
    lines = [
        "| Dimensions | Engine | Groups | Clustered items recovered | Noise items grouped "
        "| Items outside the bound | Seconds |",
        "| --- | --- | --- | --- | --- | --- | --- |",
    ]
    for items, dimensions, clusters in CASES:
        ids, narrow, truth = mixture(items, dimensions, clusters)
        vectors = np.asarray(narrow, dtype=np.float64)
        for name, engine in engines():
            request = EngineRequest(ids, vectors, clusters, BOUND)
            started = time.perf_counter()
            result = engine.group(request)
            seconds = time.perf_counter() - started
            lines.append(
                f"| {dimensions} | {name} | {len(result.groups)} "
                f"| {recovered(ids, truth, result):.3f} | {noise_grouped(ids, truth, result)} "
                f"| {outside(request, result)} | {seconds:.1f} |"
            )
    sys.stdout.write("\n".join(lines) + "\n")
    return 0


if __name__ == "__main__":
    sys.exit(main())
