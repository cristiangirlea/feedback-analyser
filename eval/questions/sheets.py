import csv
import io
import json
import math
import re
from collections import Counter

from . import (RECIPES, SEED, Invalid, available, item_id, nonempty, normal,
               publish, records, safe_id, sha, unique_fields)

CHECK = "check.csv"
BLIND = "blind.csv"
COLUMNS = {
    CHECK: ["id", "kind", "question", "review", "answer", "quote",
            *(f"closest {n}" for n in range(1, 6)), "decision", "also", "note"],
    BLIND: ["id", "question", *(f"review {n}" for n in range(1, 7)), "answer", "reviews", "note"],
}


def reviews(path):
    texts = {}
    for number, row in records(path):
        review = row.get("id")
        if (set(row) != {"id", "text"} or not isinstance(review, str)
                or not re.fullmatch(r"review-[1-9][0-9]*", review)
                or review in texts or not nonempty(row["text"])):
            raise Invalid(f"{path.name} line {number}")
        texts[review] = row["text"]
    return texts


def words(text):
    return set(re.findall(r"[^\W_]+", text.casefold()))


def index(corpus):
    terms = {review: words(text) for review, text in corpus.items()}
    frequency = Counter(word for document in terms.values() for word in document)
    weights = {word: math.log(len(corpus) / count) for word, count in frequency.items()}
    return terms, weights


def closest(question, excluded, search):
    terms, weights = search
    query = words(question)

    def score(review):
        return -math.fsum(weights[word] for word in query & terms[review]), review

    return sorted((review for review in terms if review not in excluded), key=score)[:6]


def check_manifest(folder, kind):
    dataset = folder / f"{kind}-judged"
    source = RECIPES[kind][0]
    try:
        manifest = json.loads((dataset / "manifest.json").read_bytes(), object_pairs_hook=unique_fields)
        inputs = (
            (manifest["recipe"], folder / f"{kind}.json"),
            (manifest["corpus"], folder / f"{source}.jsonl"),
            (manifest["files"]["data.jsonl"], dataset / "data.jsonl"),
        )
        if any(entry["sha256"] != sha(path.read_bytes()) for entry, path in inputs):
            raise ValueError
    except (OSError, ValueError, KeyError, TypeError, RecursionError):
        raise Invalid(f"{kind} manifest mismatch") from None


def generated(folder, kind, texts):
    path = folder / f"{kind}-judged/data.jsonl"
    answered = kind != "invented"
    for number, row in records(path):
        ids = row.get("document_ids")
        if (not nonempty(row.get("question")) or row.get("answerable") is not answered
                or not isinstance(ids, list) or len(ids) != (1 if answered else 4)
                or any(not isinstance(i, str) or i not in texts for i in ids)
                or len(set(ids)) != len(ids)
                or row.get("document_id") != (ids[0] if answered else None)
                or (answered and (not nonempty(row.get("answer")) or not nonempty(row.get("quote"))
                                  or row["quote"] not in texts[ids[0]]))
                or (not answered and ("quote" in row or "answer" in row))):
            raise Invalid(f"{kind} line {number}")
        yield item_id(kind, row["question"], ids, row.get("answer"), row.get("quote")), row


def order(*parts):
    return sha(":".join((SEED, *parts)).encode())


def candidates(folder):
    for kind in RECIPES:
        check_manifest(folder, kind)
    corpus = reviews(folder / "corpus.jsonl")
    outside = reviews(folder / "left-out.jsonl")
    if corpus.keys() & outside.keys() or set(corpus.values()) & set(outside.values()):
        raise Invalid("overlapping reviews")
    if len(corpus) < 7:
        raise Invalid("too few corpus reviews")
    search = index(corpus)
    items, seen, sources = {}, set(), set()
    refused = duplicates = repeated = 0
    for kind in RECIPES:
        dataset = folder / f"{kind}-judged"
        refused += sum(row.get("filter") == "judge" for _, row in records(dataset / "rejects.jsonl"))
        texts = outside if kind == "left-out" else corpus
        for identifier, row in generated(folder, kind, texts):
            question = normal(row["question"])
            if question in seen:
                duplicates += 1
                continue
            # The public seed tells which records share a review, so a second one could be guessed.
            source = row["document_id"]
            if source in sources:
                repeated += 1
                continue
            if source is not None:
                sources.add(source)
            if identifier in items:
                raise Invalid(identifier)
            seen.add(question)
            nearby = closest(row["question"], row["document_ids"], search)
            blind = closest(row["question"], [], search) if kind == "invented" else nearby
            items[identifier] = dict(kind=kind, row=row, nearby=nearby[:5], blind=blind, texts=texts)
    print("judge rejects", refused, "duplicates", duplicates, "same review", repeated)
    return corpus, items


