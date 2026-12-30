"""The job table against a clock the test moves: deadlines and retention hold at every call."""

from __future__ import annotations

import dataclasses
from typing import Any

import pytest

from analyst.jobs import Job, JobTable
from analyst.log import JsonLog
from analyst.protocol import HttpError
from conftest import BASE


class Clock:
    def __init__(self) -> None:
        self.now = 1000.0

    def __call__(self) -> float:
        return self.now

    def advance(self, seconds: float) -> None:
        self.now += seconds


def make(clock: Clock, **overrides: Any) -> JobTable:
    return JobTable(dataclasses.replace(BASE, **overrides), JsonLog(None), clock)


def add(table: JobTable, timeout_ms: int = 100, key: str | None = None) -> str:
    snapshot, _ = table.submit("test.delay", {"delay_ms": 0}, timeout_ms, key)
    return str(snapshot["id"])


def start(table: JobTable) -> Job:
    job = table.reserve()
    assert job is not None
    assert table.acknowledge(job)
    return job


def status(table: JobTable, job_id: str) -> object:
    snapshot = table.get(job_id)
    assert snapshot is not None
    return snapshot["status"]


def finished(table: JobTable, state: str) -> int:
    return table.counters.finished[("test.delay", state)]


def test_a_completion_after_the_deadline_records_the_timeout() -> None:
    clock = Clock()
    table = make(clock)
    add_id = add(table)
    job = start(table)
    clock.advance(0.101)
    assert table.finish(job, "succeeded", {"slept_ms": 0}, None) is False
    snapshot = table.get(add_id)
    assert snapshot is not None
    assert (snapshot["status"], snapshot["result"]) == ("timed_out", None)
    assert snapshot["error"] == {
        "code": "deadline_exceeded",
        "message": "The job did not finish within its deadline",
    }
    assert (finished(table, "timed_out"), finished(table, "succeeded")) == (1, 0)


def test_a_completion_just_before_the_deadline_stands() -> None:
    clock = Clock()
    table = make(clock)
    add(table)
    job = start(table)
    clock.advance(0.099)
    assert table.finish(job, "succeeded", {"slept_ms": 0}, None) is True
    clock.advance(1.0)
    assert status(table, job.id) == "succeeded"


def test_a_cancel_after_the_deadline_returns_the_timeout() -> None:
    clock = Clock()
    table = make(clock)
    running = add(table)
    start(table)
    queued = add(table)
    clock.advance(0.1)
    for job_id in (running, queued):
        snapshot = table.cancel(job_id)
        assert snapshot is not None
        assert snapshot["status"] == "timed_out"
    assert (finished(table, "timed_out"), finished(table, "cancelled")) == (2, 0)


def test_an_expired_queued_job_is_never_dispatched() -> None:
    clock = Clock()
    table = make(clock)
    expired = add(table, timeout_ms=500)
    clock.advance(0.25)
    live = add(table, timeout_ms=500)
    clock.advance(0.25)
    job = table.reserve()
    assert job is not None
    assert job.id == live
    assert status(table, expired) == "timed_out"
    assert table.reserve() is None


def test_a_job_that_expires_before_the_child_takes_it_does_not_run() -> None:
    clock = Clock()
    table = make(clock)
    add(table)
    job = table.reserve()
    assert job is not None
    clock.advance(0.1)
    assert table.acknowledge(job) is False
    assert status(table, job.id) == "timed_out"
    assert table.counters.queue["test.delay"].count == 0


def test_a_poll_never_returns_an_expired_result() -> None:
    clock = Clock()
    table = make(clock, retention_seconds=60)
    add(table)
    job = start(table)
    assert table.finish(job, "succeeded", {"slept_ms": 0}, None)
    clock.advance(59.5)
    assert status(table, job.id) == "succeeded"
    clock.advance(0.5)
    assert table.get(job.id) is None
    assert table.cancel(job.id) is None
    assert table.sample()[3] == 0


def test_a_key_whose_result_expired_starts_a_new_job() -> None:
    clock = Clock()
    table = make(clock, retention_seconds=60)
    first = add(table, key="key-1")
    job = start(table)
    assert table.finish(job, "succeeded", {"slept_ms": 0}, None)
    clock.advance(59.0)
    again, created = table.submit("test.delay", {"delay_ms": 0}, 100, "key-1")
    assert (again["id"], created) == (first, False)
    clock.advance(1.0)
    fresh, created = table.submit("test.delay", {"delay_ms": 0}, 100, "key-1")
    assert created is True
    assert fresh["id"] != first
    assert fresh["status"] == "queued"
    assert table.counters.submitted["test.delay"] == 2


