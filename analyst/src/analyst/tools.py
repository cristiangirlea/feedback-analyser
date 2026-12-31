"""A run credential belongs only to the client of the internal listener."""

import http.client
import json
import signal
import time
from urllib.parse import urlsplit

from analyst.chat import _expired

MAX_REPLY = 256 * 1024
# The job ends early for these and the app sends it again; at once would meet the same outage.
PASSING = ("tools_unreachable", "model_unreachable", "model_busy")


class ToolError(Exception):
    """Only a fixed code crosses the client boundary."""


class Tools:
    def __init__(self, origin: str, token: str, deadline: float) -> None:
        self.url = urlsplit(origin)
        self._token = token
        self.deadline = deadline

    def check(self, data: object, reason: str = "tool_invalid_answer") -> None:
        if self._token and self._token.rsplit("_", 1)[-1] in json.dumps(data):
            raise ToolError(reason)

    def call(self, name: str, arguments: dict[str, object]) -> object:
        if not self.url.hostname or not self._token:
            raise ToolError("tools_not_configured")
        seconds = min(15.0, self.deadline - time.monotonic() - 1)
        if seconds <= 0:
            raise ToolError("unfinished")
        connect = (
            http.client.HTTPSConnection
            if self.url.scheme == "https"
            else http.client.HTTPConnection
        )
        conn = connect(self.url.hostname, self.url.port, timeout=seconds)
        previous = signal.signal(signal.SIGALRM, _expired)
        signal.setitimer(signal.ITIMER_REAL, seconds)
        try:
            conn.request(
                "POST",
                "/internal/v1/tools/" + name,
                json.dumps(arguments),
                {
                    "Content-Type": "application/json",
                    "Accept": "application/json",
                    "Authorization": "Bearer " + self._token,
                },
            )
            with conn.getresponse() as response:
                status = response.status
                if status not in (200, 429):
                    raise ToolError(
                        {
                            401: "tools_unauthorised",
                            404: "comment_gone" if name == "get_comment" else "theme_gone",
                            422: "tool_arguments",
                            502: "tools_unreachable",
                            503: "tools_unreachable",
                            504: "tools_unreachable",
                        }.get(status, "tool_failed")
                    )
                body = response.read(MAX_REPLY + 1)
                if len(body) > MAX_REPLY or response.length:
                    raise ToolError("tool_invalid_answer")
                answer = json.loads(body)
                if status == 429:
                    raise ToolError(
                        "tool_calls" if answer.get("code") == "call_limit" else "tool_busy"
                    )
                self.check(answer)
                return answer["data"]
        except (OSError, http.client.HTTPException):
            raise ToolError("tools_unreachable") from None
        except (KeyError, AttributeError, ValueError, TypeError, RecursionError):
            raise ToolError("tool_invalid_answer") from None
        finally:
            signal.setitimer(signal.ITIMER_REAL, 0)
            signal.signal(signal.SIGALRM, previous)
            conn.close()
