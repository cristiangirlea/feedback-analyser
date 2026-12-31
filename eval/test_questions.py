import csv
import hashlib
import hmac
import io
import json
import os
import shutil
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

    def recipe(self, family="reader", status=0):
        self.run_step("recipes", "--endpoint", "https://example.invalid/a",
                      "--generator", "writer", "a" * 64, "writer",
                      "--judge-endpoint", "https://example.invalid/b",
                      "--judge", "reader", "b" * 64, family, status=status)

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
            self.assertEqual(rows, [dict(id=f"review-{n}", text="\n" + bodies[n - 1]) for n in numbers])
            self.assertIn(f"{name} {len(numbers)} {hashlib.sha256(file.read_bytes()).hexdigest()}", report)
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
        for kind, source, count in (("answered", "corpus", 220), ("left-out", "left-out", 60),
                                    ("invented", "corpus", 60)):
            row = json.loads((self.folder / f"{kind}.json").read_bytes())
            self.assertEqual((row["kind"], row["corpus"], row["count"]), ("qa", source + ".jsonl", count))
            self.assertEqual(row.get("unanswerable"), {"share": 1, "documents": 4} if kind == "invented" else None)
            self.assertEqual(row["judge"]["model"]["file_sha256"], "b" * 64)
            self.assertEqual(row["model"]["family"], "writer")
            self.assertEqual([c["name"] for c in row["categories"]], ["type", "persona", "phrasing"])
            for prompt in ("prompt", "unanswerable_prompt"):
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
        self.assertEqual(sheets.closest("LAMP glass", "a", search), ["d", "b", "c"])

    def test_formulas(self):
        values = [char + "test" for char in "=+-@\t\r"] + ["normal"]
        data = sheets.csv_bytes(sheets.CHECK, [values])
        self.assertEqual(list(csv.reader(io.StringIO(data.decode(), newline="")))[1],
                         ["'" + value for value in values[:-1]] + ["normal"])

    def fixture(self, sizes=(101, 15, 16), status=0):
        self.recipe()
        for name, start in (("corpus", 1), ("left-out", 101)):
            texts = [dict(id=f"review-{n}", text=f"💡 Lamp {n}\nThe shade is blue.")
                     for n in range(start, start + 45)]
            (self.folder / f"{name}.jsonl").write_bytes(q.jsonl(texts))
        for kind, size in zip(q.RECIPES, sizes):
            folder = self.folder / f"{kind}-judged"
            folder.mkdir()
            rows = []
            for n in range(size):
                ids = [f"review-{n % 40 + 1 + (100 if kind == 'left-out' else 0)}"]
                row = dict(index=n, document_ids=ids, question=f"What is the colour of {kind} lamp {n}?")
                if kind == "invented":
                    ids.extend(["review-41", "review-42", "review-43"])
                    row.update(document_id=None, answerable=False)
                else:
                    row.update(answerable=True, document_id=ids[0], answer="The shade is blue.",
                               quote="shade is blue")
                rows.append(row)
            if kind == "left-out":
                rows.append(dict(rows[0], question="WHAT  is the colour of answered lamp 0?"))
            (folder / "data.jsonl").write_bytes(q.jsonl(rows))
            (folder / "rejects.jsonl").write_bytes(q.jsonl([
                dict(filter="judge", raw="refused text"), dict(filter="schema", raw="failed text")]))
        (self.folder / "written.jsonl").write_bytes(q.jsonl([
            dict(kind="several", question=f"How do the two lamps compare in pair {n}?",
                 relevant=["review-1", "review-2"], answer=f"Both lamp shades are blue in pair {n}.") for n in range(3)]))
        return self.run_step("sheet", status=status)

    def read_sheet(self, name):
        with (self.folder / name).open(encoding="utf-8", newline="") as stream:
            return list(csv.reader(stream))

    def save_sheet(self, name, rows):
        with (self.folder / name).open("w", encoding="utf-8", newline="") as stream:
            csv.writer(stream).writerows(rows)

    def fill(self, sizes=(101, 15, 16)):
        self.fixture(sizes)
        check = self.read_sheet(sheets.CHECK)
        sources = {}
        for row in check[1:]:
            sources[row[2]] = row[3].splitlines()[0] if row[1] == "answered" else "none"
            row[-3] = "accept"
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
        self.assertIn("judge rejects 3 duplicates 1", report)
        check = self.read_sheet(sheets.CHECK)
        self.assertEqual(len(check), 133)
        self.assertEqual(check[0][-3:], ["decision", "also", "note"])
        self.assertTrue(all(row[-3:] == ["", "", ""] for row in check[1:]))
        self.assertNotIn("refused text", str(check))
        self.assertNotEqual([r[1] for r in check[1:]], sorted(r[1] for r in check[1:]))
        first = next(row for row in check if row[2] == "What is the colour of answered lamp 0?")
        self.assertEqual(first[0], q.item_id("answered", first[2], ["review-1"]))
        self.assertNotIn("review-1", [cell.splitlines()[0] for cell in first[6:11]])
        for name in (sheets.CHECK, sheets.BLIND):
            path = self.folder / name
            original = path.read_bytes()
            self.run_step("sheet", status=1)
            self.assertEqual(path.read_bytes(), original)
            path.unlink()

    def test_blind(self):
        self.fixture()
        check = {row[2]: row for row in self.read_sheet(sheets.CHECK)[1:]}
        blind = self.read_sheet(sheets.BLIND)
        self.assertEqual(len(blind), 31)
        self.assertEqual(blind[0][-3:], ["answer", "reviews", "note"])
        positions = set()
        for row in blind[1:]:
            self.assertEqual(len(row), len(blind[0]))
            self.assertRegex(row[0], "^[0-9a-f]{12}$")
            self.assertEqual(row[-3:], ["", "", ""])
            ids = [cell.splitlines()[0] for cell in row[2:8]]
            self.assertEqual(len(set(ids)), 6)
            self.assertTrue(all(int(i.split("-")[1]) <= 45 for i in ids))
            source = check[row[1]]
            self.assertTrue(set(source[6:11]) <= set(row[2:8]))
            if source[1] == "answered":
                positions.add(ids.index(source[3].splitlines()[0]))
        self.assertGreater(len(positions), 1)
        self.assertEqual(sum(check[r[1]][1] == "answered" for r in blind[1:]), 20)

    def test_sheet_refusals(self):
        check, blind = self.fill()
        for name, rows in ((sheets.CHECK, check), (sheets.BLIND, blind)):
            identifier = rows[1][0]
            unknown = ("answered-" if name == sheets.CHECK else "") + "f" * 12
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
        check, blind = self.fill()
        row = next(r for r in check if r[1] == "answered")
        row[-3] = "reject"
        self.save_sheet(sheets.CHECK, check)
        report = self.run_step("build")
        self.assertIn("accepted with answer 103 without answer 31", report)
        for path in (self.out / q.DEVELOPMENT, self.folder / q.HELD):
            self.assertNotIn(row[0].encode(), path.read_bytes())

    def test_sample_size(self):
        for sizes in ((19, 10, 10), (20, 4, 5)):
            self.folder = self.root / str(sizes)
            self.folder.mkdir()
            self.fixture(sizes, status=1)
            self.assertFalse((self.folder / sheets.CHECK).exists())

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
        for ids in (["review-1"], ["review-1", "review-1"], ["review-1", "review-101"]):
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
        with redirect_stdout(io.StringIO()):
            sampled = set(sheets.blind_sample(sheets.candidates(self.folder)[1]).values())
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
        self.assertEqual(manifest["corpus"], q.sha((self.folder / "corpus.jsonl").read_bytes()))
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

    def test_leaks(self):
        self.fill()
        self.run_step("build")
        held = [r for _, r in q.records(self.folder / q.HELD)]
        repo = self.root / "checkout"
        repo.mkdir()
        if shutil.which("git"):
            subprocess.run(["git", "init", "-q"], cwd=repo, check=True)
        else:
            # The offline image has no Git executable.
            git = patch.object(subprocess, "check_output", side_effect=[os.fsencode(repo), b"notes.txt" + bytes(1)] * 3)
            git.start()
            self.addCleanup(git.stop)
        tracked = repo / "notes.txt"
        tracked.write_text("clean", encoding="utf-8")
        if shutil.which("git"):
            subprocess.run(["git", "add", "notes.txt"], cwd=repo, check=True)
        (repo / "untracked").write_text(held[0]["question"], encoding="utf-8")
        original = Path.cwd()
        try:
            os.chdir(repo)
            self.run_step("verify")
            for row, field in ((held[0], "question"), (held[-1], "answer")):
                tracked.write_text(row[field].upper().replace(" ", "\n\t "), encoding="utf-8")
                self.assertEqual(self.run_step("verify", status=1), row["id"] + "\n")
        finally:
            os.chdir(original)


if __name__ == "__main__":
    unittest.main()
