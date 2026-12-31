#!/usr/bin/env python3
"""Fetch and verify the public datasets the evaluation and the demo use.

The manifest (eval/pins/datasets.json) pins every file by https URL, byte count and SHA-256, with
its licence. Commands:

  verify  check the manifest and the local cache; never opens a network connection
  fetch   download pinned files that are missing or invalid, refusing bytes that differ from the pin
  pin     for a maintainer: download files whose pin is empty and write their size and hash
  table   render the pins as a Markdown table, or write or check it in a document

The cache defaults to eval/data/ and can be moved with FEEDBACK_DATA_DIR or --data-dir.
Standard library only, Python 3.10 or later.
"""

from __future__ import annotations

import argparse
import hashlib
import http.client
import json
import os
import re
import sys
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path, PureWindowsPath
from typing import Callable

ROOT = Path(__file__).resolve().parents[1]
DEFAULT_MANIFEST = ROOT / "eval" / "pins" / "datasets.json"
DEFAULT_DATA_DIR = ROOT / "eval" / "data"
DATA_DIR_ENV = "FEEDBACK_DATA_DIR"
MANIFEST_VERSION = 1
USER_AGENT = "feedback-analyser-fetch"
TIMEOUT_SECONDS = 60
CHUNK_BYTES = 1 << 20
DEFAULT_MAX_BYTES = 2 << 30
# Licences that allow commercial use; a set under any other licence is not used.
ALLOWED_LICENCES = frozenset({
    "MIT",
    "Apache-2.0",
    "CC-BY-4.0",
    "CC-BY-SA-4.0",
    "CC0-1.0",
    "ODC-By-1.0",
    "CDLA-Sharing-1.0",
    "CDLA-Permissive-2.0",
    "BSD-3-Clause",
})
STATUSES = ("pinned", "open")
USES = ("E1", "E2-sentence", "E2-review", "E3", "E4", "E5", "E6", "demo")
ID_PATTERN = re.compile(r"[a-z0-9]+(?:-[a-z0-9]+)*")
SHA256_PATTERN = re.compile(r"[0-9a-f]{64}")
LENGTH_PATTERN = re.compile(r"[0-9]+")
# Windows refuses these names for a file or folder, with or without an extension.
RESERVED_NAME = re.compile(
    r"CON|PRN|AUX|NUL|COM[1-9¹²³]|LPT[1-9¹²³]|CONIN\$|CONOUT\$",
    re.IGNORECASE)
LOCK_WAIT_SECONDS = 30.0
LOCK_RETRY_SECONDS = 0.1
BLOCK_START = "<!-- pins:start -->"
BLOCK_END = "<!-- pins:end -->"


class Failure(Exception):
    """A failure reported to the user as one message, never as a traceback."""


# ---------------------------------------------------------------- manifest


def load_manifest(path: Path) -> dict:
    try:
        text = Path(path).read_text(encoding="utf-8")
    except UnicodeDecodeError as error:
        raise Failure(f"{path}: not valid UTF-8: {error}") from None
    except OSError as error:
        raise Failure(f"{path}: cannot read the manifest: {error}") from None
    try:
        data = json.loads(text)
    # ValueError also covers an integer longer than Python's digit limit.
    except (ValueError, RecursionError) as error:
        raise Failure(f"{path}: not valid JSON: {error}") from None
    if not isinstance(data, dict):
        raise Failure(f"{path}: the manifest must be a JSON object")
    return data


def write_manifest(path: Path, data: dict) -> None:
    text = json.dumps(data, indent=2, ensure_ascii=False) + "\n"
    write_text_atomic(Path(path), text)


def write_text_atomic(path: Path, text: str) -> None:
    # A rename keeps the old file whole if the write is interrupted.
    try:
        handle, temp_name = tempfile.mkstemp(dir=path.parent, prefix=path.name + ".", suffix=".tmp")
    except OSError as error:
        raise Failure(f"{path}: cannot write: {error}") from None
    temp = Path(temp_name)
    try:
        with os.fdopen(handle, "w", encoding="utf-8", newline="\n") as out:
            out.write(text)
        os.replace(temp, path)
    except OSError as error:
        raise Failure(f"{path}: cannot write: {error}") from None
    finally:
        # On any exception the temporary file is removed; after a rename it no longer exists.
        if temp.exists():
            _remove(temp)


