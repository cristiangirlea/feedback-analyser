"""Protocol behaviour over a socket: routes, idempotency, cancel, metrics and logs."""

from __future__ import annotations

import io
import json
import re

from analyst.log import ALLOWED
from analyst.protocol import error_body
from analyst.server import Service
from conftest import MakeName, MakeService
from support import (
    TOKEN,
    delay,
    hold,
    job,
    metric,
    post_json,
    release,
    request,
    submit,
    wait_metric,
    wait_status,
)


def test_health_ready_metrics(service: Service) -> None:
    port = service.port
    health = request(port, "GET", "/healthz")
    assert health.json() == {"status": "ok", "protocol": "1", "backend": "analyst"}
    ready = request(port, "GET", "/readyz")
    assert (ready.status, ready.json()) == (200, {"status": "ready"})
    scrape = request(port, "GET", "/metrics")
    assert scrape.status == 200
    assert scrape.headers["content-type"] == "text/plain; version=0.0.4; charset=utf-8"
    text = scrape.body.decode()
    for family in ("analyst_jobs_total", "analyst_queue_depth", "analyst_job_duration_seconds"):
        assert text.count(f"# HELP {family} ") == 1
        assert text.count(f"# TYPE {family} ") == 1
    assert 'analyst_job_duration_seconds_bucket{task="test.delay",le="+Inf"} 0' in text


def test_submit_poll_result(service: Service) -> None:
    port = service.port
    response = submit(port, "test.delay", {"delay_ms": 50}, timeout_ms=5000)
    assert response.status == 202
    snapshot = response.json()
    assert re.fullmatch(r"[0-9a-f]{32}", snapshot["id"])
    assert snapshot["status"] == "queued"
    assert snapshot["task"] == "test.delay"
    assert snapshot["timeout_ms"] == 5000
    assert (snapshot["result"], snapshot["error"], snapshot["progress"]) == (None, None, None)
    done = wait_status(port, snapshot["id"], {"succeeded"})
    assert done["result"] == {"slept_ms": 50}
    assert done["error"] is None
    assert "input" not in done


def test_unknown_task_and_routes(service: Service) -> None:
    port = service.port
    unknown = submit(port, "rerank", {})
    assert (unknown.status, unknown.body) == (400, error_body("invalid_request"))
    for method, path in (
        ("GET", "/nothing"),
        ("POST", "/healthz"),
        ("POST", "/metrics"),
        ("GET", "/v1/jobs"),
        ("GET", "/metrics?x=1"),
        ("GET", "/v1/jobs/short"),
        ("GET", "/v1/jobs/" + "0" * 32),
    ):
        response = request(port, method, path, b"{}" if method == "POST" else None)
        assert (response.status, response.body) == (404, error_body("not_found")), path


def test_idempotent_resubmission(make_service: MakeService, hold_name: MakeName) -> None:
    port = make_service(concurrency=1, capacity=1).port
    name = hold_name()
    first = submit(port, "test.hold", {"name": name}, idempotency_key="key-1")
    again = submit(port, "test.delay", {"delay_ms": 1}, idempotency_key="key-1")
    assert first.status == again.status == 202
    assert first.json()["id"] == again.json()["id"]
    assert metric(port, 'analyst_jobs_submitted_total{task="test.hold"}') == 1
    assert metric(port, 'analyst_jobs_submitted_total{task="test.delay"}') == 0
    # At capacity a new key is refused, while the repeat is still answered.
    assert submit(port, "test.delay", {"delay_ms": 1}, idempotency_key="key-2").status == 429
    repeat = submit(port, "test.delay", {"delay_ms": 1}, idempotency_key="key-1")
    assert repeat.status == 202
    assert repeat.json()["id"] == first.json()["id"]
    release(name)
    wait_status(port, first.json()["id"], {"succeeded"})
    other = submit(port, "test.delay", {"delay_ms": 0}, idempotency_key="key-2")
    assert other.status == 202
    assert other.json()["id"] != first.json()["id"]


