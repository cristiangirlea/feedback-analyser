"""Settings, tasks, metrics and the token file, without a server."""

from __future__ import annotations

import dataclasses
import os
import socket
import stat
import subprocess
import sys
import threading
from collections.abc import Callable
from pathlib import Path
from typing import Any, cast

import pytest

from analyst import healthcheck, tasks
from analyst.metrics import Counters, Gauges, Histogram, render
from analyst.server import Service
from analyst.settings import Settings, SettingsError, load_settings
from conftest import BASE
from support import TOKEN, ScriptedSocket, parse

pytestmark = pytest.mark.filterwarnings("error")


def test_defaults() -> None:
    settings = load_settings({"ANALYST_TOKEN": TOKEN})
    assert (settings.host, settings.port, settings.concurrency) == ("127.0.0.1", 8080, 2)
    assert (settings.capacity, settings.result_capacity) == (128, 384)
    assert (settings.retention_seconds, settings.drain_seconds) == (300, 30)
    assert settings.test_tasks is False
    assert settings.log_json is True


def test_empty_values_count_as_unset() -> None:
    settings = load_settings({"ANALYST_TOKEN": TOKEN, "ANALYST_PORT": "", "ANALYST_LOG": ""})
    assert settings.port == 8080


@pytest.mark.parametrize(
    "token",
    ["", "short", "x" * 31, "has space " + "x" * 30, "tab\t" + "x" * 31, "é" * 40],
)
def test_bad_tokens_are_refused_without_echo(token: str) -> None:
    with pytest.raises(SettingsError) as caught:
        load_settings({"ANALYST_TOKEN": token})
    assert "ANALYST_TOKEN" in str(caught.value)
    if token:
        assert token not in str(caught.value)


@pytest.mark.parametrize("length", [32, 256, 257, 4096])
def test_a_token_has_a_least_and_a_greatest_length(length: int) -> None:
    assert load_settings({"ANALYST_TOKEN": "x" * length}).token == "x" * length


@pytest.mark.parametrize("length", [4097, 17000, 100000])
def test_a_token_too_long_for_a_request_head_is_refused(length: int, tmp_path: Path) -> None:
    with pytest.raises(SettingsError, match="ANALYST_TOKEN must hold 32 to 4096"):
        load_settings({"ANALYST_TOKEN": "x" * length})
    if length <= 65536 and os.name == "posix":
        path = tmp_path / "token"
        path.write_text("x" * length)
        path.chmod(0o600)
        with pytest.raises(SettingsError, match="ANALYST_TOKEN_FILE must hold 32 to 4096"):
            load_settings({"ANALYST_TOKEN_FILE": str(path)})


def test_the_longest_token_still_fits_a_request_head() -> None:
    token = "x" * 4096
    service = Service(dataclasses.replace(BASE, token=token))
    padding = b"".join(b"X-Pad-%03d: " % i + b"a" * 90 + b"\r\n" for i in range(100))
    head = (
        b"GET /healthz HTTP/1.1\r\n" + padding + f"Authorization: Bearer {token}\r\n\r\n".encode()
    )
    # More than ten thousand bytes of other headers beside it, and still within the limit.
    assert len(padding) > 10000
    conn = ScriptedSocket([head])
    service._serve(cast(socket.socket, conn))
    assert parse(conn.sent).status == 200


def test_token_sources_are_exclusive(tmp_path: Path) -> None:
    path = tmp_path / "token"
    path.write_text(TOKEN)
    with pytest.raises(SettingsError, match="only one"):
        load_settings({"ANALYST_TOKEN": TOKEN, "ANALYST_TOKEN_FILE": str(path)})
    with pytest.raises(SettingsError, match="required"):
        load_settings({})


