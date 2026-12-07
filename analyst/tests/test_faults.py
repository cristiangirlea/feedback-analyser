"""Fault tests: each runs against the real server over a socket."""

from __future__ import annotations

import socket
import time

import pytest

from analyst.httpio import Timings
from analyst.protocol import error_body
from analyst.server import Service
from conftest import MakeName, MakeService
from corpus import CUT_SHORT, HEALTH, LINE, MALFORMED, SILENT, VALID, json_post, post
from support import (
    AUTH,
    JSON_HEADERS,
    TOKEN,
    converse,
    delay,
    exchange,
    hold,
    job,
    metric,
    only_response,
    parse,
    read_to_end,
    release,
    request,
    submit,
    wait_metric,
    wait_status,
    wait_until,
)

SHORT = Timings(head=1.5, body=1.5, linger=1.2, write=0.5)


def _splits_at_line_ends(data: bytes) -> list[list[bytes]]:
    """The message as two writes, the first ending on each carriage return in turn."""
    points = [index + 1 for index in range(len(data)) if data[index : index + 1] == b"\r"]
    return [[data[:point], data[point:]] for point in points[:8]]


def test_fault_malformed_frame(service: Service) -> None:
    port = service.port
    for name, data, status, code in MALFORMED:
        # A second request follows on the same connection; it must never be answered.
        raw, clean = converse(port, [data + HEALTH])
        response = only_response(raw)
        assert response.status == status, name
        assert code is not None
        assert response.body == error_body(code), name
        assert response.headers["content-type"] == "application/json", name
        assert response.headers["connection"] == "close", name
        assert b"Traceback" not in response.body, name
        # After its one answer the server closed the connection, and without a reset.
        assert clean, name
    health = request(port, "GET", "/healthz")
    assert health.status == 200
    assert health.json()["status"] == "ok"


def test_fault_malformed_frame_split_between_carriage_return_and_line_feed(
    make_service: MakeService,
) -> None:
    # Room for the job each split of a valid submission creates.
    port = make_service(capacity=256, result_capacity=1024).port
    for name, data, status, _ in VALID:
        if len(data) > 4096:
            continue
        for parts in _splits_at_line_ends(data):
            raw, clean = converse(port, parts, pause=0.02)
            assert only_response(raw).status == status, name
            assert clean, name
    for name, data, status, code in MALFORMED:
        if len(data) > 4096:
            continue
        for parts in _splits_at_line_ends(data)[:3]:
            raw, clean = converse(port, parts, pause=0.02)
            response = only_response(raw)
            assert code is not None
            assert (response.status, response.body) == (status, error_body(code)), name
            assert clean, name


def test_fault_two_valid_requests_on_one_connection_get_one_answer(service: Service) -> None:
    port = service.port
    submission = json_post(b'{"task":"test.delay","input":{"delay_ms":0}}')
    for first, status in ((HEALTH, 200), (submission, 202)):
        raw, clean = converse(port, [first + first])
        # The first is answered, the connection is closed, the second is never handled.
        assert only_response(raw).status == status
        assert clean
    assert metric(port, 'analyst_jobs_submitted_total{task="test.delay"}') == 1


def test_fault_malformed_frame_closes_without_reply(service: Service) -> None:
    port = service.port
    for name, data in SILENT:
        assert converse(port, [data]) == (b"", True), name
    for name, data in CUT_SHORT:
        # A half-close leaves the client able to read, so it gets the fixed answer.
        raw, clean = converse(port, [data])
        response = only_response(raw)
        assert (response.status, response.body) == (400, error_body("invalid_request")), name
        assert clean, name
    assert request(port, "GET", "/healthz").status == 200


