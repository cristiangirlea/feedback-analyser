import hashlib
import tempfile
import unittest
import zipfile
from collections import Counter
from pathlib import Path
from types import SimpleNamespace

import experiments as exp


class Experiments(unittest.TestCase):
    def test_templates(self):
        rows = list(exp.templates())
        self.assertEqual(rows, list(exp.templates()))
        spec = exp.read(exp.ROOT / "masking/templates.json")
        counts = Counter()
        for row in rows:
            for start, end, label in row["spans"]:
                counts[label] += 1
                self.assertIn(row["text"][start:end], spec["values"][label])
                if row["text"].startswith("🙂"):
                    self.assertEqual(start, 15)
        self.assertEqual(counts, {label: 60 for label in spec["values"]})

    def test_split(self):
        rows = [(str(i), f"review {i}", exp.LABELS[i % 2]) for i in range(500)]
        selected, _ = exp.select(rows, 20, per_label=100)
        hashes = {key: hashlib.sha256(f"feedback-sentiment-401:{key}".encode()).digest()
                  for key, _, _ in rows}
        expected = []
        for label in exp.LABELS:
            ids = [key for key, _, gold in rows if gold == label and hashes[key][0] < 128]
            expected.extend(sorted(ids, key=hashes.get)[:100])
        self.assertEqual([r["id"] for r in selected], expected)
        outside = [row for row in rows if hashes[row[0]][0] >= 128]
        with self.assertRaisesRegex(ValueError, "too few"):
            exp.select(outside, 20, per_label=1)
        held, _ = exp.select(rows, 20, part="held-out", per_label=100)
        self.assertTrue(all(hashes[r["id"]][0] >= 128 for r in held))

    def test_exclusions(self):
        ids = [str(i) for i in range(100) if exp.digest(str(i))[0] < 128]
        rows = list(zip(ids, ["yes", "yes", "too long", "no"], ["positive"] * 3 + ["negative"]))
        selected, counts = exp.select(rows, 3, per_label=1)
        self.assertEqual(counts, dict(duplicates=1, too_long=1, blank=0))
        self.assertEqual([r["id"] for r in selected], [ids[3], ids[0]])

    def test_sentence_lines(self):
        with tempfile.TemporaryDirectory() as temp:
            path = Path(temp) / "uci-sentiment-sentences/sentiment_labelled_sentences.zip"
            path.parent.mkdir()
            with zipfile.ZipFile(path, "w") as archive:
                for source in ("amazon_cells", "imdb", "yelp"):
                    archive.writestr(f"sentiment labelled sentences/{source}_labelled.txt",
                                     "first\u2028second\t0\r\ngood\t1\r\n")
            rows = list(exp.sentences(Path(temp)))
            self.assertEqual(len(rows), 6)
            self.assertEqual(rows[0], ("amazon_cells-1", "first\u2028second", "negative"))
            self.assertEqual(rows[-1], ("yelp-2", "good", "positive"))

    def test_coverage(self):
        row = dict(text="🙂 A-42 word", spans=[(2, 6, "NAME")])
        for masks, expected in [
            ([(2, 5)], ["MISSED", "WORD"]),
            ([(2, 4), (4, 6)], ["NAME", "WORD"]),
            ([(0, 9)], ["NAME", "REPLACED"]),
            ([(7, 9)], ["MISSED", "REPLACED"]),
            ([(2, 3), (4, 6)], ["NAME", "WORD"]),
        ]:
            spans = [dict(start=start, end=end, label="OTHER") for start, end in masks]
            self.assertEqual([unit[1] for unit in exp.units(row, spans)], expected)

    def test_labels_and_repeats(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            work = root / "sentences"
            work.mkdir()
            rows = [dict(id="a", label="positive"), dict(id="b", label="negative")]
            exp.jsonl(work / "items.jsonl", rows)
            exp.write(work / "notes.json", {})
            for number in (1, 2, 3):
                path = work / f"classify-{number}.jsonl"
                exp.jsonl(path, rows if number != 2 else [dict(id="a", label="neutral"), rows[1]])
                exp.write(Path(str(path) + ".json"), dict(items=2, settings=dict(text_chars=10)))
                (work / f"classify-{number}.date").write_text("2026-01-01")
            labels = root / "labels"
            args = SimpleNamespace(work=root, results=root / "results", experiment="sentiment",
                                   group="sentences", commit="test", app="test", bridge="test",
                                   tool="test", part="development", limit=10, language=labels,
                                   fixture=False)
            exp.jsonl(labels, [dict(id="a", label="neutral"), rows[1]])
            self.assertEqual(exp.score(args), 0)
            output = args.results / args.group
            systems = exp.read(output / "results.json")["systems"]
            self.assertEqual(systems[1]["counts"]["correct"], 1)
            self.assertFalse(exp.read(output / "record.json")["runs"]["classify"]["identical"])
            args.results = root / "other"
            exp.jsonl(labels, [dict(id="a", label="unexpected"), rows[1]])
            with self.assertRaisesRegex(ValueError, "invalid language label"):
                exp.score(args)
            self.assertFalse((args.results / args.group).exists())
            exp.jsonl(labels, rows)
            self.assertEqual(exp.score(args), 0)
            with self.assertRaisesRegex(ValueError, "results already exist"):
                exp.score(args)

    def test_publication(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            source, target = root / "staging", root / "final"
            source.mkdir()
            (source / "record.json").write_text("{}")
            target.mkdir()
            with self.assertRaises(FileExistsError):
                exp.publish(source, target)
            self.assertEqual(list(target.iterdir()), [])
            target.rmdir()
            exp.publish(source, target)
            self.assertTrue((target / "record.json").is_file())

    def test_people(self):
        row = dict(text="Ada in Rome", spans=[(0, 3, "NAME")])
        self.assertEqual(list(exp.units(row, [])), [
            ("NAME", "MISSED", "Ada"), ("WORD", "WORD", None), ("WORD", "WORD", None)
        ])


if __name__ == "__main__":
    unittest.main()
