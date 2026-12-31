"""Checks for the hand-off between stages and publication."""
import hashlib
import io
import json
import os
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
from files import ROOT, ExperimentError, jsonl, lines, publish_new, read, report_error, write

SOURCE = dict(commit="a" * 40, modified=False, tool="sha256:" + "b" * 64)


class HandOff(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)

    def test_feed_sample(self):
        from files import items_hash
        folder = self.root / "comparison"
        folder.mkdir()
        rows = [dict(id=str(n), text="made up message", group="private") for n in range(40)]
        designs = [(kind, {"layer-own": [{r["id"]: "a" if kind == "once" or int(r["id"]) < 20 else "b"
                                         for r in rows}]}) for kind in ("feed", "once")]
        columns, theme_ids = grouping.label_columns(designs)
        checksum = grouping.publish_labels(folder, rows, columns)
        self.assertEqual(theme_ids, {"feed-layer-own": ["a", "b"], "once-layer-own": ["a"]})
        self.assertEqual((folder / "labels.csv").read_text().splitlines()[:2],
                         ["id,category,feed-layer-own,once-layer-own", "0,private,0,0"])
        write(folder / "record.json", dict(counts=dict(group="comparison"), labels_sha256=checksum,
                                           theme_ids=theme_ids, input_sha256=items_hash(rows)))
        args = SimpleNamespace(group="comparison", part="development", system="layer-own", results=folder)
        with patch("public_data.prepare", return_value={"comparison": (rows, {})}):
            grouping.sample(args)
            rows[0]["text"] = "changed"
            with self.assertRaisesRegex(ExperimentError, "differ from prepared"):
                grouping.sample(args)
        key = lines(args.results / "sample/key.jsonl")
        self.assertEqual(len(key), 40)
        self.assertTrue(all((int(row["id"]) < 20) == (row["group"] == "a") for row in key))

    def test_label_columns(self):
        names = [entry["name"] for entry in read(grouping.ROOT / "themes/feed.json")["systems"]]
        self.assertEqual(len(names), 14)
        ids = [f"train-{n}" for n in range(5000)]
        groups = [f"th_{n:024x}" for n in range(154)]
        designs = [(kind, {name: [{i: groups[n % 154] if name != "standard" else str(n % 154)
                                   for n, i in enumerate(ids)}] for name in names}) for kind in ("feed", "once")]
        columns, lookup = grouping.label_columns(designs)
        self.assertEqual(len(columns), 28)
        for column, labels in columns.items():
            if column.split("-", 1)[1] == "standard":
                self.assertEqual(labels[ids[0]], "0")
            else:
                self.assertEqual([lookup[column][int(labels[i])] for i in ids], [groups[n % 154] for n in range(5000)])
        grouping.publish_labels(self.root, [dict(id=i, group="invented") for i in ids], columns)
        self.assertLess((self.root / "labels.csv").stat().st_size, 700000)

    def test_sample_from_fixture(self):
        import public_data
        from files import items_hash
        args = SimpleNamespace(group="comparison", part="development", experiment="themes", fixture=True,
                               data=self.root, limit=1020, system="kmeans-own", results=self.root)
        rows, _ = public_data.prepare(args)["comparison"]
        labels = {row["id"]: "th_invented" for row in rows}
        columns, theme_ids = grouping.label_columns([("feed", {"kmeans-own": [labels]})])
        checksum = grouping.publish_labels(self.root, rows, columns)
        record = dict(counts=dict(group="comparison"), labels_sha256=checksum, theme_ids=theme_ids,
                      input_sha256=items_hash(rows))
        write(self.root / "record.json", record)
        grouping.sample(args)
        key = lines(self.root / "sample/key.jsonl")
        self.assertEqual(len(key), 20)
        self.assertEqual({row["group"] for row in key}, {"th_invented"})
        with self.assertRaises(FileExistsError):
            grouping.sample(args)
        path = self.root / "labels.csv"
        path.write_text(path.read_text().replace(",0", ",1", 1))
        with self.assertRaisesRegex(ExperimentError, "differ from prepared"):
            grouping.sample(args)
        path.write_text(path.read_text().replace(rows[0]["group"], "another", 1))
        record["labels_sha256"] = hashlib.sha256(path.read_bytes()).hexdigest()
        write(self.root / "record.json", record)
        with self.assertRaisesRegex(ExperimentError, "differ from prepared"):
            grouping.sample(args)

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
            with patch.object(grouping, "feed", fake), patch.object(grouping, "warm_up") as warm:
                grouping.all_feeds((), {"layer-standard": 0.3}, once=once)
                if once:
                    warm.assert_not_called()
                else:
                    warm.assert_called_once_with(True)
            self.assertEqual(received["kmeans-standard-alone"], [2] * (1 if once else 5))
            self.assertEqual(received["kmeans-standard"], [3] * (1 if once else 5))

    def test_warm_up(self):
        from stable_themes import BoundEngine, KMeansEngine
        calls = []
        own, plain = BoundEngine.group, KMeansEngine.group

        def fit(engine, request):
            calls.append((engine, len(request.ids)))
            return (own if isinstance(engine, BoundEngine) else plain)(engine, request)

        import numpy as np
        ids = [str(n) for n in range(20)]
        items = grouping.Items(ids, np.eye(2)[np.arange(20) % 2])
        dataset = items, dict.fromkeys(ids, "invented"), dict.fromkeys(ids, "one")
        with patch.object(BoundEngine, "group", fit), patch.object(KMeansEngine, "group", fit):
            grouping.all_feeds(dataset, {"layer-own": 0.3}, once=False)
        self.assertEqual([n for _, n in calls[:3]], [40, 40, 40])
        self.assertEqual([type(engine) for engine, _ in calls[:3]], [BoundEngine, KMeansEngine, KMeansEngine])
        self.assertIsNot(calls[1][0], calls[2][0])
        self.assertTrue(calls[3:])
        for engine, _ in calls[3:]:
            self.assertTrue(all(engine is not warmed for warmed, _ in calls[:3]))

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
                language.checked_record("aspects", metadata, answers, folder / "items.jsonl", 1)
        write(metadata, record)
        published = dict(runs={}, counts={})
        aspects.score(args, folder, rows, self.root, published, dict(systems=[], comparisons=[]))
        self.assertEqual(lines(folder / "language.jsonl"), [dict(id="train-1#1", label="none")])
        self.assertEqual(published["counts"]["outside_label_set"], 1)
        self.assertNotIn("private marker", json.dumps(published))
        costs = read(self.root / "cost.json")
        self.assertIn("| clauses | 5000.000 | 4000.000 |", (self.root / "cost.md").read_text())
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
                patch.object(language.time, "monotonic", side_effect=[1, 2, 6, 8, 10]):
            with self.assertRaises(ValueError):
                language.run(args)
            language.run(args)
        self.assertEqual(read(args.out / "sentiment.json")["seconds"], 7)
        for field, value in (("file_sha256", "c" * 64), ("model", "other")):
            with self.assertRaises(ValueError):
                language.run(SimpleNamespace(**{**vars(args), field: value}))
        with patch.object(language, "VERSION", 2), self.assertRaises(ValueError):
            language.run(args)

    def test_repeat_error(self):
        folder = self.root / "private marker"
        folder.mkdir()
        write(folder / "notes.json", dict(part="development", group="comparison", experiment="themes"))
        args = SimpleNamespace(part="development", bounds=self.root / "bounds")
        with patch.object(sys, "stderr", io.StringIO()) as log:
            with self.assertRaisesRegex(ExperimentError, "repeat feed failed"):
                grouping.run_repeat(args, folder)
        self.assertRegex(log.getvalue().strip(), r"^FileNotFoundError at (files|grouping)[.]py:[0-9]+ [(](pathlib|_local|_abc)[.]py:[0-9]+[)]$")

    def test_repeat_encoding(self):
        folder = self.root / "comparison"
        folder.mkdir()
        (folder / "notes.json").write_text("private marker", encoding="utf-16")
        args = SimpleNamespace(part="development", bounds=self.root / "bounds")
        with patch.object(sys, "stderr", io.StringIO()) as log:
            with self.assertRaisesRegex(ExperimentError, "repeat feed failed"):
                grouping.run_repeat(args, folder)
        self.assertRegex(log.getvalue(), r"^UnicodeDecodeError at files[.]py:[0-9]+ [(]<frozen codecs>:[0-9]+[)]\n$")

    def test_repeat_words(self):
        lines = b"Error at x:1 (private marker:5)\nError at x:1 (<private marker/words>:5)\nError at x:1 private marker\n"
        args = SimpleNamespace(part="development", bounds=self.root / "bounds")
        answer = SimpleNamespace(returncode=1, stderr=lines)
        with (patch.object(sys, "stderr", io.StringIO()) as log, patch.object(grouping.subprocess, "run", return_value=answer),
              self.assertRaisesRegex(ExperimentError, "repeat feed failed")):
            grouping.run_repeat(args, self.root)
        self.assertEqual(log.getvalue(), "")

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
        tuning = dict(source=SOURCE, chosen={"app-plain": 0.15}, trials={"app-plain": trials}, fallback=[],
                      runs=dict(embed=dict(identical=True, repeats=[run.copy() for _ in range(3)])),
                      counts=dict(part="development", group="tuning", experiment="themes", items=10,
                                  exclusions=dict(in_development=0, duplicates=0, too_long=0, blank=0)),
                      input_sha256=checksum, vectors_sha256=checksum)
        grouping.validate_tuning(tuning)
        with patch.dict(tuning["runs"]["embed"]["repeats"][0], model="example/model:latest"):
            grouping.validate_tuning(tuning)
        for model in ("/private/marker", "C:" + "/private/marker", "org/../model"):
            with patch.dict(tuning["runs"]["embed"]["repeats"][0], model=model):
                with self.assertRaises(ExperimentError):
                    grouping.validate_tuning(tuning)
        for repeat in tuning["runs"]["embed"]["repeats"]:
            with patch.dict(repeat, revision="../marker@" + "a" * 40):
                with self.assertRaises(ExperimentError):
                    grouping.validate_tuning(tuning)

        for field, value in (("commit", "private marker"), ("tool", "/private/marker"), ("modified", "marker")):
            with patch.dict(tuning["source"], {field: value}), self.assertRaisesRegex(ExperimentError, "source"):
                grouping.validate_tuning(tuning)

    def test_other_model(self):
        run = dict(model="example/model", revision="one", file_hash="a")
        tuning = dict(runs=dict(embed=dict(repeats=[run])))
        grouping.same_model(tuning, tuning)
        for field in run:
            other = dict(runs=dict(embed=dict(repeats=[{**run, field: "another"}])))
            with self.assertRaisesRegex(ExperimentError, "another embedding model"):
                grouping.same_model(tuning, other)

    def test_model_before_feeds(self):
        run = dict(model="example/model", revision="one", file_hash="a")
        tuning = dict(chosen={}, runs=dict(embed=dict(repeats=[run])))

        def another(args, folder, rows, record, name):
            record["runs"][name] = dict(repeats=[{**run, "revision": "two"}])

        with (patch.object(grouping, "load_bounds", return_value=tuning),
              patch.object(experiments, "prediction_runs", another),
              patch.object(grouping, "data") as data):
            with self.assertRaisesRegex(ExperimentError, "another embedding model"):
                grouping.score(SimpleNamespace(), self.root, [], self.root, dict(runs={}))
            data.assert_not_called()

    def test_encoding_error(self):
        path = self.root / "answers"
        path.write_text("private marker", encoding="utf-16")
        folder = os.getcwd()
        self.addCleanup(os.chdir, folder)
        os.chdir(ROOT)
        with patch.object(sys, "stderr", io.StringIO()) as log:
            try:
                lines(path)
            except UnicodeDecodeError as error:
                report_error(error)
        self.assertRegex(log.getvalue(), r"^UnicodeDecodeError at files[.]py:[0-9]+ [(]<frozen codecs>:[0-9]+[)]\n$")

    def test_invalid_tuning(self):
        folder = self.root / "tuning"
        folder.mkdir()
        write(folder / "notes.json", dict(part="development", group="tuning", experiment="themes", items=1,
                                          exclusions=dict(in_development=0, duplicates=0, too_long=0, blank=0)))
        jsonl(folder / "items.jsonl", [dict(id="a", group="one", text="invented")])
        jsonl(folder / "embed-1.jsonl", [dict(id="a", vector="made up")])
        args = SimpleNamespace(work=self.root, extra=False, bounds=self.root / "bounds",
                               commit="fixture", modified=False, tool=SOURCE["tool"])

        def invalid_record(args, folder, rows, record, name):
            record["runs"][name] = dict(private="marker")

        with (patch.object(grouping, "data", return_value=(SimpleNamespace(ids=["a"]), {}, {"a": "one"})),
              patch.object(grouping, "feed", return_value=[{"a": "one"}]),
              patch.object(experiments, "prediction_runs", invalid_record)):
            with self.assertRaisesRegex(ExperimentError, "invalid tuning file"):
                grouping.tune(args)
        self.assertFalse(args.bounds.exists())

    def test_reuse(self):
        folder = self.root / "tuning"
        folder.mkdir()
        counts = dict(part="development", group="tuning", experiment="themes", items=1,
                      exclusions=dict(in_development=0, duplicates=0, too_long=0, blank=0))
        write(folder / "notes.json", counts)
        jsonl(folder / "items.jsonl", [dict(id="a", group="one", text="invented")])
        vector = folder / "embed-1.jsonl"
        jsonl(vector, [dict(id="a", vector="made up")])
        checksum = hashlib.sha256(vector.read_bytes()).hexdigest()
        run = dict(date="2026-01-01T00:00:00Z", sha256=checksum, seconds=2, stage="embed",
                   model="example/model:latest", items=1, settings=dict(window_chars=512, batch_texts=32, timeout=1),
                   request_timeout_ms=1, retries=1, retry_base_ms=1, retry_max_ms=1, revision="demo", file_hash="")
        trials = [dict(bound=b, themes=2, v_measure=0.5, purity=0.5, unassigned_share=0) for b in grouping.BOUNDS]
        systems = grouping.configurations(False)
        tuning = dict(source=SOURCE, chosen=dict.fromkeys(systems, 0.15), trials=dict.fromkeys(systems, trials), fallback=[],
                      runs=dict(embed=dict(identical=True, repeats=[run] * 3)), counts=counts,
                      input_sha256=hashlib.sha256((folder / "items.jsonl").read_bytes()).hexdigest(),
                      vectors_sha256=checksum)
        args = SimpleNamespace(bounds=self.root / "tuning.json", work=self.root, extra=False, reuse=True,
                               part="development", comparison_record=self.root / "record.json")
        write(args.bounds, tuning)
        self.assertEqual(grouping.load_bounds(args), tuning)
        for path in (folder / "items.jsonl", vector):
            original = path.read_bytes()
            path.write_bytes(original + b" ")
            with self.assertRaisesRegex(ExperimentError, "input or vectors differ"):
                grouping.load_bounds(args)
            path.write_bytes(original)
        args.reuse = False
        vector.write_bytes(b"wrong")
        with self.assertRaisesRegex(ExperimentError, "input or vectors differ"):
            grouping.load_bounds(args)
        vector.write_bytes(original)
        raw = args.bounds.read_bytes()
        args.bounds.write_bytes(b'{"input_sha256":"private marker",' + raw[1:])
        with self.assertRaisesRegex(ExperimentError, "duplicate tuning field"):
            grouping.load_bounds(args)
        args.bounds.write_bytes(bytes.fromhex("efbbbf") + raw)
        with self.assertRaises(json.JSONDecodeError):
            grouping.load_bounds(args)
        args.bounds.write_bytes(raw)
        args.part = "held-out"
        write(args.comparison_record, dict(counts=dict(group="comparison"), tuning_sha256="wrong"))
        with self.assertRaisesRegex(ExperimentError, "published comparison tuning differs"):
            grouping.load_bounds(args)
        write(args.comparison_record, dict(counts=dict(group="comparison"),
                                           tuning_sha256=hashlib.sha256(args.bounds.read_bytes()).hexdigest()))
        self.assertEqual(grouping.load_bounds(args), tuning)

    def test_language_preflight(self):
        folder = self.root / "aspects"
        folder.mkdir()
        rows = [dict(id="train-1", text="invented", aspects=[dict(start=0, end=2)])]
        jsonl(folder / "items.jsonl", rows)
        write(folder / "notes.json", dict(part="development", experiment="aspects", group="aspects"))
        answers, metadata = self.root / "answers", self.root / "record"
        jsonl(answers, [dict(id="train-1#1", label="positive")])
        record = language.provenance("aspects", "model", "a" * 64, folder / "items.jsonl", 1)
        record.update(requests=1, tokens_in=5, tokens_out=3, unusable=0, seconds=0.25,
                      answers_sha256=hashlib.sha256(answers.read_bytes()).hexdigest())
        command = ["experiments.py", "check-language", "aspects", "--group", "aspects", "--work",
                   str(self.root), "--language", str(answers), "--language-record", str(metadata)]
        with patch.object(sys, "argv", command), patch.object(sys, "stderr", io.StringIO()):
            write(metadata, record)
            self.assertEqual(experiments.main(), 0)
            for field in ("prompt_sha256", "input_sha256", "answers_sha256", "requests"):
                write(metadata, {**record, field: "wrong"})
                self.assertEqual(experiments.main(), 2)
            jsonl(answers, [dict(id="train-2#1", label="positive")])
            write(metadata, {**record, "answers_sha256": hashlib.sha256(answers.read_bytes()).hexdigest()})
            self.assertEqual(experiments.main(), 2)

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
