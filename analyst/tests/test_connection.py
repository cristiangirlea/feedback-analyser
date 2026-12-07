"""One connection against a scripted peer and a clock the test owns: budgets, drains, threads."""

from __future__ import annotations

import dataclasses
import fcntl
import os
import resource
import socket
import threading
from collections.abc import Callable
from typing import cast

import pytest

from analyst import httpio
from analyst.protocol import error_body
from analyst.server import Service
from conftest import BASE
from corpus import HEALTH, LINE, SUBMISSION, json_post, post
from support import (
    AUTH,
    JSON_HEADERS,
    Clock,
    ScriptedSocket,
    TimedSocket,
    free_port,
    only_response,
    parse,
)

POSIX_ONLY = pytest.mark.skipif(os.name != "posix", reason="needs POSIX descriptors")
HEAD = httpio.Timings().head
BODY = httpio.Timings().body
LINGER = httpio.Timings().linger


def serve(clock: Clock, script: list[tuple[float, bytes | None]]) -> TimedSocket:
    """Hand one scripted connection to the server's own handler; the clock then says how long."""
    conn = TimedSocket(clock, script)
    Service(BASE, clock=clock)._serve(cast(socket.socket, conn))
    return conn


def get(service: Service, path: str) -> bytes:
    conn = ScriptedSocket([b"GET " + path.encode() + b" HTTP/1.1\r\n" + AUTH + b"\r\n"])
    service._serve(cast(socket.socket, conn))
    return conn.sent


def test_a_refusal_late_in_the_read_phase_lingers_only_for_what_is_left() -> None:
    clock = Clock()
    conn = serve(clock, [(0.0, LINE), (4.0, b"Content-Length: 50\r\n\r\n")])
    assert parse(conn.sent).status == 401
    assert conn.sent_at == 4.0
    # One second of the five was left; a fresh two-second linger would end at six.
    assert clock.now == pytest.approx(HEAD)
    assert all(at < HEAD for at, _ in conn.reads)


def test_a_refusal_early_in_the_read_phase_lingers_for_the_linger_time() -> None:
    clock = Clock()
    conn = serve(clock, [(0.0, LINE + b"Content-Length: 50\r\n\r\n")])
    assert parse(conn.sent).status == 401
    assert clock.now == pytest.approx(LINGER)


def test_a_head_that_never_ends_is_closed_at_the_end_of_the_read_phase() -> None:
    clock = Clock()
    conn = serve(clock, [(1.0, b"G")] * 20)
    assert conn.sent == b""
    assert clock.now == pytest.approx(HEAD)
    assert conn.received == 5


def test_the_body_has_its_own_time_from_the_end_of_the_head() -> None:
    clock = Clock()
    head = post(JSON_HEADERS + b"Content-Length: 5\r\n")
    # The head ends four seconds in; the body then never comes.
    conn = serve(clock, [(0.0, head[:10]), (4.0, head[10:])])
    response = only_response(conn.sent)
    assert (response.status, response.body) == (408, error_body("request_timeout"))
    assert conn.sent_at == pytest.approx(4.0 + BODY)
    # Nothing is read once the time is up, so the slot is free as soon as the reply is written.
    assert clock.now == pytest.approx(4.0 + BODY)
    assert all(at < 4.0 + BODY for at, _ in conn.reads)


def test_a_slow_body_is_cut_off_however_steadily_it_arrives() -> None:
    clock = Clock()
    head = post(JSON_HEADERS + b"Content-Length: 50\r\n")
    conn = serve(clock, [(0.0, head), *[(1.0, b"x")] * 30])
    assert parse(conn.sent).status == 408
    assert conn.sent_at == pytest.approx(BODY)
    assert clock.now == pytest.approx(BODY)


def test_a_deadline_is_exact_on_the_clock() -> None:
    clock = Clock()
    service = Service(BASE, clock=clock)

    def submit(timeout_ms: int) -> str:
        body = b'{"task":"test.delay","input":{"delay_ms":0},"timeout_ms":%d}' % timeout_ms
        conn = ScriptedSocket([json_post(body)])
        service._serve(cast(socket.socket, conn))
        response = parse(conn.sent)
        assert response.status == 202
        return str(response.json()["id"])

    def status(job_id: str) -> object:
        return parse(get(service, f"/v1/jobs/{job_id}")).json()["status"]

    short, long = submit(300), submit(1500)
    clock.now = 0.299
    assert (status(short), status(long)) == ("queued", "queued")
    # Not a millisecond later than asked: a deadline rounded up to a second would still be queued.
    clock.now = 0.3
    assert (status(short), status(long)) == ("timed_out", "queued")
    clock.now = 1.499
    assert status(long) == "queued"
    clock.now = 1.5
    assert status(long) == "timed_out"


