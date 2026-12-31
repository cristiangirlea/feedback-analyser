"""Settings, read once at start from ANALYST_* variables and validated."""

from __future__ import annotations

import errno
import hashlib
import ipaddress
import os
import re
import stat
from collections.abc import Mapping
from dataclasses import dataclass, field
from urllib.parse import urlsplit

TOKEN_MIN_LENGTH = 32
# A quarter of the header block limit, so the Authorization header always fits with room left.
TOKEN_MAX_LENGTH = 4096
TOKEN_FILE_MAX_BYTES = 65536

_TOKEN_CHARS = re.compile(r"[\x21-\x7e]+")
_DIGITS = re.compile(r"[0-9]{1,9}")
# Each kind that is not a regular file, with the words the refusal uses for it.
_KINDS = (
    (stat.S_ISLNK, "a symbolic link"),
    (stat.S_ISDIR, "a directory"),
    (stat.S_ISFIFO, "a FIFO"),
    (stat.S_ISCHR, "a device"),
    (stat.S_ISBLK, "a device"),
    (stat.S_ISSOCK, "a socket"),
)


class SettingsError(ValueError):
    """A setting is missing or invalid; the message names the variable, never a value."""


@dataclass(frozen=True, repr=False)
class ModelServer:
    base: str = ""
    bearer: str = ""
    model: str = "default"


def _server(env: Mapping[str, str]) -> ModelServer:
    base = _text(env, "LLM_BASE_URL") or ""
    bearer = _text(env, "LLM_API_KEY") or ""
    model = _text(env, "LLM_MODEL") or "default"
    if base:
        try:
            url = urlsplit(base)
            if (
                not re.fullmatch(r"[!-~]{1,2048}", base)
                or url.scheme not in ("http", "https")
                or not url.hostname
                or url.username is not None
                or url.port == 0
                or "?" in base
                or "#" in base
            ):
                raise ValueError
        except ValueError:
            raise SettingsError("LLM_BASE_URL must be an HTTP(S) base URL") from None
    if bearer and (len(bearer) > TOKEN_MAX_LENGTH or not _TOKEN_CHARS.fullmatch(bearer)):
        raise SettingsError("Invalid LLM_API_KEY")
    if not re.fullmatch(r"[A-Za-z0-9._:/+-]{1,255}", model):
        raise SettingsError("Invalid LLM_MODEL")
    return ModelServer(base, bearer, model)


@dataclass(frozen=True)
class InvestigationSettings:
    tools: str = ""
    host: str = ""
    database: str = ""
    user: str = ""
    password: str = field(default="", repr=False)


@dataclass(frozen=True)
class Settings:
    token: str = field(repr=False)
    host: str = "127.0.0.1"
    port: int = 8080
    concurrency: int = 2
    capacity: int = 128
    result_capacity: int = 384
    retention_seconds: int = 300
    drain_seconds: int = 30
    max_connections: int = 32
    test_tasks: bool = False
    log_json: bool = True
    investigation: InvestigationSettings = field(default_factory=InvestigationSettings)
    model_server: ModelServer = field(default_factory=ModelServer, repr=False)


def _text(env: Mapping[str, str], name: str) -> str | None:
    value = env.get(name)
    # An empty value counts as unset, so compose's ${X:-} form works.
    return value if value else None


def _integer(env: Mapping[str, str], name: str, default: int, low: int, high: int) -> int:
    raw = _text(env, name)
    if raw is None:
        return default
    if _DIGITS.fullmatch(raw) is None or not low <= int(raw) <= high:
        raise SettingsError(f"{name} must be an integer from {low} to {high}")
    return int(raw)


def _flag(env: Mapping[str, str], name: str) -> bool:
    raw = _text(env, name)
    if raw is None or raw == "0":
        return False
    if raw == "1":
        return True
    raise SettingsError(f"{name} must be 0 or 1")


def _check_token(token: str, name: str) -> str:
    if (
        not TOKEN_MIN_LENGTH <= len(token) <= TOKEN_MAX_LENGTH
        or _TOKEN_CHARS.fullmatch(token) is None
    ):
        raise SettingsError(
            f"{name} must hold {TOKEN_MIN_LENGTH} to {TOKEN_MAX_LENGTH} printable ASCII "
            "characters without spaces"
        )
    return token


def _check_kind(mode: int, name: str) -> None:
    for is_kind, words in _KINDS:
        if is_kind(mode):
            raise SettingsError(f"{name} names {words}, not a regular file")
    if not stat.S_ISREG(mode):
        raise SettingsError(f"{name} must name a regular file")


