"""The service as its own process: start refusals, bind settings, the child's environment, drain."""

from __future__ import annotations

import json
import os
import signal
import subprocess
import sys
from collections.abc import Iterator
from typing import Any

import pytest

from analyst.protocol import error_body
from conftest import MakeName
from support import (
    TOKEN,
    free_port,
    hold,
    job,
    post_json,
    release,
    request,
    submit,
    wait_ready,
    wait_status,
    wait_until,
)

POSIX_ONLY = pytest.mark.skipif(os.name != "posix", reason="needs POSIX signals")


def _env(**extra: str) -> dict[str, str]:
    env = {k: v for k, v in os.environ.items() if not k.startswith("ANALYST_")}
    env.update({"ANALYST_HOST": "127.0.0.1", **extra})
    return env


class Running:
    def __init__(self, env: dict[str, str]) -> None:
        self.env = env
        self.host = env["ANALYST_HOST"]
        self.process = subprocess.Popen(
            [sys.executable, "-m", "analyst"],
            env=env,
            stderr=subprocess.PIPE,
            text=True,
        )
        assert self.process.stderr is not None
        first = json.loads(self.process.stderr.readline())
        assert first["event"] == "start"
        self.port = int(first["port"])
        assert self.port == int(env["ANALYST_PORT"])
        wait_ready(self.port, host=self.host)

    def health_check(self, **changed: str) -> int:
        """Run the container's health check with this service's settings."""
        return subprocess.run(
            [sys.executable, "-m", "analyst.healthcheck"],
            env={**self.env, **changed},
            timeout=20,
            check=False,
        ).returncode

    def finish(self, timeout: float = 15) -> list[dict[str, Any]]:
        assert self.process.stderr is not None
        self.process.wait(timeout)
        return [json.loads(line) for line in self.process.stderr.read().splitlines()]


@pytest.fixture
def running() -> Iterator[Any]:
    started: list[Running] = []

    def start(**extra: str) -> Running:
        env = _env(ANALYST_TOKEN=TOKEN, ANALYST_TEST_TASKS="1", **extra)
        # The service refuses port 0, so the test picks a free one.
        env.setdefault("ANALYST_PORT", str(free_port(env["ANALYST_HOST"])))
        item = Running(env)
        started.append(item)
        return item

    yield start
    for item in started:
        if item.process.poll() is None:
            item.process.kill()
        item.process.wait()
        if item.process.stderr is not None:
            item.process.stderr.close()


@pytest.mark.parametrize(
    ("env", "named"),
    [
        ({}, "ANALYST_TOKEN"),
        ({"ANALYST_TOKEN": "short"}, "ANALYST_TOKEN"),
        ({"ANALYST_TOKEN": TOKEN, "ANALYST_PORT": "http"}, "ANALYST_PORT"),
        ({"ANALYST_TOKEN": TOKEN, "ANALYST_PORT": "0"}, "ANALYST_PORT"),
        ({"ANALYST_TOKEN": TOKEN, "ANALYST_HOST": "localhost"}, "ANALYST_HOST"),
        ({"ANALYST_TOKEN": TOKEN, "ANALYST_HOST": "::ffff:127.0.0.1"}, "ANALYST_HOST"),
        ({"ANALYST_TOKEN": "x" * 4097}, "ANALYST_TOKEN"),
        ({"ANALYST_TOKEN": TOKEN, "ANALYST_CONCURRENCY": "0"}, "ANALYST_CONCURRENCY"),
        ({"ANALYST_TOKEN": TOKEN, "ANALYST_TEST_TASKS": "yes"}, "ANALYST_TEST_TASKS"),
        ({"ANALYST_TOKEN": TOKEN, "ANALYST_LOG": "text"}, "ANALYST_LOG"),
    ],
)
def test_bad_settings_refuse_to_start(env: dict[str, str], named: str) -> None:
    result = subprocess.run(
        [sys.executable, "-m", "analyst"],
        env=_env(**env),
        capture_output=True,
        text=True,
        timeout=20,
        check=False,
    )
    assert result.returncode == 2
    assert named in result.stderr
    assert TOKEN not in result.stderr + result.stdout
    assert "Traceback" not in result.stderr