@pytest.mark.skipif(os.name != "posix", reason="file modes")
def test_token_file(tmp_path: Path) -> None:
    path = tmp_path / "token"
    path.write_text(TOKEN + "\n")
    path.chmod(0o600)
    assert load_settings({"ANALYST_TOKEN_FILE": str(path)}).token == TOKEN
    path.chmod(0o640)
    with pytest.raises(SettingsError, match="group or others"):
        load_settings({"ANALYST_TOKEN_FILE": str(path)})
    path.chmod(stat.S_IRUSR | stat.S_IWUSR)
    path.write_text("short")
    with pytest.raises(SettingsError) as caught:
        load_settings({"ANALYST_TOKEN_FILE": str(path)})
    assert "short" not in str(caught.value)
    with pytest.raises(SettingsError, match="cannot be read"):
        load_settings({"ANALYST_TOKEN_FILE": str(tmp_path / "missing")})
    long = tmp_path / "long"
    long.write_text("y" * 257 + "\n")
    long.chmod(0o600)
    assert load_settings({"ANALYST_TOKEN_FILE": str(long)}).token == "y" * 257
    long.write_text("y" * 65537)
    with pytest.raises(SettingsError, match="over 65536 bytes"):
        load_settings({"ANALYST_TOKEN_FILE": str(long)})


def _token_file(tmp_path: Path, name: str = "token", text: str = TOKEN) -> Path:
    path = tmp_path / name
    path.write_text(text)
    path.chmod(0o600)
    return path


@pytest.mark.skipif(os.name != "posix", reason="file modes")
def test_token_file_that_grows_after_its_size_was_checked_is_refused(
    tmp_path: Path, monkeypatch: pytest.MonkeyPatch
) -> None:
    path = _token_file(tmp_path, text="y" * 65536)
    real_fstat = os.fstat

    def grow_after(fd: int) -> os.stat_result:
        info = real_fstat(fd)
        if info.st_size == 65536:
            # One more byte arrives between the size check and the read.
            with path.open("a") as handle:
                handle.write("y")
        return info

    monkeypatch.setattr(os, "fstat", grow_after)
    with pytest.raises(SettingsError, match="over 65536 bytes"):
        load_settings({"ANALYST_TOKEN_FILE": str(path)})


def _swap_at_open(monkeypatch: pytest.MonkeyPatch, path: Path, swap: Callable[[], None]) -> None:
    """Change what the name points at between the look at the name and its open."""
    real_open = os.open

    def swapping_open(name: Any, flags: int, *args: Any) -> int:
        if str(name) == str(path):
            swap()
        return real_open(name, flags, *args)

    monkeypatch.setattr(os, "open", swapping_open)


@pytest.mark.skipif(os.name != "posix", reason="file kinds")
def test_token_file_swapped_for_a_link_is_refused_where_open_cannot_refuse_links(
    tmp_path: Path, monkeypatch: pytest.MonkeyPatch
) -> None:
    path = _token_file(tmp_path)
    other = _token_file(tmp_path, "other", "z" * 40)

    def swap() -> None:
        path.unlink()
        path.symlink_to(other)

    # As on a platform without the flag: the open follows the link it is handed.
    monkeypatch.delattr(os, "O_NOFOLLOW")
    _swap_at_open(monkeypatch, path, swap)
    with pytest.raises(SettingsError, match="replaced while it was opened"):
        load_settings({"ANALYST_TOKEN_FILE": str(path)})


@pytest.mark.skipif(os.name != "posix", reason="file kinds")
@pytest.mark.parametrize("kind", ["link", "fifo", "device link"])
def test_token_file_swapped_before_its_open_is_judged_by_what_was_opened(
    tmp_path: Path, monkeypatch: pytest.MonkeyPatch, kind: str
) -> None:
    path = _token_file(tmp_path)
    other = _token_file(tmp_path, "other", "z" * 40)

    def swap() -> None:
        path.unlink()
        if kind == "fifo":
            os.mkfifo(path, 0o600)
        else:
            path.symlink_to(other if kind == "link" else "/dev/zero")

    _swap_at_open(monkeypatch, path, swap)
    words = "a FIFO" if kind == "fifo" else "a symbolic link"
    error = _load_within(5, path)
    assert isinstance(error, SettingsError)
    assert str(error) == f"ANALYST_TOKEN_FILE names {words}, not a regular file"


