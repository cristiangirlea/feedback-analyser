import json
import os
import re
import subprocess
from collections import Counter
from pathlib import Path

from . import (DEVELOPMENT, HELD, KINDS, MANIFEST, RECIPES, SEED, Invalid, canonical,
               mac, nonempty, normal, records, safe_id, unique_fields)
from .build import overlaps, read_key, split


def digest(value):
    return isinstance(value, str) and re.fullmatch("[0-9a-f]{64}", value)


def review(value):
    return isinstance(value, str) and re.fullmatch("review-[1-9][0-9]*", value)


def valid(row):
    kind = row.get("kind")
    if kind not in KINDS or not nonempty(row.get("question")):
        return False
    fields = {"id", "kind", "question", "answer", "relevant", "quote"}
    if kind == "left-out":
        fields.add("left_out")
        if not review(row.get("left_out")):
            return False
    if row.keys() != fields or not row["id"].startswith(kind + "-"):
        return False
    ids, quote = row["relevant"], row["quote"]
    if not isinstance(ids, list) or not all(map(review, ids)) or len(ids) != len(set(ids)):
        return False
    if kind in ("invented", "left-out"):
        return not ids and row["answer"] is None and quote is None
    if not nonempty(row["answer"]):
        return False
    if kind == "several":
        return len(ids) >= 2 and quote is None
    return (bool(ids) and isinstance(quote, dict) and quote.keys() == {"review", "start", "end"}
            and quote["review"] == ids[0] and type(quote["start"]) is type(quote["end"]) is int
            and 0 <= quote["start"] < quote["end"] <= 1000)


def load(path, seen, questions):
    rows = []
    for number, row in records(path):
        identifier = safe_id(row.get("id"), number)
        if (identifier != row.get("id") or not valid(row) or identifier in seen
                or normal(row["question"]) in questions):
            raise Invalid(identifier)
        seen.add(identifier)
        questions.add(normal(row["question"]))
        rows.append(row)
    return rows


def public_manifest(path, development):
    data = json.loads(path.read_bytes(), object_pairs_hook=unique_fields)
    if (not isinstance(data, dict) or data.keys() != {"seed", "corpus", "recipes", "counts", "digests"}
            or data["seed"] != SEED or not digest(data["corpus"])
            or not isinstance(data["recipes"], dict) or data["recipes"].keys() != set(RECIPES)
            or not all(map(digest, data["recipes"].values()))):
        raise Invalid("invalid held-out manifest")
    counts, digests = data["counts"], data["digests"]
    sizes = Counter(row["kind"] for row in development)
    if (not isinstance(counts, dict) or counts.keys() != set(KINDS)
            or any(type(n) is not int or n not in (sizes[kind], sizes[kind] + 1)
                   for kind, n in counts.items())
            or not isinstance(digests, list) or len(digests) != sum(counts.values())
            or not all(map(digest, digests)) or digests != sorted(set(digests))):
        raise Invalid("invalid held-out counts or digests")
    if (sizes["answered"] + sizes["several"] + counts["answered"] + counts["several"] < 100
            or sizes["left-out"] + sizes["invented"] + counts["left-out"] + counts["invented"] < 30):
        raise Invalid("too few questions")
    return data


def leaks(held, compared=None):
    needles = set()
    for row in held:
        for text in (row["question"], row["answer"]):
            if text and len(text) > 20:
                forms = [text, text.replace('"', '""')]
                forms.extend(json.dumps(text, ensure_ascii=ascii_only)[1:-1] for ascii_only in (False, True))
                needles.update((row["id"], normal(form)) for form in forms)
    root = Path(os.fsdecode(subprocess.check_output(
        ["git", "rev-parse", "--show-toplevel"], stderr=subprocess.DEVNULL).rstrip(b"\r\n")))
    paths = subprocess.check_output(
        ["git", "ls-files", "-z", "--cached", "--others", "--exclude-standard"],
        cwd=root, stderr=subprocess.DEVNULL)
    found = set()
    for name in paths.split(b"\0"):
        if not name:
            continue
        path = root / os.fsdecode(name)
        if compared is not None and not path.is_symlink() and path.resolve() == compared.resolve():
            continue
        if path.is_symlink():
            content = os.readlink(path)
        else:
            try:
                content = path.read_bytes().decode("utf-8", errors="replace")
            except FileNotFoundError:
                continue
        text = normal(content)
        found.update(identifier for identifier, needle in needles if needle in text)
    return sorted(found)


def verify(args):
    out = args.out
    if args.private is None and not any((out / name).exists() or (out / name).is_symlink()
                                        for name in (DEVELOPMENT, MANIFEST)):
        return
    _, _, held, _, matches = verified_split(out, args.private)
    if args.private is None:
        return
    matches.update(leaks(held, compared=out / DEVELOPMENT))
    if matches:
        raise Invalid("\n".join(sorted(matches)))


def verified_split(out, private):
    seen, questions = set(), set()
    development = load(out / DEVELOPMENT, seen, questions)
    data = public_manifest(out / MANIFEST, development)
    if private is None:
        return development, data, [], None, set()
    held = load(private / HELD, seen, questions)
    key = read_key(private)
    if (Counter(row["kind"] for row in held) != Counter(data["counts"])
            or sorted(mac(key, canonical(row)) for row in held) != data["digests"]):
        raise Invalid("held-out digest or count mismatch")
    expected, _ = split(development + held, key)
    if {row["id"] for row in expected} != {row["id"] for row in development}:
        raise Invalid("invalid split")
    # Items are compared as build compared them; JSON escapes in the file would match other text.
    matches = {identifier for pair in overlaps(held + development) for identifier in pair}
    return development, data, held, key, matches
