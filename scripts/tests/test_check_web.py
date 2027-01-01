"""The web check script's seeds, run against a stand-in docker that records every call."""
import os
import shutil
import signal
import stat
import subprocess
import tempfile
import time
import unittest

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
SCRIPT = os.path.join(ROOT, "scripts", "check_web.sh")

# Plays a docker that works up to the end-to-end tests, which fail so the run stops there. A seed
# run named by STUB_SEED_HANGS ("first" or "bulk") never answers, as a database that stopped would.
STUB = r"""#!/usr/bin/env bash
echo "$*" >> "$STUB_LOG"
case "$1" in
  inspect)
    case "$*" in
      *State.Running*) echo "false" ;;
      *State.ExitCode*) echo "1" ;;
      *) echo "10.0.0.2" ;;
    esac
    exit 0 ;;
  logs)
    echo "log from ${!#}"
    echo "SITE_ORIGIN is not set; SITE_ORIGIN must be written; TRUSTED_PROXY_HOPS"
    exit 0 ;;
  exec)
    case "$*" in
      *readyz*) echo '{"status":"ok"}' ;;
      *"node -e"*s.bulk*) printf '4 5' ;;
      *"node -e"*) printf '1 2 3' ;;
      *StubBridge::vectorOf*) printf '[0.5]' ;;
      *" php -- "*)
        case "$*" in
          *" php -- 1 2 3") which=first ;;
          *" php -- bulk 4 5") which=bulk ;;
          *" php -- 1 [0.5]") which=themes-first ;;
          *" php -- 4 [0.5]") which=themes-bulk ;;
          *) exit 1 ;;
        esac
        cat > "$STUB_LOG.$which"
        echo "seed $which" >> "$STUB_LOG"
        if [ "${STUB_SEED_FAILS:-}" = "$which" ]; then exit 1; fi
        # The stand-in becomes the sleep, so the bound's signal reaches what holds the output open.
        [ "${STUB_SEED_HANGS:-}" = "$which" ] && exec sleep 600 ;;
      *"--project=chromium"*) exit 1 ;;
    esac
    exit 0 ;;
esac
exit 0
"""


def find_bash():
    """A bash that can run the script from this checkout, or None."""
    bash = shutil.which("bash")
    if bash is None:
        return None
    if os.name == "nt":
        # Only Git Bash shares this file system and PATH; another bash would run elsewhere.
        try:
            kernel = subprocess.run([bash, "-c", "uname -s"], capture_output=True, text=True, timeout=30).stdout
        except (OSError, subprocess.SubprocessError):
            return None
        if not kernel.startswith(("MINGW", "MSYS")):
            return None
    return bash


def kill_tree(process):
    """Stops the script and everything it started, the stand-in's sleep included."""
    if os.name == "nt":
        subprocess.run(["taskkill", "/T", "/F", "/PID", str(process.pid)], capture_output=True, timeout=30)
    else:
        os.killpg(process.pid, signal.SIGKILL)
    process.wait(timeout=30)


BASH = find_bash()
BOUND = 3


@unittest.skipIf(BASH is None, "no bash that can run the script here")
class CheckWebSeedTest(unittest.TestCase):
    def setUp(self):
        self.folder = tempfile.mkdtemp(prefix="check-web-test-")
        self.addCleanup(shutil.rmtree, self.folder, True)
        stub = os.path.join(self.folder, "docker")
        with open(stub, "w", encoding="utf-8", newline="\n") as handle:
            handle.write(STUB)
        os.chmod(stub, os.stat(stub).st_mode | stat.S_IXUSR | stat.S_IXGRP | stat.S_IXOTH)
        self.log = os.path.join(self.folder, "calls.log")

    def run_script(self, **settings):
        env = dict(os.environ)
        for name in list(env):
            if name.startswith(("STUB_", "CHECK_WEB_")) or name == "CHECK_REQUIRE_DOCKER":
                del env[name]
        env["PATH"] = self.folder + os.pathsep + env.get("PATH", "")
        env["STUB_LOG"] = self.log
        env["CHECK_WEB_WAIT_SECONDS"] = "1"
        env["CHECK_WEB_SEED_SECONDS"] = str(BOUND)
        env.update(settings)
        if os.path.exists(self.log):
            os.remove(self.log)
        out_path = os.path.join(self.folder, "out.txt")
        err_path = os.path.join(self.folder, "err.txt")
        began = time.monotonic()
        # Files, not pipes: a hung seed's sleep would hold a pipe open after the script is gone.
        with open(out_path, "w", encoding="utf-8") as out, open(err_path, "w", encoding="utf-8") as err:
            process = subprocess.Popen([BASH, SCRIPT], cwd=ROOT, env=env, stdout=out, stderr=err,
                                       start_new_session=os.name != "nt")
            try:
                returncode = process.wait(timeout=60)
            except subprocess.TimeoutExpired:
                kill_tree(process)
                returncode = None
        took = time.monotonic() - began
        with open(out_path, encoding="utf-8") as handle:
            stdout = handle.read()
        with open(err_path, encoding="utf-8") as handle:
            stderr = handle.read()
        with open(self.log, encoding="utf-8") as handle:
            calls = [line.rstrip("\n") for line in handle]
        self.assertIsNotNone(returncode, f"the script did not finish within 60s\n{stderr}")
        return subprocess.CompletedProcess([SCRIPT], returncode, stdout, stderr), calls, took

    def test_seeds_that_answer_are_given_the_seed_file_and_the_run_goes_on(self):
        done, calls, _ = self.run_script()
        self.assertIn("-- web: end-to-end tests\n", done.stdout)
        self.assertIn("the end-to-end tests failed", done.stderr)
        self.assertNotIn("could not be stored", done.stderr)
        seeds = [call for call in calls if call.startswith("seed ")]
        self.assertEqual(seeds, ["seed first", "seed bulk", "seed themes-first", "seed themes-bulk"])
        for which in ("first", "bulk", "themes-first", "themes-bulk"):
            path = "web/e2e/seed_themes.php" if which.startswith("themes-") else "app/tests/E2e/seed_comments.php"
            with open(os.path.join(ROOT, path), "rb") as expected, open(f"{self.log}.{which}", "rb") as received:
                self.assertEqual(received.read(), expected.read(), which)

    def test_a_failed_theme_seed_stops_the_run_and_dumps_the_logs(self):
        done, calls, _ = self.run_script(STUB_SEED_FAILS="themes-first")
        self.assertNotEqual(done.returncode, 0)
        self.assertIn("the themes for workspace 1 could not be stored", done.stderr)
        self.assertNotIn("seed themes-bulk", calls)
        self.assertNotIn("-- web: end-to-end tests", done.stdout)
        for service in ("front", "app", "worker", "bridge", "web"):
            self.assertRegex(done.stderr, rf"(?m)^log from fa-web-check-[a-f0-9]+-{service}$")

    def test_a_seed_that_never_answers_fails_the_run_within_its_bound(self):
        for which in ("first", "bulk"):
            with self.subTest(which):
                done, calls, took = self.run_script(STUB_SEED_HANGS=which)
                self.assertNotEqual(done.returncode, 0)
                self.assertIn(f"storing the comments for the comment pages took more than {BOUND}s", done.stderr)
                self.assertIn("the comments for the comment pages could not be stored", done.stderr)
                self.assertNotIn("-- web: end-to-end tests\n", done.stdout)
                self.assertLess(took, 60)
                self.assertEqual(len([call for call in calls if call.startswith("seed ")]), 1 if which == "first" else 2)


if __name__ == "__main__":
    unittest.main()