def blind_sample(items):
    selected = {}
    for answered, count in ((True, 20), (False, 10)):
        pool = [i for i in items if (items[i]["kind"] == "answered") == answered]
        if len(pool) < count:
            raise Invalid(f"blind sample needs {count}, found {len(pool)}")
        for identifier in sorted(pool, key=lambda i: order("sample", i))[:count]:
            # The kind prefix would disclose the answer to the reader.
            alias = "blind-" + order("blind", identifier)[:12]
            if alias in selected:
                raise Invalid("duplicate blind id")
            selected[alias] = identifier
    return selected


def blind_reviews(identifier, item):
    ids = item["blind"]
    if item["kind"] == "answered":
        ids = [item["row"]["document_id"], *ids[:5]]
    return sorted(ids, key=lambda review: order("review", identifier, review))


def cell(value):
    return "'" + value if value.startswith(("=", "+", "-", "@", "\t", "\r")) else value


def csv_bytes(name, rows):
    buffer = io.StringIO(newline="")
    writer = csv.writer(buffer, quoting=csv.QUOTE_ALL, lineterminator="\n")
    writer.writerow(COLUMNS[name])
    for row in rows:
        writer.writerow(map(cell, row))
    return buffer.getvalue().encode("utf-8-sig")


def sheet(args):
    folder = args.private
    available([folder / CHECK, folder / BLIND])
    corpus, items = candidates(folder)

    def display(review):
        return f"{review}\n{corpus[review]}"

    check = []
    for identifier in sorted(items, key=lambda i: order("check", i)):
        item = items[identifier]
        row = item["row"]
        source = "\n\n".join(f"{i}\n{item['texts'][i]}" for i in row["document_ids"])
        check.append([identifier, item["kind"], row["question"], source, row.get("answer", ""),
                      row.get("quote", ""), *map(display, item["nearby"]), "", "", ""])
    sample = blind_sample(items)
    blind = []
    for alias in sorted(sample, key=lambda i: order("order", i)):
        identifier = sample[alias]
        item = items[identifier]
        blind.append([alias, item["row"]["question"], *map(display, blind_reviews(identifier, item)),
                      "", "", ""])
    publish({folder / CHECK: csv_bytes(CHECK, check), folder / BLIND: csv_bytes(BLIND, blind)})
    print("check", len(check), "blind", len(blind))


def responses(folder, name, expected):
    seen = set()
    try:
        data = (folder / name).read_bytes().decode("utf-8-sig")
    except UnicodeDecodeError:
        raise Invalid(f"{name} invalid UTF-8") from None
    source = io.StringIO(data, newline="")
    first = source.readline()
    source.seek(0)
    reader = csv.reader(source, delimiter=";" if ";" in first else ",", strict=True)
    header = COLUMNS[name]
    if next(reader, None) != header:
        raise Invalid(f"{name} line 1")
    for number, row in enumerate(reader, 2):
        if not any(row):
            continue
        row.extend([""] * (len(header) - len(row)))
        identifier = row[0]
        if len(row) != len(header) or identifier not in expected or identifier in seen:
            label = identifier if re.fullmatch("blind-[0-9a-f]{12}", identifier) else safe_id(identifier, number)
            raise Invalid(f"{name} {label}")
        seen.add(identifier)
        yield identifier, row[-3], row[-2]
    for missing in sorted(expected.keys() - seen):
        raise Invalid(f"{name} missing {missing}")