@pytest.mark.parametrize(
    ("first", "status", "jobs"),
    [(HEALTH, 200, 0), (json_post(SUBMISSION), 202, 1)],
    ids=["two reads", "two submissions"],
)
def test_a_second_request_on_the_connection_is_never_handled(
    first: bytes, status: int, jobs: int
) -> None:
    for chunks in ([first + first], [first, first], [first + first[:20], first[20:]]):
        service = Service(BASE)
        conn = ScriptedSocket(chunks)
        service._serve(cast(socket.socket, conn))
        # The protocol answers the first request, closes, and never looks at what follows.
        assert only_response(conn.sent).status == status
        assert service.table.sample()[0].submitted["test.delay"] == jobs


def test_the_lingering_close_never_reads_past_its_byte_cap() -> None:
    clock = Clock()
    flood: list[tuple[float, bytes | None]] = [(0.0, b"x"), *[(0.0, b"y" * 65536)] * 8]
    conn = TimedSocket(clock, [(0.0, HEALTH), *flood])
    Service(BASE, clock=clock)._serve(cast(socket.socket, conn))
    assert parse(conn.sent).status == 200
    # The head arrived in the first read; everything after it was discarded, up to the cap.
    assert conn.received - len(HEALTH) == httpio.LINGER_BYTES
    assert max(size for _, size in conn.reads) <= httpio.RECV_SIZE


def test_the_lingering_close_never_reads_after_its_deadline() -> None:
    clock = Clock()
    conn = TimedSocket(clock, [(0.0, HEALTH), (LINGER, b"x"), (0.0, b"z")])
    Service(BASE, clock=clock)._serve(cast(socket.socket, conn))
    # The second byte is there to be read the moment the time is up, and is left unread.
    assert conn.received - len(HEALTH) == 1
    assert clock.now == pytest.approx(LINGER)
    assert all(at < LINGER for at, _ in conn.reads)


class Drained(ScriptedSocket):
    def __init__(self, size: int) -> None:
        super().__init__([b"x" * size])


def test_the_busy_drain_keeps_to_its_cap_and_its_deadline() -> None:
    clock = Clock()
    drainer = httpio.BusyDrainer(clock=clock)
    small, large, late = Drained(200_000), Drained(200_000), Drained(10)
    pending: list[httpio.Pending] = [
        (cast(socket.socket, small), 1.0, 10),
        (cast(socket.socket, large), 1.0, httpio.LINGER_BYTES),
        (cast(socket.socket, late), 0.0, httpio.LINGER_BYTES),
    ]
    ready = [entry[0] for entry in pending]
    keep = drainer.sweep(pending, ready)
    # Ten bytes were left of its cap, so ten are asked for and then it is closed.
    assert (small.asked, small.closed) == ([10], True)
    assert (large.asked, large.closed) == ([httpio.RECV_SIZE], False)
    # Past its deadline a socket is closed without another read, ready or not.
    assert (late.asked, late.closed) == ([], True)
    assert keep == [(cast(socket.socket, large), 1.0, httpio.LINGER_BYTES - httpio.RECV_SIZE)]
    clock.now = 1.0
    assert drainer.sweep(keep, ready) == []
    assert (large.asked, large.closed) == ([httpio.RECV_SIZE], True)


def test_the_busy_drain_reads_the_clock_for_each_socket() -> None:
    clock = Clock()
    drainer = httpio.BusyDrainer(clock=clock)

    class Slow(Drained):
        def recv(self, size: int) -> bytes:
            # Reading this one takes until the next one's deadline has passed.
            clock.now = 1.0
            return super().recv(size)

    first, second = Slow(10), Drained(10)
    pending: list[httpio.Pending] = [
        (cast(socket.socket, first), 5.0, httpio.LINGER_BYTES),
        (cast(socket.socket, second), 1.0, httpio.LINGER_BYTES),
    ]
    keep = drainer.sweep(pending, [entry[0] for entry in pending])
    assert [entry[0] for entry in keep] == [cast(socket.socket, first)]
    # In time when the sweep began, out of time when its turn came: closed unread.
    assert (second.asked, second.closed) == ([], True)


def test_a_selector_that_cannot_be_made_does_not_end_the_busy_drain_for_good() -> None:
    starts: list[Callable[[], None]] = []
    failing = [True]

    def start(target: Callable[[], None]) -> threading.Thread:
        starts.append(target)
        return threading.Thread(target=target)

    def watch(socks: list[socket.socket], _timeout: float) -> list[socket.socket]:
        if failing[0]:
            raise OSError(24, "Too many open files")
        return socks

    drainer = httpio.BusyDrainer(start_thread=start, watch=watch)
    held = ScriptedSocket([])
    drainer.hand_off(cast(socket.socket, held))
    # The thread's own function, run here: its selector fails on the first look.
    starts[0]()
    assert held.closed
    assert (drainer._pending, drainer._thread) == ([], None)
    failing[0] = False
    later = ScriptedSocket([])
    drainer.hand_off(cast(socket.socket, later))
    # A new thread is started for the next socket, which is kept for it.
    assert len(starts) == 2
    assert [entry[0] for entry in drainer._pending] == [cast(socket.socket, later)]
    assert not later.closed


