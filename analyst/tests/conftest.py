from __future__ import annotations

import contextlib
import dataclasses
import uuid
from collections.abc import Callable, Iterator
from typing import Any

import pytest

from analyst import tasks
from analyst.server import Service
from analyst.settings import Settings
from support import TOKEN, wait_ready

BASE = Settings(
    token=TOKEN,
    host="127.0.0.1",
    port=0,
    concurrency=2,
    capacity=16,
    result_capacity=64,
    retention_seconds=60,
    drain_seconds=2,
    max_connections=16,
    test_tasks=True,
    log_json=False,
)

MakeService = Callable[..., Service]
MakeName = Callable[[], str]


@pytest.fixture
def make_service() -> Iterator[MakeService]:
    created: list[Service] = []

    def make(stream: Any = None, timings: Any = None, **overrides: Any) -> Service:
        settings = dataclasses.replace(BASE, **overrides)
        service = Service(settings, stream, timings)
        service.start()
        created.append(service)
        wait_ready(service.port, host=settings.host)
        return service

    yield make
    for service in created:
        service.stop()


@pytest.fixture
def service(make_service: MakeService) -> Service:
    return make_service()


@pytest.fixture
def hold_name() -> Iterator[MakeName]:
    """Names for held jobs; their release files are removed afterwards."""
    names: list[str] = []

    def make() -> str:
        names.append(uuid.uuid4().hex[:16])
        return names[-1]

    yield make
    for name in names:
        with contextlib.suppress(OSError):
            tasks.release_file(name).unlink()
