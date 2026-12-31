"""Strict HTTP/1.x framing on a raw socket: limits first, fixed answers, close after each reply."""

from __future__ import annotations

import re
import selectors
import socket
import threading
import time
from collections.abc import Callable
from dataclasses import dataclass
from typing import NoReturn

from analyst.protocol import (
    ERRORS,
    MAX_BODY_BYTES,
    MAX_HEADER_BLOCK_BYTES,
    MAX_REQUEST_LINE_BYTES,
    HttpError,
    error_body,
)

LINGER_BYTES = 327680
BUSY_DRAIN_SECONDS = 1.0
BUSY_DRAIN_SLOTS = 64
RECV_SIZE = 65536
MAX_LENGTH_DIGITS = 64
CR = 0x0D
LF = 0x0A

_HEADER_NAME = re.compile(rb"[!#$%&'*+\-.^_`|~0-9A-Za-z]+")
_CONTROL = re.compile(rb"[\x00-\x08\x0a-\x1f\x7f]")
_DIGITS = re.compile(rb"[0-9]+")
_REQUEST_LINE = re.compile(rb"([!#$%&'*+\-.^_`|~0-9A-Za-z]+) ([\x21-\x7e]+) ([\x21-\x7e]+)")
_ONCE_ONLY = frozenset({"content-length", "authorization", "content-type"})

REASONS = {
    200: "OK",
    202: "Accepted",
    400: "Bad Request",
    401: "Unauthorized",
    404: "Not Found",
    405: "Method Not Allowed",
    408: "Request Timeout",
    413: "Content Too Large",
    429: "Too Many Requests",
    431: "Request Header Fields Too Large",
    500: "Internal Server Error",
    503: "Service Unavailable",
}


class PeerGoneError(Exception):
    """The peer reset the connection; there is nobody to answer."""


class SilentCloseError(Exception):
    """A case the protocol closes without a reply."""


@dataclass(frozen=True)
class Timings:
    """Seconds a connection may take; the tests shorten them."""

    head: float = 5.0
    body: float = 5.0
    linger: float = 2.0
    # A reply is still written when its phase has no time left, within this much.
    write: float = 1.0


class Budget:
    """One clock per connection: reads, the reply and the lingering close all draw on it."""

    def __init__(self, timings: Timings, clock: Callable[[], float] = time.monotonic) -> None:
        self.timings = timings
        self._clock = clock
        self._end = clock() + timings.head

    def start_body(self) -> None:
        self._end = self._clock() + self.timings.body

    def now(self) -> float:
        return self._clock()

    def remaining(self) -> float:
        return self._end - self._clock()


@dataclass(repr=False)
class Request:
    method: str
    target: str
    headers: dict[str, str]
    leftover: bytes
    content_length: int | None


def _bad() -> HttpError:
    return HttpError("invalid_request")


class HeadScanner:
    """Reads the head one byte at a time, so the outcome never depends on how reads were split."""

    def __init__(self) -> None:
        self._buf = bytearray()
        self._pos = 0
        self._line_start = 0
        self._headers_start = -1

    def feed(self, data: bytes) -> Request | None:
        """Take more bytes; a request once the head is whole, None while it is not."""
        buf = self._buf
        buf += data
        while self._pos < len(buf):
            index = self._pos
            byte = buf[index]
            self._pos += 1
            in_line = self._pos - self._line_start
            after_cr = in_line >= 2 and buf[index - 1] == CR
            if (byte == LF) != after_cr:
                # A line feed without its carriage return, or the reverse.
                raise _bad()
            if self._headers_start < 0:
                if in_line > MAX_REQUEST_LINE_BYTES:
                    raise HttpError("headers_too_large")
            else:
                # The blank line that ends the block is not counted.
                ending = in_line == 2 if byte == LF else (in_line == 1 and byte == CR)
                if not ending and self._pos - self._headers_start > MAX_HEADER_BLOCK_BYTES:
                    raise HttpError("headers_too_large")
            if byte != LF:
                continue
            if in_line == 2:
                if self._headers_start < 0:
                    raise SilentCloseError
                return _parse_head(bytes(buf[: index - 1]), bytes(buf[self._pos :]))
            if self._headers_start < 0:
                self._headers_start = self._pos
            self._line_start = self._pos
        return None

    def at_end(self) -> NoReturn:
        """The peer stopped sending before the head was whole."""
        if not self._buf:
            raise SilentCloseError
        # Something arrived and the peer can still read, so it is told.
        raise _bad()


