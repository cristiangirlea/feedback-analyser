"""The worker pool, pass by pass: the test plays the children on real pipes and owns the clock."""

from __future__ import annotations

import dataclasses
import errno
import io
import json
import multiprocessing
import os
import threading
from collections.abc import Callable, Iterator
from multiprocessing.connection import Connection
from multiprocessing.process import BaseProcess
from typing import Any, cast

import pytest

from analyst import pool as pool_module
from analyst import tasks, worker
from analyst.jobs import Job, JobTable
from analyst.log import JsonLog
from analyst.pool import Pool, Starter, backoff
from conftest import BASE
from support import Clock, wait_until

SETTINGS = dataclasses.replace(BASE, concurrency=1)
CRASHED = {"code": "worker_crashed", "message": "The worker process ended during the job"}


class FakeProcess:
    """A process the test controls: alive until told otherwise, with hooks where races live."""

    def __init__(self) -> None:
        self.alive = False
        self.started = False
        self.killed = False
        self.before_alive: Callable[[], None] | None = None
        self.on_start: Callable[[], None] | None = None
        self.on_kill: Callable[[], None] | None = None

    def start(self) -> None:
        if self.on_start is not None:
            self.on_start()
        self.alive = True
        self.started = True

    def is_alive(self) -> bool:
        if self.before_alive is not None:
            hook, self.before_alive = self.before_alive, None
            hook()
        return self.alive

    def kill(self) -> None:
        if not self.started:
            # As a real process: nothing to signal until its start has returned.
            raise AttributeError("no process yet")
        self.killed = True
        self.alive = False
        if self.on_kill is not None:
            self.on_kill()

    def join(self, _timeout: float | None = None) -> None:
        return None

    def close(self) -> None:
        return None


@dataclasses.dataclass
class Child:
    """The child's side of one start: its process and its end of the pipe."""

    proc: FakeProcess
    conn: Connection

    def say(self, *message: object) -> None:
        self.conn.send(message)

    def heard(self) -> object:
        assert self.conn.poll(5), "the parent sent nothing"
        return self.conn.recv()

    def heard_nothing(self) -> bool:
        if not self.conn.poll(0):
            return True
        try:
            self.conn.recv()
        except EOFError:
            # The parent closed its end: that is no message.
            return True
        return False

    def die(self) -> None:
        self.proc.alive = False
        self.conn.close()


class BadClose:
    """A pipe end the parent cannot close, as when its descriptor is already gone."""

    def close(self) -> None:
        raise OSError(errno.EBADF, "Bad file descriptor")


class Scripted(Starter):
    """Starts fake processes on real pipes and keeps the child's end for the test."""

    def __init__(self) -> None:
        super().__init__(test_tasks=True)
        self.children: list[Child] = []
        self.fail_pipes = 0
        self.bad_close = False
        self.prepare: Callable[[FakeProcess], None] | None = None
        self._kept: Connection | None = None

    def pipe(self) -> tuple[Connection, Connection]:
        if self.fail_pipes > 0:
            self.fail_pipes -= 1
            raise OSError(errno.EMFILE, "Too many open files")
        parent, child = multiprocessing.Pipe(duplex=True)
        self._kept = child
        if self.bad_close:
            return parent, cast(Connection, BadClose())
        # The parent closes its copy of the child's end; the test keeps the original.
        return parent, Connection(os.dup(child.fileno()))

    def process(self, child: Connection) -> BaseProcess:
        assert self._kept is not None
        proc = FakeProcess()
        if self.prepare is not None:
            self.prepare(proc)
        self.children.append(Child(proc, self._kept))
        return cast(BaseProcess, proc)


