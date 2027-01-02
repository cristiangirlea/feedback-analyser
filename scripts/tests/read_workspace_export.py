"""Check the app's fixture through an independent ZIP and JSON reader."""

import io
import json
import sys
import zipfile


def check(data: bytes) -> None:
    assert data.startswith(b"PK\x03\x04")
    with zipfile.ZipFile(io.BytesIO(data)) as archive:
        tables = ["workspace", "sources", "comments", "segments", "themes", "questions", "investigations"]
        names = [name + ".jsonl" for name in tables]
        assert sorted(archive.namelist()) == sorted(["README.txt", *names])
        files = {name: archive.read(name).decode("utf-8") for name in archive.namelist()}
    for marker in [
        "Private Example", "hidden@example.test", "private-external",
        "private-metadata", "a" * 64, "b" * 64, "c" * 64, "d" * 40, "token_hash", "dedup_key",
    ]:
        assert all(marker not in text for text in files.values()), "private field in archive"

    rows = []
    for name in names:
        assert name in files["README.txt"]
        line, end = files[name].split("\n")
        assert not end
        rows.append(json.loads(line))
    workspace, source, comment, segment, theme, question, run = rows
    assert workspace["name"] == "Private workspace" and workspace["trend_minimum"] == 20
    assert workspace["retention_months"] is None
    odd = '=1+2,"line"\n+3\r\t@-4 🙂\u200f'
    assert source["name"] == question["masked_question"] == odd
    assert comment["source_id"] == source["id"] and comment["import_id"] > 0
    assert comment["masked_text"] == "Late again, says [PERSON]." + odd
    assert comment["labels"] == {"0": odd}
    assert comment["rating"] == 3 and comment["language"] == "en"
    assert comment["spans"] == [{"start": 17, "end": 25, "label": "PERSON"}]
    assert comment["sentiment"] == {"label": "negative", "score": 0.75, "derived": True}
    assert segment["sentiment"]["label"] == "negative"
    assert segment["comment_id"] == comment["id"]
    assert segment["theme_id"] == theme["id"] == run["theme_id"]
    assert theme["name"] == "Delivery delays"
    quote = comment["masked_text"][segment["start_offset"]:segment["end_offset"]]
    citation = {"comment_id": comment["id"], "quote": quote, "deleted": False}
    assert question["citations"] == [{"claim": 0, **citation}]
    assert question["filters"] == {"from": "2026-11-01"}
    assert question["answer"] == ["It was late."] and question["feedback"] == "up"
    draft = run["draft"]
    assert run["decision"] == draft["status"] == "approved"
    assert run["started_by"] == draft["reviewer_id"] and isinstance(run["started_by"], int)
    assert draft["text"] == "Sorry for the delay." and draft["figures"]["mentions"] == 1
    assert draft["evidence"] == [citation, {"comment_id": 999999, "quote": None, "deleted": True}]


if __name__ == "__main__":
    check(sys.stdin.buffer.read())
    print("workspace export passed")
