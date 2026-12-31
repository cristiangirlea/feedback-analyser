"""The job table: admission, states, deadlines, retention and the numbers behind /metrics."""

from __future__ import annotations

import json
import math
import statistics
import threading
import time
import uuid
from collections import deque
from collections.abc import Callable
from dataclasses import dataclass, field

from analyst import grouping, tasks
from analyst.log import JsonLog
from analyst.metrics import Counters
from analyst.protocol import MAX_BODY_BYTES, HttpError, dump, job_error
from analyst.settings import Settings

RECENT_RUNS = 100
RETRY_MIN = 1
RETRY_MAX = 300


def _fit_grouping(result: tasks.JsonObject, excess: int) -> bytes:
    """Drop the lightest terms, counting their escaped bytes and the commas they lose."""
    themes = result.get("new_themes")
    if not isinstance(themes, list):
        return dump(result)
    removals: list[tuple[float, list[object]]] = []
    for theme in themes:
        words = theme["keywords"]
        for word in reversed(words):
            removals.append((word["weight"], words))
    for _, words in sorted(removals, key=lambda entry: entry[0]):
        excess -= len(dump(words.pop())) + int(bool(words))
        if excess <= 0:
            break
    return dump(result)


@dataclass
class Job:
    id: str
    task: str
    timeout_ms: int
    key: str | None
    created: float
    deadline: float
    payload: tasks.JsonObject | None = field(repr=False)
    status: str = "queued"
    started: float | None = None
    result: bytes | None = None
    error: dict[str, object] | None = None
    # Handed to a child that has not yet said it took the job.
    offered: bool = False
    # A child died before taking it; a second such death fails it.
    returned: bool = False

    def snapshot(self) -> dict[str, object]:
        return {
            "id": self.id,
            "task": self.task,
            "status": self.status,
            "timeout_ms": self.timeout_ms,
            "result": json.loads(self.result) if self.result is not None else None,
            "error": self.error,
            "progress": None,
        }


