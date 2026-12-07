"""The command line: run, gate, page."""

from __future__ import annotations

import argparse
import sys
from collections.abc import Sequence
from pathlib import Path

from ._version import __version__
from .errors import InputError

EXIT_OK = 0
EXIT_NOT_MET = 1
EXIT_UNUSABLE = 2
EXIT_UNEXPECTED = 3


def _write(path: Path, text: str) -> None:
    try:
        # Bytes, so the file is the same on every platform.
        path.write_bytes(text.encode("utf-8"))
    except OSError as err:
        raise InputError(f"cannot write the output file ({err.strerror})") from None


def _run(args: argparse.Namespace) -> int:
    # Imported here: only this command needs the scoring libraries.
    from .runner import run_design, to_json

    results = run_design(args.design)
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
    args = _parser().parse_args(argv)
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
