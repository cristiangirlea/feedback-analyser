"""Requests and the answer each must get, however the bytes are split into reads."""

from __future__ import annotations

from analyst.protocol import MAX_BODY_BYTES
from support import AUTH, JSON_HEADERS

LINE = b"GET /healthz HTTP/1.1\r\n"
HEALTH = LINE + AUTH + b"\r\n"
PADDING = b"".join(b"X-Pad-%03d: " % i + b"a" * 90 + b"\r\n" for i in range(200))
SUBMISSION = b'{"task":"test.delay","input":{"delay_ms":0}}'
ZEROS = "0" * 32


def post(headers: bytes, body: bytes = b"", path: bytes = b"/v1/jobs") -> bytes:
    return b"POST " + path + b" HTTP/1.1\r\n" + AUTH + headers + b"\r\n" + body


def json_post(body: bytes, path: bytes = b"/v1/jobs") -> bytes:
    return post(JSON_HEADERS + f"Content-Length: {len(body)}\r\n".encode(), body, path)


def with_length(value: bytes) -> bytes:
    return post(JSON_HEADERS + b"Content-Length: " + value + b"\r\n", b"{}")


def get_with(headers: bytes, path: bytes = b"/healthz") -> bytes:
    return b"GET " + path + b" HTTP/1.1\r\n" + headers + b"\r\n"


def at_cap(extra: int = 0) -> bytes:
    """A valid submission padded with spaces to the body cap, plus `extra` bytes."""
    padding = b" " * (MAX_BODY_BYTES + extra - len(SUBMISSION))
    return SUBMISSION[:-1] + padding + SUBMISSION[-1:]


# name, bytes, status, error code (None where the answer is not an error)
Case = tuple[str, bytes, int, str | None]

VALID: list[Case] = [
    ("health", HEALTH, 200, None),
    ("old version", b"GET /healthz HTTP/1.0\r\n" + AUTH + b"\r\n", 200, None),
    ("metrics", get_with(AUTH, b"/metrics"), 200, None),
    ("other headers", get_with(b"Host: x\r\nX-Empty:\r\nX-Tab: a\tb\r\n" + AUTH), 200, None),
    ("lower-case names", get_with(AUTH.lower()), 200, None),
    ("zero length on a GET", get_with(AUTH + b"Content-Length: 0\r\n"), 200, None),
    (
        "sixteen zeros on a GET",
        get_with(AUTH + b"Content-Length: " + b"0" * 16 + b"\r\n"),
        200,
        None,
    ),
    (
        "sixty-four zeros on a GET",
        get_with(AUTH + b"Content-Length: " + b"0" * 64 + b"\r\n"),
        200,
        None,
    ),
    (
        "a length padded with zeros",
        post(JSON_HEADERS + b"Content-Length: " + b"0" * 62 + b"44\r\n", SUBMISSION),
        202,
        None,
    ),
    ("unknown job", get_with(AUTH, b"/v1/jobs/" + ZEROS.encode()), 404, "not_found"),
    ("unknown route", get_with(AUTH, b"/nothing"), 404, "not_found"),
    ("query string", get_with(AUTH, b"/healthz?x=1"), 404, "not_found"),
    ("no token", get_with(b"Host: x\r\n"), 401, "unauthorized"),
    ("submission", json_post(SUBMISSION), 202, None),
    (
        "submission with a charset",
        post(
            b"content-type: Application/JSON; charset=utf-8\r\n"
            + f"content-length: {len(SUBMISSION)}\r\n".encode(),
            SUBMISSION,
        ),
        202,
        None,
    ),
    ("submission at the cap", json_post(at_cap()), 202, None),
    (
        "cancel of an unknown job",
        json_post(b"{}", f"/v1/jobs/{ZEROS}/cancel".encode()),
        404,
        "not_found",
    ),
    ("post to an unknown route", json_post(b"{}", b"/metrics"), 404, "not_found"),
]