class JobTable:
    """Every call first applies deadlines and retention as of now, so none sees a stale state."""

    def __init__(
        self, settings: Settings, log: JsonLog, clock: Callable[[], float] = time.monotonic
    ) -> None:
        self._settings = settings
        self._log = log
        self._clock = clock
        self._lock = threading.Lock()
        self._jobs: dict[str, Job] = {}
        self._active: dict[str, Job] = {}
        self._keys: dict[str, str] = {}
        self._queue: deque[Job] = deque()
        self._expiry: deque[tuple[float, str]] = deque()
        self._running = 0
        self._recent_runs: deque[float] = deque(maxlen=RECENT_RUNS)
        self._draining = False
        self.counters = Counters.start(tasks.enabled(settings.test_tasks))

    @property
    def draining(self) -> bool:
        return self._draining

    def submit(
        self, task: str, payload: tasks.JsonObject, timeout_ms: int, key: str | None
    ) -> tuple[dict[str, object], bool]:
        with self._lock:
            now = self._now()
            if self._draining:
                raise HttpError("draining", 1)
            if key is not None and key in self._keys:
                return self._jobs[self._keys[key]].snapshot(), False
            full = len(self._active) >= self._settings.capacity
            if task.startswith("agent."):
                agents = sum(job.task.startswith("agent.") for job in self._active.values())
                full |= agents >= max(1, self._settings.concurrency - 1)
            if full:
                self.counters.rejected += 1
                raise HttpError("capacity_exceeded", self._retry_for_active())
            if len(self._expiry) >= self._settings.result_capacity:
                self.counters.rejected += 1
                raise HttpError("capacity_exceeded", self._retry_for_results(now))
            job = Job(
                uuid.uuid4().hex, task, timeout_ms, key, now, now + timeout_ms / 1000, payload
            )
            self._jobs[job.id] = job
            self._active[job.id] = job
            if key is not None:
                self._keys[key] = job.id
            self._queue.append(job)
            self.counters.submitted[task] += 1
            return job.snapshot(), True

    def get(self, job_id: str) -> dict[str, object] | None:
        with self._lock:
            self._now()
            job = self._jobs.get(job_id)
            return job.snapshot() if job else None

    def cancel(self, job_id: str) -> dict[str, object] | None:
        with self._lock:
            now = self._now()
            job = self._jobs.get(job_id)
            if job is None:
                return None
            if job.id in self._active:
                self._finish(job, "cancelled", None, None, now)
            return job.snapshot()

    def reserve(self) -> Job | None:
        """Pick the oldest queued job for a child; it stays queued until the child takes it."""
        with self._lock:
            self._now()
            if not self._queue:
                return None
            job = self._queue.popleft()
            job.offered = True
            return job

    def acknowledge(self, job: Job) -> bool:
        """The child took the job: it runs from now. False if it ended in the meantime."""
        with self._lock:
            now = self._now()
            if job.status != "queued" or not job.offered:
                return False
            job.offered = False
            job.status = "running"
            job.started = now
            self._running += 1
            self.counters.queue[job.task].observe(now - job.created)
            return True

    def is_running(self, job: Job) -> bool:
        """Whether the job still runs as of now; asked once more before a child is told to go."""
        with self._lock:
            self._now()
            return job.status == "running"

    def give_back(self, job: Job) -> None:
        """The child died before taking the job: queued for another child once, then failed."""
        with self._lock:
            now = self._now()
            if job.status != "queued" or not job.offered:
                return
            if job.returned:
                self._finish(job, "failed", None, job_error("worker_crashed"), now)
                return
            job.offered = False
            job.returned = True
            self._queue.appendleft(job)

    def finish(
        self,
        job: Job,
        status: str,
        result: tasks.JsonObject | None,
        error_code: str | None,
    ) -> bool:
        """Record how a running job ended. False if its deadline or a cancel came first."""
        with self._lock:
            now = self._now()
            if job.status != "running":
                return False
            error = job_error(error_code) if error_code else None
            self._finish(job, status, result, error, now)
            return True

    def tick(self) -> None:
        """Apply deadlines and retention when nothing else has called for a while."""
        with self._lock:
            self._now()

    def begin_drain(self) -> None:
        with self._lock:
            now = self._now()
            self._draining = True
            for job in [j for j in self._active.values() if j.status == "queued"]:
                self._finish(job, "failed", None, job_error("service_restarted"), now)

    def cancel_running(self) -> int:
        with self._lock:
            now = self._now()
            running = [j for j in self._active.values() if j.status == "running"]
            for job in running:
                self._finish(job, "cancelled", None, None, now)
            return len(running)

    def running_count(self) -> int:
        with self._lock:
            self._now()
            return self._running

    def sample(self) -> tuple[Counters, int, int, int]:
        """Copy the numbers under the lock; formatting happens outside it."""
        with self._lock:
            self._now()
            return (
                self.counters.copy(),
                len(self._active) - self._running,
                self._running,
                len(self._expiry),
            )

    def count_thread_failure(self) -> None:
        with self._lock:
            self.counters.thread_failures += 1

    def count_replaced(self, reason: str) -> None:
        with self._lock:
            self.counters.replaced[reason] += 1

    def _now(self) -> float:
        """Read the clock under the lock and bring every job up to that moment."""
        now = self._clock()
        expired = [job for job in self._active.values() if now >= job.deadline]
        # In deadline order, each ending at its deadline, so retention stays in order too.
        for job in sorted(expired, key=lambda item: item.deadline):
            self._finish(job, "timed_out", None, job_error("deadline_exceeded"), job.deadline)
        while self._expiry and self._expiry[0][0] <= now:
            _, job_id = self._expiry.popleft()
            job = self._jobs.pop(job_id)
            if job.key is not None:
                self._keys.pop(job.key, None)
        return now

    def _finish(
        self,
        job: Job,
        status: str,
        result: tasks.JsonObject | None,
        error: dict[str, object] | None,
        now: float,
    ) -> None:
        if job.status == "running":
            self._running -= 1
        elif not job.offered:
            self._queue.remove(job)
        del self._active[job.id]
        job.offered = False
        job.status = status
        job.error = error
        if result is not None:
            # Keep compact bytes and check the whole wire envelope, including Unicode escapes.
            encoded = dump(result)
            limit = MAX_BODY_BYTES - len(dump(job.snapshot())) + len(b"null")
            if len(encoded) > limit and job.task == grouping.TASK:
                encoded = _fit_grouping(result, len(encoded) - limit)
            if len(encoded) > limit:
                job.status = status = "failed"
                job.error = job_error("task_failed")
            else:
                job.result = encoded
        job.payload = None
        self._expiry.append((now + self._settings.retention_seconds, job.id))
        self.counters.finished[(job.task, status)] += 1
        self.counters.duration[job.task].observe(now - job.created)
        queue_ms = run_ms = None
        if job.started is not None:
            self._recent_runs.append(now - job.started)
            queue_ms = round((job.started - job.created) * 1000)
            run_ms = round((now - job.started) * 1000)
        level = "warning" if status in ("failed", "timed_out") else "info"
        self._log.emit(
            level,
            "job",
            job_id=job.id,
            task=job.task,
            job_status=status,
            queue_ms=queue_ms,
            run_ms=run_ms,
        )

    def _retry_for_active(self) -> int:
        median = statistics.median(self._recent_runs) if self._recent_runs else 1.0
        seconds = math.ceil(len(self._active) / self._settings.concurrency * median)
        return max(RETRY_MIN, min(RETRY_MAX, seconds))

    def _retry_for_results(self, now: float) -> int:
        # The protocol clamps the active estimate only; this is the real wait, rounded up.
        return max(RETRY_MIN, math.ceil(self._expiry[0][0] - now))
