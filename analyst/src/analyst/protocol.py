"""Fixed error answers and request validation for protocol v1."""

from __future__ import annotations

import json
import math
import re
from dataclasses import dataclass

from analyst import tasks

MAX_BODY_BYTES = 262144
MAX_REQUEST_LINE_BYTES = 8192
MAX_HEADER_BLOCK_BYTES = 16384
DEFAULT_TIMEOUT_MS = 30000
MIN_TIMEOUT_MS = 100
MAX_TIMEOUT_MS = 300000
MAX_KEY_LENGTH = 128

_KEY_CHARS = re.compile(r"[\x21-\x7e]+")

# code -> (status, fixed message)
ERRORS: dict[str, tuple[int, str]] = {
    "invalid_request": (400, "Request does not match the task contract"),
    "unauthorized": (401, "Missing or invalid bearer token"),
    "not_found": (404, "Not found"),
    "method_not_allowed": (405, "Only GET and POST are supported"),
    "request_timeout": (408, "Request body was not received in time"),
    "payload_too_large": (413, "Request body exceeds its limit"),
    "capacity_exceeded": (429, "The service is at capacity"),
    "headers_too_large": (431, "Request line or header block exceeds its limit"),
    "internal_error": (500, "Internal error"),
    "draining": (503, "The service is stopping"),
    "service_busy": (503, "All connections are in use"),
}

JOB_ERRORS: dict[str, str] = {
    "task_failed": "The task failed",
    "worker_crashed": "The worker process ended during the job",
    "deadline_exceeded": "The job did not finish within its deadline",
    "service_restarted": "The service stopped before the job finished",
}


class HttpError(Exception):
    """An answer with a fixed body; `retry_after` adds the header."""

    def __init__(self, code: str, retry_after: int | None = None) -> None:
        super().__init__(code)
        self.code = code
        self.retry_after = retry_after


def error_body(code: str) -> bytes:
    return dump({"error": {"code": code, "message": ERRORS[code][1]}})


def job_error(code: str) -> dict[str, object]:
    return {"code": code, "message": JOB_ERRORS[code]}


def dump(value: object) -> bytes:
    return json.dumps(value, separators=(",", ":")).encode()


def _no_duplicates(pairs: list[tuple[str, object]]) -> dict[str, object]:
    result: dict[str, object] = {}
    for key, value in pairs:
        if key in result:
            raise ValueError("duplicate key")
        result[key] = value
    return result


def _no_constant(_: str) -> object:
    raise ValueError("not JSON")


def _finite(text: str) -> float:
    number = float(text)
    if not math.isfinite(number):
        raise ValueError("not finite")
    return number


def strict_json(body: bytes) -> object:
    return json.loads(
        body.decode("utf-8"),
        object_pairs_hook=_no_duplicates,
        parse_constant=_no_constant,
        parse_float=_finite,
    )


def parse_object(body: bytes) -> dict[str, object]:
    """Strict UTF-8 JSON with unique keys; anything but an object is refused."""
    try:
        value = strict_json(body)
    except (ValueError, RecursionError):
        raise HttpError("invalid_request") from None
    if not isinstance(value, dict):
        raise HttpError("invalid_request")
    return value


@dataclass(frozen=True, repr=False)
class Submission:
    task: str
    payload: tasks.JsonObject
    timeout_ms: int
    key: str | None


def parse_submission(body: bytes, test_tasks: bool) -> Submission:
    data = parse_object(body)
    if not set(data) <= {"task", "input", "timeout_ms", "idempotency_key"}:
        raise HttpError("invalid_request")
    task = data.get("task")
    payload = data.get("input")
    timeout = data.get("timeout_ms", DEFAULT_TIMEOUT_MS)
    key = data.get("idempotency_key")
    if not isinstance(task, str) or not isinstance(payload, dict):
        raise HttpError("invalid_request")
    if (
        not isinstance(timeout, int)
        or isinstance(timeout, bool)
        or not MIN_TIMEOUT_MS <= timeout <= MAX_TIMEOUT_MS
    ):
        raise HttpError("invalid_request")
    if "idempotency_key" in data and (
        not isinstance(key, str) or len(key) > MAX_KEY_LENGTH or _KEY_CHARS.fullmatch(key) is None
    ):
        raise HttpError("invalid_request")
    try:
        checked = tasks.validate(task, payload, test_tasks)
    except tasks.InvalidInputError:
        raise HttpError("invalid_request") from None
    return Submission(task, checked, timeout, key if isinstance(key, str) else None)