MALFORMED: list[Case] = [
    ("bare line feeds", b"GET /healthz HTTP/1.1\nHost: x\n\n", 400, "invalid_request"),
    ("a bare line feed alone", b"\n", 400, "invalid_request"),
    ("a leading carriage return", b"\rGET /healthz HTTP/1.1\r\n\r\n", 400, "invalid_request"),
    ("garbage line", b"GARBAGE\r\n\r\n", 400, "invalid_request"),
    ("two parts", b"GET /healthz\r\n\r\n", 400, "invalid_request"),
    ("four parts", b"GET /healthz HTTP/1.1 extra\r\n\r\n", 400, "invalid_request"),
    ("double space", b"GET  /healthz HTTP/1.1\r\n\r\n", 400, "invalid_request"),
    ("second space run", b"GET /healthz  HTTP/1.1\r\n" + AUTH + b"\r\n", 400, "invalid_request"),
    ("leading space", b" GET /healthz HTTP/1.1\r\n" + AUTH + b"\r\n", 400, "invalid_request"),
    ("trailing space", b"GET /healthz HTTP/1.1 \r\n" + AUTH + b"\r\n", 400, "invalid_request"),
    (
        "tab after the target",
        b"GET /healthz\t HTTP/1.1\r\n" + AUTH + b"\r\n",
        400,
        "invalid_request",
    ),
    ("tab for a space", b"GET\t/healthz HTTP/1.1\r\n" + AUTH + b"\r\n", 400, "invalid_request"),
    ("tab in the method", b"G\tET /healthz HTTP/1.1\r\n" + AUTH + b"\r\n", 400, "invalid_request"),
    ("tab in the target", b"GET /heal\tthz HTTP/1.1\r\n" + AUTH + b"\r\n", 400, "invalid_request"),
    ("control byte in the method", b"G\x01ET /healthz HTTP/1.1\r\n\r\n", 400, "invalid_request"),
    ("delete byte in the target", b"GET /healthz\x7f HTTP/1.1\r\n\r\n", 400, "invalid_request"),
    ("version 2", b"GET /healthz HTTP/2.0\r\n\r\n", 400, "invalid_request"),
    ("version 0.9", b"GET /healthz HTTP/0.9\r\n\r\n", 400, "invalid_request"),
    ("target without slash", b"GET healthz HTTP/1.1\r\n\r\n", 400, "invalid_request"),
    ("non-ASCII target", "GET /hé HTTP/1.1\r\n\r\n".encode(), 400, "invalid_request"),
    ("unknown method", b"BREW /healthz HTTP/1.1\r\n\r\n", 405, "method_not_allowed"),
    ("delete", b"DELETE /v1/jobs HTTP/1.1\r\n\r\n", 405, "method_not_allowed"),
    ("lower-case method", b"get /healthz HTTP/1.1\r\n\r\n", 405, "method_not_allowed"),
    (
        "method of token punctuation",
        b"M-GET.x /healthz HTTP/1.1\r\n\r\n",
        405,
        "method_not_allowed",
    ),
    (
        "method that is no token",
        b"G@T /healthz HTTP/1.1\r\n" + AUTH + b"\r\n",
        400,
        "invalid_request",
    ),
    ("method with a slash", b"GET/ /healthz HTTP/1.1\r\n" + AUTH + b"\r\n", 400, "invalid_request"),
    ("header without colon", LINE + b"Broken\r\n\r\n", 400, "invalid_request"),
    ("empty header name", LINE + b": x\r\n\r\n", 400, "invalid_request"),
    ("space before colon", LINE + b"Name : x\r\n\r\n", 400, "invalid_request"),
    ("folded header", LINE + b"Host: x\r\n folded\r\n\r\n", 400, "invalid_request"),
    ("control byte in value", LINE + b"X-A: a\x01b\r\n\r\n", 400, "invalid_request"),
    ("null byte in value", LINE + b"X-A: a\x00b\r\n\r\n", 400, "invalid_request"),
    ("lone carriage return", LINE + b"X-A: a\rb\r\n\r\n", 400, "invalid_request"),
    ("carriage return ends a header", LINE + b"X-A: a\r\r\n\r\n", 400, "invalid_request"),
    (
        "malformed length on a GET",
        LINE + AUTH + b"Content-Length: abc\r\n\r\n",
        400,
        "invalid_request",
    ),
    ("body on a GET", LINE + AUTH + b"Content-Length: 2\r\n\r\n{}", 400, "invalid_request"),
    ("length letters", with_length(b"abc"), 400, "invalid_request"),
    ("length negative", with_length(b"-1"), 400, "invalid_request"),
    ("length signed", with_length(b"+2"), 400, "invalid_request"),
    ("length with space", with_length(b"1 2"), 400, "invalid_request"),
    ("length empty", with_length(b""), 400, "invalid_request"),
    ("length list", with_length(b"2, 2"), 400, "invalid_request"),
    (
        "length repeated",
        post(JSON_HEADERS + b"Content-Length: 2\r\nContent-Length: 2\r\n", b"{}"),
        400,
        "invalid_request",
    ),
    (
        "chunked",
        post(JSON_HEADERS + b"Transfer-Encoding: chunked\r\n", b"0\r\n\r\n"),
        400,
        "invalid_request",
    ),
    (
        "empty transfer encoding",
        post(JSON_HEADERS + b"Transfer-Encoding:\r\nContent-Length: 2\r\n", b"{}"),
        400,
        "invalid_request",
    ),
    (
        "transfer encoding in odd case",
        post(JSON_HEADERS + b"tRaNsFeR-eNcOdInG: chunked\r\n", b"0\r\n\r\n"),
        400,
        "invalid_request",
    ),
    ("no length", post(JSON_HEADERS), 400, "invalid_request"),
    ("no content type", post(b"Content-Length: 2\r\n", b"{}"), 400, "invalid_request"),
    (
        "wrong content type",
        post(b"Content-Type: text/plain\r\nContent-Length: 2\r\n", b"{}"),
        400,
        "invalid_request",
    ),
    ("truncated JSON", json_post(b"{"), 400, "invalid_request"),
    ("array", json_post(b"[]"), 400, "invalid_request"),
    ("string", json_post(b'"x"'), 400, "invalid_request"),
    ("null", json_post(b"null"), 400, "invalid_request"),
    ("empty body", json_post(b""), 400, "invalid_request"),
    ("duplicate keys", json_post(b'{"task":"a","task":"b"}'), 400, "invalid_request"),
    ("not a number", json_post(b'{"timeout_ms":NaN}'), 400, "invalid_request"),
    ("invalid UTF-8", json_post(b'{"task":"\xff\xfe"}'), 400, "invalid_request"),
    ("deep nesting", json_post(b"[" * 100000), 400, "invalid_request"),
    ("missing task", json_post(b'{"input":{}}'), 400, "invalid_request"),
    ("unknown task", json_post(b'{"task":"nope","input":{}}'), 400, "invalid_request"),
    (
        "unknown key",
        json_post(b'{"task":"test.delay","input":{"delay_ms":1},"x":1}'),
        400,
        "invalid_request",
    ),
    (
        "delay out of range",
        json_post(b'{"task":"test.delay","input":{"delay_ms":99999}}'),
        400,
        "invalid_request",
    ),
    (
        "delay as boolean",
        json_post(b'{"task":"test.delay","input":{"delay_ms":true}}'),
        400,
        "invalid_request",
    ),
    (
        "timeout too small",
        json_post(b'{"task":"test.delay","input":{"delay_ms":1},"timeout_ms":99}'),
        400,
        "invalid_request",
    ),
    (
        "null idempotency key",
        json_post(b'{"task":"test.delay","input":{"delay_ms":1},"idempotency_key":null}'),
        400,
        "invalid_request",
    ),
    (
        "idempotency key with a space",
        json_post(b'{"task":"test.delay","input":{"delay_ms":1},"idempotency_key":"a b"}'),
        400,
        "invalid_request",
    ),
    (
        "idempotency key too long",
        json_post(
            b'{"task":"test.delay","input":{"delay_ms":1},"idempotency_key":"' + b"k" * 129 + b'"}'
        ),
        400,
        "invalid_request",
    ),
    (
        "post to an unknown route that is not JSON",
        json_post(b"x", b"/metrics"),
        400,
        "invalid_request",
    ),
    (
        "cancel with a member",
        json_post(b'{"x":1}', f"/v1/jobs/{ZEROS}/cancel".encode()),
        400,
        "invalid_request",
    ),
    ("body one over the cap", json_post(at_cap(1)), 413, "payload_too_large"),
    (
        "declared over the cap, not sent",
        post(JSON_HEADERS + b"Content-Length: 262145\r\n"),
        413,
        "payload_too_large",
    ),
    (
        "over the cap without a token",
        b"POST /v1/jobs HTTP/1.1\r\nContent-Length: 262145\r\n\r\n",
        413,
        "payload_too_large",
    ),
    (
        "over the cap on a GET",
        LINE + AUTH + b"Content-Length: 262145\r\n\r\n",
        413,
        "payload_too_large",
    ),
    (
        "over the cap on an unknown method",
        b"BREW / HTTP/1.1\r\nContent-Length: 262145\r\n\r\n",
        413,
        "payload_too_large",
    ),
    ("length with too many digits", with_length(b"1000000000000000"), 413, "payload_too_large"),
    ("sixty-four digits over the cap", with_length(b"9" * 64), 413, "payload_too_large"),
    (
        "zeros before a length over the cap",
        with_length(b"0" * 58 + b"262145"),
        413,
        "payload_too_large",
    ),
    ("sixty-five digits", with_length(b"0" * 63 + b"02"), 400, "invalid_request"),
    (
        "length of five thousand digits",
        LINE + b"Content-Length: " + b"9" * 5000 + b"\r\n\r\n",
        400,
        "invalid_request",
    ),
    ("header block over its limit", LINE + PADDING + b"\r\n", 431, "headers_too_large"),
    ("header block that never ends", LINE + PADDING, 431, "headers_too_large"),
    (
        "request line over its limit",
        b"GET /" + b"a" * 9000 + b" HTTP/1.1\r\n\r\n",
        431,
        "headers_too_large",
    ),
    ("request line that never ends", b"G" * 20000, 431, "headers_too_large"),
]

# What the protocol closes without a reply, once the peer has stopped sending.
SILENT: list[tuple[str, bytes]] = [
    ("nothing at all", b""),
    ("an empty request line", b"\r\n"),
    ("an empty request line, then a request", b"\r\n" + HEALTH),
]

# Cut short by the peer's half-close: it can still read, so it is answered.
CUT_SHORT: list[tuple[str, bytes]] = [
    ("a lone carriage return", b"\r"),
    ("half a request line", b"GET /hea"),
    ("a request line without its line feed", b"GET /healthz HTTP/1.1\r"),
    ("headers without the blank line", LINE + AUTH),
    ("a short body", post(JSON_HEADERS + b"Content-Length: 10\r\n", b'{"a"')),
]
