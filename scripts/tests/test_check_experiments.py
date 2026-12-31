"""Run the experiments script with a docker that records calls."""
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

from test_check_app import BASH, ROOT, STUB


@unittest.skipIf(BASH is None, "no bash that can run the script here")
class ExperimentsScriptTest(unittest.TestCase):
    def run_check(self, real=False, **settings):
        with tempfile.TemporaryDirectory() as temp:
            folder = Path(temp)
            docker = folder / "docker"
            stub = STUB.replace("  run)", """  run)
    case "$*" in
      *"experiments.py prepare masking"*) echo synthetic ;;
      *"experiments.py prepare sentiment"*) echo robustness ;;
      *"experiments.py score masking"*) exit "${STUB_SCORE:-0}" ;;
    esac""")
            stub = stub.replace(
                '  network)', """  network)
    if [ "$2" = ls ] && [ "$fail_cleanup" = 0 ] && [ ! -f "$STUB_LOG.net" ]; then
      touch "$STUB_LOG.net"
      echo network-id
      exit 0
    fi""").replace(
                '  volume)', """  volume)
    if [ "$2" = inspect ]; then
      if [ "${STUB_FOREIGN:-0}" = 1 ]; then echo foreign; else echo "${3%-*}"; fi
      exit 0
    fi
    if [ "$2" = ls ] && [ "$fail_cleanup" = 0 ] && [ ! -f "$STUB_LOG.vol" ]; then
      touch "$STUB_LOG.vol"
      echo volume-id
      exit 0
    fi""").replace(
                '    if [ "$2" = "inspect" ]; then', """    if [ "$2" = "inspect" ]; then
      case "$3" in
        fa-*) echo "${3%:*}"; exit 0 ;;
      esac""")
            docker.write_text(stub, encoding="utf-8", newline="\n")
            docker.chmod(0o700)
            python = folder / "python"
            python.write_text('#!/usr/bin/env bash\necho "python $*" >> "$STUB_LOG"\nexit "${STUB_FETCH:-1}"\n',
                              encoding="utf-8", newline="\n")
            python.chmod(0o700)
            log = folder / "calls"
            env = dict(os.environ, PATH=temp + os.pathsep + os.environ["PATH"], STUB_LOG=str(log))
            env.update(settings)
            checkout = folder / "checkout"
            (checkout / "scripts").mkdir(parents=True)
            (checkout / "eval/data").mkdir(parents=True)
            for name in ("bridge.sh", "run_experiments.sh", "check_experiments.sh"):
                shutil.copy(Path(ROOT, "scripts", name), checkout / "scripts")
            shutil.copy(Path(ROOT, "compose.yaml"), checkout)
            if real:
                (folder / "git").write_text("#!/usr/bin/env bash\necho fixture\n", newline="\n")
                (folder / "git").chmod(0o700)
                env["STUB_FETCH"] = "0"
            script = "scripts/run_experiments.sh" if real else "scripts/check_experiments.sh"
            result = subprocess.run([BASH, script], cwd=checkout, env=env,
                                    capture_output=True, text=True, timeout=60)
            return result, log.read_text().splitlines()

    def test_fixture(self):
        result, calls = self.run_check()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(sum("evaluation:predict" in call for call in calls), 9)
        self.assertEqual(sum("experiments.py score" in call for call in calls), 2)
        self.assertFalse(any(" fetch" in call or call.startswith("python ") for call in calls))
        self.assertTrue(any("volume rm" in call for call in calls))
        self.assertTrue(any("network rm" in call for call in calls))
        self.assertEqual(sum("image rm" in call for call in calls), 3)

    def test_failure(self):
        result, calls = self.run_check(STUB_FAIL_STEP="evaluation:predict", STUB_NO_BRIDGE_IMAGE="1")
        self.assertEqual(result.returncode, 1)
        self.assertTrue(any("volume rm" in call for call in calls))
        self.assertEqual(sum("image rm" in call for call in calls), 3)
        self.assertFalse(any("experiments.py score" in call for call in calls))

    def test_foreign_volume(self):
        result, calls = self.run_check(STUB_FOREIGN="1")
        self.assertEqual(result.returncode, 1)
        self.assertIn("refused volume", result.stderr)
        self.assertFalse(any("chown" in call or "evaluation:predict" in call for call in calls))

    def test_threshold(self):
        result, calls = self.run_check(real=True, STUB_SCORE="10")
        self.assertEqual(result.returncode, 1, result.stderr)
        self.assertIn("threshold missed", result.stderr)
        self.assertTrue(any("score sentiment" in call for call in calls))
        self.assertTrue(any("volume rm" in call for call in calls))

    def test_scoring_error(self):
        result, calls = self.run_check(real=True, STUB_SCORE="2")
        self.assertEqual(result.returncode, 2, result.stderr)
        self.assertNotIn("threshold missed", result.stderr)
        self.assertFalse(any("score sentiment" in call for call in calls))

    def test_leftovers(self):
        result, calls = self.run_check(STUB_FAIL_CLEANUP="1")
        self.assertEqual(result.returncode, 1)
        self.assertIn("left behind", result.stderr)
        self.assertTrue(any("volume ls" in call for call in calls))

