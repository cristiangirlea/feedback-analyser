import fnmatch
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

EVAL = Path(__file__).resolve().parents[2] / "eval"


class QuestionFiles(unittest.TestCase):
    def test_context(self):
        patterns = (EVAL / ".dockerignore").read_text(encoding="utf-8").splitlines()

        def included(name):
            allowed = True
            for pattern in patterns:
                rule = pattern.lstrip("!").rstrip("/")
                if rule == "*" or name == rule or name.startswith(rule + "/") or fnmatch.fnmatchcase(name, rule):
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


if __name__ == "__main__":
    unittest.main()
