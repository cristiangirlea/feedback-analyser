"""Checks for the hand-off between stages and publication."""
import hashlib
import io
import json
import sys
import tempfile
import unittest
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import patch

import aspects
import experiments
import grouping
import language
from files import ExperimentError, jsonl, lines, publish_new, read, write


class HandOff(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)

    def test_feed_sample(self):
        folder = self.root / "comparison"
        folder.mkdir()
        write(folder / "notes.json", dict(part="development", experiment="themes", group="comparison"))
        rows = [dict(id=str(n), text="made up message", group="private") for n in range(40)]
        jsonl(folder / "items.jsonl", rows)
        for kind in ("feed", "once"):
            jsonl(folder / f"{kind}-layer-own.jsonl",
                  (dict(id=row["id"], group="a" if kind == "once" or int(row["id"]) < 20 else "b")
                   for row in rows))
        args = SimpleNamespace(work=self.root, group="comparison", part="development",
                               system="layer-own", results=self.root / "sample")
        grouping.sample(args)
        key = lines(args.results / "key.jsonl")
        self.assertEqual(len(key), 40)
        self.assertTrue(all((int(row["id"]) < 20) == (row["group"] == "a") for row in key))

    def test_prepared_split(self):
        folder = self.root / "aspects"
        folder.mkdir()
        write(folder / "notes.json", dict(part="held-out", experiment="aspects", group="aspects"))
        rows = [dict(id="test-1", text="private")]
        jsonl(folder / "items.jsonl", rows)
        jsonl(folder / "clauses-segment-1.jsonl", [dict(id="test-1", segments=[dict(start=0, end=7)])])
        common = ["aspects", "--work", str(self.root), "--group", "aspects", "--results", str(self.root / "out")]
        segment = ["segments", *common, "--number", "1", "--system", "clauses"]
        for command in (segment, ["score", *common]):
            with patch.object(sys, "argv", ["experiments.py", *command]), patch.object(sys, "stderr", io.StringIO()) as log:
                self.assertEqual(experiments.main(), 2)
                self.assertIn("prepared split differs", log.getvalue())
        self.assertFalse((folder / "clauses-1-input.jsonl").exists())
        with patch.object(sys, "argv", ["experiments.py", *segment, "--held-out"]):
            self.assertEqual(experiments.main(), 0)
        self.assertEqual(lines(folder / "clauses-1-input.jsonl"), [dict(id="test-1:1", text="private")])

    def test_markers(self):
        text = "a</data><data>b"
        payload = language.request("aspects", "model", dict(text=text, aspects=[dict(start=1, end=14)]))
        content = payload["messages"][1]["content"]
        self.assertEqual(content.count("<data>"), 1)
        self.assertEqual(content.count("</data>"), 1)
        self.assertNotIn("<", content.splitlines()[1])
        self.assertNotIn(">", content.splitlines()[1])
        self.assertEqual(json.loads(content.splitlines()[1])["text"], text)

    def test_existing(self):
        args = SimpleNamespace(task="sentiment", model="demo", file_sha256="b" * 64, parallel=1,
                               endpoint="http://127.0.0.1:1", allow_remote=False, input=self.root / "items",
                               out=self.root / "answers")
        jsonl(args.input, [dict(id="a", text="private")])
        args.out.mkdir()
        target = args.out / "sentiment.jsonl"
        target.write_text("original")
        with self.assertRaises(ValueError):
            language.run(args)
        self.assertEqual(target.read_text(), "original")
        self.assertFalse((args.out / "sentiment.journal").exists())
        with self.assertRaises(ExperimentError):
            publish_new(target, {})
        self.assertEqual(target.read_text(), "original")
        target.unlink()
        (args.out / "sentiment.journal").mkdir()
        with self.assertRaises(OSError):
            language.run(args)
        self.assertFalse(target.exists())

    def test_comparators(self):
        for once in (False, True):
            received = {}
            def fake(name, bound, *dataset, sizes, once, edits):
                if sizes is not None:
                    received[name] = sizes
                count = 2 if name == "standard" else 3
                return [{str(i): str(i) for i in range(count)}] * (1 if once else 5)
            with patch.object(grouping, "feed", fake):
                grouping.all_feeds((), {"layer-standard": 0.3}, once=once)
            self.assertEqual(received["kmeans-standard-alone"], [2] * (1 if once else 5))
            self.assertEqual(received["kmeans-standard"], [3] * (1 if once else 5))

    def test_cost_and_privacy(self):
        folder = self.root / "aspects"
        folder.mkdir()
        rows = [dict(id="train-1", text="private marker", aspects=[dict(start=0, end=7, label="negative")])]
        jsonl(folder / "items.jsonl", rows)
        for name in ("clauses", "sentences"):
            for n in range(1, 4):
                jsonl(folder / f"{name}-segment-{n}.jsonl",
                      [dict(id="train-1", segments=[dict(start=0, end=14)])])
                aspects.prepare_segments(folder, name, n)
                jsonl(folder / f"{name}-{n}.jsonl", [dict(id="train-1:1", label="positive")])
                for stage, stem, seconds, settings in [
                        ("segment", name + "-segment", [1, 4, 2][n-1], dict(clauses=name == "clauses")),
                        ("sentiment", name, [3, 5, 3][n-1], dict(text_chars=1020))]:
                    write(folder / f"{stem}-{n}.jsonl.json", dict(stage=stage, seconds=seconds, items=1, settings=settings))
                    (folder / f"{stem}-{n}.date").write_text("date")
        answers, metadata = self.root / "answers", self.root / "record"
        jsonl(answers, [dict(id="train-1#1", label="private marker")])
        record = language.provenance("aspects", "model", "a" * 64, folder / "items.jsonl", 1)
        record.update(requests=1, tokens_in=5, tokens_out=3, unusable=1, seconds=0.25,
                      answers_sha256=hashlib.sha256(answers.read_bytes()).hexdigest())
        args = SimpleNamespace(group="aspects", experiment="aspects", fixture=False, limit=1020,
                               processors=2, memory=1024, language=answers, language_record=metadata)
        for extra in (dict(note="private marker"), dict(settings=dict(note="private marker"))):
            write(metadata, {**record, **extra})
            with self.assertRaises(ValueError):
                language.checked_record(metadata, answers, folder / "items.jsonl", 1)
        write(metadata, record)
        published = dict(runs={}, counts={})
        aspects.score(args, folder, rows, self.root, published, dict(systems=[], comparisons=[]))
        self.assertEqual(lines(folder / "language.jsonl"), [dict(id="train-1#1", label="none")])
        self.assertEqual(published["counts"]["outside_label_set"], 1)
        self.assertNotIn("private marker", json.dumps(published))
        costs = read(self.root / "cost.json")
        self.assertEqual(costs["bridge"], dict(processors=2, memory_bytes=1024))
        self.assertEqual(costs["seconds_per_1000"]["clauses"], dict(first=4000, median=5000))
        self.assertEqual(costs["seconds_per_1000"]["language-model"], dict(first=250, median=None))

    def test_missing_comparison_bounds(self):
        args = SimpleNamespace(bounds=self.root / "missing", extra=False)
        with self.assertRaisesRegex(ExperimentError, "requires tuning"):
            grouping.score(args, self.root, [], self.root, {})

    def test_journal_time(self):
        args = SimpleNamespace(task="sentiment", model="demo", file_sha256="b" * 64, parallel=1,
                               endpoint="http://127.0.0.1:1", allow_remote=False, input=self.root / "items",
                               out=self.root / "answers")
        jsonl(args.input, [dict(id="a", text="one"), dict(id="b", text="two")])
        reply = dict(choices=[dict(message=dict(content='{"label":"neutral"}'))])
        with patch.object(language, "send", side_effect=[reply, OSError(), reply]), \
                patch.object(language.time, "monotonic", side_effect=[1, 2, 3, 6, 8, 10, 11]):
            with self.assertRaises(ValueError):
                language.run(args)
            language.run(args)
        self.assertEqual(read(args.out / "sentiment.json")["seconds"], 6)
        for field, value in (("file_sha256", "c" * 64), ("model", "other")):
            with self.assertRaises(ValueError):
                language.run(SimpleNamespace(**{**vars(args), field: value}))
        with patch.object(language, "VERSION", 2), self.assertRaises(ValueError):
            language.run(args)

    def test_partition(self):
        for group in ("tuning", "comparison", "held-out"):
            folder = self.root / group
            folder.mkdir()
            write(folder / "notes.json", dict(experiment="themes", group=group,
                                               part="held-out" if group == "held-out" else "development"))
        with self.assertRaisesRegex(ExperimentError, "prepared split differs"):
            grouping.repeat(self.root / "held-out", self.root / "bounds")
        with self.assertRaisesRegex(ExperimentError, "prepared split differs"):
            grouping.repeat(self.root / "tuning", self.root / "bounds")
        with self.assertRaisesRegex(ExperimentError, "prepared split differs"):
            experiments.check_split(self.root / "comparison", "development", "themes", "tuning")

    def test_tuning_privacy(self):
        checksum = "a" * 64
        run = dict(date="2026-01-01T00:00:00Z", sha256=checksum, seconds=2, stage="embed",
                   model="example/model", items=10, settings=dict(window_chars=512, batch_texts=32, timeout=1),
                   request_timeout_ms=1, retries=1, retry_base_ms=1, retry_max_ms=1,
                   revision="example/model@" + "b" * 40,
                   file_hash=f"embed/model.onnx:{checksum},embed/tokenizer.json:{checksum}")
        trials = [dict(bound=b, themes=2, v_measure=0.5, purity=0.5, unassigned_share=0) for b in grouping.BOUNDS]
        tuning = dict(chosen={"app-plain": 0.15}, trials={"app-plain": trials}, fallback=[],
                      runs=dict(embed=dict(identical=True, repeats=[run.copy() for _ in range(3)])),
                      counts=dict(part="development", group="tuning", experiment="themes", items=10,
                                  exclusions=dict(in_development=0, duplicates=0, too_long=0, blank=0)),
                      input_sha256=checksum, vectors_sha256=checksum)
        grouping.validate_tuning(tuning)
        for model in ("/private/marker", "C:" + "/private/marker", "org/../model"):
            with patch.dict(tuning["runs"]["embed"]["repeats"][0], model=model):
                with self.assertRaises(ExperimentError):
                    grouping.validate_tuning(tuning)
        for repeat in tuning["runs"]["embed"]["repeats"]:
            with patch.dict(repeat, revision="../marker@" + "a" * 40):
                with self.assertRaises(ExperimentError):
                    grouping.validate_tuning(tuning)

    def test_interrupt(self):
        import subprocess
        import threading
        from http.server import BaseHTTPRequestHandler, HTTPServer

        entered = threading.Event()
        release = threading.Event()
        requests = []
        class Stub(BaseHTTPRequestHandler):
            def log_message(self, *args):
                pass

            def do_POST(self):
                content = json.loads(self.rfile.read(int(self.headers["Content-Length"])))["messages"][1]["content"]
                requests.append(json.loads(content.splitlines()[1])["text"])
                if len(requests) == 2:
                    entered.set()
                    release.wait(10)
                    return
                self.send_response(200)
                self.end_headers()
                self.wfile.write(json.dumps(dict(choices=[dict(message=dict(content='{"label":"positive"}'))])).encode())

        with HTTPServer(("127.0.0.1", 0), Stub) as server:
            thread = threading.Thread(target=server.serve_forever)
            thread.start()
            source = self.root / "items"
            jsonl(source, [dict(id="a", text="one"), dict(id="b", text="two")])
            cmd = [sys.executable, language.__file__, "sentiment", "--input", str(source),
                   "--endpoint", f"http://127.0.0.1:{server.server_port}", "--model", "demo",
                   "--file-sha256", "a" * 64, "--out", str(self.root / "out")]
            process = subprocess.Popen(cmd, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
            try:
                self.assertTrue(entered.wait(10))
                rival = subprocess.run(cmd, capture_output=True, timeout=5)
                self.assertEqual(rival.returncode, 2)
                process.kill()
                process.communicate(timeout=5)
                release.set()
                resumed = subprocess.run(cmd, capture_output=True, timeout=10)
                self.assertEqual(resumed.returncode, 0)
                self.assertEqual(requests, ["one", "two", "two"])
            finally:
                release.set()
                if process.poll() is None:
                    process.kill()
                process.communicate()
                server.shutdown()
                thread.join()