def _load_within(seconds: float, path: Path) -> BaseException | None:
    """Load the token file on another thread, so a load that blocks fails the test, not hangs it."""
    caught: list[BaseException] = []

    def load() -> None:
        try:
            load_settings({"ANALYST_TOKEN_FILE": str(path)})
        except SettingsError as error:
            caught.append(error)

    thread = threading.Thread(target=load, daemon=True)
    thread.start()
    thread.join(seconds)
    blocked = thread.is_alive()
    if blocked and path.is_fifo():
        # Let the blocked open go: a writer appears and leaves.
        os.close(os.open(path, os.O_WRONLY | os.O_NONBLOCK))
        thread.join(5)
    assert not blocked, "reading the token file blocked"
    return caught[0] if caught else None


@pytest.mark.skipif(os.name != "posix", reason="file kinds")
def test_token_file_must_be_a_regular_file_and_never_blocks(tmp_path: Path) -> None:
    real = tmp_path / "token"
    real.write_text(TOKEN)
    real.chmod(0o600)
    fifo = tmp_path / "fifo"
    os.mkfifo(fifo, 0o600)
    link = tmp_path / "link"
    link.symlink_to(real)
    dangling = tmp_path / "dangling"
    dangling.symlink_to(tmp_path / "missing")
    kinds = {
        fifo: "a FIFO",
        link: "a symbolic link",
        dangling: "a symbolic link",
        tmp_path: "a directory",
        Path("/dev/null"): "a device",
        Path("/dev/zero"): "a device",
    }
    for path, words in kinds.items():
        error = _load_within(5, path)
        assert isinstance(error, SettingsError), path
        assert str(error) == f"ANALYST_TOKEN_FILE names {words}, not a regular file"
    assert _load_within(5, real) is None


@pytest.mark.parametrize(
    ("name", "value"),
    [
        ("ANALYST_PORT", "65536"),
        ("ANALYST_PORT", "0"),
        ("ANALYST_PORT", "00"),
        ("ANALYST_PORT", "-1"),
        ("ANALYST_PORT", "8 0"),
        ("ANALYST_CONCURRENCY", "33"),
        ("ANALYST_CAPACITY", "0"),
        ("ANALYST_RESULT_CAPACITY", "65537"),
        ("ANALYST_RETENTION_SECONDS", "86401"),
        ("ANALYST_DRAIN_SECONDS", "301"),
        ("ANALYST_MAX_CONNECTIONS", "257"),
        ("ANALYST_TEST_TASKS", "true"),
        ("ANALYST_HOST", "localhost"),
        ("ANALYST_HOST", "127.0.0.1:8080"),
        ("ANALYST_HOST", "[::1]"),
        ("ANALYST_HOST", "::ffff:127.0.0.1"),
        ("ANALYST_HOST", "::ffff:0.0.0.0"),
        ("ANALYST_HOST", "::ffff:7f00:1"),
        ("ANALYST_LOG", "yes"),
    ],
)
def test_bad_values_are_refused_naming_the_variable(name: str, value: str) -> None:
    with pytest.raises(SettingsError) as caught:
        load_settings({"ANALYST_TOKEN": TOKEN, name: value})
    assert name in str(caught.value)


@pytest.mark.parametrize(
    ("host", "probe"),
    [
        ("127.0.0.1", "127.0.0.1"),
        ("127.0.0.2", "127.0.0.2"),
        ("192.0.2.7", "192.0.2.7"),
        ("0.0.0.0", "127.0.0.1"),
        ("::1", "::1"),
        ("2001:db8::7", "2001:db8::7"),
        ("::", "::1"),
    ],
)
def test_host_takes_either_family_and_the_health_check_follows_it(host: str, probe: str) -> None:
    settings = load_settings({"ANALYST_TOKEN": TOKEN, "ANALYST_HOST": host, "ANALYST_PORT": "81"})
    assert (settings.host, settings.port) == (host, 81)
    assert healthcheck.target(settings) == (probe, 81)


