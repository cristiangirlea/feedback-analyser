import errno
import hashlib
import io
import subprocess
import sys
import tempfile
import unittest
import zipfile
from collections import Counter
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import patch

import experiments as exp
from language import provenance


class Experiments(unittest.TestCase):
    def test_error_location(self):
        def fail(args):
            raise RuntimeError("private message")

        with (patch.object(exp, "prepare", fail), patch.object(sys, "stderr", io.StringIO()) as log,
              patch.object(sys, "argv", ["experiments.py", "prepare", "themes"])):
            self.assertEqual(exp.main(), 2)
        self.assertEqual(log.getvalue().strip(), f"RuntimeError at test_experiments.py:{fail.__code__.co_firstlineno + 1}")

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

    def test_distinct_templates(self):
        spec = exp.read(exp.ROOT / "masking/templates.json")
        rows = list(exp.templates())
        for label, values in spec["values"].items():
            self.assertGreaterEqual(len(set(values)), 10)
            texts = [row["text"] for row in rows if row["spans"] and row["spans"][0][2] == label]
            self.assertEqual(len(set(texts)), 60)
        self.assertGreaterEqual(len({row["text"] for row in rows if not row["spans"]}), 40)

    def test_check_digits(self):
        values = exp.read(exp.ROOT / "masking/templates.json")["values"]
        for card in values["CARD"]:
            digits = map(int, reversed(card.replace(" ", "").replace("-", "")))
            total = sum(digit if i % 2 == 0 else sum(map(int, str(2 * digit)))
                        for i, digit in enumerate(digits))
            self.assertEqual(total % 10, 0)
        for iban in values["IBAN"]:
            compact = iban.replace(" ", "")
            number = "".join(str(int(char, 36)) if char.isalpha() else char
                             for char in compact[4:] + compact[:4])
            self.assertEqual(int(number) % 97, 1)

    def test_short_templates(self):
        spec = exp.read(exp.ROOT / "masking/templates.json")
        spec["templates"].pop()
        with patch.object(exp, "read", return_value=spec):
            with self.assertRaisesRegex(ValueError, "distinct"):
                list(exp.templates())

    def test_shared_text(self):
        keys = sorted(map(str, range(100)), key=exp.digest)
        a, b, unused = keys[:3]
        shared, c, d = [key for key in keys if exp.digest(key)[0] >= 128][:3]
        rows = [(shared, "same", "positive"), (a, "one", "negative"), (b, "two", "positive"),
                (unused, "same", "negative"), (c, "three", "positive"), (d, "four", "negative")]
        selected, counts = exp.select(iter(rows), 20, part="held-out", per_label=1)
        self.assertEqual([row["id"] for row in selected], [d, c])
        self.assertEqual(counts["in_development"], 1)
        self.assertEqual(counts["duplicates"], 0)
        development, _ = exp.select(iter(rows), 20, per_label=1)
        self.assertEqual([row["id"] for row in development], [a, b])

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
            exp.jsonl(work / "input.jsonl", [dict(id=row["id"], text="made up") for row in rows])
            exp.write(work / "notes.json", {})
            for number in (1, 2, 3):
                path = work / f"classify-{number}.jsonl"
                exp.jsonl(path, rows if number != 2 else [dict(id="a", label="neutral"), rows[1]])
                exp.write(Path(str(path) + ".json"), dict(items=2, settings=dict(text_chars=10)))
                (work / f"classify-{number}.date").write_text("2026-01-01")
            labels = root / "labels"
            args = SimpleNamespace(work=root, results=root / "results", experiment="sentiment",
                                   group="sentences", commit="test", modified=False, app="test", bridge="test",
                                   tool="test", part="development", limit=10, language=labels,
                                   language_record=root / "record", fixture=False)

            def supply(label, model="demo"):
                exp.jsonl(labels, [dict(id="a", label=label), rows[1]])
                exp.write(args.language_record, dict(
                    provenance("sentiment", model, "b" * 64, work / "input.jsonl", 1), requests=2, tokens_in=1,
                    tokens_out=1, unusable=0, seconds=0.5,
                    answers_sha256=hashlib.sha256(labels.read_bytes()).hexdigest()))

            supply("neutral")
            with (patch.object(sys, "argv", ["experiments.py", "score", "sentiment", "--group", "sentences",
                                            "--work", str(root), "--results", str(args.results), "--limit", "11"]),
                  patch.object(sys, "stderr", io.StringIO()) as log):
                self.assertEqual(exp.main(), 2)
                self.assertEqual(log.getvalue().strip(), "sentiment limit differs")
            self.assertEqual(exp.score(args), 0)
            output = args.results / args.group
            systems = exp.read(output / "results.json")["systems"]
            self.assertEqual(systems[1]["counts"]["correct"], 1)
            self.assertEqual(exp.read(output / "record.json")["language"]["model"], "demo")
            pairs = exp.read(output / "results.json")["comparisons"]
            self.assertEqual([(pair["system"], pair["baseline"]) for pair in pairs], [("classify", "language-model")])
            self.assertFalse(exp.read(output / "record.json")["runs"]["classify"]["identical"])
            args.results = root / "other"
            exp.jsonl(labels, [dict(id="a", label="positive"), rows[1]])
            with self.assertRaises(ValueError):
                exp.score(args)
            supply("unexpected")
            with self.assertRaisesRegex(ValueError, "invalid language label"):
                exp.score(args)
            self.assertFalse((args.results / args.group).exists())
            supply("none")
            self.assertEqual(exp.score(args), 0)
            self.assertEqual(exp.read(args.results / args.group / "results.json")["systems"][1]["counts"]["outside_label_set"], 1)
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

    def test_mounted_publication(self):
        with (tempfile.TemporaryDirectory() as temp, patch.object(exp.ctypes, "CDLL") as library,
              patch.object(sys, "platform", "linux")):
            source, target = Path(temp) / "staging", Path(temp) / "final"
            source.mkdir()
            (source / "record.json").write_text("{}")
            (source / "page.md").write_text("page")
            library.return_value.renameat2.return_value = -1
            with patch.object(exp.ctypes, "get_errno", return_value=errno.EINVAL):
                target.mkdir()
                (target / "original").write_text("keep")
                with self.assertRaises(FileExistsError):
                    exp.publish(source, target)
                self.assertEqual([path.name for path in target.iterdir()], ["original"])
                self.assertEqual((target / "original").read_text(), "keep")
                (target / "original").unlink()
                target.rmdir()
                with patch.object(exp, "move_file", wraps=exp.move_file) as move:
                    exp.publish(source, target)
                self.assertEqual(move.call_args.args[1], target / "record.json")
                self.assertEqual((target / "page.md").read_text(), "page")

    def test_failed_publication(self):
        with (tempfile.TemporaryDirectory() as temp, patch.object(exp.ctypes, "CDLL") as library,
              patch.object(sys, "platform", "linux")):
            source, target = Path(temp) / "staging", Path(temp) / "final"
            source.mkdir()
            (source / "record.json").write_text("{}")
            (source / "page.md").write_text("page")
            library.return_value.renameat2.return_value = -1
            with patch.object(exp.ctypes, "get_errno", return_value=errno.ENOSYS):
                move_file = exp.move_file

                def fail_record(path, destination, fd):
                    if path.name == "record.json":
                        raise OSError("failed")
                    move_file(path, destination, fd)

                with patch.object(exp, "move_file", side_effect=fail_record) as move:
                    with self.assertRaisesRegex(OSError, "failed"):
                        exp.publish(source, target)
                self.assertEqual(move.call_count, 2)
                self.assertFalse(target.exists())

    def test_other_rename_errors(self):
        with (tempfile.TemporaryDirectory() as temp, patch.object(exp.ctypes, "CDLL") as library,
              patch.object(sys, "platform", "linux")):
            source, target = Path(temp) / "staging", Path(temp) / "final"
            source.mkdir()
            (source / "record.json").touch()
            library.return_value.renameat2.return_value = -1
            with patch.object(exp.ctypes, "get_errno", return_value=errno.EACCES):
                with self.assertRaises(PermissionError):
                    exp.publish(source, target)
                self.assertFalse(target.exists())
            with patch.object(exp.ctypes, "get_errno", return_value=errno.EOPNOTSUPP):
                exp.publish(source, target)
                self.assertTrue((target / "record.json").is_file())

    def test_competing_file(self):
        with (tempfile.TemporaryDirectory() as temp, patch.object(exp.ctypes, "CDLL") as library,
              patch.object(sys, "platform", "linux")):
            source, target = Path(temp) / "staging", Path(temp) / "final"
            source.mkdir()
            (source / "page.md").touch()
            (source / "record.json").touch()
            library.return_value.renameat2.return_value = -1

            move_file = exp.move_file

            def compete(path, destination, fd):
                if path.name == "record.json":
                    destination.write_text("foreign")
                move_file(path, destination, fd)

            with (patch.object(exp.ctypes, "get_errno", return_value=errno.EINVAL),
                  patch.object(exp, "move_file", side_effect=compete)):
                with self.assertRaises(FileExistsError):
                    exp.publish(source, target)
            self.assertEqual((target / "record.json").read_text(), "foreign")
            self.assertFalse((target / "page.md").exists())

    def test_replaced_file(self):
        with (tempfile.TemporaryDirectory() as temp, patch.object(exp.ctypes, "CDLL") as library,
              patch.object(sys, "platform", "linux")):
            source, target = Path(temp) / "staging", Path(temp) / "final"
            source.mkdir()
            (source / "page.md").touch()
            (source / "record.json").touch()
            library.return_value.renameat2.return_value = -1
            move_file = exp.move_file

            def replace_page(path, destination, fd):
                if path.name == "record.json":
                    (target / "page.md").replace(source / "old")
                    (target / "page.md").write_text("foreign")
                    raise OSError("failed")
                move_file(path, destination, fd)

            with (patch.object(exp.ctypes, "get_errno", return_value=errno.EINVAL),
                  patch.object(exp, "move_file", side_effect=replace_page)):
                with self.assertRaisesRegex(OSError, "failed"):
                    exp.publish(source, target)
            self.assertEqual((target / "page.md").read_text(), "foreign")
            self.assertFalse((target / "record.json").exists())

    def test_owner(self):
        with tempfile.TemporaryDirectory() as temp:
            mount = Path(temp)
            result = mount / "staging"
            result.mkdir()
            page = result / "page.md"
            page.touch()
            (result / "record.json").touch()
            target = mount / "final"
            with (patch.object(exp.os, "chown", create=True) as chown,
                  patch.object(exp.os, "fchown", create=True) as fchown,
                  patch.object(exp.ctypes, "CDLL") as library, patch.object(sys, "platform", "linux"),
                  patch.object(exp.ctypes, "get_errno", return_value=errno.EINVAL)):
                library.return_value.renameat2.return_value = -1
                exp.give_to_owner(result, mount)
                exp.publish(result, target)
            owner = mount.stat()
            chown.assert_any_call(page, owner.st_uid, owner.st_gid, follow_symlinks=False)
            if exp.os.name == "posix":
                self.assertEqual(fchown.call_args.args[1:], (owner.st_uid, owner.st_gid))
            else:
                chown.assert_any_call(target, owner.st_uid, owner.st_gid, follow_symlinks=False)

    def test_denied_ownership(self):
        with tempfile.TemporaryDirectory() as temp:
            path = Path(temp)
            owner = SimpleNamespace(st_uid=path.stat().st_uid + 1, st_gid=path.stat().st_gid)
            with patch.object(exp.os, "chown", create=True, side_effect=PermissionError(errno.EPERM, "denied")):
                with self.assertRaises(PermissionError):
                    exp.set_owner(path, owner)
                exp.set_owner(path, path.stat())

    def test_denied_publication(self):
        with (tempfile.TemporaryDirectory() as temp, patch.object(exp.ctypes, "CDLL") as library,
              patch.object(sys, "platform", "linux")):
            root = Path(temp)
            source, target = root / "staging", root / "final"
            source.mkdir()
            (source / "record.json").touch()
            (source / "page.md").touch()
            library.return_value.renameat2.return_value = -1
            owner = SimpleNamespace(st_uid=root.stat().st_uid + 1, st_gid=root.stat().st_gid)
            denied = PermissionError(errno.EPERM, "denied")
            stat = Path.stat

            def mount_owner(path, **options):
                return owner if path == root else stat(path, **options)

            with (patch.object(exp.ctypes, "get_errno", return_value=errno.EINVAL),
                  patch.object(exp.os, "chown", create=True, side_effect=denied),
                  patch.object(exp.os, "fchown", create=True, side_effect=denied),
                  patch.object(Path, "stat", mount_owner)):
                with self.assertRaises(PermissionError):
                    exp.publish(source, target)
            self.assertFalse(target.exists())

    def test_bad_input_message(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            data = root / "uci-sentiment-sentences"
            data.mkdir()
            (data / "sentiment_labelled_sentences.zip").write_text("private marker")
            result = subprocess.run([sys.executable, "-B", exp.__file__, "prepare", "sentiment",
                                     "--work", str(root / "work"), "--data", str(root)],
                                    capture_output=True, text=True)
            self.assertEqual(result.returncode, 2)
            self.assertRegex(result.stderr.strip(), r"^BadZipFile at experiments[.]py:[0-9]+ [(](zipfile|__init__)[.]py:[0-9]+[)]$")
            self.assertEqual(result.stdout, "")

    def test_messages(self):
        for error, expected in [(exp.ExperimentError("sentiment limit differs"), "sentiment limit differs"),
                                (ValueError("private marker"), r"ValueError at experiments[.]py:[0-9]+ [(]mock[.]py:[0-9]+[)]")]:
            with (patch.object(sys, "argv", ["experiments.py", "score", "sentiment"]),
                  patch.object(exp, "score", side_effect=error), patch.object(sys, "stderr", io.StringIO()) as log):
                self.assertEqual(exp.main(), 2)
                self.assertRegex(log.getvalue().strip(), "^" + expected + "$")

    def test_modified(self):
        for modified in (True, False):
            with tempfile.TemporaryDirectory() as temp:
                root = Path(temp)
                args = SimpleNamespace(work=root, results=root / "results", experiment="sentiment",
                                       group="robustness", commit="test", modified=modified, app="test",
                                       bridge="test", tool="test", part="development", limit=10,
                                       language=None, fixture=False)
                work = root / args.group
                work.mkdir()
                rows = [dict(id="a", label="positive", kind="test")]
                exp.jsonl(work / "items.jsonl", rows)
                exp.write(work / "notes.json", {})
                for number in (1, 2, 3):
                    path = work / f"classify-{number}.jsonl"
                    exp.jsonl(path, [dict(id="a", label="positive")])
                    exp.write(Path(str(path) + ".json"), dict(items=1, settings=dict(text_chars=10)))
                    (work / f"classify-{number}.date").write_text("2026-01-01")
                with patch.object(exp.subprocess, "run"):
                    self.assertEqual(exp.score(args), 0)
                record = exp.read(args.results / args.group / "record.json")
                self.assertIs(record["modified"], modified)

    def test_people(self):
        row = dict(text="Ada in Rome", spans=[(0, 3, "NAME")])
        self.assertEqual(list(exp.units(row, [])), [
            ("NAME", "MISSED", "Ada"), ("WORD", "WORD", None), ("WORD", "WORD", None)
        ])


if __name__ == "__main__":
    unittest.main()