def _open_token_file(path: str, name: str) -> int:
    """Open without blocking and without following a link; the kind is judged on what was opened."""
    nofollow = getattr(os, "O_NOFOLLOW", 0)
    flags = os.O_RDONLY | getattr(os, "O_NONBLOCK", 0) | nofollow
    try:
        # Where a link cannot be refused at the open, the name is compared with the open file.
        before = None if nofollow else os.lstat(path)
        fd = os.open(path, flags)
    except OSError as error:
        if error.errno == errno.ELOOP:
            raise SettingsError(f"{name} names a symbolic link, not a regular file") from None
        raise SettingsError(f"{name} names a file that cannot be read") from None
    try:
        info = os.fstat(fd)
        if before is not None:
            _check_kind(before.st_mode, name)
            if (before.st_dev, before.st_ino) != (info.st_dev, info.st_ino):
                raise SettingsError(f"{name} names a file that was replaced while it was opened")
        _check_kind(info.st_mode, name)
        if info.st_size > TOKEN_FILE_MAX_BYTES:
            raise SettingsError(f"{name} names a file over {TOKEN_FILE_MAX_BYTES} bytes")
        if os.name == "posix" and info.st_mode & 0o077:
            raise SettingsError(f"{name} names a file that group or others can access")
    except BaseException:
        os.close(fd)
        raise
    return fd


def _read_token_file(path: str) -> str:
    name = "ANALYST_TOKEN_FILE"
    try:
        with os.fdopen(_open_token_file(path, name), "rb") as handle:
            data = handle.read(TOKEN_FILE_MAX_BYTES + 1)
    except OSError:
        raise SettingsError(f"{name} names a file that cannot be read") from None
    if len(data) > TOKEN_FILE_MAX_BYTES:
        # The size was checked before the read; the file may have grown since.
        raise SettingsError(f"{name} names a file over {TOKEN_FILE_MAX_BYTES} bytes")
    try:
        text = data.decode("ascii")
    except UnicodeDecodeError:
        raise SettingsError(f"{name} must hold ASCII text") from None
    return _check_token(text.removesuffix("\n").removesuffix("\r"), name)


def load_token(env: Mapping[str, str]) -> str:
    inline = _text(env, "ANALYST_TOKEN")
    path = _text(env, "ANALYST_TOKEN_FILE")
    if inline is not None and path is not None:
        raise SettingsError("set only one of ANALYST_TOKEN and ANALYST_TOKEN_FILE")
    if inline is not None:
        return _check_token(inline, "ANALYST_TOKEN")
    if path is not None:
        return _read_token_file(path)
    raise SettingsError("one of ANALYST_TOKEN and ANALYST_TOKEN_FILE is required")


def load_settings(env: Mapping[str, str]) -> Settings:
    token = load_token(env)
    host = _text(env, "ANALYST_HOST") or "127.0.0.1"
    try:
        address = ipaddress.ip_address(host)
    except ValueError:
        raise SettingsError("ANALYST_HOST must be an IPv4 or IPv6 address") from None
    if address.version == 6 and address.ipv4_mapped is not None:
        # The IPv6-only socket cannot bind it; the IPv4 address itself is what serves.
        raise SettingsError("ANALYST_HOST must not be an IPv4-mapped IPv6 address")
    log = _text(env, "ANALYST_LOG") or "json"
    if log not in ("json", "off"):
        raise SettingsError("ANALYST_LOG must be json or off")
    tools = _text(env, "ANALYST_TOOLS_URL") or ""
    if tools:
        try:
            url = urlsplit(tools)
            if (
                url.scheme not in ("http", "https")
                or not url.hostname
                or url.port == 0
                or url.username is not None
                or url.path
                or url.query
                or url.fragment
            ):
                raise ValueError
        except ValueError:
            raise SettingsError("ANALYST_TOOLS_URL must be an HTTP(S) origin") from None
    return Settings(
        investigation=InvestigationSettings(
            tools,
            env.get("ANALYST_DB_HOST", ""),
            env.get("ANALYST_DB_NAME", ""),
            env.get("ANALYST_DB_USER", "") + "_analyst",
            hashlib.sha256(("feedback-analyst-db:" + token).encode()).hexdigest(),
        ),
        token=token,
        model_server=_server(env),
        host=host,
        port=_integer(env, "ANALYST_PORT", 8080, 1, 65535),
        concurrency=_integer(env, "ANALYST_CONCURRENCY", 2, 1, 32),
        capacity=_integer(env, "ANALYST_CAPACITY", 128, 1, 1024),
        result_capacity=_integer(env, "ANALYST_RESULT_CAPACITY", 384, 1, 65536),
        retention_seconds=_integer(env, "ANALYST_RETENTION_SECONDS", 300, 1, 86400),
        drain_seconds=_integer(env, "ANALYST_DRAIN_SECONDS", 30, 0, 300),
        max_connections=_integer(env, "ANALYST_MAX_CONNECTIONS", 32, 1, 256),
        test_tasks=_flag(env, "ANALYST_TEST_TASKS"),
        log_json=log == "json",
    )
