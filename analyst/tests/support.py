"""A small raw-socket client, so the tests speak to the real server exactly as bytes."""

from __future__ import annotations

import contextlib
import json
import random
import re
import socket
import time
from collections.abc import Callable
from dataclasses import dataclass
from typing import Any

from analyst import tasks

TOKEN = "test-token-" + "x" * 30
AUTH = f"Authorization: Bearer {TOKEN}\r\n".encode("ascii")
JSON_HEADERS = b"Content-Type: application/json\r\n"


@dataclass
class Response:
    status: int
    headers: dict[str, str]
    body: bytes

    def json(self) -> dict[str, Any]:
        value = json.loads(self.body)
        assert isinstance(value, dict)
        return value


def _complete(buf: bytes) -> bool:
    head, separator, body = buf.partition(b"\r\n\r\n")
    if not separator:
        return False
    found = re.search(rb"(?i)content-length: (\d+)", head)
    return found is not None and len(body) >= int(found.group(1))


def exchange(port: int, data: bytes, timeout: float = 3.0, host: str = "127.0.0.1") -> bytes:
    """Send bytes, return what came back; stops as soon as one whole response has arrived."""
    received = b""
    with socket.create_connection((host, port), timeout=timeout) as sock:
        with contextlib.suppress(OSError):
            sock.sendall(data)
        while not _complete(received):
            try:
                chunk = sock.recv(65536)
            except OSError:
                break
            if not chunk:
                break
            received += chunk
    return received


def read_to_end(sock: socket.socket) -> tuple[bytes, bool]:
    """Everything until the server closes, and whether that close was clean, not a reset."""
    received = b""
    while True:
        try:
            chunk = sock.recv(65536)
        except OSError:
            return received, False
        if not chunk:
            return received, True
        received += chunk


def converse(
    port: int, parts: list[bytes], *, pause: float = 0.0, half_close: bool = True
) -> tuple[bytes, bool]:
    """Send the parts as separate writes, then read until the server closes the connection."""
    with socket.create_connection(("127.0.0.1", port), timeout=10) as sock:
        sock.setsockopt(socket.IPPROTO_TCP, socket.TCP_NODELAY, 1)
        try:
            for index, part in enumerate(parts):
                if index and pause:
                    time.sleep(pause)
                sock.sendall(part)
            if half_close:
                sock.shutdown(socket.SHUT_WR)
        except OSError:
            return b"", False
        return read_to_end(sock)


def parse(raw: bytes) -> Response:
    head, separator, body = raw.partition(b"\r\n\r\n")
    assert separator, f"no complete response: {raw[:80]!r}"
    lines = head.decode("latin-1").split("\r\n")
    headers = {}
    for line in lines[1:]:
        name, _, value = line.partition(":")
        headers[name.lower()] = value.strip()
    return Response(int(lines[0].split(" ")[1]), headers, body)


def only_response(raw: bytes) -> Response:
    """Parse a stream that must hold exactly one response and nothing after it."""
    response = parse(raw)
    assert len(response.body) == int(response.headers["content-length"]), raw[-80:]
    assert raw.count(b"HTTP/1.1 ") == 1
    return response


def request(
    port: int,
    method: str,
    path: str,
    body: bytes | None = None,
    *,
    token: str | None = TOKEN,
    content_type: bool = True,
    host: str = "127.0.0.1",
) -> Response:
    head = f"{method} {path} HTTP/1.1\r\nHost: test\r\n".encode("ascii")
    if token is not None:
        head += f"Authorization: Bearer {token}\r\n".encode("ascii")
    if body is not None:
        if content_type:
            head += JSON_HEADERS
        head += f"Content-Length: {len(body)}\r\n".encode("ascii")
    return parse(exchange(port, head + b"\r\n" + (body or b""), host=host))


def post_json(port: int, path: str, value: object, **kwargs: Any) -> Response:
    return request(port, "POST", path, json.dumps(value).encode(), **kwargs)


def submit(port: int, task: str, payload: dict[str, object], **extra: object) -> Response:
    return post_json(port, "/v1/jobs", {"task": task, "input": payload, **extra})


def delay(port: int, milliseconds: int, **extra: object) -> str:
    response = submit(port, "test.delay", {"delay_ms": milliseconds}, **extra)
    assert response.status == 202, response.body
    return str(response.json()["id"])


def hold(port: int, name: str, **extra: object) -> str:
    """Submit a job that runs until `release(name)`."""
    response = submit(port, "test.hold", {"name": name}, **extra)
    assert response.status == 202, response.body
    return str(response.json()["id"])


def release(name: str) -> None:
    tasks.release_file(name).touch()


def job(port: int, job_id: str) -> dict[str, Any]:
    response = request(port, "GET", f"/v1/jobs/{job_id}")
    assert response.status == 200
    return response.json()


