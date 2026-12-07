"""Container health check: GET /healthz with the service's own token, using the standard library."""

from __future__ import annotations

import http.client
import ipaddress
import os
import sys

from analyst.settings import Settings, SettingsError, load_settings

TIMEOUT_SECONDS = 2.0


def target(settings: Settings) -> tuple[str, int]:
    """Where the service listens; a wildcard address is reached on loopback of its family."""
    address = ipaddress.ip_address(settings.host)
    if address.is_unspecified:
        return ("::1" if address.version == 6 else "127.0.0.1"), settings.port
    return settings.host, settings.port


def main() -> int:
    try:
        settings = load_settings(os.environ)
        host, port = target(settings)
        connection = http.client.HTTPConnection(host, port, timeout=TIMEOUT_SECONDS)
        connection.request("GET", "/healthz", headers={"Authorization": f"Bearer {settings.token}"})
        return 0 if connection.getresponse().status == 200 else 1
    except (SettingsError, OSError, http.client.HTTPException):
        return 1


if __name__ == "__main__":
    sys.exit(main())
