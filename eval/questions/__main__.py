import argparse
import csv
import subprocess
import sys
from pathlib import Path

from . import DEFAULT_OUT, Invalid, private_folder
from .build import blind, build
from .prepare import corpus, recipes
from .sheets import sheet
from .verify import verify


class Parser(argparse.ArgumentParser):
    def error(self, message):
        raise Invalid("invalid arguments")


def main(argv=None):
    parser = Parser()
    steps = parser.add_subparsers(required=True)
    for step in (corpus, recipes, sheet, blind, build, verify):
        command = steps.add_parser(step.__name__)
        command.set_defaults(step=step)
        command.add_argument("--private", type=Path, required=step is not verify)
        if step in (build, verify):
            command.add_argument("--out", type=Path, default=DEFAULT_OUT)
        if step is corpus:
            command.add_argument("--data", type=Path, required=True)
        if step is recipes:
            for option in ("--endpoint", "--judge-endpoint"):
                command.add_argument(option, required=True)
            for option in ("--generator", "--judge"):
                command.add_argument(option, nargs=3, metavar=("ID", "SHA256", "FAMILY"), required=True)
    try:
        args = parser.parse_args(argv)
        if args.private is not None:
            args.private = private_folder(args.private)
        args.step(args)
        return 0
    except Invalid as error:
        print(error, file=sys.stderr)
    except (OSError, ValueError, TypeError, KeyError, RuntimeError, csv.Error, subprocess.SubprocessError):
        print("invalid input or file operation failed", file=sys.stderr)
    return 1


if __name__ == "__main__":
    raise SystemExit(main())
