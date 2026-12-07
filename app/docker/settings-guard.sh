#!/bin/sh
# Run before the app or the worker starts, in production and in development alike: settings that
# would only fail later stop the start here. Exits 1 with the reason on standard error.
case "${IMPORT_DEDUP_KEY:-}" in
  '' | change-me*)
    echo "IMPORT_DEDUP_KEY is empty or still change-me: set it in the settings file" >&2
    exit 1
    ;;
esac
if [ "${#IMPORT_DEDUP_KEY}" -lt 32 ]; then
  echo "IMPORT_DEDUP_KEY must be at least 32 characters" >&2
  exit 1
fi
if [ "${BRIDGE_TOKEN:-}" = "${ANALYST_TOKEN:-}" ]; then
  echo "BRIDGE_TOKEN and ANALYST_TOKEN must differ" >&2
  exit 1
fi
