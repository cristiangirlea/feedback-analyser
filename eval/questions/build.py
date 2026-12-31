import secrets
from collections import Counter

from . import (DEVELOPMENT, HELD, KINDS, MANIFEST, RECIPES, SEED, Invalid, available,
               canonical, item_id, jsonl, mac, nonempty, normal, publish, records, sha)
from .prepare import review_hash
from .sheets import (BLIND, CHECK, blind_reviews, blind_sample, candidates, csv_bytes, order,
                     responses)

SPLIT_FILE = "split.bin"


def read_key(folder):
    key = (folder / SPLIT_FILE).read_bytes()
    if len(key) != 32:
        raise Invalid("invalid split key")
    return key


def accepted(identifier, item, also):
    row = item["row"]
    kind = item["kind"]
    result = dict(id=identifier, kind=kind, question=row["question"], relevant=[], answer=None, quote=None)
    source = row["document_id"]
    if kind == "answered":
        start = item["texts"][source].index(row["quote"])
        result.update(relevant=[source, *sorted(also)], answer=row["answer"],
                      quote=dict(review=source, start=start, end=start + len(row["quote"])))
    elif kind == "left-out":
        result["left_out"] = source
    return result


def checked(folder, items):
    kept = {}
    for identifier, decision, extra in responses(folder, CHECK, items):
        item = items[identifier]
        also = extra.replace(",", " ").split()
        if (decision not in ("accept", "reject") or len(set(also)) != len(also)
                or not set(also) <= set(item["nearby"])
                or (also and item["kind"] != "answered")):
            raise Invalid(identifier)
        if decision == "accept":
            kept[identifier] = accepted(identifier, item, also)
    return kept


def blind(args):
    folder = args.private
    available([folder / BLIND])
    corpus, items = candidates(folder)
    kept = checked(folder, items)
    sample = blind_sample({identifier: items[identifier] for identifier in kept})
    rows = []
    for alias in sorted(sample, key=lambda i: order("order", i)):
        identifier = sample[alias]
        item = items[identifier]
        rows.append([alias, item["row"]["question"],
                     *(f"{i}\n{corpus[i]}" for i in blind_reviews(identifier, item)), "", "", ""])
    publish({folder / BLIND: csv_bytes(BLIND, rows)})
    print("blind", len(rows))


def agreement(folder, items, kept):
    sample = blind_sample({identifier: items[identifier] for identifier in kept})
    counts, matches, exact = Counter(), Counter(), Counter()
    for alias, answer, reviews in responses(folder, BLIND, sample):
        identifier = sample[alias]
        item = items[identifier]
        named = reviews.replace(",", " ").split()
        if not answer.strip():
            raise Invalid(alias)
        if answer.strip().casefold() == "none":
            if named and reviews.strip().casefold() != "none":
                raise Invalid(alias)
            named = []
        elif not named or not set(named) <= set(blind_reviews(identifier, item)):
            raise Invalid(alias)
        kind = item["kind"]
        counts[kind] += 1
        relevant = kept[identifier]["relevant"]
        if (relevant[0] in named if relevant else not named):
            matches[kind] += 1
        if set(named) == set(relevant):
            exact[kind] += 1
    for kind in RECIPES:
        print("blind", kind, matches[kind], "of", counts[kind], "exact", exact[kind])


def handwritten(folder, corpus, items):
    seen = {normal(item["row"]["question"]) for item in items.values()}
    for number, row in records(folder / "written.jsonl"):
        ids = row.get("relevant")
        if (set(row) != {"kind", "question", "answer", "relevant"} or row["kind"] != "several"
                or not nonempty(row["question"]) or normal(row["question"]) in seen
                or not nonempty(row["answer"]) or not isinstance(ids, list) or len(ids) < 2
                or any(not isinstance(i, str) or i not in corpus for i in ids) or len(set(ids)) != len(ids)):
            raise Invalid(f"written.jsonl line {number}")
        seen.add(normal(row["question"]))
        yield number, dict(row, id=item_id("several", row["question"], ids, row["answer"], None), quote=None)


def overlaps(rows):
    texts = [(row["id"], [(len(text) > 20, normal(text)) for text in (row["question"], row["answer"]) if text])
             for row in rows]
    for index, (first, left) in enumerate(texts):
        for second, right in texts[index + 1:]:
            if any(long and a in b or other and b in a for long, a in left for other, b in right):
                yield first, second


def split(rows, key):
    development, held = [], []
    for kind in KINDS:
        group = [row for row in rows if row["kind"] == kind]
        group.sort(key=lambda row: mac(key, row["id"].encode()))
        middle = len(group) // 2
        development.extend(group[:middle])
        held.extend(group[middle:])
    return development, held


def manifest(folder, held, key):
    counts = Counter(row["kind"] for row in held)
    return dict(seed=SEED, corpus=review_hash(row for _, row in records(folder / "corpus.jsonl")),
                recipes={kind: sha((folder / f"{kind}.json").read_bytes()) for kind in RECIPES},
                counts={kind: counts[kind] for kind in KINDS},
                digests=sorted(mac(key, canonical(row)) for row in held))


def build(args):
    folder, out = args.private, args.out
    available([folder / HELD, out / DEVELOPMENT, out / MANIFEST])
    corpus, items = candidates(folder)
    kept = checked(folder, items)
    agreement(folder, items, kept)
    written = list(handwritten(folder, corpus, items))
    rows = [*kept.values(), *(row for _, row in written)]
    if len({row["id"] for row in rows}) != len(rows):
        raise Invalid("duplicate item id")
    counts = Counter(row["kind"] for row in rows)
    answered = counts["answered"] + counts["several"]
    unanswered = counts["left-out"] + counts["invented"]
    print("accepted with answer", answered, "without answer", unanswered)
    if answered < 100 or unanswered < 30:
        raise Invalid("need 100 with an answer and 30 without")
    lines = {row["id"]: f"written.jsonl line {number}" for number, row in written}
    shared = [f"overlap {lines.get(a, a)} and {lines.get(b, b)}" for a, b in overlaps(rows)]
    if shared:
        raise Invalid("\n".join(shared))
    key_path = folder / SPLIT_FILE
    if key_path.is_symlink():
        raise Invalid("linked split key")
    files = {}
    if key_path.exists():
        key = read_key(folder)
    else:
        key = secrets.token_bytes(32)
        files[key_path] = key
    development, held = split(rows, key)
    files[folder / HELD] = jsonl(held)
    files[out / DEVELOPMENT] = jsonl(development)
    files[out / MANIFEST] = canonical(manifest(folder, held, key))
    out.mkdir(parents=True, exist_ok=True)
    publish(files, keep=key_path)
