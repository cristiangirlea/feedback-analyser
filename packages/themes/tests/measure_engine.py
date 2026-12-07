"""Memory and time of the package's own engine on synthetic vectors.

Run as a script inside a container with a memory limit, for example:

    docker run --rm --network none --memory 512m --memory-swap 512m IMAGE \
        python tests/measure_engine.py

It makes the vectors from a fixed seed as 32-bit floats, groups them through the stable
layer's `run`, and prints the peak resident memory of the whole process, input included,
and the wall time of the grouping. The cases:

    (no option)      a mixture of clusters of very different sizes and noise
    --clusters 0     noise alone: no two items form a group
    --pairs          many groups: every two items are one group of their own
    --engine-only    the engine called with a request, without the layer

`--max-rss-mib` and `--max-seconds` make it fail when a figure is above the value given.
"""

import argparse
import json
import os
import sys
import time
from pathlib import Path

import numpy as np
from numpy.typing import NDArray

from stable_themes import (
    BoundEngine,
    EngineRequest,
    EngineResult,
    Items,
    RunResult,
    Settings,
    State,
    run,
)

BOUND = 0.3
SEED = 20
# One item in five belongs to no cluster.
NOISE_SHARE = 0.2
# Clusters lie around a few shared directions, so some are much nearer than others.
CLUSTERS_PER_TOPIC = 10
ROWS_AT_ONCE = 4096
# The pairs are built on polynomials over this prime, read at this many points.
MODULUS = 61
POINTS = 6


def _unit(rows: NDArray[np.float32]) -> NDArray[np.float32]:
    return np.asarray(rows / np.linalg.norm(rows, axis=1, keepdims=True), dtype=np.float32)


def _around(
    generator: np.random.Generator, centre: NDArray[np.float32], distances: NDArray[np.float64]
) -> NDArray[np.float32]:
    """One unit vector per given cosine distance from the centre, in a random direction."""
    offsets = generator.standard_normal((distances.size, centre.size), dtype=np.float32)
    offsets -= np.outer(offsets @ centre, centre)
    scale = np.sqrt(1.0 / (1.0 - distances) ** 2 - 1.0) / np.linalg.norm(offsets, axis=1)
    return _unit(centre + scale[:, None].astype(np.float32) * offsets)


def names(items: int) -> tuple[str, ...]:
    return tuple(f"item-{number:07d}" for number in range(items))