@dataclasses.dataclass
class Rig:
    clock: Clock
    starter: Scripted
    table: JobTable
    pool: Pool
    log: io.StringIO

    def submit(self, timeout_ms: int = 30000) -> str:
        snapshot, _ = self.table.submit("test.delay", {"delay_ms": 0}, timeout_ms, None)
        return str(snapshot["id"])

    def status(self, job_id: str) -> object:
        snapshot = self.table.get(job_id)
        assert snapshot is not None
        return snapshot["status"]

    def replaced(self, reason: str) -> int:
        return self.table.sample()[0].replaced[reason]

    def ready_child(self) -> Child:
        """Start the next child and have it say it is ready."""
        before = len(self.starter.children)
        self.pool.run_pass()
        assert len(self.starter.children) == before + 1
        child = self.starter.children[-1]
        child.say("ready")
        self.pool.run_pass()
        return child

    def offered(self, child: Child, timeout_ms: int = 30000) -> str:
        """Submit a job and let the monitor offer it to the idle child."""
        job_id = self.submit(timeout_ms)
        self.pool.run_pass()
        assert child.heard() == ("run", "test.delay", {"delay_ms": 0})
        return job_id

    def running(self, child: Child) -> str:
        job_id = self.offered(child)
        child.say("taken")
        self.pool.run_pass()
        assert child.heard() == ("go",)
        return job_id


@pytest.fixture
def rig() -> Iterator[Rig]:
    clock = Clock(1000.0)
    stream = io.StringIO()
    log = JsonLog(stream)
    table = JobTable(SETTINGS, log, clock)
    starter = Scripted()
    made = Rig(clock, starter, table, Pool(SETTINGS, table, log, starter, clock), stream)
    yield made
    made.pool.stop()
    log.close()
    for child in starter.children:
        child.conn.close()


def test_backoff_doubles_up_to_its_limit() -> None:
    assert [backoff(n) for n in (1, 2, 3, 4, 5, 6, 7, 500)] == [1, 2, 4, 8, 16, 30, 30, 30]


def test_a_job_runs_only_after_the_parent_says_go(rig: Rig) -> None:
    child = rig.ready_child()
    assert rig.pool.ready() is True
    job_id = rig.offered(child)
    assert rig.status(job_id) == "queued"
    assert rig.pool.ready() is False
    child.say("taken")
    assert rig.status(job_id) == "queued"
    rig.pool.run_pass()
    # Recorded as running first, then told to go.
    assert rig.status(job_id) == "running"
    assert child.heard() == ("go",)
    child.say("done", {"slept_ms": 0})
    rig.pool.run_pass()
    snapshot = rig.table.get(job_id)
    assert snapshot is not None
    assert (snapshot["status"], snapshot["result"]) == ("succeeded", {"slept_ms": 0})
    assert rig.pool.ready() is True
    assert not child.proc.killed


@pytest.mark.parametrize("ending", ["cancelled", "timed_out", "drained"])
def test_a_job_that_ended_before_it_was_taken_is_dropped_not_run(rig: Rig, ending: str) -> None:
    child = rig.ready_child()
    job_id = rig.offered(child, timeout_ms=500)
    if ending == "cancelled":
        rig.table.cancel(job_id)
    elif ending == "timed_out":
        rig.clock.advance(0.5)
    else:
        rig.table.begin_drain()
    rig.pool.run_pass()
    child.say("taken")
    rig.pool.run_pass()
    # The child is told not to run it, and is kept: it did nothing wrong.
    assert child.heard() == ("drop",)
    assert child.heard_nothing()
    assert rig.status(job_id) == {"drained": "failed"}.get(ending, ending)
    assert not child.proc.killed
    assert len(rig.starter.children) == 1
    assert rig.table.sample()[0].queue["test.delay"].count == 0
    if ending != "drained":
        again = rig.running(child)
        assert rig.status(again) == "running"


def test_an_acknowledgement_already_in_the_pipe_is_read_before_a_death_is_acted_on(
    rig: Rig,
) -> None:
    child = rig.ready_child()
    job_id = rig.offered(child)

    def take_then_die() -> None:
        # During the parent's look at the process, which comes before it reads the pipe.
        child.say("taken")
        child.proc.alive = False

    child.proc.before_alive = take_then_die
    rig.pool.run_pass()
    snapshot = rig.table.get(job_id)
    assert snapshot is not None
    # It was taken, so it is a crash of a running job, never a second run elsewhere.
    assert (snapshot["status"], snapshot["error"]) == ("failed", CRASHED)
    assert rig.table.sample()[0].queue["test.delay"].count == 1
    assert rig.replaced("crashed") == 1


