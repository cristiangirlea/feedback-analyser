import errno
import hashlib
import io
import math
import subprocess
import sys
import tempfile
import unittest
import zipfile
from collections import Counter
from contextlib import redirect_stderr, redirect_stdout
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import patch

import experiments as exp
import questions
import retrieval as r
from files import ExperimentError, jsonl, lines, read, write
from language import provenance
from questions import build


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


def answer(score, ranked=None):
    return dict(score=score, ranked=ranked if ranked is not None else ([] if score is None else ["hit"]))


def decide(positive, *negative):
    return r.threshold([answer(v) for v in (positive, *negative)],
                       [dict(relevant=["hit"])] + [dict(relevant=[]) for _ in negative])


class Decisions(unittest.TestCase):
    def test_tied_cut(self):
        self.assertEqual(decide(0.7, 0.6, 0.6, 0.8), dict(
            threshold=0.7, hits=1, answerable=1, hit_rate=1, returned=1, no_answer=3, returned_share=1 / 3))

    def test_refuse_all(self):
        chosen = decide(0.4, 0.8, 0.8, 0.8)
        self.assertEqual(chosen["threshold"], math.nextafter(0.8, math.inf))
        self.assertEqual((chosen["hits"], chosen["returned"]), (0, 0))

    def test_refuse_none(self):
        self.assertEqual(decide(-0.2, None, None, 0.8)["threshold"], -0.2)

    def test_equal_answers(self):
        self.assertEqual(r.ranked(answer(0.5), 0.5), ["hit"])
        self.assertEqual(r.ranked(answer(0.5), math.nextafter(0.5, 1)), [])
        self.assertEqual(r.ranked(answer(None, ["hit"]), 0), [])
        self.assertEqual(r.ranked(answer(None, ["hit"]), None), ["hit"])

    def test_bar_boundary(self):
        def row(name, hit, share):
            return dict(name=name, measures=[dict(name="hit_rate@10", value=hit), dict(name=r.SHARE, value=share)])
        systems = [row("equal", 0.72, 1 / 3), row("hit", 0.71, 0), row("share", 1, 0.34)]
        record = dict(runs={})
        page = r.summary({"questions": dict(systems=systems)}, False, record)
        self.assertEqual(record["bar"]["met"], {"equal": True, "hit": False, "share": False})
        self.assertNotIn("Default rule", page)

    def held_out(self, **changes):
        modes = {name: dict(q=0.01, c=0.02, share=0.25, hit=0.8, claims=0.7) | changes.get(name.replace("-", "_"), {})
                 for name in ("fused", "fused-rerank")}

        def result(bound, hit):
            systems = {name: dict(share=0.25, hit=0.7, claims=0.7) for name in r.SYSTEMS} | modes
            return dict(
                comparisons=[dict(system=name, baseline="vector", measures=[
                    dict(name="hit_rate@10", interval=dict(low=mode[bound], high=0.3))]) for name, mode in modes.items()],
                systems=[dict(name=name, measures=[dict(name=r.SHARE, value=row["share"]),
                                                   dict(name="hit_rate@10", value=row[hit])])
                         for name, row in systems.items()])

        repeats = [dict(slowest_ms=dict.fromkeys(r.SYSTEMS, 1))]
        record = dict(runs=dict(questions=dict(repeats=repeats), claims=dict(repeats=repeats)))
        return r.summary(dict(questions=result("q", "hit"), claims=result("c", "claims")), True, record), record

    def test_default_conditions(self):
        alone = dict(q=0)
        for change, qualifies in ((dict(), True), (dict(share=0.24), True), (dict(share=0.26), False),
                                  (dict(q=0), False), (dict(c=0), False)):
            with self.subTest(change=change):
                page, record = self.held_out(fused=change, fused_rerank=alone)
                self.assertEqual(record["defaults"]["fused"]["qualifies"], qualifies)
                self.assertEqual(record["default"], "fused" if qualifies else "vector")
                self.assertIn(f"Default mode: {record['default']}.", page)
        self.assertIn("| fused | 0.01 (True) | 0.02 (True) | 0.25 <= 0.25 (True) | 0.8 | yes |", self.held_out()[0])

    def test_default_between_two_that_qualify(self):
        for fused, rerank, mode in ((0.8, 0.81, "fused-rerank"), (0.81, 0.8, "fused"), (0.8, 0.8, "fused")):
            with self.subTest(fused=fused, rerank=rerank):
                record = self.held_out(fused=dict(hit=fused), fused_rerank=dict(hit=rerank))[1]
                self.assertEqual(record["default"], mode)
        record = self.held_out(fused=dict(hit=0.81), fused_rerank=dict(claims=0.9))[1]
        self.assertEqual(record["default"], "fused")
        # A higher hit rate does not help a mode that does not qualify.
        self.assertEqual(self.held_out(fused_rerank=dict(hit=0.9, share=0.26))[1]["default"], "fused")


