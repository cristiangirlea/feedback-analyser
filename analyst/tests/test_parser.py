"""The same bytes get the same answer however they are split into reads."""

from __future__ import annotations

import dataclasses
import json
import socket
from typing import cast

import pytest

from analyst.protocol import error_body
from analyst.server import Service
from conftest import BASE
from corpus import CUT_SHORT, HEALTH, MALFORMED, SILENT, VALID, Case
from support import ScriptedSocket, parse

# Room for one job per split of a submission.
ROOMY = dataclasses.replace(BASE, capacity=10**6, result_capacity=10**6)
EVERY_SPLIT_UP_TO = 2048


def stopped() -> float:
    """A clock that stands still: a slow machine must not turn many small reads into a timeout."""
    return 0.0


Outcome = tuple[int, str | None] | None


def outcome(service: Service, chunks: list[bytes], *, stall: bool = False) -> Outcome:
    """What the server's own connection handler answers to these reads; None for no reply."""
    conn = ScriptedSocket(chunks, stall=stall)
    service._serve(cast(socket.socket, conn))
    if not conn.sent:
        return None
    response = parse(conn.sent)
    assert response.headers["connection"] == "close"
    assert len(response.body) == int(response.headers["content-length"])
    if response.headers["content-type"] != "application/json":
        return response.status, None
    error = json.loads(response.body).get("error")
    if error is None:
        return response.status, None
    assert response.body == error_body(error["code"])
    return response.status, error["code"]


def split_points(size: int) -> list[int]:
    """Every two-way split of a short message; the ends and a spread of a long one."""
    if size <= EVERY_SPLIT_UP_TO:
        return list(range(1, size))
    spread = range(300, size - 32, max(1, (size - 332) // 32))
    return sorted({*range(1, 300), *spread, *range(size - 32, size)})


def one_at_a_time(data: bytes) -> list[bytes]:
    return [data[i : i + 1] for i in range(len(data))]


@pytest.mark.parametrize("case", VALID + MALFORMED, ids=lambda case: str(case[0]))
def test_answer_does_not_depend_on_how_reads_are_split(case: Case) -> None:
    _, data, status, code = case
    service = Service(ROOMY, clock=stopped)
    expected = (status, code)
    assert outcome(service, [data]) == expected, "at once"
    assert outcome(service, one_at_a_time(data)) == expected, "one byte at a time"
    for point in split_points(len(data)):
        assert outcome(service, [data[:point], data[point:]]) == expected, f"split at {point}"


@pytest.mark.parametrize("case", SILENT, ids=lambda case: str(case[0]))
def test_only_what_the_protocol_exempts_closes_silently(case: tuple[str, bytes]) -> None:
    _, data = case
    service = Service(ROOMY, clock=stopped)
    assert outcome(service, [data]) is None
    assert outcome(service, one_at_a_time(data)) is None
    for point in range(1, len(data)):
        assert outcome(service, [data[:point], data[point:]]) is None


@pytest.mark.parametrize("case", CUT_SHORT, ids=lambda case: str(case[0]))
def test_a_request_cut_short_by_a_half_close_is_answered(case: tuple[str, bytes]) -> None:
    _, data = case
    service = Service(ROOMY)
    expected = (400, "invalid_request")
    assert outcome(service, [data]) == expected
    assert outcome(service, one_at_a_time(data)) == expected
    for point in range(1, len(data)):
        assert outcome(service, [data[:point], data[point:]]) == expected


def test_a_head_that_stalls_closes_without_a_reply() -> None:
    service = Service(ROOMY)
    for point in range(1, len(HEALTH)):
        # The time ran out while the head was read: the protocol gives that no reply.
        assert outcome(service, [HEALTH[:point]], stall=True) is None
    assert outcome(service, [HEALTH], stall=True) == (200, None)


def test_every_prefix_of_a_valid_request_waits_for_more() -> None:
    service = Service(ROOMY)
    case = next(item for item in VALID if item[0] == "submission")
    data = case[1]
    for point in range(1, len(data)):
        prefix = outcome(service, one_at_a_time(data[:point]), stall=True)
        # Nothing but silence or the body timeout: no prefix is refused as malformed.
        assert prefix in (None, (408, "request_timeout")), point
