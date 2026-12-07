"""Counters and histograms held in memory, and the Prometheus text format."""

from __future__ import annotations

from dataclasses import dataclass, field

from analyst import PROTOCOL_VERSION

BUCKET_LABELS = ("0.05", "0.1", "0.25", "0.5", "1", "2.5", "5", "10", "30", "60", "300")
BUCKETS = tuple(float(label) for label in BUCKET_LABELS)
STATUSES = ("succeeded", "failed", "timed_out", "cancelled")
REPLACE_REASONS = ("crashed", "deadline", "cancelled", "start_failed", "idle_exit")


@dataclass
class Histogram:
    counts: list[int] = field(default_factory=lambda: [0] * len(BUCKETS))
    total: float = 0.0
    count: int = 0

    def observe(self, value: float) -> None:
        for index, bound in enumerate(BUCKETS):
            if value <= bound:
                self.counts[index] += 1
        self.total += value
        self.count += 1

    def copy(self) -> Histogram:
        return Histogram(list(self.counts), self.total, self.count)


@dataclass
class Counters:
    """Every series exists from the start; label values come from fixed sets."""

    submitted: dict[str, int]
    finished: dict[tuple[str, str], int]
    duration: dict[str, Histogram]
    queue: dict[str, Histogram]
    rejected: int = 0
    replaced: dict[str, int] = field(default_factory=lambda: dict.fromkeys(REPLACE_REASONS, 0))
    thread_failures: int = 0

    @classmethod
    def start(cls, task_names: tuple[str, ...]) -> Counters:
        return cls(
            submitted=dict.fromkeys(task_names, 0),
            finished={(t, s): 0 for t in task_names for s in STATUSES},
            duration={t: Histogram() for t in task_names},
            queue={t: Histogram() for t in task_names},
        )

    def copy(self) -> Counters:
        return Counters(
            dict(self.submitted),
            dict(self.finished),
            {k: v.copy() for k, v in self.duration.items()},
            {k: v.copy() for k, v in self.queue.items()},
            self.rejected,
            dict(self.replaced),
            self.thread_failures,
        )


@dataclass(frozen=True)
class Gauges:
    queued: int
    running: int
    retained: int
    pool_size: int
    pool_ready: int
    concurrency: int
    capacity: int
    result_capacity: int


def _number(value: float) -> str:
    return repr(round(value, 6))


def _histogram(lines: list[str], name: str, help_text: str, series: dict[str, Histogram]) -> None:
    lines += [f"# HELP {name} {help_text}", f"# TYPE {name} histogram"]
    for task, hist in series.items():
        for label, count in zip(BUCKET_LABELS, hist.counts, strict=True):
            lines.append(f'{name}_bucket{{task="{task}",le="{label}"}} {count}')
        lines.append(f'{name}_bucket{{task="{task}",le="+Inf"}} {hist.count}')
        lines.append(f'{name}_sum{{task="{task}"}} {_number(hist.total)}')
        lines.append(f'{name}_count{{task="{task}"}} {hist.count}')


def render(counters: Counters, gauges: Gauges) -> str:
    lines: list[str] = []

    def family(name: str, kind: str, help_text: str, samples: list[str]) -> None:
        lines.extend([f"# HELP {name} {help_text}", f"# TYPE {name} {kind}", *samples])

    family(
        "analyst_jobs_total",
        "counter",
        "Jobs that reached a terminal status.",
        [
            f'analyst_jobs_total{{task="{t}",status="{s}"}} {n}'
            for (t, s), n in counters.finished.items()
        ],
    )
    family(
        "analyst_jobs_submitted_total",
        "counter",
        "Accepted submissions that created a job.",
        [f'analyst_jobs_submitted_total{{task="{t}"}} {n}' for t, n in counters.submitted.items()],
    )
    family(
        "analyst_submissions_rejected_total",
        "counter",
        "Submissions answered 429.",
        [f'analyst_submissions_rejected_total{{reason="capacity"}} {counters.rejected}'],
    )
    family(
        "analyst_workers_replaced_total",
        "counter",
        "Worker processes that were ended and replaced.",
        [
            f'analyst_workers_replaced_total{{reason="{r}"}} {n}'
            for r, n in counters.replaced.items()
        ],
    )
    family(
        "analyst_thread_start_failures_total",
        "counter",
        "Connections closed because no thread could be started for them.",
        [f"analyst_thread_start_failures_total {counters.thread_failures}"],
    )
    for name, help_text, value in (
        ("analyst_queue_depth", "Jobs queued now.", gauges.queued),
        ("analyst_jobs_running", "Jobs running now.", gauges.running),
        ("analyst_pool_size", "Worker processes, starting or started.", gauges.pool_size),
        ("analyst_pool_ready", "Worker processes that are ready or busy.", gauges.pool_ready),
        ("analyst_concurrency", "The concurrency setting.", gauges.concurrency),
        ("analyst_capacity", "The capacity setting.", gauges.capacity),
        ("analyst_result_capacity", "The result capacity setting.", gauges.result_capacity),
        ("analyst_results_retained", "Finished jobs retained now.", gauges.retained),
    ):
        family(name, "gauge", help_text, [f"{name} {value}"])
    _histogram(
        lines,
        "analyst_job_duration_seconds",
        "Seconds from submission to terminal status.",
        counters.duration,
    )
    _histogram(
        lines,
        "analyst_job_queue_seconds",
        "Seconds from submission to running.",
        counters.queue,
    )
    family(
        "analyst_info",
        "gauge",
        "Always 1.",
        [f'analyst_info{{protocol="{PROTOCOL_VERSION}"}} 1'],
    )
    return "\n".join(lines) + "\n"