def test_a_result_already_in_the_pipe_is_read_before_a_death_is_acted_on(rig: Rig) -> None:
    child = rig.ready_child()
    job_id = rig.running(child)

    def finish_then_die() -> None:
        child.say("done", {"slept_ms": 0})
        child.proc.alive = False

    child.proc.before_alive = finish_then_die
    rig.pool.run_pass()
    snapshot = rig.table.get(job_id)
    assert snapshot is not None
    assert (snapshot["status"], snapshot["result"]) == ("succeeded", {"slept_ms": 0})
    assert (rig.replaced("crashed"), rig.replaced("idle_exit")) == (0, 1)


def test_a_child_that_dies_before_taking_the_job_leaves_it_queued(rig: Rig) -> None:
    first = rig.ready_child()
    job_id = rig.offered(first)
    first.die()
    rig.pool.run_pass()
    # Read straight from the table after the pass that saw the death: still queued, never run.
    assert rig.status(job_id) == "queued"
    assert rig.table.sample()[0].queue["test.delay"].count == 0
    assert rig.replaced("crashed") == 1
    rig.clock.advance(1.0)
    second = rig.ready_child()
    assert second.heard() == ("run", "test.delay", {"delay_ms": 0})
    second.say("taken")
    rig.pool.run_pass()
    assert second.heard() == ("go",)
    second.say("done", {"slept_ms": 0})
    rig.pool.run_pass()
    assert rig.status(job_id) == "succeeded"
    assert rig.table.sample()[0].queue["test.delay"].count == 1


def test_a_second_death_before_taking_the_job_fails_it(rig: Rig) -> None:
    first = rig.ready_child()
    job_id = rig.offered(first)
    first.die()
    rig.pool.run_pass()
    rig.clock.advance(1.0)
    second = rig.ready_child()
    assert second.heard() == ("run", "test.delay", {"delay_ms": 0})
    second.die()
    rig.pool.run_pass()
    snapshot = rig.table.get(job_id)
    assert snapshot is not None
    assert (snapshot["status"], snapshot["error"]) == ("failed", CRASHED)
    assert rig.replaced("crashed") == 2


def test_a_child_that_never_answers_an_offer_is_ended(rig: Rig) -> None:
    child = rig.ready_child()
    job_id = rig.offered(child, timeout_ms=300000)
    rig.clock.advance(pool_module.TAKE_TIMEOUT_SECONDS)
    rig.pool.run_pass()
    assert not child.proc.killed
    rig.clock.advance(0.001)
    rig.pool.run_pass()
    assert child.proc.killed
    assert rig.status(job_id) == "queued"


def test_a_cancelled_running_job_ends_its_child_at_once(rig: Rig) -> None:
    child = rig.ready_child()
    job_id = rig.running(child)
    rig.table.cancel(job_id)
    rig.pool.run_pass()
    assert child.proc.killed
    assert rig.replaced("cancelled") == 1
    # It had been sent `go`, so its place is filled without a delay.
    rig.pool.run_pass()
    assert len(rig.starter.children) == 2


@pytest.mark.parametrize("ending", ["cancelled", "timed_out"])
def test_a_job_that_ends_between_its_recording_and_go_costs_the_child(
    rig: Rig, ending: str
) -> None:
    child = rig.ready_child()
    job_id = rig.offered(child, timeout_ms=500)
    acknowledge = rig.table.acknowledge

    def acknowledge_then_end(job: Job) -> bool:
        recorded = acknowledge(job)
        # The moment after the table recorded `running` and before `go` is sent.
        if ending == "cancelled":
            rig.table.cancel(job_id)
        else:
            rig.clock.advance(0.5)
        return recorded

    rig.table.acknowledge = acknowledge_then_end  # type: ignore[method-assign]
    child.say("taken")
    rig.pool.run_pass()
    assert rig.status(job_id) == ending
    # Never told to go, ended, and counted as a replacement.
    assert child.heard_nothing()
    assert child.proc.killed
    reason = "cancelled" if ending == "cancelled" else "deadline"
    assert rig.replaced(reason) == 1
    assert rig.pool._slots[0].state == "down"


