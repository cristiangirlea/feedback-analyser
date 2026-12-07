"""The service: accept loop, routing, authentication, drain and shutdown."""

from __future__ import annotations

import hashlib
import hmac
import ipaddress
import re
import signal
import socket
import threading
import time
from collections.abc import Callable
from dataclasses import dataclass
from types import FrameType
from typing import TextIO

from analyst import PROTOCOL_VERSION, httpio, metrics
from analyst.jobs import JobTable
from analyst.log import JsonLog
from analyst.pool import Pool
from analyst.protocol import HttpError, dump, error_body, parse_object, parse_submission
from analyst.settings import Settings

_JOB = re.compile(r"/v1/jobs/([0-9a-f]{32})")
_CANCEL = re.compile(r"/v1/jobs/([0-9a-f]{32})/cancel")
_BEARER = re.compile(r"[Bb][Ee][Aa][Rr][Ee][Rr] (.*)", re.DOTALL)
_JSON_TYPE = re.compile(r"\s*application/json\s*(;.*)?", re.IGNORECASE | re.DOTALL)
METRICS_TYPE = "text/plain; version=0.0.4; charset=utf-8"
ACCEPT_POLL_SECONDS = 0.2
SIGNAL_POLL_SECONDS = 0.05


@dataclass
class Reply:
    status: int
    body: bytes
    content_type: str = "application/json"
    extra: tuple[tuple[str, str], ...] = ()


def route_of(target: str) -> tuple[str, str | None]:
    """The route template for a request target, and the job id it names."""
    if target in ("/healthz", "/readyz", "/metrics", "/v1/jobs"):
        return target, None
    if match := _JOB.fullmatch(target):
        return "/v1/jobs/{id}", match.group(1)
    if match := _CANCEL.fullmatch(target):
        return "/v1/jobs/{id}/cancel", match.group(1)
    return "other", None


