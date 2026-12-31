"""Worker processes: one monitor thread starts, feeds, watches and replaces them."""

from __future__ import annotations

import contextlib
import multiprocessing
import threading
import time
from collections.abc import Callable
from dataclasses import dataclass
from multiprocessing.connection import Connection
from multiprocessing.process import BaseProcess

from analyst import naming, worker
from analyst.jobs import Job, JobTable
from analyst.log import JsonLog
from analyst.settings import Settings

TICK_SECONDS = 0.01
START_TIMEOUT_SECONDS = 30.0
TAKE_TIMEOUT_SECONDS = 30.0
BACKOFF_FIRST_SECONDS = 1.0
BACKOFF_MAX_SECONDS = 30.0
ERROR_PAUSE_SECONDS = 0.1
JOIN_SECONDS = 2.0
STOP_LOCK_SECONDS = 2.0
STALE_SECONDS = 5.0

_EOF = object()


def backoff(failures: int) -> float:
    """Seconds before the next start after this many failures in a row: 1, 2, 4, up to 30."""
    return float(min(BACKOFF_MAX_SECONDS, BACKOFF_FIRST_SECONDS * 2 ** min(failures - 1, 10)))


class Starter:
    """Opens the pipe and makes the process for one child; the tests put their own in its place."""

    def __init__(self, settings: Settings) -> None:
        self._context = multiprocessing.get_context("spawn")
        self._test_tasks = settings.test_tasks
        self._server = settings.model_server
        self._investigation = settings.investigation

    def pipe(self) -> tuple[Connection, Connection]:
        return self._context.Pipe(duplex=True)

    def process(self, child: Connection) -> BaseProcess:
        return self._context.Process(
            target=worker.main,
            args=(child, self._test_tasks, self._server, self._investigation),
            daemon=True,
        )


@dataclass
class Slot:
    state: str = "down"  # down, starting, idle, offered, running
    proc: BaseProcess | None = None
    conn: Connection | None = None
    job: Job | None = None
    # When the slot entered its state, for the start and take timeouts.
    since: float = 0.0
    retry_at: float = 0.0
    # Children in a row that ended before they were sent `go` for a job.
    failures: int = 0
    took_job: bool = False


@dataclass(frozen=True)
class View:
    """What the monitor last saw; requests read this and never wait for the monitor."""

    size: int = 0
    ready: int = 0
    idle: int = 0
    at: float = 0.0