class Retrieval(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.args = SimpleNamespace(part="development", private=None, fixture=True, held_out=False,
                                    experiment="retrieval", group="comparison", work=self.root / "work",
                                    results=self.root / "results", data=self.root, bounds=None,
                                    comparison_record=None, commit="fixture", modified=False,
                                    app="fixture", bridge="fixture", tool="fixture")

    def test_options(self):
        for options in (["--fixture", "--held-out"], ["--private", "unused"],
                        ["--part", "held-out"], ["--language", "unused"], ["--bounds", "unused"],
                        ["--held-out"], ["--group", "claims"], ["--number", "1"]):
            with (self.subTest(options=options), patch.object(sys, "argv", ["experiments.py", "prepare", "retrieval", *options]),
                  patch.object(r, "prepare") as prepare, redirect_stderr(io.StringIO())):
                self.assertEqual(exp.main(), 2)
                prepare.assert_not_called()

    def test_fixture_order(self):
        r.prepare(self.args)
        folder = self.args.work / "questions"
        texts = lines(folder / "texts.jsonl")
        self.assertEqual(len(texts), 30)
        self.assertEqual(sum(len(row["text"]) > 512 for row in texts), 2)
        self.assertEqual([row["id"] for row in texts],
                         sorted((f"c{i}" for i in range(1, 31)), key=lambda key: r.digest(r.SEED, key)))
        self.assertEqual([bool(row["relevant"]) for row in lines(folder / "reference.jsonl")],
                         [True] * 12 + [False] * 6)

    def test_evidence(self):
        raw = r.fixture_archive()
        texts, items = r.scifact(raw, "development")
        self.assertEqual(texts[0]["text"], "Bean growth\nBean shoots grew towards the light. The team repeated the trial.")
        self.assertEqual(items[0]["relevant"], ["1"])
        self.assertEqual([row["id"] for row in items], list("123456"))
        self.assertEqual(r.scifact(raw, "held-out")[1][0]["id"], "11")

    def test_corpus_hash(self):
        self.args.fixture = False
        with (patch.object(r, "source") as check_pin,
              patch.object(r, "verified_split", return_value=([], {"corpus": "0" * 64}, [], None, set())),
              patch.object(r, "reviews", return_value=[]), patch.object(r, "select", return_value=[])):
            with self.assertRaisesRegex(ExperimentError, "corpus hash"):
                r.review_set(self.args)
        check_pin.assert_called_once_with(self.root, "amazon-polarity/test-00000-of-00001.parquet", False)

    def test_worktree(self):
        self.args.fixture = False
        self.args.held_out = True
        self.args.part = "held-out"
        self.args.private = self.root / "sub"
        self.args.private.mkdir()
        (self.root / ".git").touch()
        with patch.object(r, "verified_split") as verify, self.assertRaisesRegex(ExperimentError, "verification failed"):
            r.review_set(self.args)
        verify.assert_not_called()

    def predict(self, distinct=False):
        for group in ("questions", "claims"):
            folder = self.args.work / group
            reference = lines(folder / "reference.jsonl")
            rows = []
            texts = [row["id"] for row in lines(folder / "texts.jsonl")]
            for name in r.SYSTEMS:
                misses, returned, score = self.PLAN[name] if distinct else (0, 0, 0.7)
                seen = [0, 0]
                for ref in reference:
                    ids = ref["relevant"]
                    other = next((i for i in texts if i not in ids), None)
                    place = seen[not ids]
                    seen[not ids] += 1
                    if distinct and ids:
                        found = answer(score, [other] if place < misses else ids)
                    elif distinct:
                        # Below the threshold, keyword finds nothing and the others find something.
                        found = answer(*((score, [other]) if place < returned else
                                         (None, []) if name == "keyword" else (score - 0.1, [other])))
                    else:
                        found = answer(score if ids else None, ids)
                    rows.append(dict(id=ref["id"], system=name, **found))
            for i in (1, 2, 3):
                path = folder / f"search-{i}.jsonl"
                jsonl(path, rows)
                write(path.with_suffix(".jsonl.json"), dict(stage="search", items=len(reference), seconds=1,
                      texts=len(lines(folder / "texts.jsonl")), models={}, slowest_ms=dict.fromkeys(r.SYSTEMS, i), settings=dict(limit=10, first_window=True)))
                path.with_suffix(".date").write_text("fixture")

    # Misses among the questions with answers, answers among the others, and the deciding score.
    PLAN = {"keyword": (0, 3, 2.5), "vector": (1, 1, 0.7), "fused": (2, 1, 0.7),
            "fused-rerank": (3, 2, 0.3), "vector-first": (4, 0, 0.6), "fused-first": (5, 0, 0.6)}

    def rewrite(self, group, change, meta=None):
        for i in (1, 2, 3):
            path = self.args.work / group / f"search-{i}.jsonl"
            rows = lines(path)
            change(rows)
            jsonl(path, rows)
            if meta:
                record = path.with_suffix(".jsonl.json")
                write(record, {**read(record), **meta})

    def first(self, system, **change):
        def apply(rows):
            next(row for row in rows if row["system"] == system and row["ranked"]).update(change)
        return apply

    def test_system_results(self):
        r.prepare(self.args)
        # What an earlier experiment leaves in the shared volume.
        (self.args.work / "tuning.json").write_text("{}")
        self.predict(distinct=True)
        r.tune(self.args)
        exp.score(self.args)
        folder = self.args.results / "comparison"
        found = {}
        for name in ("questions", "ranking", "claims"):
            found[name] = {s["name"]: {m["name"]: m["value"] for m in s["measures"]}
                           for s in read(folder / f"{name}-results.json")["systems"]}
        tuning = read(folder / "tuning.json")["systems"]
        self.assertEqual(tuning.keys(), set(r.SYSTEMS) - {"keyword"})
        for name, (misses, returned, score) in self.PLAN.items():
            with self.subTest(system=name):
                if name != "keyword":
                    self.assertEqual(tuning[name]["threshold"], score)
                    self.assertEqual(found["ranking"][name][r.SHARE], 1)
                for group in ("questions", "ranking"):
                    self.assertAlmostEqual(found[group][name]["hit_rate@10"], (12 - misses) / 12)
                self.assertAlmostEqual(found["questions"][name][r.SHARE], returned / 6)
                self.assertAlmostEqual(found["claims"][name]["hit_rate@10"], (6 - misses) / 6)
                self.assertNotIn(r.SHARE, found["claims"][name])

    def test_bands_are_thirds_that_must_hold(self):
        def found(rows, threshold=0.5):
            return r.bands([dict(score=s, ranked=["a"] if s is not None else []) for s, _ in rows],
                           [dict(relevant=["a"] if right else ["b"]) for _, right in rows], threshold)

        scores = [0.9, 0.5, 0.7, 0.6, 0.8, 1.0]
        # What the threshold refuses, or an empty list, counts in no band.
        rows = [(0.4, True), (None, False), *((s, s >= 0.7) for s in scores)]
        self.assertEqual(found(rows), dict(edges=[0.7, 0.9], questions=[2, 2, 2], right=[0, 2, 2], holds=True))
        # Seven questions: the lowest score with a third of them below it has three below.
        self.assertEqual(found([(s / 10, s > 6) for s in range(5, 12)])["edges"], [0.8, 1.0])
        # Equal scores stay in one band.
        self.assertEqual(found([(s, True) for s in (0.5, 0.5, 0.5, 0.8, 0.9, 1.0)])["questions"], [3, 1, 2])
        # So many equal scores leave no medium band.
        none = dict(edges=[None, None], questions=[], right=[], holds=False)
        self.assertEqual(found([(s, s > 0.5) for s in (0.5, 0.5, 0.5, 0.5, 0.8, 0.9)]), none)
        # A question the corpus cannot answer counts, and is never right.
        answers = [dict(score=s, ranked=["a"]) for s in (0.6, 0.7, 0.8)]
        self.assertEqual(r.bands(answers, [dict(relevant=ids) for ids in ([], ["a"], ["a"])], 0.5),
                         dict(edges=[0.7, 0.8], questions=[1, 1, 1], right=[0, 1, 1], holds=True))
        for right, holds in (((0, 1, 1), True), ((0, 0, 1), True), ((1, 1, 1), False), ((0, 1, 0), False),
                             ((1, 0, 1), False), ((0, 0, 0), False)):
            with self.subTest(right=right):
                self.assertEqual(found([(0.6, right[0]), (0.7, right[1]), (0.8, right[2])]),
                                 dict(edges=[0.7, 0.8] if holds else [None, None], questions=[1, 1, 1],
                                      right=list(right), holds=holds))
        # High beats low in both, but one band is right less often than the band below it.
        for right in ((1, 0, 0, 0, 1, 1), (0, 0, 1, 1, 0, 1)):
            with self.subTest(right=right):
                result = found([(s, bool(x)) for s, x in zip(sorted(scores), right)])
                self.assertEqual((result["edges"], result["holds"]), ([None, None], False))
        for rows in ([], [(0.6, True)], [(0.6, False), (0.6, True), (0.6, True)]):
            with self.subTest(rows=rows):
                self.assertEqual(found(rows), none)

    def test_bands_are_published_for_development_only(self):
        r.prepare(self.args)
        self.predict(distinct=True)
        r.tune(self.args)
        exp.score(self.args)
        folder = self.args.results / "comparison"
        record = read(folder / "record.json")
        self.assertEqual(record["bands"].keys(), set(r.SYSTEMS) - {"keyword"})
        self.assertNotIn("bands", read(folder / "tuning.json"))
        page = (folder / "page.md").read_text(encoding="utf-8")
        self.assertIn("## Confidence bands", page)
        self.assertIn(r.band_page(record["bands"]), page)
        self.assertEqual(r.band_page(dict(one=dict(edges=[0.5, 0.7], questions=[3, 2, 1], right=[0, 1, 1], holds=True),
                                          two=dict(edges=[None, None], questions=[1, 1, 1], right=[0, 1, 0], holds=False),
                                          three=dict(edges=[None, None], questions=[], right=[], holds=False)))
                         .splitlines()[-3:],
                         ["| one | 0.5 | 0.7 | 0 of 3 | 1 of 2 | 1 of 1 | yes |",
                          "| two | none | none | 0 of 1 | 1 of 1 | 0 of 1 | no |",
                          "| three | none | none | none | none | none | no |"])

    def test_wrong_answers(self):
        cases = [("fused", dict(score=0.5), "fusion decision differs"),
                 ("fused-rerank", dict(score=None), "missing deciding score"),
                 ("vector", dict(ranked=["absent"]), "invalid ranked list"),
                 ("vector", dict(ranked=["c1", "c1"]), "invalid ranked list"),
                 ("keyword", dict(ranked=[]), "invalid ranked list"),
                 ("keyword", dict(id="absent"), "prediction ids differ")]
        r.prepare(self.args)
        self.predict()
        self.assertEqual(len(r.predictions(self.args, "questions")[1]), 6)
        for system, change, reason in cases:
            with self.subTest(change=change):
                self.predict()
                self.rewrite("questions", self.first(system, **change))
                with self.assertRaisesRegex(ExperimentError, reason):
                    r.tune(self.args)

    def test_changed_after_tuning(self):
        r.prepare(self.args)
        self.predict()
        r.tune(self.args)
        self.rewrite("questions", self.first("keyword", score=0.6))
        with self.assertRaisesRegex(ExperimentError, "tuning inputs changed"):
            exp.score(self.args)
        self.predict()
        self.rewrite("claims", lambda rows: None, dict(models=dict(embed="another")))
        with self.assertRaisesRegex(ExperimentError, "search settings changed"):
            exp.score(self.args)

    def test_published_content(self):
        r.prepare(self.args)
        self.predict()
        r.tune(self.args)
        exp.score(self.args)
        notes = read(self.args.work / "questions/notes.json")
        folder = self.args.results / "comparison"
        good, record = read(folder / "tuning.json"), read(folder / "record.json")
        self.args.bounds = self.root / "tuning.json"
        self.args.comparison_record = self.root / "record.json"

        def check(**change):
            write(self.args.bounds, {**good, **change})
            write(self.args.comparison_record,
                  {**record, "tuning_sha256": questions.sha(self.args.bounds.read_bytes())})
            return r.published(self.args, notes)

        self.assertEqual(check(), self.args.bounds.read_bytes())
        fewer = {k: v for k, v in good["systems"].items() if k != "fused"}
        for change in (dict(part="held-out"), dict(corpus="x"), dict(development="x"), dict(predictions="x"),
                       dict(models=dict(embed="x")), dict(settings={}), dict(systems=fewer),
                       dict(systems={**good["systems"], "fused": dict(threshold="0.7")}),
                       dict(systems={**good["systems"], "fused": dict(threshold=0.9)}),
                       dict(systems={**good["systems"], "vector-first": dict(threshold=0.9)})):
            with self.subTest(change=change), self.assertRaisesRegex(ExperimentError, "invalid development tuning"):
                check(**change)

    def test_repeats(self):
        r.prepare(self.args)
        self.predict()
        path = self.args.work / "questions/search-2.jsonl"
        path.write_bytes(path.read_bytes() + b"\n")
        with self.assertRaisesRegex(ExperimentError, "repeats differ"):
            r.tune(self.args)

    def test_missing_tuning(self):
        self.args.held_out = True
        self.args.part = "held-out"
        with self.assertRaisesRegex(ExperimentError, "missing published"):
            r.published(self.args, {})
        with self.assertRaisesRegex(ExperimentError, "only development"):
            r.tune(self.args)

    def test_changed_tuning(self):
        self.args.bounds = self.root / "tuning.json"
        self.args.comparison_record = self.root / "record.json"
        write(self.args.comparison_record, dict(part="development", tuning_sha256=questions.sha(b"{}")))
        self.args.bounds.write_bytes(b"{} ")
        with self.assertRaisesRegex(ExperimentError, "published tuning differs"):
            r.published(self.args, {})

    def test_private_results(self):
        marker = "Hushed marmalade packed in a brown box"
        review = "review-95862931"
        private = self.root / "outside"
        private.mkdir()
        public = self.root / "published"
        public.mkdir()
        key = bytes(range(32))
        rows = [dict(id=f"{kind}-{i:012x}", kind=kind, question=f"Question number {i:03d}?",
                     relevant=[review] if i < 100 else [], answer="yes" if i < 100 else None,
                     quote=dict(review=review, start=0, end=3) if i < 100 else None)
                for i in range(130) for kind in ["answered" if i < 100 else "invented"]]
        dev, held = build.split(rows, key)
        held[0]["question"] = marker
        texts = [dict(id=review, text="yes")]
        (private / build.SPLIT_FILE).write_bytes(key)
        jsonl(private / questions.HELD, held)
        jsonl(public / questions.DEVELOPMENT, dev)
        manifest = dict(seed=questions.SEED, corpus=r.review_hash(texts),
                        recipes=dict.fromkeys(questions.RECIPES, "a" * 64),
                        counts={"answered": 50, "several": 0, "invented": 15, "left-out": 0},
                        digests=sorted(questions.mac(key, questions.canonical(row)) for row in held))
        write(public / questions.MANIFEST, manifest)
        self.args.fixture = False
        log = io.StringIO()
        with (patch.object(questions, "DEFAULT_OUT", public), patch.object(r, "reviews", return_value=[]),
              patch.object(r, "select", return_value=texts), patch.object(r, "source", return_value=r.fixture_archive()),
              redirect_stdout(log), redirect_stderr(log)):
            r.prepare(self.args)
            self.predict()
            r.tune(self.args)
            exp.score(self.args)
            comparison = self.args.results / "comparison"
            self.args.bounds = comparison / "tuning.json"
            self.args.comparison_record = comparison / "record.json"
            self.args.work = self.root / "second"
            self.args.results = self.root / "release"
            self.args.part = "held-out"
            self.args.held_out = True
            self.args.private = private
            r.prepare(self.args)
            self.predict()
            exp.score(self.args)
            (private / build.SPLIT_FILE).write_bytes(bytes(32))
            with self.assertRaisesRegex(ExperimentError, "^question verification failed$"):
                r.review_set(self.args)
        work = self.args.work / "questions"
        for path in (work / "input.jsonl", work / "search-1.jsonl"):
            self.assertEqual({row["id"] for row in lines(path)}, set(manifest["digests"]))
        published = self.args.results / "comparison"
        output = log.getvalue() + "".join(path.read_text() for path in published.iterdir())
        for secret in (review, marker, held[0]["id"]):
            self.assertNotIn(secret, output)
        self.assertIn("did not establish a difference", output)
        self.assertIn("ranking alone", output)
        self.assertNotIn("bands", read(published / "record.json"))
        self.assertNotIn("Confidence bands", (published / "page.md").read_text(encoding="utf-8"))
        self.assertIn("| fused-rerank | 3 | 3 |", output)
        record = read(published / "record.json")
        self.assertEqual([rule["qualifies"] for rule in record["defaults"].values()], [False, False])
        self.assertEqual(record["default"], "vector")
        self.assertIn("Default mode: vector.", output)
        result = read(published / "questions-results.json")
        self.assertEqual({row["id"] for row in result["systems"][0]["items"]}, set(manifest["digests"]))


if __name__ == "__main__":
    unittest.main()