def is_https_url(value: object) -> bool:
    if not isinstance(value, str):
        return False
    try:
        parts = urllib.parse.urlsplit(value)
    except ValueError:
        return False
    return parts.scheme == "https" and bool(parts.netloc)


def segment_error(segment: str) -> str | None:
    if not segment:
        return "is empty"
    if segment.endswith((".", " ")):
        return "ends with a dot or a space"
    if RESERVED_NAME.fullmatch(segment.split(".", 1)[0].rstrip(" ")):
        return "is a name Windows reserves"
    return None


def path_error(path: object, dataset_id: str) -> str | None:
    """Return why a cache path is unsafe or misplaced, or None when it is fine."""
    if not isinstance(path, str) or not path:
        return "path must be a non-empty string"
    if path.startswith(("/", "\\")):
        return f"path {path!r} must be relative, with no leading slash"
    if PureWindowsPath(path).drive or ":" in path:
        return f"path {path!r} must not name a drive"
    if "\\" in path:
        return f"path {path!r} must use forward slashes"
    segments = path.split("/")
    if ".." in segments:
        return f"path {path!r} must not contain '..'"
    for segment in segments:
        problem = segment_error(segment)
        if problem:
            return f"path {path!r} has a segment {segment!r} that {problem}"
    if len(segments) < 2 or segments[0] != dataset_id:
        return f"path {path!r} must be '{dataset_id}/<file name>'"
    return None


def is_pinned(entry: dict) -> bool:
    size = entry.get("bytes")
    digest = entry.get("sha256")
    return (
        isinstance(size, int) and not isinstance(size, bool) and size > 0
        and isinstance(digest, str) and SHA256_PATTERN.fullmatch(digest) is not None
    )


def pin_errors(entry: dict, where: str) -> list[str]:
    errors = []
    size = entry.get("bytes")
    digest = entry.get("sha256")
    if size is None:
        errors.append(f"{where}: bytes not pinned")
    elif isinstance(size, bool) or not isinstance(size, int) or size <= 0:
        errors.append(f"{where}: bytes must be a positive integer")
    if digest is None:
        errors.append(f"{where}: sha256 not pinned")
    elif not isinstance(digest, str) or SHA256_PATTERN.fullmatch(digest) is None:
        errors.append(f"{where}: sha256 must be 64 lowercase hex characters")
    return errors


def licences_of(dataset: dict) -> list:
    value = dataset.get("licence")
    return value if isinstance(value, list) else [value]


def licence_errors(dataset: dict, dataset_id: str) -> list[str]:
    value = dataset.get("licence")
    if isinstance(value, str):
        items = [("licence", value)]
    elif isinstance(value, list):
        if not value:
            return [f"{dataset_id}: licence must not be an empty list"]
        items = [(f"licence[{number}]", item) for number, item in enumerate(value)]
    else:
        return [f"{dataset_id}: licence must be a string or a list of strings"]
    errors = []
    for field, licence in items:
        # Type first: an unhashable value would break the membership test.
        if not isinstance(licence, str):
            errors.append(f"{dataset_id}: {field} must be a string")
        elif licence not in ALLOWED_LICENCES:
            errors.append(f"{dataset_id}: {field} {licence!r} is not in the allowlist")
    return errors


