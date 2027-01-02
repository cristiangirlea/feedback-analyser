"""The release check's clean-up, run against a stand-in docker that refuses to make a builder."""
import os
import re
from pathlib import Path
import subprocess
import tempfile
import unittest

from scripts.tests.test_publish_release import BASH, ROOT

DOCKER = """#!/usr/bin/env bash
case "$*" in
  *inspect*) exit 1 ;;
  "buildx create"*) echo "no builder" >&2; exit 1 ;;
  "volume ls"*) exit "${STUB_LIST:-0}" ;;
esac
"""


@unittest.skipIf(BASH is None, "no bash that can run the script here")
class CleanUp(unittest.TestCase):
    def run_check(self, folder, **settings):
        path = Path(folder)
        (path / "docker").write_text(DOCKER, encoding="utf-8", newline="\n")
        (path / "docker").chmod(0o755)
        env = {**os.environ, "TMPDIR": path.as_posix(), "PATH": str(path) + os.pathsep + os.environ["PATH"], **settings}
        result = subprocess.run([BASH, str(ROOT / "scripts" / "check_release.sh")], env=env, capture_output=True, text=True, timeout=90)
        self.assertEqual(result.returncode, 1, result.stderr)
        self.assertIn("no builder", result.stderr)
        return result.stderr

    def test_what_stays_behind_is_named(self):
        with tempfile.TemporaryDirectory() as folder:
            self.assertNotIn("left behind", self.run_check(folder))
            self.assertEqual([path.name for path in Path(folder).iterdir()], ["docker"])
            self.assertIn("left behind: what docker could not list", self.run_check(folder, STUB_LIST="1"))
            # A remover that removes nothing, as with a file another program holds open.
            (Path(folder) / "rm").write_text("#!/usr/bin/env bash\nexit 1\n", encoding="utf-8", newline="\n")
            (Path(folder) / "rm").chmod(0o755)
            self.assertRegex(self.run_check(folder), r"left behind: +\S*/tmp\.")

    def test_a_check_that_passed_fails_when_something_stays_behind(self):
        script = (ROOT / "scripts" / "check_release.sh").read_text(encoding="utf-8")
        cleanup = re.search(r"(?ms)^cleanup\(\) \{\n.*?^\}\n", script).group()
        begin = 'images=""; project=p; project_label=l; registry_name=r; builder=b; checkout="$PWD"; scratch="$PWD/scratch"\n'
        for ending, remover, code in (("true", "", 0), ("true", "rm() { return 1; }\n", 1), ("exit 3", "rm() { return 1; }\n", 3)):
            with self.subTest(ending=ending, code=code), tempfile.TemporaryDirectory() as folder:
                (Path(folder) / "scratch").mkdir()
                docker = 'docker() { [ "$2" != inspect ]; }\n'
                result = subprocess.run([BASH, "-c", begin + docker + remover + cleanup + f"trap cleanup EXIT\n{ending}\n"],
                                        cwd=folder, capture_output=True, text=True, timeout=30)
                self.assertEqual(result.returncode, code, result.stderr)
                self.assertEqual("left behind" in result.stderr, bool(remover), result.stderr)


if __name__ == "__main__":
    unittest.main()
