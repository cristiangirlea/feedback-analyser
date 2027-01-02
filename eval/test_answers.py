import csv
import io
import json
import sys
import tempfile
import unittest
from collections import Counter
from contextlib import redirect_stderr, redirect_stdout
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import patch

import answers as a
import experiments
import questions
import scripted_model
from files import ExperimentError, jsonl, lines, read, write


class Answers(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.folder = self.root / "answers"
        self.args = SimpleNamespace(work=self.root, fixture=True, part="development", private=None, keep=None,
                                    held_out=False, results=self.root / "results", experiment="answers", group="answers",
                                    commit="fixture", modified=False, processors=4, memory=2048, model_memory=128, model_threads=1,
                                    model="fixture", app="fixture", tool="fixture", bridge="fixture",
                                    writer="scripted@" + "0" * 40 + ":" + "1" * 64)
        with redirect_stdout(io.StringIO()):
            a.prepare(self.args)
        self.path = self.folder / "answers.jsonl"
        self.record = self.folder / "answers.jsonl.json"
        self.private = self.root / "private"
        self.private.mkdir()

    def command(self):
        comments = lines(self.folder / "texts.jsonl")
        queries = lines(self.folder / "questions.jsonl")
        refs = lines(self.folder / "references.jsonl")
        jsonl(self.folder / "answers.jsonl.corpus", comments)
        jsonl(self.folder / "answers.jsonl.references", refs)
        corpus = {c["id"]: c["text"] for c in comments}
        rows = []
        outcomes = ["answered", "answered", "no_claims", "no_claims", "below_threshold", "failed"]
        for q, outcome, kept, drops in zip(queries, outcomes, [2, 1, 0, 0, 0, 0], [0, 1, 1, 0, 0, 0], strict=True):
            asked = outcome != "below_threshold"
            written = scripted_model.ask_reply(dict(question=q["text"], comments=corpus))["claims"] if asked else []
            rows.append(dict(id=q["id"], outcome=outcome, score=0.8 if asked else 0.2, ms=10 + len(rows),
                             read=list(corpus) if asked else [], written=written, shown=written[:kept],
                             writer="scripted / ask-v1" if asked and outcome != "failed" else None,
                             dropped={"invalid_quote": drops} if drops else [],
                             failure="model_invalid_answer" if outcome == "failed" else None))
        jsonl(self.path, (dict(**r, round=i) for i in (1, 2, 3) for r in rows))
        model = dict(name="scripted", revision="0" * 40, file_hash="1" * 64)
        sha = {k: questions.sha((self.folder / (k + ".jsonl")).read_bytes()) for k in a.INPUTS}
        sha.update({k: questions.sha((self.folder / v).read_bytes()) for k, v in a.OUTPUTS.items()})
        write(self.record, dict(stage="answer", date="2026-10-10T00:00:00Z", texts=len(comments), items=len(queries),
                                references=len(refs), seconds=dict(load=2, rounds=[1, 2, 3]), sha256=sha,
                                settings=dict(search="vector", threshold=0.55, limit=10, prompt="ask-v1",
                                              answer_timeout_ms=120000), models=dict(mask=model, embed=model, writer=model)))

    def test_prepare(self):
        self.assertEqual(lines(self.folder / "references.jsonl"), [
            dict(id="handles:0", text="The red handle cracked."), dict(id="handles:1", text="The blue handle snapped."),
            dict(id="desk:0", text="The desk was scratched."), dict(id="bag:0", text="The straps tore.")])
        self.assertEqual(list(a.references([dict(id="one", answer="A. B!", kind="answered")])),
                         [dict(id="one:0", text="A. B!")])

    def test_real_references(self):
        rows = lines(questions.DEFAULT_OUT / "development.jsonl")
        counts = Counter(r["id"].rsplit(":", 1)[0] for r in a.references(rows))
        for row in rows:
            self.assertEqual(counts[row["id"]], dict(answered=1, several=2).get(row["kind"], 0), row["id"])

    def test_development_only(self):
        for action in ("prepare", "score"):
            for options in (["--held-out"], ["--part", "held-out"], ["--private", "unused"]):
                with (self.subTest(action=action, options=options), redirect_stderr(io.StringIO()),
                      patch.object(sys, "argv", ["experiments.py", action, "answers", *options]),
                      patch.object(a, "prepare") as prepare, patch.object(experiments, "score") as score):
                    self.assertEqual(experiments.main(), 2)
                    prepare.assert_not_called()
                    score.assert_not_called()

    def test_mapping(self):
        self.command()
        _, _, rounds, _ = a.predictions(self.args)
        rows = [*rounds[0], dict(rounds[0][4], outcome="nothing_found", score=None)]
        for system, refused, lengths in (("shown", [2, 3, 4, 6], [2, 1, 0, 0, 0, 0, 0]),
                                         ("written", [3, 4, 6], [2, 2, 1, 0, 0, 0, 0])):
            predictions = [a.prediction(r, system) for r in rows]
            self.assertEqual([i for i, r in enumerate(predictions) if r["refused"]], refused)
            self.assertEqual([len(r["claims"]) for r in predictions], lengths)
            self.assertEqual(predictions[0]["retrieved"], rows[0]["read"])
            self.assertEqual(predictions[4]["retrieved"], [])
        blank = dict(rows[2], written=[dict(rows[2]["written"][0], text="")])
        self.assertEqual(a.prediction(blank, "written")["claims"][0]["text"], " ")
        self.assertEqual(blank["written"][0]["text"], "")

    def test_sample(self):
        items = [dict(id=str(n), claims=[dict(check="passed")]) for n in range(72)]
        items.extend([dict(id="empty", claims=[]), dict(id="bad", claims=[dict(check="quote_not_found")])])
        expected = sorted(map(str, range(72)), key=lambda s: questions.sha(("feedback-answers-402:" + s).encode()))
        self.assertEqual(a.sample(dict(items=items[::-1])), expected[:50])
        self.assertEqual(a.sample(dict(items=items[-3:])), ["71"])

    def test_tampering(self):
        self.command()
        for path in [*(self.folder / (k + ".jsonl") for k in a.INPUTS),
                     *(self.folder / v for v in a.OUTPUTS.values())]:
            raw = path.read_bytes()
            path.write_bytes(b" " + raw)
            with self.subTest(path=path.name), self.assertRaises(ExperimentError):
                a.predictions(self.args)
            path.write_bytes(raw)
        for field in ("items", "texts", "references"):
            meta = read(self.record)
            write(self.record, {**meta, field: meta[field] + 1})
            with self.assertRaises(ExperimentError):
                a.predictions(self.args)
            write(self.record, meta)
        meta = read(self.record)
        meta["models"]["writer"]["name"] = "other"
        write(self.record, meta)
        with self.assertRaises(ExperimentError):
            a.predictions(self.args)

    def test_rounds(self):
        self.command()
        rows = lines(self.path)
        for change in (None, dict(id="desk"), dict(round=2), dict(writer="different"), dict(read=["unknown"]),
                       dict(outcome="failed"), dict(shown=[]), dict(dropped={"invalid_quote": 1})):
            changed = rows[1:] if change is None else [{**rows[0], **change}, *rows[1:]]
            jsonl(self.path, changed)
            meta = read(self.record)
            meta["sha256"]["answers"] = questions.sha(self.path.read_bytes())
            write(self.record, meta)
            with self.subTest(change=change), self.assertRaises(ExperimentError):
                a.predictions(self.args)

    def test_publication(self):
        self.command()
        with redirect_stdout(io.StringIO()) as output:
            self.assertEqual(experiments.score(self.args), 0)
        self.assertIn("sample 2 rows 6", output.getvalue())
        published = self.args.results / "answers"
        self.assertEqual({p.name for p in published.iterdir()}, {"page.md", "record.json", "results.json"})
        public = "".join(p.read_text(encoding="utf-8") for p in published.iterdir())
        for marker in ("green lamp", "kettle", "handle cracked", "arrived scratched", "missing a leg",
                       "canvas bag", "The straps tore", "soap weigh", str(self.root), self.root.as_posix()):
            self.assertNotIn(marker, public)
        data = read(published / "results.json")
        self.assertIsNone(data["judge"])
        self.assertEqual(data["bootstrap"]["repeats"], 1000)
        record = read(published / "record.json")
        self.assertEqual(record["rounds"][0]["median_ms"], 12.5)
        self.assertEqual(record["rounds"][0]["largest_ms"], 15)
        for i, row in enumerate(record["rounds"]):
            self.assertEqual("interval" in row["systems"]["shown"]["refusal_recall"], i == 0)
        self.assertEqual(len(lines(self.root / "hand/hand.jsonl")), 6)

    def test_real_run(self):
        self.command()
        meta = read(self.record)
        # The shapes that the published records of a real run hold.
        mask, sha = "org/ner-model", "1" * 64
        meta["models"]["mask"] = dict(
            name=f"{mask}:int8+{mask}-uncased:int8", revision=f"{mask}@{"0" * 40},{mask}-uncased@{"0" * 40}",
            file_hash=f"redact/model.onnx:{sha},redact/tokenizer.json:{sha}")
        meta["models"]["writer"]["name"] = "Model-4B_K.gguf"
        rows = [dict(r, writer=r["writer"] and "Model-4B_K.gguf / ask-v1") for r in lines(self.path)]
        jsonl(self.path, rows)
        meta["sha256"]["answers"] = questions.sha(self.path.read_bytes())
        write(self.record, meta)
        image = "sha256:" + sha
        vars(self.args).update(fixture=False, keep=self.private, commit="2" * 40, app=image, tool=image, bridge=image,
                               model="ghcr.io/org/server@" + image, writer="Model-4B_K.gguf@" + "0" * 40 + ":" + sha)
        result = self.root / "results"
        result.mkdir()
        # A file manager may leave a file of its own there.
        (self.private / ".folder").touch()
        with redirect_stdout(io.StringIO()) as output:
            self.assertEqual(a.score(self.args, result), 0)
        self.assertEqual(output.getvalue().strip(), "sample 2 rows 6")
        self.assertEqual({p.name for p in self.private.iterdir()}, {*a.KEPT, "hand.csv", "key.json", ".folder"})
        self.assertEqual(read(result / "record.json")["hardware"]["model_threads"], 1)
        self.assertIn("used 1 threads", (result / "page.md").read_text(encoding="utf-8"))
        with self.assertRaisesRegex(questions.Invalid, "already exists"):
            a.score(self.args, result)
        checkout = self.root / "checkout"
        (checkout / ".git").mkdir(parents=True)
        self.args.keep = checkout
        with self.assertRaisesRegex(questions.Invalid, "refused private folder"):
            a.score(self.args, result)
        self.assertEqual([p.name for p in checkout.iterdir()], [".git"])

    def test_changes_and_absence(self):
        self.command()
        rows = lines(self.path)[:3]
        other = json.loads(json.dumps(rows))
        other[0]["shown"][0]["citations"][0]["quote"] = "other"
        other[1]["shown"][0]["text"] = "other"
        other[2]["outcome"] = "failed"
        self.assertEqual(a.changes(rows, other), dict(outcome=1, text=1))
        self.assertEqual(a.figure(dict(value=None, reason="no claim to check", numerator=0, denominator=0)),
                         "absent, no claim to check (0/0)")

    def make_sheet(self):
        for name in a.KEPT:
            (self.folder / name).write_bytes(b"{}\n")
        refs = [dict(id="invented-one", question="=Question?", reference_claims=[]),
                dict(id="several-two", question="Which?", reference_claims=["+First.", "Second."])]
        shown = [dict(id="invented-one", claims=[dict(text="@Marker", citations=[dict(quote="-One"), dict(quote="Two")])]),
                 dict(id="several-two", claims=[dict(text="A", citations=[dict(quote="a")]),
                                                dict(text="B", citations=[dict(quote="b")])])]
        jsonl(self.folder / "reference.jsonl", refs)
        jsonl(self.folder / "shown.jsonl", shown)
        with redirect_stdout(io.StringIO()):
            a.keep(self.private, self.folder, [r["id"] for r in refs])
        self.csv = self.private / "hand.csv"
        self.scores = self.private / "hand.jsonl"
        return list(csv.reader(io.StringIO(self.csv.read_bytes().decode("utf-8-sig"), newline="")))

    def test_sheet(self):
        header, *rows = self.make_sheet()
        self.assertEqual(header, ["row", "part", "question", "statement", "evidence", "verdict", "note"])
        self.assertEqual([r[1:] for r in rows], [
            ["supported", "'=Question?", "'@Marker", "'-One\n\nTwo", "", ""],
            ["supported", "Which?", "A", "a", "", ""], ["supported", "Which?", "B", "b", "", ""],
            ["stated", "Which?", "'+First.", "A\n\nB", "", ""], ["stated", "Which?", "Second.", "A\n\nB", "", ""]])
        self.assertTrue(self.csv.read_bytes().startswith(b"\xef\xbb\xbf"))
        self.assertEqual(len({r[0] for r in rows}), 5)
        for row in rows:
            self.assertRegex(row[0], r"^r-[a-f0-9]{16}$")

    def test_hand(self):
        header, *rows = self.make_sheet()
        verdicts = ["supported", "not supported", "cannot tell", "supported", "cannot tell"]
        for row, verdict in zip(rows, verdicts):
            row[5:] = [verdict.upper(), "Private note"]
        with self.csv.open("w", encoding="utf-8-sig", newline="") as file:
            csv.writer(file, delimiter=";").writerows([header, *reversed(rows)])
        with (redirect_stdout(io.StringIO()) as output,
              patch.object(sys, "argv", ["answers", "hand", "--private", str(self.private)])):
            self.assertEqual(a.main(), 0)
        self.assertEqual(output.getvalue().strip(), "answers 2 rows 5")
        scores = {r["id"]: r for r in lines(self.scores)}
        for i, row in enumerate(rows):
            self.assertEqual(scores[row[0]], dict(id=row[0], answer="several-two" if i else "invented-one",
                                                  index=[0, 0, 1, 0, 1][i], verdict=verdicts[i],
                                                  measure="faithfulness" if i < 3 else "answer_correctness"))
        original = self.scores.read_bytes()
        with self.assertRaisesRegex(questions.Invalid, "already exists"):
            a.hand(self.private)
        self.assertEqual(self.scores.read_bytes(), original)

    def test_hand_saved_by_a_spreadsheet(self):
        header, *rows = self.make_sheet()
        short = [[*row[:5], "supported"] for row in rows]
        for name, end, sheet in (("short", "\n", short), ("line ends", "\r\n", rows)):
            for row in rows:
                row[5] = "supported"
            buffer = io.StringIO(newline="")
            csv.writer(buffer, lineterminator="\n").writerows([header, *sheet])
            self.csv.write_bytes(buffer.getvalue().replace("\n", end).encode("utf-8-sig"))
            with self.subTest(name=name), redirect_stdout(io.StringIO()) as output:
                a.hand(self.private)
            self.assertEqual(output.getvalue().strip(), "answers 2 rows 5")
            self.scores.unlink()

    def test_hand_refusals(self):
        header, *rows = self.make_sheet()
        for row in rows:
            row[5] = "supported"
        alias = rows[0][0]
        for kind in ("missing", "extra", "repeated", "blank", "unknown", "part", "question", "statement", "evidence"):
            changed = [r[:] for r in rows]
            if kind == "missing":
                changed.pop(0)
            elif kind == "extra":
                changed.insert(0, ["unknown", *rows[0][1:]])
            elif kind == "repeated":
                changed.append(rows[0])
            elif kind in ("blank", "unknown"):
                changed[0][5] = "" if kind == "blank" else "probably"
            else:
                changed[0][header.index(kind)] = "altered"
            with self.csv.open("w", encoding="utf-8", newline="") as file:
                csv.writer(file).writerows([header, *changed])
            with self.subTest(kind=kind), self.assertRaisesRegex(questions.Invalid, "line 2" if kind == "extra" else alias):
                a.hand(self.private)
            self.assertFalse(self.scores.exists())

    def test_hand_key(self):
        header, *rows = self.make_sheet()
        for row in rows:
            row[5] = "supported"
        self.csv.write_bytes(a.table_bytes(header, rows))
        path = self.private / "key.json"
        key = read(path)
        first, second = key["rows"][rows[1][0]], key["rows"][rows[2][0]]
        first["index"], second["index"] = second["index"], first["index"]
        write(path, key)
        with self.assertRaisesRegex(questions.Invalid, "changed key"):
            a.hand(self.private)
        self.assertFalse(self.scores.exists())

    def test_hand_inputs(self):
        self.make_sheet()
        for name in a.KEPT:
            path = self.private / name
            original = path.read_bytes()
            path.write_bytes(original + b" ")
            with self.subTest(name=name), self.assertRaisesRegex(questions.Invalid, "input files changed"):
                a.hand(self.private)
            path.write_bytes(original)
            self.assertFalse(self.scores.exists())