def validate_manifest(data: object, require_pins: bool = True) -> list[str]:
    """Return every problem in the manifest; an empty list means it is valid.

    With require_pins=False an empty (null) pin is accepted, as `pin` and `table` need, but a pin
    that is present must still be well formed.
    """
    if not isinstance(data, dict):
        return ["the manifest must be a JSON object"]
    errors = []
    if data.get("version") != MANIFEST_VERSION:
        errors.append(f"version must be {MANIFEST_VERSION}")
    datasets = data.get("datasets")
    if not isinstance(datasets, list) or not datasets:
        return errors + ["datasets must be a non-empty list"]
    seen_ids: set[str] = set()
    seen_paths: set[str] = set()
    for index, dataset in enumerate(datasets):
        if not isinstance(dataset, dict):
            errors.append(f"datasets[{index}]: must be an object")
            continue
        dataset_id = dataset.get("id")
        if not isinstance(dataset_id, str) or not ID_PATTERN.fullmatch(dataset_id):
            errors.append(f"datasets[{index}]: id must be kebab-case")
            dataset_id = f"datasets[{index}]"
        elif dataset_id in seen_ids:
            errors.append(f"{dataset_id}: duplicate id")
        seen_ids.add(dataset_id)
        for key in ("name", "licence_note"):
            if not isinstance(dataset.get(key), str) or not dataset[key].strip():
                errors.append(f"{dataset_id}: {key} must be a non-empty string")
        for key in ("homepage", "licence_source"):
            if not is_https_url(dataset.get(key)):
                errors.append(f"{dataset_id}: {key} must be an https URL")
        uses = dataset.get("use")
        if not isinstance(uses, list) or not uses:
            errors.append(f"{dataset_id}: use must be a non-empty list")
        else:
            for use in uses:
                if not isinstance(use, str) or use not in USES:
                    errors.append(f"{dataset_id}: use {use!r} is not one of {', '.join(USES)}")
        errors.extend(licence_errors(dataset, dataset_id))
        status = dataset.get("status")
        if not isinstance(status, str) or status not in STATUSES:
            errors.append(f"{dataset_id}: status must be one of {', '.join(STATUSES)}")
        files = dataset.get("files")
        if not isinstance(files, list) or not files:
            errors.append(f"{dataset_id}: files must be a non-empty list")
            continue
        for number, entry in enumerate(files):
            where = f"{dataset_id}: files[{number}]"
            if not isinstance(entry, dict):
                errors.append(f"{where}: must be an object")
                continue
            problem = path_error(entry.get("path"), dataset_id)
            if problem:
                errors.append(f"{where}: {problem}")
            else:
                # Case-folded: the cache may sit on a case-insensitive file system.
                key = entry["path"].casefold()
                if key in seen_paths:
                    errors.append(f"{where}: duplicate path {entry['path']!r}")
                seen_paths.add(key)
            if not is_https_url(entry.get("url")):
                errors.append(f"{where}: url must be an https URL")
            if require_pins:
                errors.extend(pin_errors(entry, where))
            else:
                errors.extend(e for e in pin_errors(entry, where) if not e.endswith("not pinned"))
    return errors


def select(data: dict, only: list[str] | None) -> list[dict]:
    datasets = data["datasets"]
    if not only:
        return datasets
    known = {dataset["id"] for dataset in datasets}
    unknown = sorted(set(only) - known)
    if unknown:
        raise Failure(f"unknown dataset {', '.join(unknown)}: choose from {', '.join(sorted(known))}")
    return [dataset for dataset in datasets if dataset["id"] in only]


def require_valid(data: dict, require_pins: bool) -> None:
    errors = validate_manifest(data, require_pins=require_pins)
    if errors:
        raise Failure("the manifest is invalid:\n" + "\n".join(f"  {error}" for error in errors))


# ---------------------------------------------------------------- files


def safe_target(data_dir: Path, entry: dict) -> Path:
    """Return the cache path of entry, refusing one that could lead outside the data directory."""
    base = Path(data_dir).resolve()
    parts = entry["path"].split("/")
    current = base
    for part in parts:
        current = current / part
        # A symlink below the data directory could point anywhere.
        if current.is_symlink():
            raise Failure(f"{entry['path']}: refused, {current} is a symlink")
    target = base.joinpath(*parts)
    if not target.resolve().is_relative_to(base):
        raise Failure(f"{entry['path']}: refused, it resolves outside the data directory {base}")
    return target


