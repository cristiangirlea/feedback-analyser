import hashlib
import importlib.util
import urllib.error
import json
import tempfile
import threading
import unittest
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import patch

import numpy as np
from stable_themes import Items, Settings, State, Theme, ThemeState, ThemesError

import aspects
import experiments
import grouping
import language
import public_data
import theme_edits
from files import ExperimentError, jsonl, lines


class PublicData(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)

    def test_mapping(self):
        raw = """<sentences><sentence><text>🙂 tea but tea</text><aspectTerms>
        <aspectTerm term="tea but" from="2" to="9" polarity="positive"/>
        <aspectTerm term="tea" from="10" to="13" polarity="negative"/>
        </aspectTerms></sentence></sentences>"""
        rows = list(public_data.mams(raw, "train"))
        cuts = [dict(segments=[dict(start=0, end=6), dict(start=6, end=13)])]
        inputs = aspects.segments(rows, cuts)
        self.assertEqual([x["text"] for x in inputs], ["🙂 tea ", "but tea"])
        ref, predictions, stats = aspects.map_aspects(rows, cuts, {"train-1:1": "neutral", "train-1:2": "negative"})
        self.assertEqual([r["id"] for r in ref], ["train-1#1", "train-1#2"])
        self.assertEqual([p["label"] for p in predictions], ["neutral", "negative"])
        self.assertEqual(stats["crossing"], 1)

    def test_separation(self):
        rows = [dict(id=str(n), aspects=[dict(start=0, end=1, label="negative"),
                                         dict(start=1, end=2, label=label)])
                for n, label in enumerate(["positive", "positive", "neutral"])]
        cuts = [dict(segments=[dict(start=0, end=1), dict(start=1, end=2)]),
                dict(segments=[dict(start=0, end=2)]), dict(segments=[dict(start=0, end=2)])]
        labels = {i: "positive" for i in ("0:1", "0:2", "1:1", "2:1")}
        self.assertEqual(aspects.map_aspects(rows, cuts, labels)[2],
                         dict(crossing=0, eligible=2, separated=1, share=0.5))

    def test_split(self):
        for experiment in ("aspects", "themes"):
            args = SimpleNamespace(experiment=experiment, part="development", limit=1020, fixture=True,
                                   work=self.root / experiment, data=self.root)
            original = public_data.source
            def train_only(data, path, fixture):
                self.assertIn("/train.", path)
                return original(data, path, fixture)
            with patch.object(public_data, "source", train_only):
                experiments.prepare(args)
            for path in args.work.rglob("*.jsonl"):
                self.assertTrue(all(row["id"].startswith("train-") for row in lines(path)))
            if experiment == "themes":
                for group in ("tuning", "comparison"):
                    rows = lines(args.work / group / "items.jsonl")
                    self.assertTrue(all((hashlib.sha256(("feedback-themes-407:" + r["id"]).encode()).digest()[0] < 128)
                                        == (group == "tuning") for r in rows))
            else:
                ids = [r["id"] for r in lines(args.work / "aspects/items.jsonl")]
                self.assertEqual(ids, sorted(ids, key=lambda i: hashlib.sha256(("feedback-aspects-406:" + i).encode()).digest()))

    def test_held_out(self):
        for experiment in ("themes", "aspects"):
            args = SimpleNamespace(experiment=experiment, part="held-out", limit=1020, fixture=False,
                                   work=self.root / experiment, data=self.root)
            original = public_data.source
            def load(data, path, fixture):
                self.assertNotIn("val.", path)
                raw = original(data, path.replace("test.", "train."), True)
                if "test." in path:
                    raw = raw.replace(b"cash", b"cash2").replace(b"Soup", b"Stew")
                return raw
            with patch.object(public_data, "source", load):
                if experiment == "themes":
                    groups = public_data.prepare(args)
                    rows, counts = groups["held-out"]
                    self.assertEqual(len(rows), 55)
                    self.assertEqual(counts["in_development"], 165)
                    self.assertTrue(all(r["id"].startswith("test-") for r in rows))
                else:
                    rows, counts = public_data.prepare(args)["aspects"]
                    self.assertEqual(counts["eligible"], 1)
                    self.assertEqual([r["id"] for r in rows], ["test-1"])
                    self.assertEqual(counts["in_development"], 2)

    def test_aspect_limit(self):
        args = SimpleNamespace(experiment="aspects", part="development", limit=1020, fixture=False, data=self.root)
        raw = ("<sentences>" + "".join(f"<sentence><text>invented {i}</text></sentence>"
                                        for i in range(1001)) + "</sentences>").encode()
        with patch.object(public_data, "source", return_value=raw):
            rows, counts = public_data.prepare(args)["aspects"]
        self.assertEqual(len(rows), 1000)
        self.assertEqual(counts["eligible"], 1001)
        ids = sorted((f"train-{i}" for i in range(1, 1002)),
                     key=lambda i: hashlib.sha256(("feedback-aspects-406:" + i).encode()).digest())
        self.assertEqual([r["id"] for r in rows], ids[:1000])

    def test_exclusions(self):
        rows = [dict(text=t) for t in ("shared", "x", "x", "  ", "longer")]
        kept, counts = public_data.exclude(rows, 2, {"shared"})
        self.assertEqual(kept, [dict(text="x")])
        self.assertEqual(counts, dict(in_development=1, duplicates=1, blank=1, too_long=1))

    def test_pairing(self):
        left = dict(zip("abcdefghijk", "AAAAAAABBBB"))
        right = dict(zip("abcdefghijk", "XXXXYYYXXXX"))
        self.assertEqual(theme_edits.pair(left, right), {"X": "B", "Y": "A"})

    def test_stability(self):
        history = [dict(a="1", b="1", c=None), dict(a="2", b="2", c="3"),
                   dict(a="5", b="6", c="7")]
        self.assertEqual(theme_edits.stability(history, False), 2 / 3)
        self.assertEqual(theme_edits.stability(history, True), 0)

    def test_repeatability(self):
        left = dict(a="x", b="x", c=None, d="y")
        right = dict(a="a", b="a", c=None, d="a")
        self.assertEqual(theme_edits.repeatability(left, right), 0.75)

    def test_merge(self):
        self.assertTrue(theme_edits.held("merge", ("abc", "def"), dict(zip("abcdef", "XXYXXZ"))))
        self.assertFalse(theme_edits.held("merge", ("abc", "def"), dict(zip("abcdef", "XXYXYZ"))))

    def test_move(self):
        self.assertTrue(theme_edits.held("move", ("abc", "d"), dict(zip("abcd", "XXYX"))))
        self.assertFalse(theme_edits.held("move", ("abc", "d"), dict(zip("abcd", "XXYY"))))

    def test_edit_split(self):
        self.assertTrue(theme_edits.held("split", ("abc", "def"), dict(zip("abcdef", "XXYYYX"))))
        self.assertFalse(theme_edits.held("split", ("abc", "def"), dict(zip("abcdef", "XXYXXZ"))))

    def test_edits(self):
        labels = dict(zip("abcdefghijklmn", "AAABBCCCDDDDEE"))
        gold = dict(zip("abcdefghijklmn", "aaaaabbbccddbe"))
        for n in range(6):
            for i in range(4):
                item = f"{n}-{i}"
                labels[item] = f"mixed-{n}"
                gold[item] = f"{n}-{i // 2}"
        labels["o"] = "E"
        gold["o"] = "e"
        items = Items(list(labels), np.tile([1., 0.], (len(labels), 1)))
        themes = tuple(Theme(g, ThemeState.ACTIVE, (float(n), 0.), n)
                       for g in sorted(set(labels.values())) for n in [list(labels.values()).count(g)])
        state, made, counts = theme_edits.edit(State(themes, labels), labels, gold, items)
        self.assertEqual([kind for kind, _ in made], ["merge"] + ["split"] * 7 + ["move"])
        self.assertEqual(len(state.rules), 23)
        self.assertEqual([v["made"] for v in counts.values()], [1, 7, 1])
        self.assertTrue(all(theme_edits.held(kind, sides, labels) for kind, sides in made))

    def test_tuning(self):
        trials = [dict(bound=b, themes=t, v_measure=v) for b, t, v in
                  [(0.15, 155, 1), (0.25, 154, 0.8), (0.2, 154, 0.8)]]
        self.assertEqual(grouping.choose(trials), (0.2, False))
        self.assertEqual(grouping.choose([trials[0]]), (0.15, True))

    def test_missing_bounds(self):
        with self.assertRaisesRegex(ExperimentError, "requires tuning"):
            grouping.load_bounds(SimpleNamespace(bounds=self.root / "missing"))

    def test_request(self):
        ids = [str(n) for n in range(120)]
        items = Items(ids, np.eye(2)[np.arange(120) % 2])
        texts = dict.fromkeys(ids, "é")
        state = State(tuple(Theme(str(i), ThemeState.ACTIVE, (1., 0.), 1) for i in range(5)))
        sent, selected = grouping.request(ids, items, texts, state, False)
        # 239488 less 4 times 2112 leaves room for 109 entries of 2116 bytes.
        self.assertEqual(sent, (ids[::2] + ids[1::2])[:109])
        self.assertEqual(selected, {"0", "1", "2", "3"})
        self.assertEqual(grouping.request(ids, items, texts, State(), True)[0], ids[:113])

    def test_sample(self):
        labels = {str(i): str(i // 21) for i in range(231)}
        texts = {i: "invented sentence " + i for i in labels}
        gold = dict.fromkeys(labels, "private-category")
        for name in ("one", "two"):
            grouping.sample_page(labels, texts, gold, self.root / name)
        page = (self.root / "one/sample.md").read_text(encoding="utf-8")
        self.assertEqual(page, (self.root / "two/sample.md").read_text(encoding="utf-8"))
        self.assertNotIn("private-category", page)
        self.assertIn("CC BY 4.0", page)
        self.assertIn("Casanueva", page)
        key = lines(self.root / "one/key.jsonl")
        self.assertEqual(len(key), 200)
        self.assertEqual(key[0]["id"], min((i for i in labels if labels[i] == key[0]["group"]),
                         key=lambda i: public_data.digest("feedback-themes-407:sample:item", i)))

    def test_feed(self):
        ids = [str(n) for n in range(20)]
        items = Items(ids, np.tile([1., 0.], (20, 1)))
        texts = dict.fromkeys(ids, "invented")
        gold = dict.fromkeys(ids, "one")
        parts = grouping.parts(items)
        expected = sorted(ids, key=lambda i: hashlib.sha256(("feedback-themes-407:order:" + i).encode()).digest())
        self.assertEqual(parts, [expected[i:i+4] for i in range(0, 20, 4)])
        for name in grouping.configurations(False):
            history = grouping.feed(name, 0.3, items, texts, gold)
            self.assertEqual([len(step) for step in history], [4, 8, 12, 16, 20])
            self.assertEqual([grouping.count(step) for step in history], [1] * 5)
            self.assertEqual(theme_edits.stability(history, True), 1)
            self.assertNotIn(None, history[-1].values())

    def test_standard(self):
        class Engine:
            def group(self, request):
                self.model = SimpleNamespace(topics_=[1, 0] if request.ids == ("a", "b") else [2, 2, 3, -1])
                return SimpleNamespace(groups=[request.ids])
        items = Items(list("abcd"), np.eye(4))
        ids = []
        engine = Engine()
        self.assertEqual(grouping.standard_step(engine, items, ["b", "a"], 0.3, ids), {"a": "1", "b": "0"})
        self.assertEqual(grouping.standard_step(engine, items, ["d", "c"], 0.3, ids),
                         {"a": "2", "b": "2", "c": "3", "d": None})

    def test_app_pass(self):
        ids = [str(n) for n in range(27)]
        vectors = [[1, 0]] * 3 + [[0.8, 0.6]] * 20 + [[0.5, np.sqrt(0.75)]] + [[0, -1]] * 3
        items = Items(ids, vectors)
        texts = dict.fromkeys(ids, "a" * 8192)
        settings = Settings(0.3, 3)
        # 23 entries of 10306 bytes fit. The next vector is within the bound of (19, 12).
        state = grouping.app_pass(State(), ids[:25], ids[:25], items, texts, "own", settings)
        self.assertEqual(set(state.assignments), set(ids[:24]))
        self.assertEqual(len(state.themes), 1)
        np.testing.assert_allclose(state.themes[0].vector_sum, [19.5, 12 + np.sqrt(0.75)])
        state = grouping.app_pass(state, ids[25:], ids[24:], items, texts, "own", settings)
        self.assertEqual(set(state.assignments), set(ids))
        self.assertEqual(len({state.assignments[i] for i in ids[24:]}), 1)
        self.assertNotEqual(state.assignments["24"], state.assignments["0"])

    def test_refused_edit(self):
        labels = dict(zip("abcdef", "AAABBC"))
        gold = dict.fromkeys(labels, "one")
        items = Items(list(labels), np.tile([1., 0.], (6, 1)))
        state = State(tuple(Theme(g, ThemeState.ACTIVE, (float(n), 0.), n)
                            for g, n in zip("ABC", (3, 2, 1))), labels)
        merge = theme_edits.merge_themes

        def refuse_first(*args, **kwargs):
            if kwargs["merged"] == "B":
                raise ThemesError("refused")
            return merge(*args, **kwargs)

        with patch.object(theme_edits, "merge_themes", refuse_first):
            state, made, counts = theme_edits.edit(state, labels, gold, items)
        self.assertEqual(counts["merge"], dict(held=0, made=1, refused=1))
        self.assertEqual(made, [("merge", (list("abc"), ["f"]))])
        self.assertEqual(state.assignments["f"], state.assignments["a"])
        self.assertNotEqual(state.assignments["d"], state.assignments["a"])

    def four_groups(self):
        ids = [str(n) for n in range(300)]
        vectors = np.eye(4)[np.arange(300) % 4] + np.random.default_rng(42).normal(0, 0.01, (300, 4))
        items = Items(ids, vectors / np.linalg.norm(vectors, axis=1)[:, None])
        return items, dict.fromkeys(ids, "invented"), {i: str(int(i) % 4 // 2) for i in ids}

    def check_feed_edits(self, name, held):
        sizes = [4] * 5 if name == "kmeans-own" else None
        counts = grouping.feed(name, 0.3, *self.four_groups(), sizes=sizes, edits=True)
        # Two pairs share a category. Each group is pure, so there are no splits or moves.
        self.assertEqual(counts["merge"], dict(held=held, made=2, refused=0))
        for kind in ("split", "move"):
            self.assertEqual(counts[kind], dict(held=0, made=0, refused=0))

    def test_feed_edits(self):
        for name, held in (("layer-own", 2), ("app-own", 2), ("kmeans-own", 0)):
            with self.subTest(name=name):
                self.check_feed_edits(name, held)

    def test_feed_split_and_move(self):
        ids = [str(n) for n in range(125)]
        order = sorted(ids, key=lambda i: public_data.digest(public_data.THEMES + ":order", i))
        places = {i: n % 10 for n, i in enumerate(order)}
        items = Items(ids, np.eye(10)[[places[i] for i in ids]])
        # After two parts, eight groups have three of their own category and two of category 9.
        gold = {i: str(places[i]) if n < 30 or places[i] >= 8 else "9" for n, i in enumerate(order)}
        for name in ("layer-own", "app-own", "kmeans-own"):
            keep = name != "kmeans-own"
            counts = grouping.feed(name, 0.3, items, dict.fromkeys(ids, "invented"), gold,
                                   sizes=None if keep else [10] * 5, edits=True)
            self.assertEqual(counts["merge"], dict(held=0, made=0, refused=0))
            self.assertEqual(counts["split"], dict(held=7 if keep else 0, made=7, refused=0))
            self.assertEqual(counts["move"], dict(held=1 if keep else 0, made=1, refused=0))

    @unittest.skipUnless(importlib.util.find_spec("bertopic"), "requires bertopic extra")
    def test_standard_edits(self):
        self.check_feed_edits("standard", 0)

    @unittest.skipUnless(importlib.util.find_spec("bertopic"), "requires bertopic extra")
    def test_standard_merges(self):
        items, _, _ = self.four_groups()
        engine = grouping.make_engine("standard")
        held_ids, seen = [], set()
        for part in grouping.parts(items)[:3]:
            seen.update(part)
            labels = grouping.standard_step(engine, items, part, 0.3, held_ids)
            self.assertEqual(set(labels), seen)
            groups = [{labels[i] for i in seen if int(i) % 4 == n} for n in range(4)]
            self.assertTrue(all(len(group) == 1 for group in groups))
            self.assertEqual(len(set(labels.values()) - {None}), 4)

    def test_redirect(self):
        requests = []

        class Stub(BaseHTTPRequestHandler):
            def log_message(self, *args):
                pass

            def do_POST(self):
                requests.append(self.path)
                self.send_response(302)
                self.send_header("Location", "/other")
                self.end_headers()

            def do_GET(self):
                requests.append(self.path)
                self.send_error(403)

        with HTTPServer(("127.0.0.1", 0), Stub) as server:
            thread = threading.Thread(target=server.serve_forever)
            thread.start()
            try:
                with self.assertRaises(urllib.error.HTTPError) as error:
                    language.send(f"http://127.0.0.1:{server.server_port}/chat/completions", {})
                self.assertEqual(error.exception.code, 302)
                self.assertEqual(requests, ["/chat/completions"])
            finally:
                server.shutdown()
                thread.join()

    def test_client_resume(self):
        args = SimpleNamespace(task="sentiment", model="demo", file_sha256="b" * 64, parallel=1,
                               endpoint="http://127.0.0.1:1", allow_remote=False, input=self.root / "items",
                               out=self.root / "answers")
        rows = [dict(id="a", text="private"), dict(id="b", text="invented")]
        jsonl(args.input, rows)
        reply = dict(choices=[dict(message=dict(content='{"label":"positive"}'))])
        with patch.object(language, "send", side_effect=[reply, OSError("private")]):
            with self.assertRaises(ValueError):
                language.run(args)
        self.assertFalse((args.out / "sentiment.jsonl").exists())
        with patch.object(language, "send", return_value=reply) as send:
            language.run(args)
            self.assertEqual(send.call_count, 1)
            self.assertIn("invented", send.call_args.args[1]["messages"][1]["content"])
        jsonl(args.input, rows[::-1])
        with self.assertRaises(ValueError):
            language.run(args)

    def test_client(self):
        requests = []
        replies = [429, 503, '{"labels":["positive"]}', '{"labels":["positive","negative"]}',
                   "prose", "prose", '{"label":"neutral"}']

        class Stub(BaseHTTPRequestHandler):
            def log_message(self, *args):
                pass

            def do_POST(self):
                requests.append(json.loads(self.rfile.read(int(self.headers["Content-Length"]))))
                reply = replies.pop(0)
                self.send_response(reply if isinstance(reply, int) else 200)
                self.end_headers()
                if isinstance(reply, str):
                    self.wfile.write(json.dumps(dict(choices=[dict(message=dict(content=reply))],
                                                     usage=dict(prompt_tokens=5, completion_tokens=2))).encode())

        with HTTPServer(("127.0.0.1", 0), Stub) as server:
            thread = threading.Thread(target=server.serve_forever)
            thread.start()
            self.addCleanup(thread.join)
            self.addCleanup(server.shutdown)
            args = SimpleNamespace(task="aspects", model="demo", file_sha256="a" * 64, parallel=1,
                                   endpoint=f"http://127.0.0.1:{server.server_port}/v1", allow_remote=False,
                                   input=self.root / "items", out=self.root / "out")
            row = dict(id="a", text="private tea tea", aspects=[dict(start=8, end=11), dict(start=12, end=15)])
            jsonl(args.input, [row, dict(row, id="b")])
            language.run(args)
            language.run(args)
            self.assertEqual(len(requests), 6)
            self.assertEqual(requests[0]["response_format"]["type"], "json_schema")
            self.assertFalse(requests[0]["chat_template_kwargs"]["enable_thinking"])
            self.assertEqual(requests[0]["temperature"], 0)
            self.assertIn('"start": 12', requests[0]["messages"][1]["content"])
            self.assertEqual([r["label"] for r in lines(args.out / "aspects.jsonl")],
                             ["positive", "negative", "none", "none"])
            record = json.loads((args.out / "aspects.json").read_text())
            self.assertEqual((record["tokens_in"], record["tokens_out"], record["unusable"]), (20, 8, 2))
            args.model = "different"
            with self.assertRaises(ValueError):
                language.run(args)
            args.task = "sentiment"
            jsonl(args.input, [row])
            language.run(args)
            self.assertEqual(lines(args.out / "sentiment.jsonl"), [dict(id="a", label="neutral")])
            with self.assertRaises(ValueError):
                language.endpoint("https://example.invalid", False)
            with patch("sys.argv", ["language.py", "aspects", "--input", str(args.input), "--out", str(args.out),
                                    "--model", "different", "--endpoint", "https://example.invalid",
                                    "--file-sha256", "a" * 64]), patch("sys.stderr") as log:
                self.assertEqual(language.main(), 2)
                self.assertNotIn("private", str(log.mock_calls))
            server.shutdown()
            thread.join()
