"""The command line: run, gate, page."""

from __future__ import annotations

import argparse
import contextlib
import os
import secrets
import stat
import sys
from collections.abc import Sequence
from importlib import import_module
from pathlib import Path

from ._version import __version__
from .errors import InputError

EXIT_OK = 0
EXIT_NOT_MET = 1
EXIT_UNUSABLE = 2
EXIT_UNEXPECTED = 3


def _write(path: Path, text: str) -> None:
    """Write beside the target and rename over it, so a failed write leaves no partial file."""
    # Bytes, so the file is the same on every platform; encoded first, so a failure leaves nothing.
    data = text.encode("utf-8")
    temporary = path.parent / f".{path.name}.{secrets.token_hex(8)}.tmp"
    created = False
    try:
        try:
            mode: int | None = stat.S_IMODE(os.stat(path).st_mode)
        except FileNotFoundError:
            mode = None
        # Created like a plain write, so the process umask applies and is never changed; over an
        # existing output, no more open than it from the start.
        flags = os.O_WRONLY | os.O_CREAT | os.O_EXCL | getattr(os, "O_BINARY", 0)
        handle = os.open(temporary, flags, 0o666 if mode is None else mode)
        created = True
        with os.fdopen(handle, "wb") as stream:
            stream.write(data)
            stream.flush()
            os.fsync(stream.fileno())
        if mode is not None:
            # A replaced output keeps the mode it had.
            os.chmod(temporary, mode)
        os.replace(temporary, path)
        created = False
    except OSError as err:
        raise InputError(
            f"cannot write the output file ({err.strerror or type(err).__name__})"
        ) from None
    finally:
        if created:
            _remove(temporary)


def _remove(path: Path) -> None:
    """Delete a temporary file, also one made read-only by the mode it was created with."""
    with contextlib.suppress(OSError):
        try:
            os.unlink(path)
        except PermissionError:
            if os.name != "nt":
                raise
            # Windows refuses to delete a read-only file until its read-only attribute is cleared.
            os.chmod(path, stat.S_IWRITE)
            os.unlink(path)


def _load_judge(spec: str) -> object:
    """Import MODULE and return its ATTRIBUTE: a judge object the caller wrote."""
    module_name, _, attribute = spec.partition(":")
    if not module_name or not attribute:
        raise InputError(f"--judge must be MODULE:ATTRIBUTE, found {spec!r}")
    try:
        found: object = import_module(module_name)
    except ImportError as err:
        raise InputError(
            f"cannot import the judge module {module_name!r} ({type(err).__name__})"
        ) from None
    for part in attribute.split("."):
        # One lookup per part: a lazy attribute may build a new object on every access.
        try:
            found = getattr(found, part)
        except AttributeError:
            raise InputError(f"the judge module {module_name!r} has no {attribute!r}") from None
    return found


def _run(args: argparse.Namespace) -> int:
    # Imported here: only this command needs the scoring libraries.
    from .judge import Judge
    from .runner import run_design, to_json

    judge = None
    if args.judge is not None:
        loaded = _load_judge(args.judge)
        if not isinstance(loaded, Judge):
            raise InputError(f"{args.judge} is not a judge: it needs an identity and a call")
        judge = loaded
    results = run_design(args.design, judge, args.judge_cache)
    _write(args.out, to_json(results))
    print(f"scored {results['counts']['systems']} system(s) on {results['counts']['items']} items")
    return EXIT_OK


def _gate(args: argparse.Namespace) -> int:
    from .gate import compare

    outcomes = compare(args.results, args.thresholds)
    for outcome in outcomes:
        print(outcome.line)
    return EXIT_OK if all(outcome.passed for outcome in outcomes) else EXIT_NOT_MET


def _page(args: argparse.Namespace) -> int:
    from .files import read_json
    from .page import build_page

    name = str(args.results)
    results, _ = read_json(args.results, name, exact_numbers=True)
    _write(args.out, build_page(results, name))
    return EXIT_OK


def _parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(
        prog="scorefiles", description="Score prediction files against reference files."
    )
    parser.add_argument("--version", action="version", version=__version__)
    commands = parser.add_subparsers(dest="command", required=True)

    run = commands.add_parser("run", help="score the systems of a design file")
    run.add_argument("design", type=Path, help="the design file (JSON)")
    run.add_argument("--out", type=Path, required=True, help="where to write the results (JSON)")
    run.add_argument(
        "--judge-cache", type=Path, help="the folder of cached judge calls, for judged measures"
    )
    run.add_argument(
        "--judge",
        metavar="MODULE:ATTRIBUTE",
        help="the judge object to import; without it the run scores from the cache alone",
    )
    run.set_defaults(handler=_run)

    gate = commands.add_parser("gate", help="compare a results file with a thresholds file")
    gate.add_argument("results", type=Path, help="a results file written by run")
    gate.add_argument("thresholds", type=Path, help="the thresholds file (JSON)")
    gate.set_defaults(handler=_gate)

    page = commands.add_parser("page", help="build a results page from a results file")
    page.add_argument("results", type=Path, help="a results file written by run")
    page.add_argument("--out", type=Path, required=True, help="where to write the page (Markdown)")
    page.set_defaults(handler=_page)
    return parser


def main(argv: Sequence[str] | None = None) -> int:
    parser = _parser()
    args = parser.parse_args(argv)
    if getattr(args, "judge", None) is not None and args.judge_cache is None:
        parser.error("--judge needs --judge-cache: every judge call goes through the cache")
    try:
        code: int = args.handler(args)
    except InputError as err:
        print(f"error: {err}", file=sys.stderr)
        return EXIT_UNUSABLE
    except Exception as err:
        # A fault of the program is never a pass and never a traceback.
        print(f"error: unexpected failure ({type(err).__name__})", file=sys.stderr)
        return EXIT_UNEXPECTED
    return code