def hash_file(path: Path) -> str:
    digest = hashlib.sha256()
    with open(path, "rb") as source:
        for chunk in iter(lambda: source.read(CHUNK_BYTES), b""):
            digest.update(chunk)
    return digest.hexdigest()


def verify_file(path: Path, entry: dict) -> str:
    """Return 'ok', 'absent', 'MISMATCH size' or 'MISMATCH sha256' for one pinned file."""
    path = Path(path)
    if not path.is_file():
        return "absent"
    # Size first: it is cheap and catches most damage before hashing.
    if path.stat().st_size != entry["bytes"]:
        return "MISMATCH size"
    if hash_file(path) != entry["sha256"]:
        return "MISMATCH sha256"
    return "ok"


def _remove(path: Path) -> None:
    try:
        path.unlink()
    except OSError:
        pass


class _HttpsOnlyRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        if not is_https_url(newurl):
            raise urllib.error.URLError(f"refused a redirect to a non-https URL: {newurl}")
        return super().redirect_request(req, fp, code, msg, headers, newurl)


def open_url(url: str, timeout: float):
    """Open url and return the response: the one place that touches the network."""
    opener = urllib.request.build_opener(_HttpsOnlyRedirect)
    request = urllib.request.Request(url, headers={"User-Agent": USER_AGENT})
    return opener.open(request, timeout=timeout)


def declared_length(url: str, response) -> int | None:
    headers = getattr(response, "headers", None)
    value = headers.get("Content-Length") if headers is not None else None
    if value is None:
        return None
    text = str(value).strip()
    if not LENGTH_PATTERN.fullmatch(text):
        raise Failure(f"{url}: refused, invalid Content-Length {value!r}")
    return int(text)


def download(url: str, target: Path, limit: int,
             accept: Callable[[int, str], str | None]) -> tuple[int, str]:
    """Stream url into a .part file beside target and rename it over target once accepted.

    accept(size, sha256) returns None to keep the bytes or the reason to refuse them. Only a
    complete 200 response of at most limit bytes reaches accept; returns (size, sha256).
    """
    if not is_https_url(url):
        raise Failure(f"{url}: refused, not an https URL")
    try:
        with open_url(url, TIMEOUT_SECONDS) as response:
            return _receive(url, response, target, limit, accept)
    except (OSError, http.client.HTTPException, ValueError) as error:
        raise Failure(f"{url}: download failed: {error}") from None


def _receive(url: str, response, target: Path, limit: int,
             accept: Callable[[int, str], str | None]) -> tuple[int, str]:
    status = getattr(response, "status", None)
    if status != 200:
        raise Failure(f"{url}: refused, HTTP status {status} instead of 200")
    final_url = response.geturl()
    if not is_https_url(final_url):
        raise Failure(f"{url}: refused, ended at a non-https URL {final_url}")
    declared = declared_length(url, response)
    if declared is not None and declared > limit:
        raise Failure(f"{url}: refused, declares {declared} bytes, more than the limit of {limit}")
    target.parent.mkdir(parents=True, exist_ok=True)
    handle, temp_name = tempfile.mkstemp(dir=target.parent, prefix=target.name + ".", suffix=".part")
    temp = Path(temp_name)
    try:
        digest = hashlib.sha256()
        size = 0
        with os.fdopen(handle, "wb") as out:
            while True:
                # Reading at most one byte past the limit is intended: it detects an oversized
                # body that declared no length.
                chunk = response.read(min(CHUNK_BYTES, limit + 1 - size))
                if not chunk:
                    break
                size += len(chunk)
                if size > limit:
                    raise Failure(f"{url}: served more than {limit} bytes")
                digest.update(chunk)
                out.write(chunk)
        if declared is not None and size != declared:
            raise Failure(f"{url}: truncated, received {size} bytes of the {declared} declared")
        if size == 0:
            raise Failure(f"{url}: refused, the body is empty")
        sha256 = digest.hexdigest()
        reason = accept(size, sha256)
        if reason:
            raise Failure(f"{url}: {reason}")
        try:
            os.replace(temp, target)
        except OSError as error:
            raise Failure(f"{target}: cannot move the download into place: {error}") from None
        return size, sha256
    finally:
        # Whatever failed, no partial download is left; after a rename it no longer exists.
        if temp.exists():
            _remove(temp)


