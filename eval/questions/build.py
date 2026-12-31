import secrets
from collections import Counter

from . import (DEVELOPMENT, HELD, KINDS, MANIFEST, RECIPES, SEED, Invalid, available,
               canonical, item_id, jsonl, mac, nonempty, normal, publish, records, sha)
from .sheets import BLIND, CHECK, blind_reviews, blind_sample, candidates, responses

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
                or not set(also) <= set(item["nearby"][:5])
                or (decision == "accept" and also and item["kind"] != "answered")):
            raise Invalid(identifier)
        if decision == "accept":
            kept[identifier] = accepted(identifier, item, also)
    return kept


def agreement(folder, items, kept):
    sample = blind_sample(items)
    counts, matches = Counter(), Counter()
    for alias, answer, reviews in responses(folder, BLIND, sample):
        identifier = sample[alias]
        item = items[identifier]
        named = reviews.replace(",", " ").split()
        if not answer.strip():
            raise Invalid(alias)
        if answer.strip().casefold() == "none":
            if named and named != ["none"]:
                raise Invalid(alias)
            named = []
        elif not named or not set(named) <= set(blind_reviews(identifier, item)):
            raise Invalid(alias)
        if identifier in kept:
            kind = item["kind"]
            counts[kind] += 1
            if set(named) == set(kept[identifier]["relevant"]):
                matches[kind] += 1
    for kind in RECIPES:
        print("blind", kind, matches[kind], "of", counts[kind])
    print("blind rejected", len(sample) - sum(counts.values()))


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
        yield dict(row, id=item_id("several", row["question"], ids), quote=None)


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
    return dict(seed=SEED, corpus=sha((folder / "corpus.jsonl").read_bytes()),
                recipes={kind: sha((folder / f"{kind}.json").read_bytes()) for kind in RECIPES},
                counts={kind: counts[kind] for kind in KINDS},
                digests=sorted(mac(key, canonical(row)) for row in held))


def build(args):
    folder, out = args.private, args.out
    available([folder / HELD, out / DEVELOPMENT, out / MANIFEST])
    corpus, items = candidates(folder)
    kept = checked(folder, items)
    agreement(folder, items, kept)
    rows = [*kept.values(), *handwritten(folder, corpus, items)]
    if len({row["id"] for row in rows}) != len(rows):
        raise Invalid("duplicate item id")
    counts = Counter(row["kind"] for row in rows)
    answered = counts["answered"] + counts["several"]
    unanswered = counts["left-out"] + counts["invented"]
    print("accepted with answer", answered, "without answer", unanswered)
    if answered < 100 or unanswered < 30:
        raise Invalid("need 100 with an answer and 30 without")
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
    publish(files)