def test_fault_oversized_payload(service: Service) -> None:
    port = service.port
    too_large = error_body("payload_too_large")
    # Headers only: a server that waited for the body would hit the client's two-second timeout.
    for length in (262145, 10_000_000, 10**15, 10**16, 10**40):
        started = time.monotonic()
        head = post(JSON_HEADERS + f"Content-Length: {length}\r\n".encode())
        response = parse(exchange(port, head, timeout=2))
        assert (response.status, response.body) == (413, too_large), length
        assert time.monotonic() - started < 1.5
    # One byte over the cap, sent in full: the reply still arrives and is not reset.
    body = b" " * 262145
    raw, clean = converse(port, [json_post(body)])
    response = only_response(raw)
    assert (response.status, response.body) == (413, too_large)
    assert clean
    # Exactly the cap is read whole and judged as JSON, both ways.
    at_cap = parse(exchange(port, json_post(b" " * 262144), timeout=5))
    assert (at_cap.status, at_cap.body) == (400, error_body("invalid_request"))
    document = b'{"task":"test.delay","input":{"delay_ms":0}' + b" " * 262100 + b"}"
    assert len(document) == 262144
    accepted = parse(exchange(port, json_post(document), timeout=5))
    assert accepted.status == 202
    assert accepted.json()["status"] == "queued"
    over = parse(exchange(port, json_post(document[:-1] + b" }"), timeout=5))
    assert (over.status, over.body) == (413, too_large)

    too_big_head = error_body("headers_too_large")
    padding = b"".join(b"X-Pad-%03d: " % i + b"a" * 90 + b"\r\n" for i in range(200))
    response = parse(exchange(port, LINE + padding + b"\r\n"))
    assert (response.status, response.body) == (431, too_big_head)
    # No blank line ever arrives: the answer comes before the block is finished.
    response = parse(exchange(port, LINE + padding, timeout=2))
    assert (response.status, response.body) == (431, too_big_head)
    # Before authentication: there is no token on these.
    long_line = b"GET /" + b"a" * 9000 + b" HTTP/1.1\r\n\r\n"
    response = parse(exchange(port, long_line))
    assert (response.status, response.body) == (431, too_big_head)
    response = parse(exchange(port, b"G" * 20000, timeout=2))
    assert response.status == 431
    assert request(port, "GET", "/healthz").status == 200


def test_fault_oversized_payload_is_refused_before_authentication(service: Service) -> None:
    port = service.port
    too_large = error_body("payload_too_large")
    for method, path in (
        ("POST", "/v1/jobs"),
        ("POST", "/v1/jobs/" + "0" * 32 + "/cancel"),
        ("POST", "/nothing"),
        ("GET", "/healthz"),
        ("GET", "/readyz"),
        ("GET", "/metrics"),
        ("GET", "/v1/jobs/" + "0" * 32),
        ("GET", "/nothing"),
    ):
        for token in (None, "wrong-" + "x" * 34, TOKEN):
            for length in (b"262145", b"1000000000000000"):
                head = f"{method} {path} HTTP/1.1\r\n".encode()
                if token is not None:
                    head += f"Authorization: Bearer {token}\r\n".encode()
                head += JSON_HEADERS + b"Content-Length: " + length + b"\r\n\r\n"
                response = parse(exchange(port, head, timeout=2))
                assert (response.status, response.body) == (413, too_large), (method, path)
                assert "www-authenticate" not in response.headers
    # At the cap the limit does not apply, so the token is what is missing.
    head = b"POST /v1/jobs HTTP/1.1\r\n" + JSON_HEADERS + b"Content-Length: 262144\r\n\r\n"
    assert parse(exchange(port, head, timeout=2)).status == 401


def test_fault_body_on_a_route_that_takes_none(service: Service) -> None:
    port = service.port
    for path in ("/healthz", "/readyz", "/metrics", "/v1/jobs/" + "0" * 32, "/nothing"):
        response = request(port, "GET", path, b"{}")
        assert (response.status, response.body) == (400, error_body("invalid_request")), path
        # Without a token the request is refused for that first.
        assert request(port, "GET", path, b"{}", token=None).status == 401
    empty = parse(exchange(port, LINE + AUTH + b"Content-Length: 0\r\n\r\n"))
    assert empty.status == 200


def test_fault_half_close_after_a_short_body_is_answered(service: Service) -> None:
    head = post(JSON_HEADERS + b"Content-Length: 10\r\n", b'{"a"')
    with socket.create_connection(("127.0.0.1", service.port), timeout=5) as sock:
        sock.sendall(head)
        sock.shutdown(socket.SHUT_WR)
        raw, clean = read_to_end(sock)
    response = only_response(raw)
    assert (response.status, response.body) == (400, error_body("invalid_request"))
    assert clean


def test_fault_bytes_after_a_complete_request_do_not_reset_the_reply(
    make_service: MakeService,
) -> None:
    port = make_service(timings=SHORT).port
    # More than one read takes, so some of it is still unread when the reply is written.
    extra = b"x" * 200_000
    for first in (HEALTH, json_post(b'{"task":"test.delay","input":{"delay_ms":0}}')):
        for half_close in (True, False):
            raw, clean = converse(port, [first + extra], half_close=half_close)
            response = only_response(raw)
            assert response.status in (200, 202)
            assert clean, "the close reset a client that was still sending"