# ---------------------------------------------------------------- table


def _cell(value: str) -> str:
    return value.replace("|", "\\|").replace("\n", " ")


def render_table(data: dict) -> str:
    lines = [
        "| Dataset file | Use | Licence | Status | Bytes | SHA-256 | URL |",
        "| --- | --- | --- | --- | --- | --- | --- |",
    ]
    for dataset in data["datasets"]:
        use = ", ".join(dataset["use"])
        licence = ", ".join(licences_of(dataset))
        for entry in dataset["files"]:
            size = entry.get("bytes")
            digest = entry.get("sha256")
            row = [
                f"`{entry['path']}`",
                use,
                licence,
                dataset["status"],
                "not pinned" if size is None else str(size),
                "not pinned" if digest is None else f"`{digest}`",
                entry["url"],
            ]
            lines.append("| " + " | ".join(_cell(value) for value in row) + " |")
    return "\n".join(lines) + "\n"


def replace_block(text: str, table: str) -> str:
    """Put table between the pins markers in text; line endings come back as LF."""
    text = text.replace("\r\n", "\n")
    if text.count(BLOCK_START) != 1 or text.count(BLOCK_END) != 1:
        raise Failure(f"the document needs exactly one {BLOCK_START} line and one {BLOCK_END} line")
    start = text.index(BLOCK_START) + len(BLOCK_START)
    end = text.index(BLOCK_END)
    if end < start:
        raise Failure(f"{BLOCK_END} comes before {BLOCK_START}")
    return text[:start] + "\n\n" + table.replace("\r\n", "\n").strip("\n") + "\n\n" + text[end:]


# ---------------------------------------------------------------- commands


def cmd_verify(data: dict, data_dir: Path, only: list[str] | None, require_all: bool) -> int:
    require_valid(data, require_pins=False)
    chosen = select(data, only)
    errors = [error for dataset in chosen for number, entry in enumerate(dataset["files"])
              for error in pin_errors(entry, f"{dataset['id']}: files[{number}]")]
    if errors:
        raise Failure("the manifest is invalid:\n" + "\n".join(f"  {error}" for error in errors))
    counts = {"ok": 0, "absent": 0, "mismatch": 0}
    for dataset in chosen:
        for entry in dataset["files"]:
            status = verify_file(safe_target(data_dir, entry), entry)
            print(f"{status:<16} {entry['path']}")
            counts["mismatch" if status.startswith("MISMATCH") else status] += 1
    total = sum(counts.values())
    print(f"{total} files: {counts['ok']} ok, {counts['absent']} absent, {counts['mismatch']} mismatched")
    failed = counts["mismatch"] > 0 or (require_all and counts["absent"] > 0)
    if counts["absent"] and not require_all:
        print("absent files are not a failure without --require-all; run `fetch` to download them")
    return 1 if failed else 0


def matches_pin(entry: dict) -> Callable[[int, str], str | None]:
    def accept(size: int, digest: str) -> str | None:
        if size != entry["bytes"] or digest != entry["sha256"]:
            return "served bytes differ from the pinned size and SHA-256"
        return None
    return accept


def agrees_with(known_size: object, known_digest: object) -> Callable[[int, str], str | None]:
    # A half-filled pin is kept: the download has to agree with the part that exists.
    def accept(size: int, digest: str) -> str | None:
        if (known_size is not None and size != known_size) or (
                known_digest is not None and digest != known_digest):
            return "download disagrees with the existing pin"
        return None
    return accept


