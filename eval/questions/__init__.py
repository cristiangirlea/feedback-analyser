"""Prepare and check the feedback question set."""
import hashlib
import hmac
import json
import os
import re
import sys
import tempfile
from pathlib import Path

from experiments import publish as rename_noreplace

SEED = "feedback-questions-403"
RECIPES = {"answered": ("corpus", 220), "left-out": ("left-out", 60), "invented": ("corpus", 60)}
KINDS = (*RECIPES, "several")
DEFAULT_OUT = Path(__file__).resolve().parents[1] / "gold/questions"
DEVELOPMENT = "development.jsonl"
MANIFEST = "held-out.json"
HELD = "held-out.jsonl"


class Invalid(ValueError):
    pass


def private_folder(path):
    folder = path.resolve(strict=True)
    if not folder.is_dir() or any((parent / ".git").exists() or (parent / ".git").is_symlink()
                                  for parent in (folder, *folder.parents)):
        raise Invalid("refused private folder")
    return folder


def available(paths):
    for path in paths:
        if path.exists() or path.is_symlink():
            raise Invalid(f"{path.name} already exists")


def publish(files):
    available(files)
    for path, data in files.items():
        with tempfile.NamedTemporaryFile(dir=path.parent, delete=False) as temporary:
            staged = Path(temporary.name)
            temporary.write(data)
        try:
            if os.name == "nt":
                staged.rename(path)
            elif sys.platform == "linux":
                rename_noreplace(staged, path)
            else:
                # A competing writer must never replace a finished file.
                path.hardlink_to(staged)
        finally:
            staged.unlink(missing_ok=True)


def canonical(row):
    return json.dumps(row, ensure_ascii=False, sort_keys=True, separators=(",", ":")).encode() + b"\n"


def jsonl(rows):
    return b"".join(map(canonical, rows))


def sha(data):
    return hashlib.sha256(data).hexdigest()


def mac(key, data):
    return hmac.digest(key, data, "sha256").hex()


def unique_fields(pairs):
    result = dict(pairs)
    if len(result) != len(pairs):
        raise ValueError
    return result


def records(path):
    with path.open("rb") as source:
        for number, line in enumerate(source, 1):
            try:
                row = json.loads(line.decode(), object_pairs_hook=unique_fields)
                if not isinstance(row, dict):
                    raise ValueError
            except (ValueError, RecursionError):
                raise Invalid(f"{path.name} line {number}") from None
            yield number, row


def nonempty(value):
    return isinstance(value, str) and bool(value.strip())


def normal(text):
    return " ".join(text.casefold().split())


def item_id(kind, question, ids):
    return kind + "-" + sha(canonical([kind, question, ids]))[:12]


def safe_id(value, number):
    if isinstance(value, str) and re.fullmatch(r"(answered|left-out|invented|several)-[0-9a-f]{12}", value):
        return value
    return f"line {number}"