@pytest.mark.parametrize("host", ["127.0.0.1", "127.0.0.2", "::1", "0.0.0.0", "::"])
def test_bind_address_and_health_check(running: Any, host: str) -> None:
    item = running(ANALYST_HOST=host, ANALYST_CONCURRENCY="1")
    reach = {"0.0.0.0": "127.0.0.1", "::": "::1"}.get(host, host)
    health = request(item.port, "GET", "/healthz", host=reach)
    assert health.status == 200
    # The health check finds the service where it was told to listen.
    assert item.health_check() == 0
    if host == "127.0.0.2":
        # Bound to one address only: nothing answers on another.
        with pytest.raises(OSError, match="refused"):
            request(item.port, "GET", "/healthz", host="127.0.0.1")
    # It is a real check: a wrong port or a wrong token fails it.
    assert item.health_check(ANALYST_PORT=str(free_port(reach))) == 1
    assert item.health_check(ANALYST_TOKEN="wrong-" + "x" * 34) == 1
    item.process.kill()


def test_child_environment_has_no_token(running: Any) -> None:
    item = running(ANALYST_CONCURRENCY="1")
    response = submit(item.port, "test.env", {})
    done = wait_status(item.port, response.json()["id"], {"succeeded"})
    names = done["result"]["analyst_variables"]
    assert "ANALYST_TOKEN" not in names
    assert "ANALYST_PORT" in names
    assert TOKEN not in json.dumps(done)
    item.process.kill()


def _wait_draining(port: int) -> None:
    wait_until(
        lambda: request(port, "GET", "/readyz").json().get("reason") == "draining",
        "the drain to begin",
    )


@POSIX_ONLY
def test_drain_lets_a_running_job_finish(running: Any, hold_name: MakeName) -> None:
    item = running(ANALYST_CONCURRENCY="1", ANALYST_DRAIN_SECONDS="30")
    port = item.port
    name = hold_name()
    first = hold(port, name)
    wait_status(port, first, {"running"})
    queued = hold(port, hold_name())
    item.process.send_signal(signal.SIGTERM)
    _wait_draining(port)
    ready = request(port, "GET", "/readyz")
    assert (ready.status, ready.json()) == (503, {"status": "not_ready", "reason": "draining"})
    refused = submit(port, "test.delay", {"delay_ms": 0})
    assert (refused.status, refused.body) == (503, error_body("draining"))
    assert refused.headers["retry-after"] == "1"
    # A malformed submission is still a 400, and reads keep working.
    assert post_json(port, "/v1/jobs", {"task": 1}).status == 400
    assert request(port, "GET", "/healthz").status == 200
    assert job(port, queued)["error"]["code"] == "service_restarted"
    # Still running: the drain waits for it, and it ends only when the test lets it.
    assert job(port, first)["status"] == "running"
    release(name)
    events = item.finish()
    assert item.process.returncode == 0
    jobs = {e["job_id"]: e["job_status"] for e in events if e["event"] == "job"}
    assert jobs[first] == "succeeded"
    assert jobs[queued] == "failed"
    drain = next(e for e in events if e["event"] == "drain")
    assert (drain["running"], drain["interrupted"]) == (0, False)
    assert next(e for e in events if e["event"] == "stop")["cancelled"] == 0


@POSIX_ONLY
def test_drain_second_signal_ends_it(running: Any, hold_name: MakeName) -> None:
    item = running(ANALYST_CONCURRENCY="1", ANALYST_DRAIN_SECONDS="30")
    port = item.port
    first = hold(port, hold_name())
    wait_status(port, first, {"running"})
    item.process.send_signal(signal.SIGTERM)
    # The first signal has been acted on before the second is sent.
    _wait_draining(port)
    item.process.send_signal(signal.SIGTERM)
    events = item.finish()
    assert item.process.returncode == 0
    drain = next(e for e in events if e["event"] == "drain")
    assert (drain["running"], drain["interrupted"]) == (1, True)
    assert next(e for e in events if e["event"] == "stop")["cancelled"] == 1
    assert {e["job_id"]: e["job_status"] for e in events if e["event"] == "job"}[first] == (
        "cancelled"
    )