def read_head(sock: socket.socket, budget: Budget) -> Request:
    """Read the request line and headers within the budget."""
    scanner = HeadScanner()
    while True:
        try:
            chunk = _recv(sock, budget.remaining())
        except TimeoutError:
            raise SilentCloseError from None
        except OSError:
            raise PeerGoneError from None
        if not chunk:
            scanner.at_end()
        request = scanner.feed(chunk)
        if request is not None:
            return request


def _parse_head(head: bytes, leftover: bytes) -> Request:
    if _CONTROL.search(head.replace(b"\r\n", b"")):
        raise _bad()
    lines = head.split(b"\r\n")[:-1]
    # A method token and two runs of visible ASCII, one space between: no tab, no other byte.
    first = _REQUEST_LINE.fullmatch(lines[0])
    if first is None:
        raise _bad()
    method, target, version = (part.decode("ascii") for part in first.groups())
    if version not in ("HTTP/1.0", "HTTP/1.1"):
        raise _bad()
    headers: dict[str, str] = {}
    for line in lines[1:]:
        name, colon, value = line.partition(b":")
        if not colon or _HEADER_NAME.fullmatch(name) is None:
            raise _bad()
        key = name.decode("ascii").lower()
        if key in headers and key in _ONCE_ONLY:
            raise _bad()
        headers[key] = value.strip(b" \t").decode("latin-1")
    if "transfer-encoding" in headers:
        raise _bad()
    length = None
    if "content-length" in headers:
        raw = headers["content-length"].encode("latin-1")
        # Judged by its value, leading zeros included, up to a fixed number of digits.
        if _DIGITS.fullmatch(raw) is None or len(raw) > MAX_LENGTH_DIGITS:
            raise _bad()
        length = int(raw)
        # The cap comes before the method, the route and the token: nothing that large is read.
        if length > MAX_BODY_BYTES:
            raise HttpError("payload_too_large")
    if method not in ("GET", "POST"):
        raise HttpError("method_not_allowed")
    if not target.startswith("/"):
        raise _bad()
    return Request(method, target, headers, leftover, length)


def read_body(sock: socket.socket, request: Request, length: int, budget: Budget) -> bytes:
    """Read exactly `length` bytes on a fresh budget; the head parser has checked the cap."""
    budget.start_body()
    body = bytearray(request.leftover[:length])
    while len(body) < length:
        try:
            chunk = _recv(sock, budget.remaining(), length - len(body))
        except TimeoutError:
            raise HttpError("request_timeout") from None
        except OSError:
            raise PeerGoneError from None
        if not chunk:
            # A short body and a half-close: the peer can still read its answer.
            raise _bad()
        body += chunk
    return bytes(body)


def _recv(sock: socket.socket, remaining: float, limit: int = RECV_SIZE) -> bytes:
    if remaining <= 0:
        raise TimeoutError
    sock.settimeout(remaining)
    return sock.recv(min(limit, RECV_SIZE))


def build_response(
    status: int,
    body: bytes,
    content_type: str = "application/json",
    extra: tuple[tuple[str, str], ...] = (),
) -> bytes:
    lines = [
        f"HTTP/1.1 {status} {REASONS[status]}",
        f"Content-Type: {content_type}",
        f"Content-Length: {len(body)}",
        "Connection: close",
        *(f"{name}: {value}" for name, value in extra),
    ]
    return ("\r\n".join(lines) + "\r\n\r\n").encode("ascii") + body


def error_response(error: HttpError) -> tuple[int, bytes]:
    extra: list[tuple[str, str]] = []
    if error.retry_after is not None:
        extra.append(("Retry-After", str(error.retry_after)))
    if error.code == "unauthorized":
        extra.append(("WWW-Authenticate", "Bearer"))
    status = ERRORS[error.code][0]
    return status, build_response(status, error_body(error.code), extra=tuple(extra))


def send(sock: socket.socket, data: bytes, budget: Budget) -> None:
    sock.settimeout(max(budget.remaining(), budget.timings.write))
    sock.sendall(data)