def test_settings_repr_hides_the_token() -> None:
    assert TOKEN not in repr(Settings(token=TOKEN))


def test_task_validation() -> None:
    assert tasks.validate("test.delay", {"delay_ms": 5}, False) == {"delay_ms": 5}
    bad_inputs: list[dict[str, object]] = [
        {},
        {"delay_ms": -1},
        {"delay_ms": 5001},
        {"delay_ms": "5"},
        {"delay_ms": 1, "x": 1},
    ]
    for bad in bad_inputs:
        with pytest.raises(tasks.InvalidInputError):
            tasks.validate("test.delay", bad, False)
    for name in ("test.die", "test.hold", "test.env", "rerank", ""):
        with pytest.raises(tasks.InvalidInputError):
            tasks.validate(name, {}, False)
    for name in ("test.die", "test.hold"):
        assert tasks.validate(name, {"name": "a1"}, True) == {"name": "a1"}
        bad_names: list[object] = ["", "A", "../x", "a/b", "a" * 33, 1, None]
        for bad_name in bad_names:
            with pytest.raises(tasks.InvalidInputError):
                tasks.validate(name, {"name": bad_name}, True)
    assert tasks.validate("test.env", {}, True) == {}
    with pytest.raises(tasks.InvalidInputError):
        tasks.validate("test.env", {"a": 1}, True)


def test_delay_task_returns_a_typed_result() -> None:
    assert tasks.run("test.delay", {"delay_ms": 0}, False) == {"slept_ms": 0}


def test_hold_task_waits_for_its_release_file(monkeypatch: pytest.MonkeyPatch) -> None:
    name = "unitholdtest"
    path = tasks.release_file(name)
    assert path.name == "analyst-hold-unitholdtest"
    path.unlink(missing_ok=True)
    monkeypatch.setattr(tasks, "MAX_HOLD_SECONDS", 0.05)
    assert tasks.run("test.hold", {"name": name}, True) == {"released": False}
    path.touch()
    try:
        assert tasks.run("test.hold", {"name": name}, True) == {"released": True}
    finally:
        path.unlink()


def test_histograms_are_cumulative() -> None:
    hist = Histogram()
    for value in (0.01, 0.2, 400.0):
        hist.observe(value)
    assert hist.counts[0] == 1
    assert hist.counts[2] == 2
    assert hist.counts[-1] == 2
    assert hist.count == 3


def test_render_has_every_series_from_the_start() -> None:
    gauges = Gauges(0, 0, 0, 1, 1, 2, 128, 384)
    text = render(Counters.start(("test.delay",)), gauges)
    assert 'analyst_jobs_total{task="test.delay",status="timed_out"} 0' in text
    assert 'analyst_workers_replaced_total{reason="crashed"} 0' in text
    assert 'analyst_info{protocol="1"} 1' in text
    assert text.endswith("\n")


LIBRARY_LINES = """
import logging, multiprocessing, threading, warnings
from analyst import tasks, worker

def run(*args, **kwargs):
    logging.getLogger("psycopg").warning("planted line")
    warnings.warn("planted warning")
    library = logging.getLogger("library")
    library.addHandler(logging.StreamHandler())
    library.error("planted error")
    return {}

tasks.run = run
here, there = multiprocessing.Pipe()

def parent():
    here.recv()
    here.send(("run", "agent.investigate", {}))
    here.recv()
    here.send(("go", 1.0))
    print(here.recv())
    here.close()

threading.Thread(target=parent).start()
worker.main(there, False, None, None)
"""


def test_a_library_cannot_write_to_the_log_from_a_worker() -> None:
    done = subprocess.run(
        [sys.executable, "-c", LIBRARY_LINES],
        capture_output=True,
        text=True,
        timeout=30,
        check=False,
    )
    assert (done.returncode, done.stdout, done.stderr) == (0, "('done', {})\n", "")