def cmd_fetch(data: dict, data_dir: Path, only: list[str] | None, force: bool) -> int:
    require_valid(data, require_pins=False)
    failures = 0
    for dataset in select(data, only):
        for entry in dataset["files"]:
            if not is_pinned(entry):
                print(f"not pinned       {entry['path']} (a maintainer runs `pin` first)")
                failures += 1
                continue
            try:
                target = safe_target(data_dir, entry)
                if not force and verify_file(target, entry) == "ok":
                    print(f"ok (cached)      {entry['path']}")
                    continue
                size, _ = download(entry["url"], target, entry["bytes"], matches_pin(entry))
            except Failure as error:
                print(f"FAILED           {entry['path']}: {error}")
                failures += 1
                continue
            print(f"fetched          {entry['path']} ({size} bytes)")
    print("fetch failed" if failures else "fetch complete")
    return 1 if failures else 0


def record_pin(manifest: Path, path: str, size: int, digest: str,
               wait: float = LOCK_WAIT_SECONDS) -> bool:
    """Fill the pin fields of path that are still null in the manifest on disk.

    A lock file beside the manifest serialises runs; re-reading inside it keeps a pin another run
    wrote meanwhile. Returns whether the manifest was written.
    """
    lock = Path(str(manifest) + ".lock")
    deadline = time.monotonic() + wait
    while True:
        try:
            os.close(os.open(lock, os.O_CREAT | os.O_EXCL | os.O_WRONLY))
            break
        except FileExistsError:
            if time.monotonic() >= deadline:
                raise Failure(f"{lock}: another run holds the lock; remove it if no run is active") from None
            time.sleep(LOCK_RETRY_SECONDS)
        except OSError as error:
            raise Failure(f"{lock}: cannot create the lock: {error}") from None
    try:
        return _record_pin_locked(manifest, path, size, digest)
    finally:
        _remove(lock)


def _record_pin_locked(manifest: Path, path: str, size: int, digest: str) -> bool:
    data = load_manifest(manifest)
    require_valid(data, require_pins=False)
    entry = next((item for dataset in data["datasets"] for item in dataset["files"]
                  if item["path"] == path), None)
    if entry is None:
        raise Failure(f"{path}: no longer in {manifest}; nothing written")
    filled = False
    for key, value in (("bytes", size), ("sha256", digest)):
        if entry.get(key) is None:
            entry[key] = value
            filled = True
        elif entry[key] != value:
            raise Failure(f"{path}: a pin written meanwhile disagrees with this download; "
                          "kept the pin on disk, run `fetch` to replace the cached file")
    if filled:
        write_manifest(manifest, data)
    return filled


def cmd_pin(data: dict, manifest: Path, data_dir: Path, only: list[str] | None, max_bytes: int) -> int:
    if max_bytes <= 0:
        raise Failure("--max-bytes must be positive")
    require_valid(data, require_pins=False)
    failures = 0
    pinned = 0
    for dataset in select(data, only):
        for entry in dataset["files"]:
            known_size = entry.get("bytes")
            known_digest = entry.get("sha256")
            if known_size is not None and known_digest is not None:
                continue
            try:
                target = safe_target(data_dir, entry)
                size, digest = download(entry["url"], target, known_size or max_bytes,
                                        agrees_with(known_size, known_digest))
                written = record_pin(manifest, entry["path"], size, digest)
            except Failure as error:
                print(f"FAILED  {entry['path']}: {error}")
                failures += 1
                continue
            if written:
                pinned += 1
                print(f"pinned  {entry['path']}: {size} bytes, sha256 {digest}")
            else:
                print(f"kept    {entry['path']}: already pinned on disk by another run")
    if pinned:
        print(f"wrote {pinned} new pins to {manifest}")
    else:
        print("nothing new to pin")
    return 1 if failures else 0