@pytest.mark.parametrize("ending", ["cancelled", "timed_out"])
def test_an_answer_that_comes_after_the_job_ended_still_costs_the_child(
    rig: Rig, ending: str
) -> None:
    child = rig.ready_child()
    job_id = rig.offered(child, timeout_ms=500)
    child.say("taken")
    rig.pool.run_pass()
    assert child.heard() == ("go",)
    if ending == "cancelled":
        rig.table.cancel(job_id)
    else:
        rig.clock.advance(0.5)
    # Its answer is already in the pipe when the monitor next looks.
    child.say("done", {"slept_ms": 0})
    waiting = rig.submit()
    rig.pool.run_pass()
    snapshot = rig.table.get(job_id)
    assert snapshot is not None
    assert (snapshot["status"], snapshot["result"]) == (ending, None)
    assert child.proc.killed
    assert rig.replaced("cancelled" if ending == "cancelled" else "deadline") == 1
    # The next job waits for the replacement; the ended child is offered nothing.
    assert child.heard_nothing()
    assert rig.status(waiting) == "queued"
    rig.pool.run_pass()
    assert len(rig.starter.children) == 2


def _starts_only_at(rig: Rig, delay: float) -> None:
    """No child is started until `delay` seconds from now, and one is started then."""
    count = len(rig.starter.children)
    rig.pool.run_pass()
    began = rig.clock.now
    rig.clock.now = began + delay - 0.001
    rig.pool.run_pass()
    assert len(rig.starter.children) == count, f"a child started before {delay} seconds"
    rig.clock.now = began + delay
    rig.pool.run_pass()
    assert len(rig.starter.children) == count + 1


def test_children_that_die_before_any_job_start_ever_later(rig: Rig) -> None:
    for delay in (1.0, 2.0, 4.0, 8.0):
        child = rig.starter.children[-1] if rig.starter.children else None
        if child is None:
            rig.pool.run_pass()
            child = rig.starter.children[-1]
        child.say("ready")
        child.die()
        _starts_only_at(rig, delay)
    assert rig.replaced("idle_exit") == 4
    # One that takes a job ends the run of failures.
    child = rig.starter.children[-1]
    child.say("ready")
    rig.pool.run_pass()
    rig.running(child)
    child.die()
    rig.pool.run_pass()
    rig.pool.run_pass()
    assert len(rig.starter.children) == 6


def test_a_pipe_that_cannot_be_opened_is_counted_and_retried(rig: Rig) -> None:
    rig.starter.fail_pipes = 2
    rig.pool.run_pass()
    assert (rig.replaced("start_failed"), len(rig.starter.children)) == (1, 0)
    rig.clock.advance(1.0)
    _starts_only_at(rig, 2.0)
    assert rig.replaced("start_failed") == 2


@pytest.mark.parametrize("ending", ["cancelled", "timed_out"])
def test_a_child_that_dies_on_an_ended_offer_still_counts_for_the_backoff(
    rig: Rig, ending: str
) -> None:
    child = rig.ready_child()
    job_id = rig.offered(child, timeout_ms=500)
    if ending == "cancelled":
        rig.table.cancel(job_id)
    else:
        rig.clock.advance(0.5)
    child.die()
    _starts_only_at(rig, 1.0)
    assert rig.replaced("crashed") == 1
    assert rig.replaced("cancelled") == 0


def test_the_backoff_runs_from_the_moment_the_child_was_ended(rig: Rig) -> None:
    child = rig.ready_child()
    # Ending this child takes five seconds, as a slow join would.
    child.proc.on_kill = lambda: rig.clock.advance(5.0)
    child.die()
    rig.pool.run_pass()
    assert child.proc.killed
    _starts_only_at(rig, 1.0)


def test_a_child_is_recorded_even_if_the_parent_cannot_close_its_pipe_end(rig: Rig) -> None:
    rig.starter.bad_close = True
    rig.pool.run_pass()
    assert rig.replaced("start_failed") == 0
    child = rig.starter.children[0]
    assert rig.pool._slots[0].proc is cast(Any, child.proc)
    rig.pool.run_pass()
    # One child, not a new one on every pass.
    assert len(rig.starter.children) == 1
    rig.pool.stop()
    assert child.proc.killed


def test_a_start_that_fails_is_ended_counted_and_retried(rig: Rig) -> None:
    def fail(proc: FakeProcess) -> None:
        def explode() -> None:
            raise RuntimeError("no more processes")

        proc.on_start = explode

    rig.starter.prepare = fail
    rig.pool.run_pass()
    child = rig.starter.children[0]
    assert not child.proc.alive
    assert rig.pool._slots[0].state == "down"
    assert rig.replaced("start_failed") == 1
    assert rig.pool.size_and_ready() == (0, 0)
    rig.starter.prepare = None
    _starts_only_at(rig, 1.0)


