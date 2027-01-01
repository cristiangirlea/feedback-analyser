"""The scratch PostgreSQL and search calls, using a recording Docker."""
import os
import subprocess
import tempfile
import unittest
from pathlib import Path

from test_check_app import BASH, ROOT, STUB


@unittest.skipIf(BASH is None, "no bash that can run the script here")
class SearchCalls(unittest.TestCase):
    def calls(self, fail=""):
        with tempfile.TemporaryDirectory() as temp:
            folder = Path(temp)
            log = folder / "calls"
            docker = folder / "docker"
            stub = STUB.replace('fail_cleanup=', """case "$1 $2" in
  "volume inspect") echo fa-experiments-example; exit 0 ;;
  "volume ls"|"network ls"|"ps -aq")
    if [ ! -f "$STUB_LOG.$1" ]; then echo "$1-id"; fi
    exit 0 ;;
  "network rm"|"volume rm") touch "$STUB_LOG.$1"; exit 0 ;;
  "rm -fv") touch "$STUB_LOG.ps"; exit 0 ;;
esac
fail_cleanup=""")
            docker.write_text(stub, newline=chr(10))
            docker.chmod(0o700)
            env = dict(os.environ, PATH=temp + os.pathsep + os.environ["PATH"], STUB_LOG=str(log),
                       STUB_FAIL_STEP=fail)
            runner = Path(ROOT, "scripts/run_experiments.sh").read_text()
            cleanup = runner[runner.index("cleanup() {"):runner.index("trap 'exit 143' TERM")]
            result = subprocess.run([BASH, "-c", """
set -eu
source scripts/bridge.sh
source scripts/search.sh
run=fa-experiments-example
suffix=example
label=feedback-analyser.check=$run
network=$run-net
work=$run-work
app=$run:app
bridge=$run-bridge
bridge_token=fixture
app_mounts=()
mode=demo
demo=(--demo)
created_images=()
""" + cleanup + """
start_database
search questions 2
"""], cwd=ROOT, env=env, capture_output=True, text=True, timeout=30)
            return result.returncode, log.read_text().splitlines()

    def test_scratch_roles(self):
        code, calls = self.calls()
        self.assertEqual(code, 0)
        database = next(c for c in calls if "pgvector/pgvector" in c)
        self.assertIn("--name fa-experiments-example-db", database)
        self.assertIn("--label feedback-analyser.check=fa-experiments-example", database)
        self.assertNotIn(" -p ", database)
        self.assertNotIn("--publish", database)
        self.assertIn("-c log_error_verbosity=terse -c log_min_error_statement=panic", database)
        self.assertIn("fa-experiments-example-postgres:/var/lib/postgresql/data", database)
        self.assertTrue(any("volume create --label feedback-analyser.check=fa-experiments-example" in c for c in calls))
        migration = next(c for c in calls if "artisan migrate" in c)
        search = next(c for c in calls if "evaluation:search" in c)
        self.assertIn("--database=migration", migration)
        self.assertIn("DB_USERNAME=feedback_test", search)
        self.assertNotIn("DB_MIGRATION", search)
        self.assertIn("--scratch --first-window --demo", search)
        self.assertIn("--output=/work/questions/search-2.jsonl", search)
        self.assertNotIn("/private", search)
        self.assertIn("MASK_MODEL_MANIFEST_DIR=/work/models", search)

    def test_migration_failure(self):
        code, calls = self.calls("artisan migrate")
        self.assertNotEqual(code, 0)
        self.assertFalse(any("evaluation:search" in c for c in calls))

    def test_cleanup(self):
        for fail in ("", "evaluation:search"):
            with self.subTest(fail=fail):
                code, calls = self.calls(fail)
                self.assertEqual(code, int(bool(fail)))
                for command in ("rm -fv ps-id", "volume rm volume-id", "network rm network-id"):
                    self.assertIn(command, calls)
                for command in ("ps -aq", "network ls -q", "volume ls -q"):
                    self.assertEqual(calls.count(command + " --filter label=feedback-analyser.check=fa-experiments-example"), 2)