def test_cancel_queued_job(make_service: MakeService, hold_name: MakeName) -> None:
    port = make_service(concurrency=1).port
    running = hold(port, hold_name())
    wait_status(port, running, {"running"})
    queued = delay(port, 0)
    assert job(port, queued)["status"] == "queued"
    cancelled = post_json(port, f"/v1/jobs/{queued}/cancel", {})
    assert cancelled.status == 200
    assert cancelled.json()["status"] == "cancelled"
    assert job(port, queued)["status"] == "cancelled"
    # The running job was not touched.
    assert job(port, running)["status"] == "running"
    assert metric(port, "analyst_queue_depth") == 0


def test_cancel_running_job(make_service: MakeService, hold_name: MakeName) -> None:
    port = make_service(concurrency=1).port
    running = hold(port, hold_name())
    wait_status(port, running, {"running"})
    cancelled = post_json(port, f"/v1/jobs/{running}/cancel", {})
    assert cancelled.json()["status"] == "cancelled"
    assert metric(port, "analyst_jobs_running") == 0
    follow = delay(port, 0)
    assert wait_status(port, follow, {"succeeded"})["status"] == "succeeded"
    wait_metric(port, 'analyst_workers_replaced_total{reason="cancelled"}', 1)
    # A finished job is returned unchanged; an unknown one is 404; a body must be {}.
    again = post_json(port, f"/v1/jobs/{follow}/cancel", {})
    assert again.json()["status"] == "succeeded"
    assert post_json(port, "/v1/jobs/" + "1" * 32 + "/cancel", {}).status == 404
    assert post_json(port, f"/v1/jobs/{follow}/cancel", {"x": 1}).status == 400


def test_metrics_change_with_jobs(service: Service) -> None:
    port = service.port
    done = 'analyst_jobs_total{task="test.delay",status="succeeded"}'
    assert metric(port, done) == 0
    job_id = delay(port, 20)
    wait_status(port, job_id, {"succeeded"})
    assert metric(port, 'analyst_jobs_submitted_total{task="test.delay"}') == 1
    assert metric(port, done) == 1
    assert metric(port, 'analyst_job_duration_seconds_count{task="test.delay"}') == 1
    assert metric(port, 'analyst_job_queue_seconds_count{task="test.delay"}') == 1
    assert metric(port, "analyst_results_retained") == 1
    assert metric(port, "analyst_capacity") == 16
    wait_metric(port, "analyst_pool_size", 2, timeout=30)
    wait_metric(port, "analyst_pool_ready", 2, timeout=30)
    # Buckets are cumulative.
    assert metric(port, 'analyst_job_duration_seconds_bucket{task="test.delay",le="300"}') == 1
    assert metric(port, 'analyst_job_duration_seconds_bucket{task="test.delay",le="0.05"}') in (
        0,
        1,
    )


def test_logs_hold_no_secrets(make_service: MakeService) -> None:
    stream = io.StringIO()
    service = make_service(stream, log_json=True)
    port = service.port
    key = "idempotency-key-must-not-appear"
    job_id = delay(port, 0, idempotency_key=key)
    wait_status(port, job_id, {"succeeded"})
    request(port, "GET", "/healthz?secret=query-must-not-appear")
    request(port, "GET", "/healthz", token="wrong-token-must-not-appear-" + "x" * 10)
    service.stop()
    text = stream.getvalue()
    for secret in (TOKEN, key, "query-must-not-appear", "wrong-token", "Bearer", "Authorization"):
        assert secret not in text
    lines = [json.loads(line) for line in text.splitlines()]
    assert {line["event"] for line in lines} >= {"start", "request", "job", "stop"}
    for line in lines:
        assert set(line) <= ALLOWED[line["event"]] | {"ts", "level", "event"}
    routes = {line["route"] for line in lines if line["event"] == "request"}
    assert routes >= {"/v1/jobs", "/v1/jobs/{id}", "/healthz", "other"} - {"other"}
    assert all(isinstance(line["duration_ms"], int) for line in lines if line["event"] == "request")
    assert job_id not in {line.get("route") for line in lines}