def test_readiness_is_what_the_monitor_last_published(rig: Rig) -> None:
    assert rig.pool.ready() is False
    rig.pool.run_pass()
    assert (rig.pool.ready(), rig.pool.size_and_ready()) == (False, (1, 0))
    child = rig.starter.children[0]
    child.say("ready")
    rig.pool.run_pass()
    assert (rig.pool.ready(), rig.pool.size_and_ready()) == (True, (1, 1))
    # A monitor that has not published for a while cannot start a job either.
    rig.clock.advance(pool_module.STALE_SECONDS + 0.001)
    assert rig.pool.ready() is False
    rig.pool.run_pass()
    assert rig.pool.ready() is True


def test_readiness_never_counts_a_dead_child(rig: Rig) -> None:
    rig.pool.run_pass()
    child = rig.starter.children[0]
    child.say("ready")

    def die_quietly() -> None:
        # After the monitor's look at the process, before it publishes.
        child.proc.before_alive = lambda: setattr(child.proc, "alive", False)

    child.proc.before_alive = die_quietly
    rig.pool.run_pass()
    assert rig.pool._slots[0].state == "idle"
    # Seen dead when the snapshot was made: neither idle nor part of the pool's size.
    assert (rig.pool.ready(), rig.pool.size_and_ready()) == (False, (0, 0))


def _use_while_stuck(pool: Pool, entered: threading.Event, resume: threading.Event) -> None:
    """Read the pool and stop it while its monitor is stuck; neither may wait for the monitor."""
    assert entered.wait(30)
    results: list[object] = []

    def use() -> None:
        results.append(pool.ready())
        results.append(pool.size_and_ready())
        pool.stop()
        results.append("stopped")

    user = threading.Thread(target=use, daemon=True)
    user.start()
    user.join(30)
    stuck = user.is_alive()
    if stuck:
        resume.set()
    assert not stuck, "a request or the stop waited for the stuck monitor"
    assert results == [False, (0, 0), "stopped"]


def test_a_child_whose_start_outlasts_the_stop_is_ended_by_the_monitor(
    rig: Rig, monkeypatch: pytest.MonkeyPatch
) -> None:
    monkeypatch.setattr(pool_module, "STOP_LOCK_SECONDS", 0.05)
    monkeypatch.setattr(pool_module, "JOIN_SECONDS", 0.05)
    entered, resume = threading.Event(), threading.Event()

    def stall(proc: FakeProcess) -> None:
        def inside_the_start() -> None:
            # The process is being made; nobody can signal it until the start returns.
            entered.set()
            resume.wait(60)

        proc.on_start = inside_the_start

    rig.starter.prepare = stall
    rig.pool.start()
    _use_while_stuck(rig.pool, entered, resume)
    child = rig.starter.children[0]
    # The stop left the slot to the monitor, which still holds the only way to end the child.
    assert rig.pool._slots[0].proc is cast(Any, child.proc)
    resume.set()
    rig.pool._thread.join(30)
    assert not rig.pool._thread.is_alive()
    assert child.proc.started
    assert child.proc.killed
    assert [slot.state for slot in rig.pool._slots] == ["down"]
    assert len(rig.starter.children) == 1


