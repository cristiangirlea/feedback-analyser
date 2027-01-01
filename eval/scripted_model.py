"""Chat fixture for the analyst. Evidence ids come from the request."""
import json
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path

ANSWERS = json.loads(Path("fixtures/investigations/answers.json").read_text(encoding="utf-8"))


def reply(request):
    payload = request["messages"][1]["content"]
    data = json.loads(payload.removeprefix("<data>\n").removesuffix("\n</data>"))
    script = ANSWERS[data.get("name") or data["theme"]]
    if script.get("refuse") and "comments" in data:
        raise ValueError
    if request["response_format"]["json_schema"]["name"] == "plan":
        answer = {"looks": script.get("looks", [{"kind": "recent", "words": ""}])}
    else:
        entries = list(data["comments"].items())
        evidence = []
        for index in script.get("cite", range(min(2, len(entries)))):
            key, text = entries[index]
            evidence.append(dict(comment_id=int(key), quote=text[:180]))
        answer = dict(changed=script.get("changed", "Reports increased."),
                      cause_guess="The cause is unclear.", text=script.get("text", "Review the reports."),
                      type=script.get("type", "internal_ticket"), evidence=evidence,
                      enough=script.get("enough", True), further=None)
    return dict(model=request["model"], usage=dict(total_tokens=script.get("tokens", 100)),
                choices=[dict(finish_reason="stop", message=dict(role="assistant", content=json.dumps(answer)))])


class Chat(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_POST(self):
        if self.path != "/v1/chat/completions":
            self.send_error(404)
            return
        try:
            body = json.dumps(reply(json.loads(self.rfile.read(int(self.headers["Content-Length"]))))).encode()
        except (ValueError, KeyError, TypeError, IndexError):
            self.send_error(400)
            return
        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)


if __name__ == "__main__":
    HTTPServer(("", 8080), Chat).serve_forever()
