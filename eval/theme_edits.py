"""Pair successive partitions and measure the effects of edits."""
from collections import Counter, defaultdict
from itertools import combinations

import numpy as np
from scipy.optimize import linear_sum_assignment
from stable_themes import Items, ThemesError, merge_themes, move_items, split_theme


def pair(previous, current):
    old = sorted(set(previous.values()) - {None})
    new = sorted(set(current.values()) - {None})
    rows, cols = {k: i for i, k in enumerate(old)}, {k: i for i, k in enumerate(new)}
    counts = np.zeros((len(old), len(new)), dtype=int)
    for item, label in current.items():
        if label is not None and previous.get(item) is not None:
            counts[rows[previous[item]], cols[label]] += 1
    a, b = linear_sum_assignment(counts, maximize=True)
    return {new[j]: old[i] for i, j in zip(a, b) if counts[i, j]}


def stability(history, layered):
    first, previous = {}, {}
    for step, current in enumerate(history):
        if not layered:
            match = pair(previous, current)
            current = {i: None if g is None else match.get(g, f"{step}:{g}") for i, g in current.items()}
        for item, label in current.items():
            if label is not None:
                first.setdefault(item, label)
        previous = current
    return sum(previous[i] == g for i, g in first.items()) / len(first) if first else None


def repeatability(left, right):
    match = pair(left, right)
    return sum((g is None and left[i] is None) or (g in match and left[i] == match[g])
               for i, g in right.items()) / len(left)


def candidates(labels, gold):
    members = defaultdict(list)
    for item, group in labels.items():
        if group is not None:
            members[group].append(item)
    order = sorted(members, key=lambda g: (-len(members[g]), g))
    votes = {g: sorted(Counter(gold[i] for i in members[g]).items(), key=lambda p: (-p[1], p[0]))
             for g in order}
    top = {g: votes[g][0][0] for g in order}
    pairs = [(a, b) for a, b in combinations(order, 2) if top[a] == top[b]]
    for a, b in sorted(pairs, key=lambda p: (-len(members[p[0]]) - len(members[p[1]]), p)):
        yield "merge", (a, b), (members[a], members[b])
    mixed = [g for g in order if len(votes[g]) > 1]
    for g in sorted(mixed, key=lambda g: (-votes[g][1][1], g)):
        yield "split", (g,), tuple([i for i in members[g] if gold[i] == label] for label, _ in votes[g][:2])
    for target in order:
        for item in sorted(labels):
            source = labels[item]
            if source is not None and gold[item] == top[target] and top[source] != gold[item]:
                yield "move", (target, source), (members[target], [item])


def edit(state, labels, gold, vectors):
    used, made = set(), []
    counts = {kind: dict(held=0, made=0, refused=0) for kind in ("merge", "split", "move")}
    for kind, groups, sides in candidates(labels.copy(), gold):
        if counts[kind]["made"] >= (6 if kind == "move" else 7) or used.intersection(groups):
            continue
        if state is not None:
            key = f"edit-{len(made)}"
            try:
                if kind == "merge":
                    state = merge_themes(state, key, into=groups[0], merged=groups[1])
                elif kind == "split":
                    state, _ = split_theme(state, key, theme=groups[0],
                                           parts=[Items(side, vectors.rows(side)) for side in sides])
                else:
                    state = move_items(state, key, theme=groups[0], items=Items(sides[1], vectors.rows(sides[1])))
            except ThemesError:
                counts[kind]["refused"] += 1
                continue
            labels.update(state.assignments)
        elif kind == "split":
            for index, side in enumerate(sides):
                labels.update(dict.fromkeys(side, f"split-{len(made)}-{index}"))
        else:
            labels.update(dict.fromkeys(sides[1], groups[0]))
        counts[kind]["made"] += 1
        used.update(groups)
        made.append((kind, sides))
    return state, made, counts


def held(kind, sides, labels):
    def winner(side):
        counts = Counter(labels[i] for i in side)
        group, n = min(counts.items(), key=lambda pair: (-pair[1], pair[0] or ""))
        return group, n > len(side) / 2

    (a, majority_a), (b, majority_b) = map(winner, sides)
    if kind == "split":
        return a != b
    return a is not None and a == b and majority_a and majority_b
