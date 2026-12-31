"""Prepare and check the feedback question set."""
import ctypes
import errno
import hashlib
import hmac
import json
import os
import re
import tempfile
from pathlib import Path

SEED = "feedback-questions-403"
RECIPES = {"answered": ("corpus", 340), "left-out": ("left-out", 60), "invented": ("corpus", 60)}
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


def rename_noreplace(source, target):
    if os.name == "nt":
        source.rename(target)
        return
    rename = getattr(ctypes.CDLL(None, use_errno=True), "renameat2", None)
    if rename is None:
        raise OSError(errno.ENOSYS, "renameat2 unavailable")
    if rename(-100, os.fsencode(source), -100, os.fsencode(target), 1):
        error = ctypes.get_errno()
        raise OSError(error, os.strerror(error))


def install(staged, path, data):
    try:
        rename_noreplace(staged, path)
        return
    except OSError as error:
        if error.errno not in (errno.EINVAL, errno.ENOSYS, errno.EOPNOTSUPP):
            raise
    try:
        path.hardlink_to(staged)
        return
    except OSError as error:
        if error.errno not in (errno.EPERM, errno.EACCES, errno.EXDEV, errno.ENOSYS,
                               errno.EOPNOTSUPP, errno.EINVAL, errno.EMLINK):
            raise
    # Match the staged file's private permissions when links are unavailable.
    target = open(path, "xb", opener=lambda name, flags: os.open(name, flags, 0o600))
    try:
        with target:
            target.write(data)
    except BaseException:
        path.unlink()
        raise


def publish(files, keep=None):
    available(files)
    published = []
    try:
        for path, data in files.items():
            temporary = tempfile.NamedTemporaryFile(dir=path.parent, delete=False)
            staged = Path(temporary.name)
            try:
                with temporary:
                    temporary.write(data)
                install(staged, path, data)
                published.append(path)
            finally:
                staged.unlink(missing_ok=True)
    except BaseException:
        for path in reversed(published):
            if path != keep:
                path.unlink()
        raise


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


def item_id(kind, question, ids, answer, quote):
    return kind + "-" + sha(canonical([kind, question, ids, answer, quote]))[:12]


def safe_id(value, number):
    if isinstance(value, str) and re.fullmatch(r"(answered|left-out|invented|several)-[0-9a-f]{12}", value):
        return value
    return f"line {number}"
