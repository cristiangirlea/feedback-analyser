import csv
import errno
import hashlib
import hmac
import io
import json
import os
import subprocess
import tempfile
import unittest
from collections import Counter
from contextlib import redirect_stderr, redirect_stdout
from pathlib import Path
from unittest.mock import patch

import questions as q
from questions import build, prepare, sheets, verify
from questions.__main__ import main


class Questions(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name).resolve()
        self.folder = self.root / "private"
        self.folder.mkdir()
        self.out = self.root / "public"

    def run_step(self, step, *options, status=0, private=True):
        args = [step, *map(str, options)]
        if private:
            args.extend(["--private", str(self.folder)])
        if step in ("build", "verify"):
            args.extend(["--out", str(self.out)])
        output = io.StringIO()
        with redirect_stdout(output), redirect_stderr(output):
            result = main(args)
        self.assertEqual(result, status, output.getvalue())
        return output.getvalue()

    def recipe(self, family="reader", status=0, name="reader", digest="b" * 64, endpoint="https://example.invalid/a"):
        self.run_step("recipes", "--endpoint", endpoint,
                      "--generator", "writer", "a" * 64, "writer",
                      "--judge-endpoint", "https://example.invalid/b",
                      "--judge", name, digest, family, status=status)

    def test_corpus(self):
        import pyarrow as pa
        import pyarrow.parquet as parquet

        path = self.root / "amazon-polarity/test-00000-of-00001.parquet"
        path.parent.mkdir()
        bodies = [" " * 199, "s" * 198, "l" * 1000, "x" * 199, "y" * 999, "x" * 199]
        bodies.extend(f"lamp {n}".ljust(199, ".") for n in range(2200))
        parquet.write_table(pa.table(dict(title=[""] * len(bodies), content=bodies,
                                          label=[1] * len(bodies))), path)
        report = self.run_step("corpus", "--data", self.root)
        expected = sorted([4, 5, *range(7, len(bodies) + 1)],
                          key=lambda n: hashlib.sha256(f"feedback-questions-403:review-{n}".encode()).digest())
        for name, numbers in (("corpus", expected[:2000]), ("left-out", expected[2000:2200])):
            file = self.folder / f"{name}.jsonl"
            rows = [json.loads(line) for line in file.read_bytes().splitlines()]
            ordered = sorted(rows, key=lambda row: row["id"])
            self.assertEqual(ordered, sorted([dict(id=f"review-{n}", text="\n" + bodies[n - 1]) for n in numbers],
                                             key=lambda row: row["id"]))
            digest = hashlib.sha256(q.jsonl(ordered)).hexdigest()
            self.assertIn(f"{name} {len(numbers)} {digest}", report)
            if os.name == "posix":
                self.assertEqual(file.stat().st_mode & 0o777, 0o600)
        self.assertNotIn("lamp", report)
        self.assertEqual(prepare.select([(f"review-{i}", text, 0) for i, body in enumerate(bodies, 1)
                                         for text in ["\n" + body]]), [
            dict(id=f"review-{n}", text="\n" + bodies[n - 1]) for n in expected[:2200]])

    def test_short_corpus(self):
        with patch.object(prepare, "reviews", return_value=[("review-1", "x" * 200, 1)]):
            self.assertIn("1", self.run_step("corpus", "--data", self.root, status=1))
        self.assertEqual(list(self.folder.iterdir()), [])

    def test_recipes(self):
        self.recipe("WRITER", status=1)
        self.recipe()
        for kind, source, count in (("answered", "corpus", 340), ("left-out", "left-out", 60),
                                    ("invented", "corpus", 60)):
            row = json.loads((self.folder / f"{kind}.json").read_bytes())
            self.assertEqual((row["kind"], row["corpus"], row["count"]), ("qa", source + ".jsonl", count))
            self.assertEqual(row.get("unanswerable"), {"share": 1, "documents": 4} if kind == "invented" else None)
            self.assertEqual(row["judge"]["model"]["file_sha256"], "b" * 64)
            self.assertEqual(row["model"]["family"], "writer")
            self.assertEqual([c["name"] for c in row["categories"]], ["type", "persona", "phrasing"])
            self.assertEqual("unanswerable_prompt" in row, "unanswerable" in row)
            self.assertEqual(row["seed"], {"answered": 403, "left-out": 404, "invented": 405}[kind])
            for prompt in ("prompt", "unanswerable_prompt") if kind == "invented" else ("prompt",):
                for word in ("type", "persona", "phrasing", "document"):
                    self.assertIn("{{" + word + "}}", row[prompt])

    def test_private(self):
        self.run_step("sheet", status=1, private=False)
        self.folder = self.root / "missing"
        self.run_step("sheet", status=1)
        self.folder.mkdir()
        for marker in (self.folder / ".git", self.root / ".git"):
            marker.touch()
            self.assertIn("refused private", self.run_step("sheet", status=1))
            marker.unlink()
            marker.mkdir()
            self.assertIn("refused private", self.run_step("sheet", status=1))
            marker.rmdir()
        if os.name == "posix":
            with tempfile.TemporaryDirectory() as temp:
                link = Path(temp) / "link"
                link.symlink_to(self.folder, target_is_directory=True)
                self.folder = link
                (self.root / ".git").mkdir()
                self.assertIn("refused private", self.run_step("sheet", status=1))

    def test_overlap(self):
        search = sheets.index({"a": "lamp glass", "b": "lamp", "c": "lamp", "d": "glass"})
        self.assertEqual(sheets.closest("LAMP glass", ["a"], search), ["d", "b", "c"])

    def test_formulas(self):
        values = [char + "test" for char in "=+-@\t\r"] + ["normal"]
        data = sheets.csv_bytes(sheets.CHECK, [values])
        self.assertEqual(list(csv.reader(io.StringIO(data.decode("utf-8-sig"), newline="")))[1],
                         ["'" + value for value in values[:-1]] + ["normal"])

    def fixture(self, sizes=(101, 15, 16), status=0):
        self.recipe()
        for name, start in (("corpus", 1), ("left-out", 1001)):
            texts = [dict(id=f"review-{n}", text=f"💡 Lamp {n}\nThe shade is blue.")
                     for n in range(start, start + 120)]
            (self.folder / f"{name}.jsonl").write_bytes(q.jsonl(texts))
        for kind, size in zip(q.RECIPES, sizes):
            folder = self.folder / f"{kind}-judged"
            folder.mkdir()
            rows = []
            for n in range(size):
                ids = [f"review-{n + 1 + (1000 if kind == 'left-out' else 0)}"]
                row = dict(index=n, document_ids=ids, question=f"What is the colour of {kind} lamp {n}?",
                           categories=dict(type="a factual question", persona="a support adviser",
                                           phrasing="plain conversational English"))
                if kind == "invented":
                    ids.extend(["review-111", "review-112", "review-113"])
                    row.update(document_id=None, answerable=False)
                else:
                    row.update(answerable=True, document_id=ids[0], answer=f"The shade is blue for {kind} lamp {n}.",
                               quote="shade is blue")
                rows.append(row)
            if kind == "left-out":
                rows.append(dict(rows[0], index=size, question="WHAT  is the colour of answered lamp 0?"))
            (folder / "data.jsonl").write_bytes(q.jsonl(rows))
            self.write_manifest(kind)
            (folder / "rejects.jsonl").write_bytes(q.jsonl([
                dict(filter="judge", raw="refused text"), dict(filter="schema", raw="failed text")]))
        (self.folder / "written.jsonl").write_bytes(q.jsonl([
            dict(kind="several", question=f"How do the two lamps compare in pair {n}?",
                 relevant=["review-1", "review-2"], answer=f"Both lamp shades are blue in pair {n}.") for n in range(3)]))
        return self.run_step("sheet", status=status)

    def write_manifest(self, kind):
        folder = self.folder / f"{kind}-judged"
        recipe = self.folder / f"{kind}.json"
        source = self.folder / json.loads(recipe.read_bytes())["corpus"]
        manifest = {
            "recipe": dict(name=kind, kind="qa", sha256=q.sha(recipe.read_bytes())),
            "corpus": dict(documents=120, sha256=q.sha(source.read_bytes())),
            "files": {"data.jsonl": dict(sha256=q.sha((folder / "data.jsonl").read_bytes()))},
        }
        (folder / "manifest.json").write_bytes(q.canonical(manifest))

    def read_sheet(self, name):
        with (self.folder / name).open(encoding="utf-8-sig", newline="") as stream:
            return list(csv.reader(stream))

    def save_sheet(self, name, rows):
        with (self.folder / name).open("w", encoding="utf-8", newline="") as stream:
            csv.writer(stream).writerows(rows)

    def decide(self, rejected=()):
        rows = self.read_sheet(sheets.CHECK)
        for row in rows[1:]:
            row[-3] = "reject" if row[0] in rejected else "accept"
        self.save_sheet(sheets.CHECK, rows)
        return self.run_step("blind")

    def sampled(self):
        with redirect_stdout(io.StringIO()):
            items = sheets.candidates(self.folder)[1]
        return set(sheets.blind_sample(items).values()), items

    def fill(self, sizes=(101, 15, 16), reject=False):
        self.fixture(sizes)
        check = self.read_sheet(sheets.CHECK)
        sources = {row[2]: row[3].splitlines()[0] if row[1] == "answered" else "none" for row in check[1:]}
        sample, items = self.sampled() if reject else ((), {})
        self.decide([i for i in sorted(sample) if items[i]["kind"] == "answered"][:1])
        check = self.read_sheet(sheets.CHECK)
        for row in check[1:]:
            row[2:6] = ["changed"] * 4
        self.save_sheet(sheets.CHECK, check)
        blind = self.read_sheet(sheets.BLIND)
        for row in blind[1:]:
            review = sources[row[1]]
            row[-3:-1] = ["blue" if review != "none" else "none", review]
        self.save_sheet(sheets.BLIND, blind)
        return check, blind

    def test_sheet(self):
        report = self.fixture()
        self.assertIn("judge rejects 3 duplicates 1 same review 0", report)
        check = self.read_sheet(sheets.CHECK)
        self.assertEqual(len(check), 133)
        self.assertEqual(check[0][-3:], ["decision", "also", "note"])
        self.assertTrue(all(row[-3:] == ["", "", ""] for row in check[1:]))
        self.assertNotIn("refused text", str(check))
        self.assertNotEqual([r[1] for r in check[1:]], sorted(r[1] for r in check[1:]))
        first = next(row for row in check if row[2] == "What is the colour of answered lamp 0?")
        self.assertEqual(first[0], q.item_id("answered", first[2], ["review-1"], first[4], first[5]))
        self.assertNotIn("review-1", [cell.splitlines()[0] for cell in first[6:11]])
        self.assertFalse((self.folder / sheets.BLIND).exists())
        self.decide()
        for name, step in ((sheets.CHECK, "sheet"), (sheets.BLIND, "blind")):
            path = self.folder / name
            original = path.read_bytes()
            self.run_step(step, status=1)
            self.assertEqual(path.read_bytes(), original)

    def test_blind_needs_decisions(self):
        self.fixture()
        self.assertRegex(self.run_step("blind", status=1), "(?m)^(answered|left-out|invented)-[0-9a-f]+$")
        self.assertFalse((self.folder / sheets.BLIND).exists())

    def test_blind_accepted_only(self):
        self.fixture()
        items = {row[0]: row for row in self.read_sheet(sheets.CHECK)[1:]}
        rejected, _ = self.sampled()
        self.assertIn("blind 30", self.decide(rejected))
        questions = {row[1] for row in self.read_sheet(sheets.BLIND)[1:]}
        self.assertEqual(len(questions), 30)
        self.assertFalse(questions & {items[identifier][2] for identifier in rejected})

    def test_blind(self):
        self.fixture()
        self.decide()
        check = {row[2]: row for row in self.read_sheet(sheets.CHECK)[1:]}
        blind = self.read_sheet(sheets.BLIND)
        self.assertEqual(len(blind), 31)
        self.assertEqual(blind[0][-3:], ["answer", "reviews", "note"])
        positions = set()
        for row in blind[1:]:
            self.assertEqual(len(row), len(blind[0]))
            self.assertRegex(row[0], "^blind-[0-9a-f]{12}$")
            self.assertEqual(row[-3:], ["", "", ""])
            ids = [cell.splitlines()[0] for cell in row[2:8]]
            self.assertEqual(len(set(ids)), 6)
            self.assertTrue(all(int(i.split("-")[1]) <= 120 for i in ids))
            source = check[row[1]]
            if source[1] != "invented":
                self.assertTrue(set(source[6:11]) <= set(row[2:8]))
            if source[1] == "answered":
                positions.add(ids.index(source[3].splitlines()[0]))
        self.assertGreater(len(positions), 1)
        self.assertEqual(sum(check[r[1]][1] == "answered" for r in blind[1:]), 20)

    def test_sheet_refusals(self):
        check, blind = self.fill()
        for name, rows in ((sheets.CHECK, check), (sheets.BLIND, blind)):
            identifier = rows[1][0]
            unknown = ("answered-" if name == sheets.CHECK else "blind-") + "f" * 12
            for bad, label in ((rows[:-1], rows[-1][0]), (rows + [rows[1]], identifier),
                               (rows + [[unknown, *rows[1][1:]]], unknown)):
                self.save_sheet(name, bad)
                self.assertIn(label, self.run_step("build", status=1))
            for col, value in ((-3, "invalid" if name == sheets.CHECK else ""), (-2, "review-999")):
                bad = [row.copy() for row in rows]
                bad[1][col] = value
                self.save_sheet(name, bad)
                report = self.run_step("build", status=1)
                self.assertIn(identifier, report)
                self.assertNotIn("changed", report)
            self.save_sheet(name, rows)
        self.assertFalse(self.out.exists())

    def test_reject(self):
        check, _ = self.fill(reject=True)
        row = next(r for r in check if r[-3] == "reject")
        report = self.run_step("build")
        self.assertIn("accepted with answer 103 without answer 31", report)
        self.assertIn("blind answered 20 of 20 exact 20", report)
        for path in (self.out / q.DEVELOPMENT, self.folder / q.HELD):
            self.assertNotIn(row[0].encode(), path.read_bytes())

    def test_decision_after_the_draw(self):
        check, _ = self.fill()
        sample, items = self.sampled()
        identifier = next(i for i in sorted(sample) if items[i]["kind"] == "answered")
        next(r for r in check if r[0] == identifier)[-3] = "reject"
        self.save_sheet(sheets.CHECK, check)
        self.assertRegex(self.run_step("build", status=1), r"blind\.csv (missing )?blind-[0-9a-f]{12}")
        for path in (self.out, self.folder / q.HELD, self.folder / build.SPLIT_FILE):
            self.assertFalse(path.exists())

    def test_sample_size(self):
        for sizes in ((19, 10, 10), (20, 4, 5)):
            self.folder = self.root / str(sizes)
            self.folder.mkdir()
            self.fixture(sizes)
            rows = self.read_sheet(sheets.CHECK)
            for row in rows[1:]:
                row[-3] = "accept"
            self.save_sheet(sheets.CHECK, rows)
            self.assertIn("blind sample needs", self.run_step("blind", status=1))
            self.assertFalse((self.folder / sheets.BLIND).exists())

    def test_minimum(self):
        for sizes in ((96, 15, 15), (101, 14, 15)):
            with self.subTest(sizes=sizes):
                self.folder = self.root / str(sizes)
                self.folder.mkdir()
                self.fill(sizes)
                report = self.run_step("build", status=1)
                self.assertIn(f"with answer {sizes[0] + 3} without answer {sum(sizes[1:])}", report)
                self.assertFalse(self.out.exists())
                self.assertFalse((self.folder / q.HELD).exists())
                self.assertFalse((self.folder / build.SPLIT_FILE).exists())

    def test_written(self):
        self.fill()
        path = self.folder / "written.jsonl"
        for ids in (["review-1"], ["review-1", "review-1"], ["review-1", "review-1001"]):
            path.write_bytes(q.jsonl([dict(kind="several", question="Which lamps?", relevant=ids, answer="Blue")]))
            self.assertIn("line 1", self.run_step("build", status=1))

    def test_split(self):
        rows = [dict(id=f"{kind}-{n}", kind=kind) for kind in q.KINDS for n in range(7)]
        parts = []
        for key in (b"a" * 32, b"b" * 32):
            dev, held = build.split(rows, key)
            self.assertEqual(Counter(r["kind"] for r in held), dict.fromkeys(q.KINDS, 4))
            self.assertEqual(Counter(r["kind"] for r in dev), dict.fromkeys(q.KINDS, 3))
            for kind in q.KINDS:
                ordered = sorted((r for r in rows if r["kind"] == kind),
                                 key=lambda r: hmac.digest(key, r["id"].encode(), "sha256"))
                self.assertEqual([r for r in dev if r["kind"] == kind], ordered[:3])
            parts.append(dev)
        self.assertNotEqual(*parts)

    def test_build(self):
        check, blind = self.fill()
        sampled, _ = self.sampled()
        row = next(r for r in check if r[1] == "answered" and r[0] not in sampled)
        row[-2] = row[6].splitlines()[0]
        self.save_sheet(sheets.CHECK, check)
        answered = next(r for r in blind[1:] if r[-3] != "none")
        answered[-3:-1] = ["none", "none"]
        self.save_sheet(sheets.BLIND, blind)
        output = self.run_step("build")
        self.assertIn("accepted with answer 104 without answer 31", output)
        self.assertEqual(sum(int(line.split()[2]) for line in output.splitlines() if line.startswith("blind ")), 29)
        self.assertNotIn("blue", output)
        dev = [r for _, r in q.records(self.out / q.DEVELOPMENT)]
        held = [r for _, r in q.records(self.folder / q.HELD)]
        self.assertEqual(len(dev) + len(held), 135)
        items = {r["id"]: r for r in dev + held}
        self.assertEqual(items[row[0]]["relevant"][1:], [row[-2]])
        for item in items.values():
            self.assertNotEqual(item["question"], "changed")
            if item["kind"] == "answered":
                quote = item["quote"]
                text = f"💡 Lamp {quote['review'].split('-')[1]}\nThe shade is blue."
                self.assertEqual(text[quote["start"]:quote["end"]], "shade is blue")
            elif item["kind"] in ("left-out", "invented"):
                self.assertEqual(item["relevant"], [])
                self.assertIsNone(item["answer"])
                self.assertIsNone(item["quote"])
                self.assertEqual("left_out" in item, item["kind"] == "left-out")
        public = (self.out / q.MANIFEST).read_bytes()
        manifest = json.loads(public)
        key = (self.folder / build.SPLIT_FILE).read_bytes()
        self.assertEqual(len(key), 32)
        self.assertEqual(manifest["counts"], dict(answered=51, several=2, invented=8, **{"left-out": 8}))
        corpus = [row for _, row in q.records(self.folder / "corpus.jsonl")]
        self.assertEqual(manifest["corpus"], q.sha(q.jsonl(sorted(corpus, key=lambda row: row["id"]))))
        self.assertEqual(manifest["recipes"], {k: q.sha((self.folder / f"{k}.json").read_bytes()) for k in q.RECIPES})
        self.assertEqual(manifest["digests"], sorted(hmac.digest(key, q.canonical(r), "sha256").hex() for r in held))
        for item in held:
            for value in (item["id"], item["question"], q.sha(item["question"].encode()), q.sha(q.canonical(item))):
                self.assertNotIn(value.encode(), public)
        self.run_step("build", status=1)
        self.assertEqual((self.out / q.MANIFEST).read_bytes(), public)
        self.assertEqual((self.folder / build.SPLIT_FILE).read_bytes(), key)

    def test_key_reuse(self):
        self.fill()
        path = self.folder / build.SPLIT_FILE
        path.write_bytes(b"x" * 31)
        self.run_step("build", status=1)
        self.assertFalse(self.out.exists())
        path.write_bytes(b"x" * 32)
        self.run_step("build")
        self.assertEqual(path.read_bytes(), b"x" * 32)
        with patch.object(verify, "leaks", return_value=[]):
            self.run_step("verify")
            path.write_bytes(b"y" * 32)
            self.run_step("verify", status=1)

    def test_public_verify(self):
        self.run_step("verify", private=False)
        self.fill()
        self.run_step("build")
        self.run_step("verify", private=False)
        path = self.out / q.DEVELOPMENT
        rows = [r for _, r in q.records(path)]
        duplicate = dict(rows[1], id=rows[0]["id"])
        for bad in (rows + [rows[0]], [rows[0], duplicate, *rows[2:]], rows[1:], [dict(rows[0], kind="other"), *rows[1:]],
                    [dict(rows[0], extra=True), *rows[1:]]):
            path.write_bytes(q.jsonl(bad))
            self.run_step("verify", private=False, status=1)
        path.unlink()
        self.run_step("verify", private=False, status=1)

    def test_private_verify(self):
        self.fill()
        self.run_step("build")
        path = self.folder / q.HELD
        held = [r for _, r in q.records(path)]
        with patch.object(verify, "leaks", return_value=[]):
            self.run_step("verify")
            path.write_bytes(q.jsonl([dict(held[0], question="A different question?"), *held[1:]]))
            self.run_step("verify", status=1)
            path.write_bytes(q.jsonl(held))
            public = self.out / q.DEVELOPMENT
            public.write_bytes(public.read_bytes() + q.canonical(held[0]))
            self.assertIn(held[0]["id"], self.run_step("verify", status=1))

    def test_no_written_items(self):
        self.fill()
        (self.folder / "written.jsonl").write_bytes(b"")
        self.run_step("build")
        manifest = json.loads((self.out / q.MANIFEST).read_bytes())
        self.assertEqual(manifest["counts"]["several"], 0)
        with patch.object(verify, "leaks", return_value=[]):
            self.run_step("verify")
            manifest["counts"]["several"] = 1
            (self.out / q.MANIFEST).write_bytes(q.canonical(manifest))
            self.run_step("verify", status=1)

    def test_leaks(self):
        row = dict(id="item", question='Which "caf\u00e9"\n sells the blue lamps?', answer=None)
        path = self.root / "notes.txt"
        with patch.object(subprocess, "check_output", side_effect=[os.fsencode(self.root), b"notes.txt\0"] * 4):
            for form in (row["question"], row["question"].replace('"', '""'),
                         json.dumps(row["question"], ensure_ascii=False), json.dumps(row["question"])):
                path.write_text(form.upper().replace(" ", "\t  "), encoding="utf-8")
                self.assertEqual(verify.leaks([row]), ["item"])


    def test_recipe_conflicts(self):
        self.recipe(name="WRITER", status=1)
        self.recipe(digest="A" * 64, status=1)
        self.recipe(endpoint="https://user@example.invalid", status=1)
        self.recipe(endpoint="https://example.invalid/?option=1", status=1)
        self.assertFalse(any(self.folder.iterdir()))

    def test_random_corpus(self):
        rows = [(f"review-{i}", f"lamp {i}".ljust(200), 1) for i in range(1, 2201)]
        with patch.object(prepare, "reviews", return_value=rows):
            first = self.run_step("corpus", "--data", self.root)
            original = {p.name: p.read_bytes() for p in self.folder.iterdir()}
            self.folder = self.root / "second"
            self.folder.mkdir()
            second = self.run_step("corpus", "--data", self.root)
        self.assertEqual(first, second)
        for name, data in original.items():
            other = (self.folder / name).read_bytes()
            self.assertNotEqual(data, other)
            self.assertEqual(sorted(data.splitlines()), sorted(other.splitlines()))
            self.assertNotIn(q.sha(data), first)
            self.assertNotIn(q.sha(other), second)

    def test_order_independent(self):
        self.fill()
        (self.folder / build.SPLIT_FILE).write_bytes(b"x" * 32)
        self.run_step("build")
        paths = [self.out / q.MANIFEST, self.out / q.DEVELOPMENT, self.folder / q.HELD]
        before = [p.read_bytes() for p in paths]
        for path in paths:
            path.unlink()
        for name in ("corpus", "left-out"):
            path = self.folder / f"{name}.jsonl"
            path.write_bytes(b"".join(reversed(path.read_bytes().splitlines(keepends=True))))
        for kind in q.RECIPES:
            self.write_manifest(kind)
        self.run_step("build")
        self.assertEqual([p.read_bytes() for p in paths], before)

    def test_manifest(self):
        self.fill()
        for kind, source in q.RECIPES.items():
            dataset = self.folder / f"{kind}-judged"
            paths = [self.folder / f"{kind}.json", dataset / "data.jsonl"]
            if kind != "invented":
                paths.append(self.folder / f"{source[0]}.jsonl")
            for path in paths:
                original = path.read_bytes()
                path.write_bytes(original.replace(b"\n", b"\r\n"))
                self.assertIn(f"{kind} manifest", self.run_step("build", status=1))
                path.write_bytes(original)
            manifest = dataset / "manifest.json"
            original = manifest.read_bytes()
            manifest.unlink()
            self.assertIn(f"{kind} manifest", self.run_step("build", status=1))
            manifest.write_bytes(original)
        self.assertFalse(self.out.exists())

    def test_item_id(self):
        self.fill()
        path = self.folder / "answered-judged/data.jsonl"
        rows = [r for _, r in q.records(path)]
        base = rows[0]
        ids = set()
        for change in ({}, {"answer": "Blue"}, {"quote": "shade"}, {"question": "Which colour?"},
                       {"document_ids": ["review-2"], "document_id": "review-2"}):
            path.write_bytes(q.jsonl([dict(base, **change), *rows[1:]]))
            self.write_manifest("answered")
            with redirect_stdout(io.StringIO()):
                items = sheets.candidates(self.folder)[1]
            ids.add(next(i for i, item in items.items() if item["row"] == dict(base, **change)))
            if change:
                self.assertIn("check.csv", self.run_step("build", status=1))
        self.assertEqual(len(ids), 5)
        self.assertIn("answered-" + q.sha(q.canonical(["answered", base["question"], base["document_ids"],
                                                        base["answer"], base["quote"]]))[:12], ids)

    def test_invalid_record(self):
        self.fill()
        path = self.folder / "answered-judged/data.jsonl"
        rows = [r for _, r in q.records(path)]
        for change in (dict(quote="green"), dict(answerable=False)):
            path.write_bytes(q.jsonl([dict(rows[0], **change), *rows[1:]]))
            self.write_manifest("answered")
            self.assertIn("answered line 1", self.run_step("build", status=1))

    def test_review_overlap(self):
        self.fill()
        path = self.folder / "left-out.jsonl"
        original = path.read_bytes()
        for change in (dict(id="review-1"), dict(text="\U0001f4a1 Lamp 1\nThe shade is blue.")):
            rows = [json.loads(line) for line in original.splitlines()]
            rows[0].update(change)
            path.write_bytes(q.jsonl(rows))
            self.write_manifest("left-out")
            self.assertIn("overlapping reviews", self.run_step("build", status=1))

    def test_written_duplicate(self):
        self.fill()
        path = self.folder / "written.jsonl"
        rows = [r for _, r in q.records(path)]
        for question in (rows[0]["question"], "WHAT  is the colour of answered lamp 0?"):
            path.write_bytes(q.jsonl([rows[0], dict(rows[1], question=question)]))
            self.assertIn("written.jsonl line 2", self.run_step("build", status=1))

    def test_neighbours(self):
        self.fixture()
        self.decide()
        check = {r[2]: r for r in self.read_sheet(sheets.CHECK)[1:]}
        blind = self.read_sheet(sheets.BLIND)[1:]
        for row in check.values():
            if row[1] == "invented":
                sources = {part.splitlines()[0] for part in row[3].split("\n\n")}
                self.assertEqual(len(sources), 4)
                self.assertFalse(sources & {cell.splitlines()[0] for cell in row[6:11]})
        corpus = sheets.reviews(self.folder / "corpus.jsonl")
        invented = [r for r in blind if check[r[1]][1] == "invented"]
        self.assertTrue(invented)
        for row in invented:
            expected = sheets.closest(row[1], [], sheets.index(corpus))
            self.assertCountEqual([c.splitlines()[0] for c in row[2:8]], expected)

    def test_blind_order(self):
        self.fixture()
        self.decide()
        check = {r[2]: r for r in self.read_sheet(sheets.CHECK)[1:]}
        blind = self.read_sheet(sheets.BLIND)[1:]

        def rank(*parts):
            return hashlib.sha256(":".join(("feedback-questions-403", *parts)).encode()).hexdigest()

        expected = {}
        for answered, count in ((True, 20), (False, 10)):
            pool = [r for r in check.values() if (r[1] == "answered") == answered]
            for row in sorted(pool, key=lambda r: rank("sample", r[0]))[:count]:
                expected["blind-" + rank("blind", row[0])[:12]] = row[2]
        order = sorted(expected, key=lambda alias: rank("order", alias))
        self.assertEqual([(r[0], r[1]) for r in blind], [(i, expected[i]) for i in order])
        kinds = [check[r[1]][1] for r in blind]
        self.assertGreater(sum(a != b for a, b in zip(kinds, kinds[1:])), 2)
        positions = set()
        for row in blind:
            source = check[row[1]]
            ids = [cell.splitlines()[0] for cell in row[2:8]]
            self.assertEqual(ids, sorted(ids, key=lambda i: rank("review", source[0], i)))
            if source[1] == "answered":
                positions.add(ids.index(source[3].splitlines()[0]))
        self.assertTrue(positions & {1, 2, 3, 4})
        self.assertGreater(len(positions), 1)


    def test_blind_formulas(self):
        self.fixture()
        path = self.folder / "answered-judged/data.jsonl"
        rows = [r for _, r in q.records(path)]
        for row in rows:
            row["question"] = '="Caf\u00e9"\n' + row["question"]
        path.write_bytes(q.jsonl(rows))
        self.write_manifest("answered")
        (self.folder / sheets.CHECK).unlink()
        self.run_step("sheet")
        self.decide()
        cells = [r[1] for r in self.read_sheet(sheets.BLIND)[1:] if "Caf" in r[1]]
        self.assertEqual(len(cells), 20)
        self.assertTrue(all(c.startswith("'=") for c in cells))

    def test_round_trip(self):
        check, blind = self.fill()
        for name, rows in ((sheets.CHECK, check), (sheets.BLIND, blind)):
            path = self.folder / name
            self.assertTrue(sheets.csv_bytes(name, rows[1:]).startswith(b"\xef\xbb\xbf"))
            with path.open("w", encoding="utf-8-sig", newline="") as stream:
                writer = csv.writer(stream, delimiter=";")
                writer.writerow(rows[0])
                writer.writerow([])
                writer.writerow([""] * len(rows[0]))
                for row in reversed(rows[1:]):
                    row[2] = 'Caf\u00e9, "lamps"\nblue; white'
                    writer.writerow(row[:-1] if row[-2] else row[:-2])
        self.assertIn("accepted with answer 104", self.run_step("build"))

    def test_decode(self):
        self.fill()
        for name in (sheets.CHECK, sheets.BLIND):
            path = self.folder / name
            original = path.read_bytes()
            path.write_bytes(original + b"\xff")
            self.assertIn(name, self.run_step("build", status=1))
            path.write_bytes(original)

    def test_also(self):
        check, _ = self.fill()
        for kind in q.RECIPES:
            row = next(r for r in check if r[1] == kind)
            row[-2] = "review-45" if kind == "answered" else row[6].splitlines()[0]
            self.assertNotIn("review-45", [c.splitlines()[0] for c in row[6:11]])
            self.save_sheet(sheets.CHECK, check)
            self.assertIn(row[0], self.run_step("build", status=1))
            row[-2] = ""

    def test_agreement(self):
        check, blind = self.fill()
        answered = [r for r in blind[1:] if r[-3] != "none"]
        for row in blind[1:]:
            if row[-3] == "none":
                row[-3:-1] = ["NoNe", "NONE"]
        for row in answered[:2]:
            other = next(c.splitlines()[0] for c in row[2:8] if c.splitlines()[0] != row[-2])
            row[-2] = other if row is answered[0] else row[-2] + ", " + other
        self.save_sheet(sheets.BLIND, blind)
        output = self.run_step("build")
        self.assertIn("blind answered 19 of 20 exact 18", output)
        self.assertEqual(sum(int(line.split()[2]) for line in output.splitlines()
                             if line.startswith(("blind invented", "blind left-out"))), 10)

    def test_blind_refusals(self):
        _, blind = self.fill()
        row = next(r for r in blind if r[-3] == "blue")
        source = row[-2]
        for answer, ids in (("none", source), ("blue", ""), ("blue", "none")):
            row[-3:-1] = [answer, ids]
            self.save_sheet(sheets.BLIND, blind)
            self.assertIn(row[0], self.run_step("build", status=1))

    def test_left_out(self):
        self.fill()
        check = [row for _, row in q.records(self.folder / "left-out-judged/data.jsonl")]
        self.run_step("build")
        items = {r["id"]: r for p in (self.folder / q.HELD, self.out / q.DEVELOPMENT)
                 for _, r in q.records(p)}
        for row in check[:-1]:
            identifier = q.item_id("left-out", row["question"], row["document_ids"], row["answer"], row["quote"])
            self.assertEqual(items[identifier]["left_out"], row["document_id"])

    def test_split_verify(self):
        self.fill()
        self.run_step("build")
        public = self.out / q.DEVELOPMENT
        private = self.folder / q.HELD
        dev = [r for _, r in q.records(public)]
        held = [r for _, r in q.records(private)]
        dev[0], held[0] = held[0], dev[0]
        public.write_bytes(q.jsonl(dev))
        private.write_bytes(q.jsonl(held))
        key = build.read_key(self.folder)
        (self.out / q.MANIFEST).write_bytes(q.canonical(build.manifest(self.folder, held, key)))
        with patch.object(verify, "leaks", return_value=[]):
            self.assertIn("invalid split", self.run_step("verify", status=1))

    def test_public_minimum(self):
        self.fill()
        self.run_step("build")
        original = (self.out / q.DEVELOPMENT).read_bytes()
        for kind, count in (("answered", 3), ("invented", 1)):
            dev = [json.loads(line) for line in original.splitlines()]
            held = [r for _, r in q.records(self.folder / q.HELD)]
            for rows in (dev, held):
                for _ in range(count):
                    rows.remove(next(r for r in rows if r["kind"] == kind))
            (self.out / q.DEVELOPMENT).write_bytes(q.jsonl(dev))
            manifest = build.manifest(self.folder, held, build.read_key(self.folder))
            (self.out / q.MANIFEST).write_bytes(q.canonical(manifest))
            self.assertIn("too few questions", self.run_step("verify", private=False, status=1))

    def test_overlapping_items(self):
        self.fill()
        path = self.folder / "written.jsonl"
        rows = [r for _, r in q.records(path)]
        rows[0]["answer"] = "Prefix the SHADE  is\nblue for answered lamp 0."
        rows[2]["answer"] = rows[1]["answer"]
        path.write_bytes(q.jsonl(rows))
        output = self.run_step("build", status=1)
        self.assertRegex(output, r"overlap answered-[0-9a-f]{12} and written.jsonl line 1\n"
                                 r"overlap written.jsonl line 2 and written.jsonl line 3\n$")
        self.assertNotIn("shade", output.casefold())
        self.assertFalse(self.out.exists())
        self.assertFalse((self.folder / q.HELD).exists())
        self.assertFalse((self.folder / build.SPLIT_FILE).exists())

    def test_overlap_forms(self):
        short, long = "The shade is a blue.", "The    shade is blue."
        self.assertEqual((len(short), len(long)), (20, 21))
        for first, second, found in (
                (dict(question=long, answer=None), dict(question="Why?", answer="Yes, THE shade is blue."), True),
                (dict(question="Why?", answer="Yes, the shade is blue."), dict(question="How?", answer=long), True),
                (dict(question=long, answer=None), dict(question="The shade is blue. Why?", answer=None), True),
                (dict(question=short, answer=None), dict(question="Why?", answer="Yes. " + short), False)):
            rows = [dict(first, id="a"), dict(second, id="b")]
            self.assertEqual(list(build.overlaps(rows)), [("a", "b")] if found else [])

    def test_one_item_per_review(self):
        self.fixture()
        (self.folder / sheets.CHECK).unlink()
        for kind in ("answered", "left-out"):
            path = self.folder / f"{kind}-judged/data.jsonl"
            rows = [r for _, r in q.records(path)]
            for field in ("document_id", "document_ids"):
                rows[4][field] = rows[2][field]
            path.write_bytes(q.jsonl(rows))
            self.write_manifest(kind)
        self.assertIn("same review 2", self.run_step("sheet"))
        questions = {r[2] for r in self.read_sheet(sheets.CHECK)[1:]}
        for kind in ("answered", "left-out"):
            self.assertIn(f"What is the colour of {kind} lamp 2?", questions)
            self.assertNotIn(f"What is the colour of {kind} lamp 4?", questions)

    def test_publish_fallback(self):
        path = self.folder / "result"
        for code in (errno.EINVAL, errno.ENOSYS, errno.EOPNOTSUPP):
            with patch.object(q, "rename_noreplace", side_effect=OSError(code, "unsupported")), \
                    patch.object(Path, "hardlink_to", autospec=True, side_effect=Path.hardlink_to) as link:
                q.publish({path: b"first"})
                link.assert_called_once()
            self.assertEqual(path.read_bytes(), b"first")
            self.assertEqual(list(self.folder.iterdir()), [path])
            path.unlink()

    def test_exclusive_fallback(self):
        path = self.folder / "result"
        with patch.object(q, "rename_noreplace", side_effect=OSError(errno.EINVAL, "unsupported")), \
                patch.object(Path, "hardlink_to", side_effect=OSError(errno.EPERM, "unsupported")):
            q.publish({path: b"first"})
            self.assertEqual(path.read_bytes(), b"first")
            if os.name == "posix":
                self.assertEqual(path.stat().st_mode & 0o777, 0o600)
            path.unlink()
            with patch.object(q, "available", side_effect=lambda paths: path.write_bytes(b"other")):
                with self.assertRaises(FileExistsError):
                    q.publish({path: b"second"})
            self.assertEqual(path.read_bytes(), b"other")
            self.assertEqual(list(self.folder.iterdir()), [path])

    def test_failed_write(self):
        path = self.folder / "result"
        def partial(target, mode, **kwargs):
            stream = open(target, mode, **kwargs)
            write = stream.write

            def fail(data):
                write(data[:1])
                raise OSError("failed")

            stream.write = fail
            return stream

        with patch.object(q, "rename_noreplace", side_effect=OSError(errno.EINVAL, "unsupported")), \
                patch.object(Path, "hardlink_to", side_effect=OSError(errno.EPERM, "unsupported")), \
                patch.object(q, "open", partial, create=True):
            with self.assertRaises(OSError):
                q.publish({path: b"first"})
        self.assertFalse(any(self.folder.iterdir()))

    def test_publish_failure(self):
        self.fill()
        original = q.install

        def fail(staged, path, data):
            if path.name == q.MANIFEST:
                path.write_bytes(b"other")
                raise FileExistsError
            original(staged, path, data)

        before = set(self.folder.iterdir())
        with patch.object(q, "install", fail):
            self.run_step("build", status=1)
        key = self.folder / build.SPLIT_FILE
        self.assertEqual(set(self.folder.iterdir()), before | {key})
        self.assertEqual(len(key.read_bytes()), 32)
        self.assertEqual(list(self.out.iterdir()), [self.out / q.MANIFEST])
        self.assertEqual((self.out / q.MANIFEST).read_bytes(), b"other")


if __name__ == "__main__":
    unittest.main()
