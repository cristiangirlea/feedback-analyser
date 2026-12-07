"""Start the service: python -m analyst."""

from __future__ import annotations

import os
import sys

from analyst.server import Service
from analyst.settings import SettingsError, load_settings


def main() -> int:
    try:
        settings = load_settings(os.environ)
    except SettingsError as error:
        print(f"analyst: {error}", file=sys.stderr)
        return 2
    # Worker processes inherit the environment, so the token leaves it before any starts.
    os.environ.pop("ANALYST_TOKEN", None)
    return Service(settings, sys.stderr).run()


if __name__ == "__main__":
    sys.exit(main())
