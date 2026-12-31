import fnmatch
import os
from pathlib import Path
import subprocess
import sys
import tempfile
from types import SimpleNamespace
import unittest
from unittest.mock import patch

EVAL = Path(__file__).resolve().parents[2] / "eval"


class QuestionFiles(unittest.TestCase):
    def test_context(self):
        patterns = (EVAL / ".dockerignore").read_text(encoding="utf-8").splitlines()

        def included(name):
            # A pattern matches at its own depth only, the file itself or a folder above it.
            allowed = True
            parts = name.split("/")
            for pattern in patterns:
                rule = pattern.lstrip("!").rstrip("/").split("/")
                if len(rule) <= len(parts) and all(map(fnmatch.fnmatchcase, parts, rule)):
                    allowed = pattern.startswith("!")
            return allowed

        for name in ("questions/check.csv", "questions/blind.csv", "questions/extra.py",
                     "gold/questions/held-out.jsonl", "gold/questions/split.bin"):
            self.assertFalse(included(name), name)
        for name in ("questions/__init__.py", "questions/__main__.py", "questions/prepare.py",
                     "questions/sheets.py", "questions/build.py", "questions/verify.py",
                     "questions/recipe.json", "test_questions.py", "gold/questions/development.jsonl",
                     "gold/questions/held-out.json"):
            self.assertTrue(included(name), name)

    def test_git_leaks(self):
        with patch.object(sys, "path", [str(EVAL), *sys.path]):
            from questions.verify import leaks

        held = [dict(id="item", question="Which lamps have a blue shade?", answer="The lamps have a blue shade.")]
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            tracked = root / "notes.txt"
            new = root / "new file.txt"
            tracked.write_text("clean", encoding="utf-8")
            (root / ".gitignore").write_text("ignored\n", encoding="utf-8")
            (root / "ignored").write_text(held[0]["question"], encoding="utf-8")
            subprocess.run(["git", "init", "-q"], cwd=root, check=True)
            subprocess.run(["git", "add", "notes.txt"], cwd=root, check=True)
            original = Path.cwd()
            try:
                os.chdir(root)
                self.assertEqual(leaks(held), [])
                tracked.write_text(held[0]["answer"].upper(), encoding="utf-8")
                self.assertEqual(leaks(held), ["item"])
                tracked.unlink()
                self.assertEqual(leaks(held), [])
                new.write_text(held[0]["question"], encoding="utf-8")
                self.assertEqual(leaks(held), ["item"])
            finally:
                os.chdir(original)

    def test_items_compared_alike(self):
        with patch.object(sys, "path", [str(EVAL), *sys.path]):
            from questions import DEVELOPMENT, HELD, Invalid, jsonl, verify
            from questions.build import overlaps

        plain = 'What did they say about "Express"?'
        escaped = 'What did they say about \\"Express\\"?'
        inside = 'They were asked: what did they say  about "express"?'
        for held, development, refused in ((escaped, plain, False), (plain, escaped, False),
                                           (plain, inside, True), (inside, plain, True)):
            rows = [dict(id="held", kind="invented", question=held, answer=None),
                    dict(id="development", kind="invented", question=development, answer=None)]
            self.assertEqual(bool(list(overlaps(rows))), refused)
            with tempfile.TemporaryDirectory() as temp:
                root = Path(temp)
                (root / DEVELOPMENT).write_bytes(jsonl(rows[1:]))
                subprocess.run(["git", "init", "-q"], cwd=root, check=True)
                data = dict(counts={"invented": 1}, digests=["digest"])
                loaded = {root / DEVELOPMENT: rows[1:], root / "private" / HELD: rows[:1]}
                original = Path.cwd()
                try:
                    os.chdir(root)
                    with patch.object(verify, "load", side_effect=lambda path, *_: loaded[path]), \
                            patch.object(verify, "public_manifest", return_value=data), \
                            patch.object(verify, "read_key", return_value=b"key"), \
                            patch.object(verify, "mac", return_value="digest"), \
                            patch.object(verify, "split", return_value=(rows[1:], rows[:1])):
                        args = SimpleNamespace(out=root, private=root / "private")
                        if refused:
                            with self.assertRaisesRegex(Invalid, "^development\nheld$"):
                                verify.verify(args)
                        else:
                            verify.verify(args)
                            (root / "notes.txt").write_text(held, encoding="utf-8")
                            with self.assertRaisesRegex(Invalid, "^held$"):
                                verify.verify(args)
                finally:
                    os.chdir(original)


if __name__ == "__main__":
    unittest.main()