def wait_until(condition: Callable[[], bool], what: str, timeout: float = 10.0) -> None:
    """A bounded poll: what another thread or process publishes is waited for, never assumed."""
    end = time.monotonic() + timeout
    while not condition():
        assert time.monotonic() < end, f"timed out waiting for {what}"
        time.sleep(0.01)


def wait_status(port: int, job_id: str, wanted: set[str], timeout: float = 10.0) -> dict[str, Any]:
    end = time.monotonic() + timeout
    while True:
        snapshot = job(port, job_id)
        if snapshot["status"] in wanted:
            return snapshot
        assert time.monotonic() < end, f"job stayed {snapshot['status']}"
        time.sleep(0.02)


def wait_ready(port: int, timeout: float = 30.0, host: str = "127.0.0.1") -> None:
    end = time.monotonic() + timeout
    while True:
        try:
            if request(port, "GET", "/readyz", host=host).status == 200:
                return
        except (AssertionError, OSError):
            pass
        assert time.monotonic() < end, "service did not become ready"
        time.sleep(0.05)


def metric(port: int, series: str) -> float:
    """The value of one series line, matched on its name and labels exactly."""
    text = request(port, "GET", "/metrics").body.decode()
    for line in text.splitlines():
        if line.startswith(series + " "):
            return float(line.rsplit(" ", 1)[1])
    raise AssertionError(f"no series {series}")


def wait_metric(port: int, series: str, value: float, timeout: float = 10.0) -> None:
    wait_until(lambda: metric(port, series) == value, f"{series} == {value}", timeout)


def free_port(host: str = "127.0.0.1") -> int:
    """A port nothing listens on, below the range the kernel hands to outgoing connections."""
    family = socket.AF_INET6 if ":" in host else socket.AF_INET
    for _ in range(200):
        port = random.randint(20000, 30000)  # noqa: S311
        with socket.socket(family, socket.SOCK_STREAM) as probe:
            try:
                probe.bind((host, port))
            except OSError:
                continue
            return port
    raise AssertionError("no free port found")


class Clock:
    """A clock that moves only when the test, or a scripted wait, moves it."""

    def __init__(self, now: float = 0.0) -> None:
        self.now = now

    def __call__(self) -> float:
        return self.now

    def advance(self, seconds: float) -> None:
        self.now += seconds


class TimedSocket:
    """A scripted peer on the test's clock: each chunk arrives after its delay, None is its close.

    A read that would wait longer than its timeout moves the clock by the timeout and fails,
    as a real socket would; after the script the peer stays silent.
    """

    def __init__(self, clock: Clock, script: list[tuple[float, bytes | None]]) -> None:
        self._clock = clock
        self._script = list(script)
        self._timeout: float | None = None
        self.sent = b""
        self.sent_at: float | None = None
        self.reads: list[tuple[float, int]] = []
        self.received = 0

    def settimeout(self, value: float | None) -> None:
        self._timeout = value

    def recv(self, size: int) -> bytes:
        self.reads.append((self._clock.now, size))
        delay, data = self._script[0] if self._script else (float("inf"), None)
        if self._timeout is not None and delay > self._timeout:
            self._clock.advance(self._timeout)
            if self._script:
                self._script[0] = (delay - self._timeout, data)
            raise TimeoutError
        assert self._script, "a read without a timeout on a silent peer would never return"
        self._clock.advance(delay)
        if data is None:
            self._script[0] = (0.0, None)
            return b""
        if len(data) > size:
            self._script[0] = (0.0, data[size:])
            data = data[:size]
        else:
            del self._script[0]
        self.received += len(data)
        return data

    def sendall(self, data: bytes) -> None:
        self.sent += data
        self.sent_at = self._clock.now

    def shutdown(self, _how: int) -> None:
        return None

    def close(self) -> None:
        self.closed = True


class ScriptedSocket:
    """Stands in for a socket: one given chunk per read, then end of stream or silence."""

    def __init__(self, chunks: list[bytes], *, stall: bool = False) -> None:
        self._chunks = [chunk for chunk in chunks if chunk]
        self._stall = stall
        self.sent = b""
        self.asked: list[int] = []
        self.closed = False

    def settimeout(self, _value: float | None) -> None:
        return None

    def setblocking(self, _flag: bool) -> None:
        return None

    def recv(self, size: int) -> bytes:
        self.asked.append(size)
        if not self._chunks:
            if self._stall:
                raise TimeoutError
            return b""
        chunk = self._chunks[0]
        if len(chunk) > size:
            self._chunks[0] = chunk[size:]
            return chunk[:size]
        del self._chunks[0]
        return chunk

    def sendall(self, data: bytes) -> None:
        self.sent += data

    def shutdown(self, _how: int) -> None:
        return None

    def close(self) -> None:
        self.closed = True