class Pool:
    def __init__(
        self,
        settings: Settings,
        table: JobTable,
        log: JsonLog,
        starter: Starter | None = None,
        clock: Callable[[], float] = time.monotonic,
    ) -> None:
        self._table = table
        self._log = log
        self._starter = starter or Starter(settings)
        self._clock = clock
        self._slots = [Slot() for _ in range(settings.concurrency)]
        # Held for a whole pass of the monitor; a stop waits for it only so long.
        self._lock = threading.Lock()
        self._closed = False
        # The slot whose child is being started right now, if any.
        self._filling: Slot | None = None
        self._view = View()
        self._stop = threading.Event()
        self._thread = threading.Thread(target=self._loop, name="pool", daemon=True)

    def start(self) -> None:
        self._thread.start()

    def stop(self) -> None:
        self._closed = True
        self._stop.set()
        # A monitor stuck in a start or a pipe keeps the lock; the stop goes on without it.
        held = self._lock.acquire(timeout=STOP_LOCK_SECONDS)
        try:
            # A slot the monitor is still filling is its own to end, once the start returns.
            self._end_all(keep=None if held else self._filling)
            self._publish()
        finally:
            if held:
                self._lock.release()
        if self._thread.is_alive():
            self._thread.join(JOIN_SECONDS)

    def ready(self) -> bool:
        view = self._view
        # A monitor that has stopped publishing cannot start a job either.
        return view.idle > 0 and self._clock() - view.at <= STALE_SECONDS

    def size_and_ready(self) -> tuple[int, int]:
        view = self._view
        return view.size, view.ready

    def run_pass(self) -> None:
        """One look at every slot; the monitor's loop, and the tests, call this."""
        with self._lock:
            if not self._closed:
                self._table.tick()
                for slot in self._slots:
                    if self._closed:
                        break
                    self._step(slot)
            if self._closed:
                # Also what a stop that could not wait for the lock left to this thread.
                self._end_all()
            self._publish()

    def _loop(self) -> None:
        while not self._stop.is_set():
            try:
                self.run_pass()
            except Exception:
                # The monitor must outlive anything unexpected; the line holds no exception text.
                self._log.emit("warning", "monitor_error")
                self._stop.wait(ERROR_PAUSE_SECONDS)
            self._stop.wait(TICK_SECONDS)

    def _publish(self) -> None:
        seen = [(slot.state, self._alive(slot)) for slot in self._slots]
        self._view = View(
            # A child seen dead is not counted, though its slot is not yet cleared.
            size=sum(state != "down" and alive for state, alive in seen),
            ready=sum(state in ("idle", "offered", "running") and alive for state, alive in seen),
            idle=sum(state == "idle" and alive for state, alive in seen),
            at=self._clock(),
        )

    def _step(self, slot: Slot) -> None:
        if slot.state == "down":
            if self._clock() >= slot.retry_at:
                self._spawn(slot)
            return
        # Asked before the pipe is read: whatever a child wrote before it died is then in the pipe.
        dead = not self._alive(slot)
        while True:
            message = self._poll(slot)
            if message is None:
                break
            if message is _EOF or not self._apply(slot, message):
                dead = True
                break
        if slot.state == "down":
            # A message ended the child: its job had been cancelled or had run out of time.
            return
        if dead:
            self._gone(slot)
            return
        waited = self._clock() - slot.since
        if slot.state == "starting":
            if waited > START_TIMEOUT_SECONDS:
                self._gone(slot)
        elif slot.state == "idle":
            self._offer(slot)
        elif slot.state == "offered":
            if waited > TAKE_TIMEOUT_SECONDS:
                self._gone(slot)
        elif slot.job is None or slot.job.status != "running":
            # Cancelled or past its deadline while the child runs it: the table already ended it.
            self._replace(slot)

    def _apply(self, slot: Slot, message: object) -> bool:
        """Act on one message from a child; False when it is not one the slot's state allows."""
        job, conn = slot.job, slot.conn
        if slot.state == "starting" and message == ("ready",):
            slot.state = "idle"
            return True
        if job is None or conn is None or not isinstance(message, tuple):
            return False
        if slot.state == "offered" and message == ("taken",):
            try:
                if self._table.acknowledge(job):
                    # Recorded as running first, so the task never starts on a job that ended.
                    slot.state = "running"
                    if not self._table.is_running(job):
                        # Ended since it was recorded: the child goes, without its `go`.
                        self._replace(slot)
                        return True
                    conn.send(
                        ("go", job.deadline)
                        if job.task == naming.TASK or job.task.startswith("agent.")
                        else ("go",)
                    )
                    slot.took_job = True
                    slot.failures = 0
                else:
                    # Cancelled, expired or drained meanwhile: the child must not run it.
                    conn.send(("drop",))
                    slot.job = None
                    slot.state = "idle"
            except OSError:
                return False
            return True
        if slot.state == "running" and message[:1] in (("done",), ("failed",)):
            if message[0] == "done" and len(message) == 2 and isinstance(message[1], dict):
                recorded = self._table.finish(job, "succeeded", message[1], None)
            else:
                recorded = self._table.finish(job, "failed", None, "task_failed")
            if recorded:
                slot.job = None
                slot.state = "idle"
            else:
                # A cancel or a deadline came first: it costs the worker, answer or no answer.
                self._replace(slot)
            return True
        return False

    def _offer(self, slot: Slot) -> None:
        job = self._table.reserve()
        if job is None or slot.conn is None:
            return
        slot.job = job
        slot.state = "offered"
        slot.since = self._clock()
        try:
            slot.conn.send(("run", job.task, job.payload))
        except OSError:
            self._gone(slot)

    def _alive(self, slot: Slot) -> bool:
        proc = slot.proc
        try:
            return proc is not None and proc.is_alive()
        except ValueError:
            # Closed by a stop that ran beside this thread.
            return False

    def _poll(self, slot: Slot) -> object:
        try:
            if slot.conn is None or not slot.conn.poll():
                return None
            return slot.conn.recv()
        except (EOFError, OSError):
            return _EOF

    def _spawn(self, slot: Slot) -> None:
        parent: Connection | None = None
        child: Connection | None = None
        if self._closed:
            # A stop began while this pass was under way: nothing more is started.
            return
        self._filling = slot
        try:
            parent, child = self._starter.pipe()
            if self._closed:
                parent.close()
                child.close()
                return
            proc = self._starter.process(child)
            # Recorded before it starts, so it is never without an owner.
            slot.proc, slot.conn, slot.state, slot.since = proc, parent, "starting", self._clock()
            proc.start()
            if self._closed:
                # Started after the stop began: ended at once, never placed.
                self._end(slot)
        except Exception:
            # Out of descriptors, processes or memory: counted, backed off and tried again.
            self._end(slot)
            for end in (parent, child):
                if end is not None:
                    with contextlib.suppress(OSError):
                        end.close()
            self._table.count_replaced("start_failed")
            slot.failures += 1
            slot.retry_at = self._clock() + backoff(slot.failures)
            return
        finally:
            self._filling = None
        # Closing the parent's copy makes a dead child show up as end-of-file.
        with contextlib.suppress(Exception):
            child.close()

    def _gone(self, slot: Slot) -> None:
        """The child ended on its own, or stopped answering; what it left unanswered is settled."""
        job, state, took_job = slot.job, slot.state, slot.took_job
        if job is not None and state == "offered":
            self._table.give_back(job)
        elif job is not None and state == "running":
            self._table.finish(job, "failed", None, "worker_crashed")
        self._end(slot)
        reasons = {"starting": "start_failed", "idle": "idle_exit"}
        self._table.count_replaced(reasons.get(state, "crashed"))
        if not took_job:
            # It was never sent `go` for a job, whatever became of the job it was offered.
            slot.failures += 1
        # The clock is read now: ending the child may have taken a while.
        slot.retry_at = self._clock() + (0.0 if took_job else backoff(slot.failures))

    def _replace(self, slot: Slot) -> None:
        """End a healthy child because the job it runs was ended for it."""
        job = slot.job
        self._end(slot)
        slot.retry_at = self._clock()
        timed_out = job is not None and job.status == "timed_out"
        self._table.count_replaced("deadline" if timed_out else "cancelled")

    def _end_all(self, keep: Slot | None = None) -> None:
        for slot in self._slots:
            if slot is not keep:
                self._end(slot)

    def _end(self, slot: Slot) -> None:
        proc, conn = slot.proc, slot.conn
        slot.proc, slot.conn, slot.job = None, None, None
        slot.state, slot.took_job = "down", False
        if proc is not None:
            # One that never started, or that another thread closed, has nothing to end.
            with contextlib.suppress(OSError, ValueError, AttributeError, AssertionError):
                proc.kill()
                proc.join(JOIN_SECONDS)
            with contextlib.suppress(ValueError):
                proc.close()
        if conn is not None:
            with contextlib.suppress(OSError):
                conn.close()