def mixture(
    items: int, dimensions: int, clusters: int, seed: int = SEED
) -> tuple[tuple[str, ...], NDArray[np.float32], NDArray[np.int32]]:
    """Ids, unit vectors and, per item, its cluster or -1 for noise.

    Cluster sizes are log-normal, so a few are large and most are small. The members of a
    cluster lie between 0.2 and 0.9 of the bound from its centre. Half the noise is spread
    over the whole sphere and half lies loosely around the shared directions. Rows are in
    a shuffled order, so the ids say nothing about the clusters. With no clusters, every
    item is noise.
    """
    generator = np.random.default_rng(seed)
    noise = int(items * NOISE_SHARE) if clusters else items
    shares = generator.lognormal(0.0, 1.0, clusters)
    sizes = np.maximum(3, (shares / max(shares.sum(), 1.0) * (items - noise)).astype(np.int64))
    if clusters:
        spare = items - noise - int(sizes.sum())
        if spare + int(sizes.max()) < 3:
            raise ValueError("too many clusters for this many items")
        sizes[int(np.argmax(sizes))] += spare
    topics = _unit(
        generator.standard_normal((max(1, clusters // CLUSTERS_PER_TOPIC), dimensions)).astype(
            np.float32
        )
    )
    vectors = np.empty((items, dimensions), dtype=np.float32)
    truth = np.full(items, -1, dtype=np.int32)
    rows = generator.permutation(items)
    at = 0
    for cluster in range(clusters):
        # A centre at cosine distance 0.5 from its shared direction.
        centre = _around(generator, topics[cluster % len(topics)], np.asarray([0.5]))[0]
        for start in range(0, int(sizes[cluster]), ROWS_AT_ONCE):
            count = min(ROWS_AT_ONCE, int(sizes[cluster]) - start)
            distances = generator.uniform(0.2, 0.9, count) * BOUND
            mine = rows[at : at + count]
            vectors[mine] = _around(generator, centre, distances)
            truth[mine] = cluster
            at += count
    for start in range(at, items, ROWS_AT_ONCE):
        mine = rows[start : start + ROWS_AT_ONCE]
        spread = _unit(generator.standard_normal((mine.size, dimensions), dtype=np.float32))
        # Every other noise item is pulled towards a shared direction.
        loose = np.arange(mine.size) % 2 == 0
        for n in np.flatnonzero(loose):
            spread[n] = _around(generator, topics[int(n) % len(topics)], np.asarray([0.7]))[0]
        vectors[mine] = spread
    return names(items), vectors, truth


def pairs(
    items: int, dimensions: int
) -> tuple[tuple[str, ...], NDArray[np.float32], NDArray[np.int32]]:
    """Ids, unit vectors and, per item, its pair: every two rows are one direction twice.

    A direction is a polynomial of degree two over a prime, written as one mark per
    point it is read at. Two of them agree at two points at most, so two directions are
    at least two thirds apart: nothing is near a pair but its own two items.
    """
    groups = items // 2
    if 2 * groups != items or groups > MODULUS**3 or dimensions < MODULUS * POINTS:
        raise ValueError(
            f"pairs need an even number of items, at most {2 * MODULUS**3}, "
            f"and at least {MODULUS * POINTS} dimensions"
        )
    vectors = np.zeros((items, dimensions), dtype=np.float32)
    number = np.arange(groups)
    first, second, third = number % MODULUS, (number // MODULUS) % MODULUS, number // MODULUS**2
    for point in range(POINTS):
        column = point * MODULUS + (first + second * point + third * point * point) % MODULUS
        for twin in (0, 1):
            vectors[2 * number + twin, column] = np.float32(1.0 / np.sqrt(POINTS))
    return names(items), vectors, np.repeat(number, 2).astype(np.int32)


def _cgroup(name: str) -> int | None:
    try:
        text = Path("/sys/fs/cgroup", name).read_text(encoding="ascii").strip()
    except OSError:
        return None
    return int(text) if text.isdigit() else None


def _cpus() -> int:
    if hasattr(os, "sched_getaffinity"):
        return len(os.sched_getaffinity(0))
    return os.cpu_count() or 1


def _peak_rss_mib() -> float | None:
    try:
        # Not importable on every system; without it the peak is not reported.
        import resource
    except ImportError:
        return None
    return round(resource.getrusage(resource.RUSAGE_SELF).ru_maxrss / 1024.0, 1)


def recovered(ids: tuple[str, ...], truth: NDArray[np.int32], result: EngineResult) -> float:
    """The share of clustered items that sit in the group holding most of their cluster."""
    where = {item: number for number, group in enumerate(result.groups) for item in group}
    best: dict[int, dict[int, int]] = {}
    for n in np.flatnonzero(truth >= 0):
        if ids[int(n)] in where:
            votes = best.setdefault(int(truth[n]), {})
            votes[where[ids[int(n)]]] = votes.get(where[ids[int(n)]], 0) + 1
    found = sum(max(votes.values()) for votes in best.values())
    return round(found / max(1, int((truth >= 0).sum())), 4)


def noise_grouped(ids: tuple[str, ...], truth: NDArray[np.int32], result: EngineResult) -> int:
    """How many noise items were put in a group."""
    grouped = {item for group in result.groups for item in group}
    return sum(1 for n in np.flatnonzero(truth < 0) if ids[int(n)] in grouped)


def as_groups(result: RunResult) -> EngineResult:
    """What a run from nothing made, as groups: one theme per group."""
    groups: dict[str, list[str]] = {}
    for item, theme in result.assigned:
        groups.setdefault(theme, []).append(item)
    return EngineResult(tuple(tuple(group) for group in groups.values()), result.unassigned)


def measure(
    items: int, dimensions: int, clusters: int, *, paired: bool = False, layer: bool = True
) -> tuple[EngineResult, dict[str, object]]:
    """Groups the vectors once and reports what it took."""
    if paired:
        ids, vectors, truth = pairs(items, dimensions)
    else:
        ids, vectors, truth = mixture(items, dimensions, clusters)
    started = time.perf_counter()
    made: RunResult | EngineResult
    if layer:
        made = run(State(), Items(ids, vectors), BoundEngine(), Settings(bound=BOUND))
    else:
        made = BoundEngine().group(EngineRequest(ids, vectors, None, BOUND))
    seconds = time.perf_counter() - started
    # Read before the result is looked at, so the figures are of the grouping alone.
    peak = _peak_rss_mib()
    result = as_groups(made) if isinstance(made, RunResult) else made
    limit = _cgroup("memory.max")
    report: dict[str, object] = {
        "case": "pairs" if paired else "mixture" if clusters else "noise",
        "through": "run" if layer else "engine",
        "items": items,
        "dimensions": dimensions,
        "vector_bytes": int(vectors.nbytes),
        "clusters": int(truth.max()) + 1,
        "noise_items": int((truth < 0).sum()),
        "bound": BOUND,
        "cpus": _cpus(),
        "memory_limit_mib": None if limit is None else round(limit / 2**20),
        "groups": len(result.groups),
        "left_out": len(result.left_out),
        "clustered_items_recovered": recovered(ids, truth, result),
        "noise_items_grouped": noise_grouped(ids, truth, result),
        "seconds": round(seconds, 1),
        "peak_rss_mib": peak,
    }
    return result, report


def main() -> int:
    parser = argparse.ArgumentParser(description=(__doc__ or "").splitlines()[0])
    parser.add_argument("--items", type=int, default=100_000)
    parser.add_argument("--dimensions", type=int, default=384)
    parser.add_argument("--clusters", type=int, default=None, help="default: items / 250")
    parser.add_argument("--pairs", action="store_true", help="every two items are one group")
    parser.add_argument("--engine-only", action="store_true", help="without the layer")
    parser.add_argument("--max-rss-mib", type=float, default=None)
    parser.add_argument("--max-seconds", type=float, default=None)
    asked = parser.parse_args()
    clusters = asked.clusters if asked.clusters is not None else max(1, asked.items // 250)
    _, report = measure(
        asked.items, asked.dimensions, clusters, paired=asked.pairs, layer=not asked.engine_only
    )
    sys.stdout.write(json.dumps(report) + "\n")
    seconds, peak = report["seconds"], report["peak_rss_mib"]
    assert isinstance(seconds, float)
    if asked.max_rss_mib is not None and not (
        isinstance(peak, float) and peak <= asked.max_rss_mib
    ):
        sys.stderr.write(f"peak resident memory is not within {asked.max_rss_mib} MiB\n")
        return 1
    if asked.max_seconds is not None and seconds > asked.max_seconds:
        sys.stderr.write(f"the grouping took more than {asked.max_seconds} s\n")
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