class Service:
    def __init__(
        self,
        settings: Settings,
        log_stream: TextIO | None = None,
        timings: httpio.Timings | None = None,
        clock: Callable[[], float] = time.monotonic,
    ) -> None:
        self.settings = settings
        self.log = JsonLog(log_stream if settings.log_json else None)
        self.table = JobTable(settings, self.log, clock)
        self.pool = Pool(settings, self.table, self.log)
        self._timings = timings or httpio.Timings()
        self._clock = clock
        self._digest = hashlib.sha256(settings.token.encode("ascii")).digest()
        self._slots = threading.BoundedSemaphore(settings.max_connections)
        self._busy = httpio.BusyDrainer(self.table.count_thread_failure)
        # Starts the thread for one connection; the tests make it fail.
        self.start_thread: Callable[[socket.socket], None] = self._start_connection_thread
        self._stopping = threading.Event()
        self._signals = 0
        self._listener: socket.socket | None = None
        self._acceptor: threading.Thread | None = None
        self.port = 0

    def start(self) -> None:
        version = ipaddress.ip_address(self.settings.host).version
        family = socket.AF_INET6 if version == 6 else socket.AF_INET
        listener = socket.create_server((self.settings.host, self.settings.port), family=family)
        try:
            listener.settimeout(ACCEPT_POLL_SECONDS)
            self._listener = listener
            self.port = listener.getsockname()[1]
            self.pool.start()
            self.start_acceptor()
        except BaseException:
            # A start that fails part of the way leaves no port bound and no worker running.
            self._listener = None
            listener.close()
            self.pool.stop()
            raise
        s = self.settings
        self.log.emit(
            "info",
            "start",
            port=self.port,
            concurrency=s.concurrency,
            capacity=s.capacity,
            result_capacity=s.result_capacity,
            retention_seconds=s.retention_seconds,
            drain_seconds=s.drain_seconds,
            max_connections=s.max_connections,
            test_tasks=s.test_tasks,
        )

    def start_acceptor(self) -> None:
        acceptor = threading.Thread(target=self._accept_loop, name="accept", daemon=True)
        acceptor.start()
        # Kept only once it runs, so a stop never waits for a thread that did not start.
        self._acceptor = acceptor

    def begin_drain(self) -> None:
        self.table.begin_drain()

    def stop(self) -> None:
        """Stop serving, end the workers and report what was still running as cancelled."""
        if self._stopping.is_set():
            return
        self._stopping.set()
        if self._listener is not None:
            self._listener.close()
        if self._acceptor is not None:
            self._acceptor.join(ACCEPT_POLL_SECONDS * 5)
        self.pool.stop()
        cancelled = self.table.cancel_running()
        self._busy.close()
        self.log.emit("warning" if cancelled else "info", "stop", cancelled=cancelled)
        self.log.close()

    def run(self) -> int:
        """Serve until SIGTERM or SIGINT, then drain as the protocol describes."""
        self.start()
        signal.signal(signal.SIGTERM, self._on_signal)
        signal.signal(signal.SIGINT, self._on_signal)
        while self._signals == 0:
            time.sleep(SIGNAL_POLL_SECONDS)
        began = time.monotonic()
        self.begin_drain()
        limit = began + self.settings.drain_seconds
        while self._signals < 2 and self.table.running_count() > 0 and time.monotonic() < limit:
            time.sleep(SIGNAL_POLL_SECONDS)
        self.log.emit(
            "warning" if self.table.running_count() else "info",
            "drain",
            duration_ms=round((time.monotonic() - began) * 1000),
            running=self.table.running_count(),
            interrupted=self._signals >= 2,
        )
        self.stop()
        return 0

    def _on_signal(self, _signum: int, _frame: FrameType | None) -> None:
        # Only a counter: a handler that takes a lock can deadlock against the thread it interrupts.
        self._signals += 1

    def _accept_loop(self) -> None:
        listener = self._listener
        if listener is None:
            return
        while not self._stopping.is_set():
            try:
                conn, _ = listener.accept()
            except TimeoutError:
                continue
            except OSError:
                return
            self.admit(conn)

    def admit(self, conn: socket.socket) -> None:
        """Give an accepted connection a slot and a thread, or refuse it; never raises."""
        if not self._slots.acquire(blocking=False):
            self._refuse_busy(conn)
            return
        try:
            self.start_thread(conn)
        except Exception:
            # No thread could be started: the permit goes back and the accept loop goes on.
            self._slots.release()
            conn.close()
            self.table.count_thread_failure()

    def _start_connection_thread(self, conn: socket.socket) -> None:
        threading.Thread(target=self._connection, args=(conn,), daemon=True).start()

    def _refuse_busy(self, conn: socket.socket) -> None:
        # Written before anything of the request is read, so it carries no authentication.
        conn.settimeout(1.0)
        try:
            conn.sendall(
                httpio.build_response(
                    503, error_body("service_busy"), extra=(("Retry-After", "1"),)
                )
            )
        except OSError:
            conn.close()
            return
        self._busy.hand_off(conn)
        self.log.emit("info", "request", method=None, route="other", status=503, duration_ms=0)

    def _connection(self, conn: socket.socket) -> None:
        try:
            self._serve(conn)
        finally:
            conn.close()
            self._slots.release()

    def _serve(self, conn: socket.socket) -> None:
        started = time.monotonic()
        budget = httpio.Budget(self._timings, self._clock)
        method: str | None = None
        route = "other"
        try:
            # The head parser applies the size limits, so they come before the token.
            request = httpio.read_head(conn, budget)
            method = request.method
            route, job_id = route_of(request.target)
            self._authenticate(request.headers.get("authorization"))
            reply = self._dispatch(conn, request, route, job_id, budget)
            status = reply.status
            data = httpio.build_response(status, reply.body, reply.content_type, reply.extra)
        except HttpError as error:
            status, data = httpio.error_response(error)
        except (httpio.SilentCloseError, httpio.PeerGoneError, OSError):
            return
        except Exception:
            # Never a traceback on the wire: the fixed body only.
            status = 500
            data = httpio.build_response(500, error_body("internal_error"))
        try:
            httpio.send(conn, data, budget)
        except OSError:
            return
        self.log.emit(
            "warning" if status >= 500 else "info",
            "request",
            method=method,
            route=route,
            status=status,
            duration_ms=round((time.monotonic() - started) * 1000),
        )
        # Always: bytes may follow any request, and closing on them would reset the reply.
        httpio.linger(conn, budget)

    def _authenticate(self, header: str | None) -> None:
        match = _BEARER.fullmatch(header) if header is not None else None
        given = hashlib.sha256(match.group(1).encode("latin-1")).digest() if match else b""
        # Digests of equal length, so the comparison time does not depend on the token.
        if not hmac.compare_digest(given, self._digest):
            raise HttpError("unauthorized")

    def _dispatch(
        self,
        conn: socket.socket,
        request: httpio.Request,
        route: str,
        job_id: str | None,
        budget: httpio.Budget,
    ) -> Reply:
        if request.method == "GET":
            return self._get(request, route, job_id)
        body = self._read_json_body(conn, request, budget)
        if route == "/v1/jobs":
            submission = parse_submission(body, self.settings.test_tasks)
            snapshot, _ = self.table.submit(
                submission.task, submission.payload, submission.timeout_ms, submission.key
            )
            return Reply(202, dump(snapshot))
        if route == "/v1/jobs/{id}/cancel" and job_id is not None:
            if parse_object(body):
                raise HttpError("invalid_request")
            return self._job_reply(200, self.table.cancel(job_id))
        # Any other POST is read and checked as JSON like the rest, then not found.
        parse_object(body)
        raise HttpError("not_found")

    def _get(self, request: httpio.Request, route: str, job_id: str | None) -> Reply:
        if request.content_length:
            # No GET route takes a body, so one that declares a body is refused.
            raise HttpError("invalid_request")
        if route == "/healthz":
            return Reply(
                200, dump({"status": "ok", "protocol": PROTOCOL_VERSION, "backend": "analyst"})
            )
        if route == "/readyz":
            return self._ready()
        if route == "/metrics":
            return self._metrics()
        if route == "/v1/jobs/{id}" and job_id is not None:
            return self._job_reply(200, self.table.get(job_id))
        raise HttpError("not_found")

    def _read_json_body(
        self, conn: socket.socket, request: httpio.Request, budget: httpio.Budget
    ) -> bytes:
        if request.content_length is None or not _JSON_TYPE.fullmatch(
            request.headers.get("content-type", "")
        ):
            raise HttpError("invalid_request")
        return httpio.read_body(conn, request, request.content_length, budget)

    def _job_reply(self, status: int, snapshot: dict[str, object] | None) -> Reply:
        if snapshot is None:
            raise HttpError("not_found")
        return Reply(status, dump(snapshot))

    def _ready(self) -> Reply:
        if self.table.draining:
            reason = "draining"
        elif not self.pool.ready():
            reason = "no_idle_child"
        else:
            return Reply(200, dump({"status": "ready"}))
        return Reply(503, dump({"status": "not_ready", "reason": reason}))

    def _metrics(self) -> Reply:
        counters, queued, running, retained = self.table.sample()
        # The monitor's last published numbers: a scrape never waits for the monitor.
        size, ready = self.pool.size_and_ready()
        s = self.settings
        gauges = metrics.Gauges(
            queued, running, retained, size, ready, s.concurrency, s.capacity, s.result_capacity
        )
        return Reply(200, metrics.render(counters, gauges).encode(), METRICS_TYPE)
