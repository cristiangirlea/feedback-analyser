"""Chat fixture for the analyst and Ask. Evidence ids come from the request."""
import json
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path

ANSWERS = json.loads(Path("fixtures/investigations/answers.json").read_text(encoding="utf-8"))
ASK = json.loads(Path("fixtures/answers/chat.json").read_text(encoding="utf-8"))


def ask_reply(data):
    claims = ASK[data["question"]]
    if claims is None:
        return dict(answered=True, claims=[])
    comments = data["comments"]
    answer = []
    for marker, quote, text in claims:
        key, = [key for key, comment in comments.items() if marker in comment]
        answer.append(dict(text=text, citations=[dict(id=key, quote=quote)]))
    return dict(answered=bool(answer), claims=answer)


def reply(request):
    payload = request["messages"][1]["content"]
    data = json.loads(payload.removeprefix("<data>\n").removesuffix("\n</data>"))
    if "question" in data:
        return completion(request, ask_reply(data), 100)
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
        answer = dict(evidence=evidence, cause_guess=script.get("cause_guess", "The cause is unclear."),
                      type=script.get("type", "internal_ticket"),
                      action=script.get("action", "Review the reports."), further=None)
    return completion(request, answer, script.get("tokens", 100))


def completion(request, answer, tokens):
    return dict(model=request["model"], usage=dict(total_tokens=tokens),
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
