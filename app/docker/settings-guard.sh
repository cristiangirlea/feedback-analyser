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
# The model server. With no LLM_BASE_URL set, the `llm` profile's server is used when its name
# resolves, and its key must be fit to use. The line printed on standard output is for the start
# command to evaluate; a value set in LLM_BASE_URL wins and prints nothing.
if [ -z "${LLM_BASE_URL:-}" ] && getent hosts llm >/dev/null 2>&1; then
  case "${LLM_API_KEY:-}" in
    '' | change-me*)
      echo "LLM_API_KEY is empty or still change-me: set it in the settings file" >&2
      exit 1
      ;;
    *,*)
      echo "LLM_API_KEY must not contain a comma" >&2
      exit 1
      ;;
  esac
  if [ "${#LLM_API_KEY}" -lt 32 ]; then
    echo "LLM_API_KEY must be at least 32 characters" >&2
    exit 1
  fi
  echo "export LLM_BASE_URL=http://llm:8080/v1"
fi