def test_fault_busy(make_service: MakeService, hold_name: MakeName) -> None:
    service = make_service(concurrency=1, capacity=2)
    port = service.port
    names = (hold_name(), hold_name())
    first = hold(port, names[0])
    second = hold(port, names[1])
    # Both stay unfinished until they are released, however long the next lines take.
    refused = submit(port, "test.delay", {"delay_ms": 0})
    assert refused.status == 429
    assert refused.body == error_body("capacity_exceeded")
    assert refused.headers["retry-after"].isdigit()
    assert 1 <= int(refused.headers["retry-after"]) <= 300
    assert metric(port, 'analyst_submissions_rejected_total{reason="capacity"}') == 1
    assert job(port, first)["status"] in ("queued", "running")
    assert job(port, second)["status"] == "queued"
    for name in names:
        release(name)
    # A 429 created no job, so waiting and sending again cannot duplicate work.
    assert wait_status(port, first, {"succeeded"})["result"] == {"released": True}
    assert wait_status(port, second, {"succeeded"})["status"] == "succeeded"
    again = submit(port, "test.delay", {"delay_ms": 0})
    assert again.status == 202
    assert metric(port, 'analyst_jobs_submitted_total{task="test.hold"}') == 2
    assert metric(port, 'analyst_jobs_submitted_total{task="test.delay"}') == 1


def test_fault_busy_retained_results(make_service: MakeService) -> None:
    port = make_service(result_capacity=1, retention_seconds=3600).port
    wait_status(port, delay(port, 0), {"succeeded"})
    refused = submit(port, "test.delay", {"delay_ms": 0})
    assert (refused.status, refused.body) == (429, error_body("capacity_exceeded"))
    # The time until the one retained result expires, not the 300 of the active estimate.
    assert 3590 <= int(refused.headers["retry-after"]) <= 3600


def test_fault_busy_connections(make_service: MakeService) -> None:
    service = make_service(max_connections=1)
    port = service.port
    busy = b""
    end = time.monotonic() + 10
    while not busy.startswith(b"HTTP/1.1 503"):
        assert time.monotonic() < end, "the holder never held the only slot"
        with socket.create_connection(("127.0.0.1", port), timeout=2):
            # Accepted in order: if the holder got the slot, this one is refused at once.
            busy = exchange(port, b"", timeout=0.5)
    response = parse(busy)
    assert response.status == 503
    assert response.body == error_body("service_busy")
    assert response.headers["retry-after"] == "1"
    wait_until(lambda: request(port, "GET", "/healthz").status == 200, "a free slot")


def test_fault_timeout(make_service: MakeService, hold_name: MakeName) -> None:
    service = make_service(concurrency=2)
    port = service.port
    # Both children up first, so each job runs and its child is the one replaced.
    wait_metric(port, "analyst_pool_ready", 2, timeout=30)
    deadlines = {"short": 0.3, "long": 1.5}
    started = time.monotonic()
    jobs = {
        label: hold(port, hold_name(), timeout_ms=round(seconds * 1000))
        for label, seconds in deadlines.items()
    }
    for label, seconds in deadlines.items():
        snapshot = wait_status(port, jobs[label], {"timed_out"}, timeout=30)
        # Never before its own deadline; how exact it is, a controlled clock shows elsewhere.
        assert time.monotonic() - started >= seconds, label
        assert snapshot["error"]["code"] == "deadline_exceeded"
        assert snapshot["result"] is None
    wait_metric(port, 'analyst_workers_replaced_total{reason="deadline"}', 2)
    assert metric(port, 'analyst_jobs_total{task="test.hold",status="timed_out"}') == 2
    # The children were replaced: the next job runs.
    follow = delay(port, 0)
    assert wait_status(port, follow, {"succeeded"})["result"] == {"slept_ms": 0}


def test_fault_worker_death(make_service: MakeService, hold_name: MakeName) -> None:
    service = make_service(concurrency=1)
    port = service.port
    name = hold_name()
    job_id = str(submit(port, "test.die", {"name": name}).json()["id"])
    wait_status(port, job_id, {"running"})
    # The child ends itself only now, so the job was seen running first.
    release(name)
    snapshot = wait_status(port, job_id, {"failed"})
    assert snapshot["error"]["code"] == "worker_crashed"
    wait_metric(port, 'analyst_workers_replaced_total{reason="crashed"}', 1)
    follow = delay(port, 0)
    assert wait_status(port, follow, {"succeeded"})["status"] == "succeeded"
    assert job(port, job_id)["status"] == "failed"


def test_test_tasks_are_off_by_default(make_service: MakeService) -> None:
    service = make_service(test_tasks=False)
    for task in ("test.die", "test.hold"):
        response = submit(service.port, task, {"name": "a"})
        assert (response.status, response.body) == (400, error_body("invalid_request"))
    assert delay(service.port, 0)


@pytest.mark.parametrize("token", [None, "wrong-" + "x" * 34, TOKEN[:-1], TOKEN + "x"])
def test_wrong_or_missing_token(service: Service, token: str | None) -> None:
    port = service.port
    for method, path in (("GET", "/healthz"), ("GET", "/metrics"), ("GET", "/nothing")):
        response = request(port, method, path, token=token)
        assert response.status == 401
        assert response.body == error_body("unauthorized")
        assert response.headers["www-authenticate"] == "Bearer"
    assert submit(port, "test.delay", {"delay_ms": 0}).status == 202