def linger(sock: socket.socket, budget: Budget) -> None:
    """Stop sending, then discard what the client still sends so the close does not reset it."""
    try:
        sock.shutdown(socket.SHUT_WR)
    except OSError:
        return
    # Out of what the read phase has left, never a fresh allowance.
    end_time = budget.now() + min(budget.timings.linger, max(budget.remaining(), 0.0))
    left = LINGER_BYTES
    while left > 0:
        wait = end_time - budget.now()
        if wait <= 0:
            # Nothing is read once the time is up.
            return
        try:
            sock.settimeout(wait)
            # Never more than the cap still allows.
            chunk = sock.recv(min(RECV_SIZE, left))
        except OSError:
            return
        if not chunk:
            return
        left -= len(chunk)


def _start_thread(target: Callable[[], None]) -> threading.Thread:
    thread = threading.Thread(target=target, daemon=True)
    thread.start()
    return thread


def readable(socks: list[socket.socket], timeout: float) -> list[socket.socket]:
    """The sockets with something to read; no limit on how high a descriptor number may be."""
    found: list[socket.socket] = []
    with selectors.DefaultSelector() as selector:
        for sock in socks:
            try:
                selector.register(sock, selectors.EVENT_READ)
            except (OSError, ValueError, KeyError):
                # Closed meanwhile: reading it will say so.
                found.append(sock)
        if len(found) < len(socks):
            for key, _ in selector.select(timeout):
                if isinstance(key.fileobj, socket.socket):
                    found.append(key.fileobj)
    return found


Pending = tuple[socket.socket, float, int]


class BusyDrainer:
    """After a busy 503, one thread discards a bounded amount from a bounded set of sockets."""

    def __init__(
        self,
        on_thread_failure: Callable[[], None] = lambda: None,
        start_thread: Callable[[Callable[[], None]], threading.Thread] = _start_thread,
        clock: Callable[[], float] = time.monotonic,
        watch: Callable[[list[socket.socket], float], list[socket.socket]] = readable,
    ) -> None:
        self._watch = watch
        self._lock = threading.Lock()
        self._pending: list[Pending] = []
        self._closed = False
        self._thread: threading.Thread | None = None
        self._on_thread_failure = on_thread_failure
        self._start_thread = start_thread
        self._clock = clock

    def hand_off(self, sock: socket.socket) -> None:
        try:
            sock.shutdown(socket.SHUT_WR)
            sock.setblocking(False)
        except OSError:
            sock.close()
            return
        with self._lock:
            if self._closed or len(self._pending) >= BUSY_DRAIN_SLOTS:
                sock.close()
                return
            if self._thread is None:
                try:
                    # Started before the socket is kept, so a failure leaves nothing pending.
                    self._thread = self._start_thread(self._run)
                except Exception:
                    sock.close()
                    self._on_thread_failure()
                    return
            self._pending.append((sock, self._clock() + BUSY_DRAIN_SECONDS, LINGER_BYTES))

    def close(self) -> None:
        with self._lock:
            self._closed = True
            for sock, _, _ in self._pending:
                sock.close()
            self._pending = []
            # Read under the lock: the thread clears the field itself when its selector fails.
            thread = self._thread
        if thread is not None:
            thread.join(1.0)

    def sweep(self, pending: list[Pending], ready: list[socket.socket]) -> list[Pending]:
        """Read once from each socket that is ready and in time; return those to keep."""
        keep: list[Pending] = []
        for sock, deadline, allowed in pending:
            left = allowed
            # The clock is read for each socket: past its deadline it is closed unread.
            done = self._clock() >= deadline
            if not done and sock in ready:
                try:
                    chunk = sock.recv(min(RECV_SIZE, left))
                    left -= len(chunk)
                    done = not chunk or left <= 0
                except BlockingIOError:
                    pass
                except OSError:
                    done = True
            if done:
                sock.close()
            else:
                keep.append((sock, deadline, left))
        return keep

    def _run(self) -> None:
        try:
            self._drain()
        except Exception:
            # No selector: what is held is closed, and the next hand-off starts a new thread.
            with self._lock:
                for sock, _, _ in self._pending:
                    sock.close()
                self._pending = []
                self._thread = None

    def _drain(self) -> None:
        while True:
            with self._lock:
                if self._closed:
                    return
                pending = list(self._pending)
            if not pending:
                time.sleep(0.05)
                continue
            keep = self.sweep(pending, self._watch([p[0] for p in pending], 0.05))
            with self._lock:
                if self._closed:
                    for sock, _, _ in keep:
                        sock.close()
                    return
                handed = [p for p in self._pending if p not in pending]
                self._pending = keep + handed