def cmd_table(data: dict, write: str | None, check: str | None) -> int:
    require_valid(data, require_pins=False)
    table = render_table(data)
    if not write and not check:
        sys.stdout.write(table)
        return 0
    path = Path(write or check)
    try:
        current = path.read_text(encoding="utf-8").replace("\r\n", "\n")
    except UnicodeDecodeError as error:
        raise Failure(f"{path}: not valid UTF-8: {error}") from None
    except OSError as error:
        raise Failure(f"{path}: cannot read: {error}") from None
    updated = replace_block(current, table)
    if write:
        if updated != current:
            write_text_atomic(path, updated)
            print(f"updated the pins table in {path}")
        else:
            print(f"the pins table in {path} is current")
        return 0
    if updated != current:
        print(f"the pins table in {path} is out of date: run `table --write {path}`")
        return 1
    print(f"the pins table in {path} is current")
    return 0


# ---------------------------------------------------------------- entry point


def build_parser() -> argparse.ArgumentParser:
    common = argparse.ArgumentParser(add_help=False)
    common.add_argument("--manifest", type=Path, default=DEFAULT_MANIFEST,
                        help="manifest file (default: eval/pins/datasets.json)")
    common.add_argument("--data-dir", type=Path, default=None,
                        help=f"cache directory (default: ${DATA_DIR_ENV} or eval/data)")
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    commands = parser.add_subparsers(dest="command", required=True)

    verify = commands.add_parser("verify", parents=[common], help="check the manifest and the cache, offline")
    verify.add_argument("--require-all", action="store_true", help="fail when a pinned file is absent")
    verify.add_argument("--file", metavar="NAME", help="one pinned filename within a single dataset")
    verify.add_argument("--only", action="append", metavar="ID", help="only this dataset (repeatable)")

    fetch = commands.add_parser("fetch", parents=[common], help="download missing or invalid pinned files")
    fetch.add_argument("--file", metavar="NAME", help="one pinned filename within a single dataset")
    fetch.add_argument("--only", action="append", metavar="ID", help="only this dataset (repeatable)")
    fetch.add_argument("--force", action="store_true", help="download again even when the cached file is valid")

    pin = commands.add_parser("pin", parents=[common], help="fill in empty pins (for a maintainer)")
    pin.add_argument("--only", action="append", metavar="ID", help="only this dataset (repeatable)")
    pin.add_argument("--max-bytes", type=int, default=DEFAULT_MAX_BYTES,
                     help="largest file to download when its size is not pinned (default: 2 GiB)")

    table = commands.add_parser("table", parents=[common], help="render the pins as a Markdown table")
    mode = table.add_mutually_exclusive_group()
    mode.add_argument("--write", metavar="FILE", help="replace the pins block in FILE")
    mode.add_argument("--check", metavar="FILE", help="exit 1 when the pins block in FILE is out of date")
    return parser


def resolve_data_dir(option: Path | None) -> Path:
    if option is not None:
        return option
    from_env = os.environ.get(DATA_DIR_ENV)
    return Path(from_env) if from_env else DEFAULT_DATA_DIR


def main(argv: list[str] | None = None) -> int:
    args = build_parser().parse_args(argv)
    try:
        data = load_manifest(args.manifest)
        data_dir = resolve_data_dir(args.data_dir)
        if getattr(args, "file", None) is not None:
            require_valid(data, require_pins=False)
            if not args.only or len(args.only) != 1:
                raise Failure("--file requires one dataset")
            dataset = select(data, args.only)[0]
            files = [entry for entry in dataset["files"] if entry["path"] == f"{args.only[0]}/{args.file}"]
            if len(files) != 1:
                raise Failure("unknown dataset file")
            data = {**data, "datasets": [{**dataset, "files": files}]}
        if args.command == "verify":
            return cmd_verify(data, data_dir, args.only, args.require_all)
        if args.command == "fetch":
            return cmd_fetch(data, data_dir, args.only, args.force)
        if args.command == "pin":
            return cmd_pin(data, args.manifest, data_dir, args.only, args.max_bytes)
        return cmd_table(data, args.write, args.check)
    except Failure as error:
        print(f"error: {error}", file=sys.stderr)
        return 1
    except OSError as error:
        print(f"error: {error}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main())