def test_no_child_is_started_once_a_stop_has_begun(monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setattr(pool_module, "STOP_LOCK_SECONDS", 0.05)
    monkeypatch.setattr(pool_module, "JOIN_SECONDS", 0.05)
    entered, resume = threading.Event(), threading.Event()

    class StuckPipe(Scripted):
        def pipe(self) -> tuple[Connection, Connection]:
            entered.set()
            resume.wait(60)
            return super().pipe()

    log = JsonLog(None)
    two = dataclasses.replace(SETTINGS, concurrency=2)
    starter = StuckPipe()
    pool = Pool(two, JobTable(two, log), log, starter)
    pool.start()
    _use_while_stuck(pool, entered, resume)
    resume.set()
    pool._thread.join(30)
    assert not pool._thread.is_alive()
    # Neither the slot whose pipe was being opened nor the one after it got a child.
    assert starter.children == []
    assert [slot.state for slot in pool._slots] == ["down", "down"]


def test_the_monitor_survives_an_unexpected_error(rig: Rig) -> None:
    real_tick = rig.table.tick
    failures = [3]

    def tick() -> None:
        if failures[0] > 0:
            failures[0] -= 1
            raise RuntimeError("secret text that must not be logged")
        real_tick()

    rig.table.tick = tick  # type: ignore[method-assign]
    rig.pool.start()
    wait_until(lambda: len(rig.starter.children) == 1, "the monitor to go on and start a child")
    rig.pool.stop()
    rig.table.tick = real_tick  # type: ignore[method-assign]
    wait_until(lambda: rig.log.getvalue().count("monitor_error") == 3, "three error lines")
    lines = [json.loads(line) for line in rig.log.getvalue().splitlines()]
    errors = [line for line in lines if line["event"] == "monitor_error"]
    assert all(set(line) == {"ts", "level", "event"} for line in errors)
    assert all(line["level"] == "warning" for line in errors)
    assert "secret text" not in rig.log.getvalue()
    assert "RuntimeError" not in rig.log.getvalue()


def test_real_workers_run_a_job_and_none_outlives_a_stop() -> None:
    log = JsonLog(None)
    table = JobTable(SETTINGS, log)

    procs: list[BaseProcess] = []

    class Recording(Starter):
        def process(self, child: Connection) -> BaseProcess:
            procs.append(super().process(child))
            return procs[-1]

    pool = Pool(SETTINGS, table, log, Recording(test_tasks=True))
    pool.start()
    try:
        snapshot, _ = table.submit("test.delay", {"delay_ms": 0}, 30000, None)

        def ended() -> bool:
            current = table.get(str(snapshot["id"]))
            return current is not None and current["status"] == "succeeded"

        wait_until(ended, "the job to succeed", 60)
    finally:
        pool.stop()
    assert len(procs) == 1
    with pytest.raises(ValueError, match="closed"):
        # Killed, joined and closed by the stop.
        procs[0].is_alive()
    assert pool.size_and_ready() == (0, 0)


class Parent:
    """The parent's side of a pipe to `worker.serve` running on a thread of the test."""

    def __init__(self, go_wait: float = 30.0) -> None:
        self.calls: list[str] = []
        self.conn, child = multiprocessing.Pipe(duplex=True)
        self.thread = threading.Thread(
            target=worker.serve, args=(child, True, self._run, go_wait), daemon=True
        )
        self.thread.start()
        assert self.heard() == ("ready",)

    def _run(self, task: str, payload: tasks.JsonObject, _test_tasks: bool) -> tasks.JsonObject:
        self.calls.append(task)
        return {"ran": payload}

    def heard(self) -> object:
        assert self.conn.poll(10), "the worker sent nothing"
        return self.conn.recv()

    def offer(self) -> None:
        self.conn.send(("run", "test.delay", {"delay_ms": 0}))
        assert self.heard() == ("taken",)

    def ended(self) -> bool:
        self.thread.join(10)
        return not self.thread.is_alive()


def test_the_worker_runs_a_task_only_on_go() -> None:
    parent = Parent()
    parent.offer()
    assert parent.calls == []
    parent.conn.send(("drop",))
    # Dropped: it is back waiting for work and has run nothing.
    parent.offer()
    assert parent.calls == []
    parent.conn.send(("go",))
    assert parent.heard() == ("done", {"ran": {"delay_ms": 0}})
    assert parent.calls == ["test.delay"]
    parent.conn.close()
    assert parent.ended()


def test_the_worker_exits_when_neither_go_nor_drop_comes() -> None:
    parent = Parent(go_wait=0.05)
    parent.offer()
    assert parent.ended()
    assert parent.calls == []


@pytest.mark.parametrize("answer", [("run", "test.delay", {}), ("stop",), "go", None])
def test_the_worker_exits_on_anything_but_go_or_drop(answer: object) -> None:
    parent = Parent()
    parent.offer()
    if answer is None:
        parent.conn.close()
    else:
        parent.conn.send(answer)
    assert parent.ended()
    assert parent.calls == []