def test_a_start_that_fails_part_of_the_way_leaves_nothing_behind() -> None:
    service = Service(dataclasses.replace(BASE, port=free_port()))

    def no_acceptor() -> None:
        raise RuntimeError("can't start new thread")

    service.start_acceptor = no_acceptor  # type: ignore[method-assign]
    with pytest.raises(RuntimeError, match="can't start new thread"):
        service.start()
    # The port is free again and no worker is left running.
    with socket.create_server(("127.0.0.1", service.settings.port)):
        pass
    assert not service.pool._thread.is_alive()
    assert [slot.state for slot in service.pool._slots] == ["down", "down"]
    assert service.pool.size_and_ready() == (0, 0)
    # A stop after the failed start is safe, and so is a second one.
    service.stop()
    service.stop()


def test_a_stop_without_a_start_is_safe() -> None:
    service = Service(BASE)
    service.stop()
    assert service.pool.size_and_ready() == (0, 0)


@POSIX_ONLY
def test_a_high_descriptor_number_does_not_stop_the_busy_drain() -> None:
    soft, hard = resource.getrlimit(resource.RLIMIT_NOFILE)
    if soft < 2048:
        resource.setrlimit(resource.RLIMIT_NOFILE, (2048, hard))
    ours, theirs = socket.socketpair()
    # Above the 1024 that a select() call can watch.
    high = socket.socket(fileno=fcntl.fcntl(ours.fileno(), fcntl.F_DUPFD, 1100))
    try:
        assert high.fileno() >= 1100
        assert httpio.readable([high], 0.0) == []
        theirs.sendall(b"x")
        assert httpio.readable([high], 5.0) == [high]
    finally:
        for sock in (ours, theirs, high):
            sock.close()


def _no_thread(_target: object) -> threading.Thread:
    raise RuntimeError("can't start new thread")


def test_a_connection_thread_that_cannot_start_costs_no_slot() -> None:
    service = Service(dataclasses.replace(BASE, max_connections=1))
    started: list[socket.socket] = []
    service.start_thread = cast(Callable[[socket.socket], None], _no_thread)
    refused = ScriptedSocket([])
    service.admit(cast(socket.socket, refused))
    # Closed, counted, and the one permit is back: the next connection gets it.
    assert (refused.closed, refused.sent) == (True, b"")
    assert service.table.sample()[0].thread_failures == 1
    service.start_thread = started.append
    accepted = ScriptedSocket([])
    service.admit(cast(socket.socket, accepted))
    assert started == [cast(socket.socket, accepted)]
    assert not accepted.closed
    text = get(service, "/metrics").decode()
    assert "analyst_thread_start_failures_total 1\n" in text


def test_a_drain_thread_that_cannot_start_leaves_no_socket_pending() -> None:
    failures: list[int] = []
    starts: list[Callable[[], None]] = []

    def start(target: Callable[[], None]) -> threading.Thread:
        if not starts:
            starts.append(target)
            raise RuntimeError("can't start new thread")
        starts.append(target)
        return threading.Thread(target=target)

    drainer = httpio.BusyDrainer(lambda: failures.append(1), start)
    first, second = ScriptedSocket([]), ScriptedSocket([])
    drainer.hand_off(cast(socket.socket, first))
    assert (first.closed, failures, drainer._pending) == (True, [1], [])
    # The next hand-off tries again, and this time the socket is kept for the thread.
    drainer.hand_off(cast(socket.socket, second))
    assert (second.closed, failures, len(starts)) == (False, [1], 2)
    assert [entry[0] for entry in drainer._pending] == [cast(socket.socket, second)]


def test_a_busy_refusal_survives_a_drain_thread_that_cannot_start() -> None:
    service = Service(dataclasses.replace(BASE, max_connections=1))
    service._busy = httpio.BusyDrainer(service.table.count_thread_failure, _no_thread)
    service.start_thread = lambda _conn: None
    service.admit(cast(socket.socket, ScriptedSocket([])))
    busy = ScriptedSocket([])
    service.admit(cast(socket.socket, busy))
    response = only_response(busy.sent)
    assert (response.status, response.body) == (503, error_body("service_busy"))
    assert busy.closed
    assert service.table.sample()[0].thread_failures == 1