def test_a_timeout_ends_at_its_deadline_whenever_it_is_noticed() -> None:
    clock = Clock()
    table = make(clock, retention_seconds=60)
    job_id = add(table, timeout_ms=100)
    clock.advance(30.0)
    assert status(table, job_id) == "timed_out"
    # Retention runs from the deadline, not from the call that noticed it.
    clock.advance(30.099)
    assert status(table, job_id) == "timed_out"
    clock.advance(0.002)
    assert table.get(job_id) is None
    assert table.counters.duration["test.delay"].total == pytest.approx(0.1)


def test_a_job_runs_only_once_a_child_has_taken_it() -> None:
    clock = Clock()
    table = make(clock)
    job_id = add(table, timeout_ms=5000)
    job = table.reserve()
    assert job is not None
    assert status(table, job_id) == "queued"
    assert table.sample()[1:3] == (1, 0)
    assert table.counters.queue["test.delay"].count == 0
    assert table.reserve() is None
    clock.advance(0.25)
    assert table.acknowledge(job) is True
    assert status(table, job_id) == "running"
    assert table.sample()[1:3] == (0, 1)
    queue = table.counters.queue["test.delay"]
    assert queue.count == 1
    assert queue.total == pytest.approx(0.25)


def test_a_child_that_dies_before_taking_a_job_leaves_it_queued_once() -> None:
    clock = Clock()
    table = make(clock)
    first = add(table, timeout_ms=5000)
    second = add(table, timeout_ms=5000)
    job = table.reserve()
    assert job is not None
    table.give_back(job)
    assert status(table, first) == "queued"
    # It keeps its place at the head of the queue for the next child.
    again = table.reserve()
    assert again is job
    table.give_back(again)
    snapshot = table.get(first)
    assert snapshot is not None
    assert snapshot["status"] == "failed"
    assert snapshot["error"] == {
        "code": "worker_crashed",
        "message": "The worker process ended during the job",
    }
    other = table.reserve()
    assert other is not None
    assert other.id == second


def test_a_cancel_of_an_offered_job_stands() -> None:
    clock = Clock()
    table = make(clock)
    job_id = add(table, timeout_ms=5000)
    job = table.reserve()
    assert job is not None
    snapshot = table.cancel(job_id)
    assert snapshot is not None
    assert snapshot["status"] == "cancelled"
    assert table.acknowledge(job) is False
    table.give_back(job)
    assert status(table, job_id) == "cancelled"
    assert table.sample()[1:3] == (0, 0)


def test_retry_after_at_the_retained_limit_is_the_time_to_the_first_expiry() -> None:
    clock = Clock()
    table = make(clock, result_capacity=1, retention_seconds=3600)
    add(table)
    job = start(table)
    assert table.finish(job, "succeeded", {"slept_ms": 0}, None)
    clock.advance(10.5)
    with pytest.raises(HttpError) as refused:
        add(table)
    assert (refused.value.code, refused.value.retry_after) == ("capacity_exceeded", 3590)
    clock.advance(3589.0)
    with pytest.raises(HttpError) as refused:
        add(table)
    assert refused.value.retry_after == 1
    clock.advance(0.5)
    assert add(table)


def test_retry_after_at_the_active_limit_stays_within_300() -> None:
    clock = Clock()
    table = make(clock, capacity=1, concurrency=1)
    add(table, timeout_ms=10**7)
    job = start(table)
    clock.advance(1000.0)
    assert table.finish(job, "succeeded", {"slept_ms": 0}, None)
    add(table, timeout_ms=10**7)
    # One active job at a median run of 1000 seconds: the estimate is cut to the protocol's 300.
    with pytest.raises(HttpError) as refused:
        add(table, timeout_ms=10**7)
    assert (refused.value.code, refused.value.retry_after) == ("capacity_exceeded", 300)
    assert table.counters.rejected == 1


def test_a_drain_fails_what_is_queued_or_offered() -> None:
    clock = Clock()
    table = make(clock)
    running = add(table, timeout_ms=5000)
    start(table)
    offered = add(table, timeout_ms=5000)
    job = table.reserve()
    assert job is not None
    waiting = add(table, timeout_ms=5000)
    table.begin_drain()
    assert status(table, running) == "running"
    assert status(table, offered) == "failed"
    assert status(table, waiting) == "failed"
    assert table.acknowledge(job) is False
    with pytest.raises(HttpError) as refused:
        add(table)
    assert (refused.value.code, refused.value.retry_after) == ("draining", 1)


def test_oversized_snapshot() -> None:
    table = make(Clock())
    add(table)
    job = start(table)
    assert table.finish(job, "succeeded", {"text": "x" * 262144}, None)
    assert job.status == "failed"
    assert job.result is None
    assert job.error == {"code": "task_failed", "message": "The task failed"}
