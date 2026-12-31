"""Direct, bounded JSON chat requests shared by the model tasks."""

import http.client
import json
import re
import signal
import time
import unicodedata
from typing import Final
from urllib.parse import urlsplit

from analyst.settings import ModelServer

MAX_BYTES: Final = 65536
ANSWER_MARGIN: Final = 0.25


def marked(payload: object, *, compact: bool = False) -> str:
    data = json.dumps(payload, ensure_ascii=False, separators=(",", ":") if compact else None)
    data = data.replace("<", r"\u003c").replace(">", r"\u003e")
    return f"<data>\n{data}\n</data>"


def request(model: str, system: str, data: str, name: str, schema: object, *, cap: int) -> bytes:
    return json.dumps(
        {
            "model": model,
            "messages": [
                {"role": "system", "content": system},
                {"role": "user", "content": data},
            ],
            "temperature": 0,
            "max_tokens": cap,
            "chat_template_kwargs": {"enable_thinking": False},
            "response_format": {
                "type": "json_schema",
                "json_schema": {"name": name, "strict": True, "schema": schema},
            },
        },
        ensure_ascii=False,
    ).encode()


def clean(value: object, limit: int) -> bool:
    invisible = (
        r"[\u034f\u115f\u1160\u17b4\u17b5\u180b-\u180f\u3164"
        r"\ufe00-\ufe0f\uffa0\U000e0100-\U000e01ef]"
    )
    return (
        isinstance(value, str)
        and len(value) <= limit
        and all(
            unicodedata.category(char) not in {"Cc", "Cf", "Cs", "Zl", "Zp"}
            and not re.fullmatch(invisible, char)
            for char in value
        )
    )


def _expired(_signum: int, _frame: object) -> None:
    raise TimeoutError


def send(data: bytes, server: ModelServer, deadline: float) -> dict[str, object]:
    from analyst.protocol import HttpError, parse_object  # noqa: PLC0415

    if not server.base:
        return {"error": "model_not_configured"}
    url = urlsplit(server.base)
    headers = {"Content-Type": "application/json"}
    if server.bearer:
        headers["Authorization"] = "Bearer " + server.bearer
    seconds = deadline - time.monotonic() - ANSWER_MARGIN
    if deadline == float("inf"):
        seconds = 30.0
    if seconds <= 0:
        return {"error": "model_slow"}
    connect = http.client.HTTPSConnection if url.scheme == "https" else http.client.HTTPConnection
    conn = connect(url.hostname or "", url.port, timeout=seconds)
    # A peer trickling bytes must still finish inside the worker's deadline.
    previous = signal.signal(signal.SIGALRM, _expired)
    signal.setitimer(signal.ITIMER_REAL, seconds)
    try:
        try:
            conn.connect()
        except TimeoutError:
            return {"error": "model_unreachable"}
        conn.request("POST", url.path.rstrip("/") + "/chat/completions", data, headers)
        with conn.getresponse() as response:
            if response.status in (502, 504):
                return {"error": "model_unreachable"}
            if response.status in (429, 503):
                return {"error": "model_busy"}
            if response.status in (401, 403, 404) or 300 <= response.status < 400:
                return {"error": "model_unavailable"}
            if response.status in (400, 413, 422):
                return {"error": "model_refused"}
            if response.status == 408:
                return {"error": "model_slow"}
            if response.status != 200:
                return {"error": "model_failed"}
            body = response.read(MAX_BYTES + 1)
            if len(body) > MAX_BYTES or response.length:
                raise ValueError
            outer = parse_object(body)
            choices = outer["choices"]
            if not isinstance(choices, list) or len(choices) != 1:
                raise ValueError
            choice = choices[0]
            message = choice["message"]
            if message.get("refusal"):
                return {"error": "model_refused"}
            if choice["finish_reason"] != "stop":
                raise ValueError
            content = message["content"].encode()
            result = parse_object(content)
            return {"answer": result, "usage": outer.get("usage"), "model": outer.get("model")}
    except TimeoutError:
        return {"error": "model_slow"}
    except (OSError, http.client.HTTPException):
        return {"error": "model_unreachable"}
    except (HttpError, ValueError, TypeError, KeyError, AttributeError, RecursionError):
        return {"error": "model_invalid_answer"}
    finally:
        signal.setitimer(signal.ITIMER_REAL, 0)
        signal.signal(signal.SIGALRM, previous)
        conn.close()
