"""The demo seed script, run against a stand-in docker, Python and rm that record every call, and a stand-in tee."""
import json
import os
import re
import shutil
import stat
import subprocess
import tempfile
import unittest

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
SCRIPT = os.path.join(ROOT, "scripts", "demo_seed.sh")
PINNED = "bitext-customer-support/Bitext_Sample_Customer_Support_Training_Dataset_27K_responses-v11.csv"
CONTENT = "instruction,category,intent,flags,response\nstand-in row,ORDER,cancel_order,B,stand-in reply\n"
REPLACED = "instruction,category,intent,flags,response\nreplaced row,ORDER,cancel_order,B,replaced reply\n"

# Plays docker compose for a running stack, or one that fails where the STUB_* variables say.
DOCKER = r"""#!/usr/bin/env bash
echo "docker $*" >> "$STUB_LOG"
[ "$1" = "compose" ] || exit 0
shift
case "$1" in
  ps)
    [ "${STUB_NOT_RUNNING:-0}" = "1" ] || echo "app-container-id"
    exit 0 ;;
  exec)
    case "$*" in
      *"demo:seed"*)
        cat > "$STUB_STREAMED"
        echo "workspace 7, source 8, import 9: 10 rows sent, status queued"
        [ -n "${STUB_SEED_SAYS:-}" ] && echo "$STUB_SEED_SAYS" >&2
        exit "${STUB_SEED_STATUS:-0}" ;;
    esac ;;
esac
exit 0
"""

# Plays Python for the script: the version probe passes, the fetch writes the pinned file or fails
# as on a mismatch, and the verify records what it was given to check.
PYTHON = r"""#!/usr/bin/env bash
[ "$1" = "-c" ] && exit 0
echo "python $*" >> "$STUB_LOG"
case "$2" in
  fetch)
    if [ "${STUB_FETCH_FAIL:-0}" = "1" ]; then
      echo "FAILED           pinned file: sha256 differs from the pin"
      exit 1
    fi
    mkdir -p "$FEEDBACK_DATA_DIR/bitext-customer-support"
    printf '%s' "$STUB_CONTENT" > "$FEEDBACK_DATA_DIR/$STUB_PINNED"
    exit 0 ;;
  verify)
    dir=""
    while [ "$#" -gt 0 ]; do
      [ "$1" = "--data-dir" ] && dir="$2"
      shift
    done
    printf '%s' "$dir" > "$STUB_VERIFIED_DIR"
    cat "$dir/$STUB_PINNED" > "$STUB_VERIFIED"
    stat -c '%a' "$dir/$STUB_PINNED" > "$STUB_VERIFIED_MODE" 2>/dev/null || true
    # Another process replaces the shared cache just after the check.
    [ -n "${STUB_REPLACE_CACHE:-}" ] && printf '%s' "$STUB_REPLACE_CACHE" > "$FEEDBACK_DATA_DIR/$STUB_PINNED"
    if [ "${STUB_VERIFY_FAIL:-0}" = "1" ]; then
      echo "MISMATCH sha256   $STUB_PINNED"
      exit 1
    fi
    exit 0 ;;
esac
exit 0
"""

# Plays rm: the real one, unless the run is told it fails.
RM = r"""#!/usr/bin/env bash
echo "rm $*" >> "$STUB_LOG"
[ "${STUB_FAIL_RM:-0}" = "1" ] && exit 1
PATH=/usr/bin:/bin exec rm "$@"
"""

# Plays tee: the real one, unless the run is told it fails. Then the whole output still reaches the
# file, so a script that ignores the failure would read a complete result from it.
TEE = r"""#!/usr/bin/env bash
if [ "${STUB_FAIL_TEE:-0}" = "1" ]; then
  cat > "$1"
  exit 1
fi
PATH=/usr/bin:/bin exec tee "$@"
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


BASH = find_bash()


def posix(path):
    return path.replace("\\", "/")


@unittest.skipIf(BASH is None, "no bash that can run the script here")
class DemoSeedScriptTest(unittest.TestCase):
    def setUp(self):
        self.folder = tempfile.mkdtemp(prefix="demo-seed-test-")
        self.addCleanup(shutil.rmtree, self.folder, True)
        self.bin = os.path.join(self.folder, "bin")
        os.mkdir(self.bin)
        for name, body in (("docker", DOCKER), ("python3", PYTHON), ("python", PYTHON), ("rm", RM), ("tee", TEE)):
            path = os.path.join(self.bin, name)
            with open(path, "w", encoding="utf-8", newline="\n") as handle:
                handle.write(body)
            os.chmod(path, os.stat(path).st_mode | stat.S_IXUSR | stat.S_IXGRP | stat.S_IXOTH)
        self.log = os.path.join(self.folder, "calls.log")
        self.streamed = os.path.join(self.folder, "streamed.csv")
        self.verified = os.path.join(self.folder, "verified.csv")
        self.verified_dir = os.path.join(self.folder, "verified-dir")
        self.verified_mode = os.path.join(self.folder, "verified-mode")
        self.data = os.path.join(self.folder, "data")
        # The script's own temporary folder goes here, so a test can see it is gone.
        self.tmp = os.path.join(self.folder, "tmp")
        os.mkdir(self.tmp)
        # Git Bash spells a drive path its own way, so a path is told by its part under the test's folder.
        self.under_tmp = os.path.basename(self.folder) + "/tmp/"

    def run_script(self, *args, **settings):
        # Nothing of the calling shell's own settings reaches these runs.
        env = {name: value for name, value in os.environ.items()
               if not name.startswith(("STUB_", "DEMO_SEED_", "COMPOSE_", "FEEDBACK_DATA_DIR"))}
        env["PATH"] = self.bin + os.pathsep + env.get("PATH", "")
        env["STUB_LOG"] = self.log
        env["STUB_STREAMED"] = posix(self.streamed)
        env["STUB_VERIFIED"] = posix(self.verified)
        env["STUB_VERIFIED_DIR"] = posix(self.verified_dir)
        env["STUB_VERIFIED_MODE"] = posix(self.verified_mode)
        env["STUB_CONTENT"] = CONTENT
        env["STUB_PINNED"] = PINNED
        env["FEEDBACK_DATA_DIR"] = posix(self.data)
        env["TMPDIR"] = posix(self.tmp)
        env.update(settings)
        for path in (self.log, self.streamed, self.verified, self.verified_dir, self.verified_mode):
            if os.path.exists(path):
                os.remove(path)
        # The stubs never wait, so a run that does not end within this is a fault of the script.
        done = subprocess.run([BASH, SCRIPT, *args], cwd=ROOT, env=env, capture_output=True, text=True, timeout=120)
        calls = []
        if os.path.exists(self.log):
            with open(self.log, encoding="utf-8") as handle:
                calls = [line.rstrip("\n") for line in handle]
        return done, calls

    @staticmethod
    def step(calls, pattern):
        """The place of the first call that matches, or -1."""
        for place, call in enumerate(calls):
            if re.search(pattern, call):
                return place
        return -1

    def read(self, path):
        with open(path, encoding="utf-8") as handle:
            return handle.read()

    def assert_nothing_written_into_the_container(self, calls):
        docker = [call for call in calls if call.startswith("docker")]
        for call in docker:
            self.assertNotRegex(call, r"docker cp|cat >|tee |rm |/tmp/", call)
        self.assertTrue(all(re.match(r"^docker compose (ps --status running --quiet app|exec -T app php artisan demo:seed )", call)
                            for call in docker), docker)

    def assert_local_copy_removed(self):
        self.assertEqual(os.listdir(self.tmp), [])

    def test_runs_the_steps_in_order_and_streams_the_checked_copy(self):
        done, calls = self.run_script("--owner", "maintainer@example.test", "--rows", "500")

        self.assertEqual(done.returncode, 0, done.stderr)
        fetch = self.step(calls, r"^python scripts/fetch_data\.py fetch --only bitext-customer-support$")
        verify = self.step(calls, r"^python scripts/fetch_data\.py verify --only bitext-customer-support --require-all --data-dir ")
        running = self.step(calls, r"^docker compose ps --status running --quiet app$")
        seed = self.step(calls, r"demo:seed")
        self.assertTrue(0 <= fetch < verify < running < seed, calls)
        self.assertEqual(calls[seed], "docker compose exec -T app php artisan demo:seed --owner=maintainer@example.test "
                         "--file=- --wait --wait-seconds=1800 --rows=500")
        # The copy checked was a private one, under the run's TMPDIR, not the shared cache.
        checked = self.read(self.verified_dir)
        self.assertRegex(checked, re.escape(self.under_tmp) + r"demo-seed\.[^/]+/data$")
        if os.name != "nt":
            self.assertEqual(self.read(self.verified_mode).strip(), "600")
        # The bytes streamed into the command are the bytes checked.
        self.assertEqual(self.read(self.verified), CONTENT)
        self.assertEqual(self.read(self.streamed), CONTENT)
        self.assert_nothing_written_into_the_container(calls)
        self.assert_local_copy_removed()
        self.assertIn("demo seed done", done.stdout)

    def test_streams_the_checked_bytes_when_the_cache_is_replaced_after_the_check(self):
        done, calls = self.run_script("--owner", "maintainer@example.test", STUB_REPLACE_CACHE=REPLACED)

        self.assertEqual(done.returncode, 0, done.stderr)
        self.assertEqual(self.read(os.path.join(self.data, PINNED)), REPLACED)
        self.assertEqual(self.read(self.streamed), CONTENT)

    def test_leaves_the_number_of_rows_to_the_command_when_none_is_given(self):
        done, calls = self.run_script("--owner=maintainer@example.test")

        self.assertEqual(done.returncode, 0, done.stderr)
        seed = calls[self.step(calls, r"demo:seed")]
        self.assertNotIn("--rows", seed)
        self.assertTrue(seed.endswith("--wait --wait-seconds=1800"), seed)

    def test_a_fetch_that_does_not_match_its_pin_stops_before_anything_runs_in_the_stack(self):
        done, calls = self.run_script("--owner", "maintainer@example.test", STUB_FETCH_FAIL="1")

        self.assertNotEqual(done.returncode, 0)
        self.assertIn("SHA-256", done.stderr)
        self.assertEqual([call for call in calls if call.startswith("docker")], [])

    def test_a_private_copy_that_does_not_match_its_pin_stops_before_any_docker_call(self):
        done, calls = self.run_script("--owner", "maintainer@example.test", STUB_VERIFY_FAIL="1")

        self.assertEqual(done.returncode, 1)
        self.assertIn("private copy", done.stderr)
        self.assertEqual([call for call in calls if call.startswith("docker")], [])
        self.assert_local_copy_removed()

    def test_a_stack_without_a_running_app_stops_before_the_seed(self):
        done, calls = self.run_script("--owner", "maintainer@example.test", STUB_NOT_RUNNING="1")

        self.assertNotEqual(done.returncode, 0)
        self.assertIn("not running", done.stderr)
        self.assertEqual(self.step(calls, r"exec"), -1, calls)
        self.assert_local_copy_removed()

    def test_removes_the_local_copy_on_every_exit_and_writes_nothing_into_the_container(self):
        for name, settings in (
            ("success", {}),
            ("seed failed", {"STUB_SEED_STATUS": "1"}),
            ("paused", {"STUB_SEED_STATUS": "3"}),
            ("time limit", {"STUB_SEED_STATUS": "4"}),
            ("check failed", {"STUB_VERIFY_FAIL": "1"}),
        ):
            with self.subTest(name):
                done, calls = self.run_script("--owner", "maintainer@example.test", **settings)
                self.assert_local_copy_removed()
                self.assert_nothing_written_into_the_container(calls)
                self.assertRegex(calls[-1], r"^rm -rf -- \S*" + re.escape(self.under_tmp) + r"demo-seed\.")
                if settings:
                    self.assertNotEqual(done.returncode, 0)

    def test_a_local_copy_that_cannot_be_removed_is_reported_and_fails_the_run(self):
        done, calls = self.run_script("--owner", "maintainer@example.test", STUB_FAIL_RM="1")

        self.assertEqual(done.returncode, 1)
        self.assertIn("could not be removed", done.stderr)
        left = os.listdir(self.tmp)
        self.assertEqual(len(left), 1, left)
        self.assertIn(self.under_tmp + left[0] + " could not be removed", done.stderr)

    def test_bounds_the_wait_by_a_time_limit(self):
        for args, settings, limit in (
            ((), {}, "1800"),
            ((), {"DEMO_SEED_TIMEOUT": "60"}, "60"),
            (("--timeout", "90"), {"DEMO_SEED_TIMEOUT": "60"}, "90"),
            (("--timeout=45",), {}, "45"),
        ):
            with self.subTest(args=args, settings=settings):
                done, calls = self.run_script("--owner", "maintainer@example.test", *args, **settings)
                self.assertEqual(done.returncode, 0, done.stderr)
                self.assertIn(f"--wait-seconds={limit}", calls[self.step(calls, r"demo:seed")])

    def test_reports_a_wait_past_the_time_limit(self):
        done, calls = self.run_script("--owner", "maintainer@example.test", "--timeout", "30", STUB_SEED_STATUS="4")

        self.assertEqual(done.returncode, 4)
        self.assertIn("did not end within 30 seconds", done.stderr)

    def test_says_an_import_paused_for_the_bridge_goes_on_by_itself(self):
        done, calls = self.run_script("--owner", "maintainer@example.test", STUB_SEED_STATUS="3",
                                      STUB_SEED_SAYS="import 9 is paused: masking waits for the bridge")

        self.assertEqual(done.returncode, 3)
        self.assertIn("masking is paused for the bridge", done.stderr)
        self.assertIn("goes on by itself", done.stderr)
        self.assertNotIn("held for review", done.stderr)
        self.assertNotIn("demo seed done", done.stdout)

    def test_says_a_held_row_needs_a_person(self):
        done, calls = self.run_script("--owner", "maintainer@example.test", STUB_SEED_STATUS="3",
                                      STUB_SEED_SAYS="import 9 is held: masking waits for a person to skip or resume line 3")

        self.assertEqual(done.returncode, 3)
        self.assertIn("a row is held for review", done.stderr)
        self.assertIn("skips or resumes", done.stderr)
        self.assertNotIn("goes on by itself", done.stderr)
        self.assertNotIn("demo seed done", done.stdout)

    def test_a_failed_capture_is_reported_and_its_output_is_never_read(self):
        for status, says, expected in (
            ("0", "", 1),
            ("3", "import 9 is held: masking waits for a person to skip or resume line 3", 3),
            ("3", "import 9 is paused: masking waits for the bridge", 3),
        ):
            with self.subTest(status=status, says=says):
                done, calls = self.run_script("--owner", "maintainer@example.test", STUB_FAIL_TEE="1",
                                              STUB_SEED_STATUS=status, STUB_SEED_SAYS=says)

                self.assertEqual(done.returncode, expected, done.stderr)
                self.assertIn("output could not be kept", done.stderr)
                self.assertIn(f"the command itself exited {status}", done.stderr)
                self.assertNotIn("demo seed done", done.stdout)
                self.assertNotIn("held for review", done.stderr)
                self.assertNotIn("paused for the bridge", done.stderr)
                self.assertNotIn("paused or held", done.stderr)
                self.assert_local_copy_removed()

    def test_refuses_bad_arguments_before_anything_runs(self):
        for args in (
            (),
            ("--owner",),
            ("--owner", "maintainer@example.test", "--rows", "0"),
            ("--owner", "maintainer@example.test", "--rows", "ten"),
            ("--owner", "maintainer@example.test", "--rows", "-5"),
            ("--owner", "maintainer@example.test", "--timeout", "0"),
            ("--owner", "maintainer@example.test", "--timeout", "1h"),
            ("--owner", "maintainer@example.test", "--colour"),
        ):
            with self.subTest(args=args):
                done, calls = self.run_script(*args)
                self.assertEqual(done.returncode, 2, done.stderr)
                self.assertEqual(calls, [])
                self.assert_local_copy_removed()


class DemoSeedPinTest(unittest.TestCase):
    """The command's pin and the dataset pin are one pin: neither may change alone."""

    def test_the_command_pins_the_file_that_the_dataset_pin_records(self):
        with open(os.path.join(ROOT, "eval", "pins", "datasets.json"), encoding="utf-8") as handle:
            datasets = json.load(handle)["datasets"]
        (dataset,) = [d for d in datasets if d["id"] == "bitext-customer-support"]
        (pinned,) = [f for f in dataset["files"] if f["path"] == PINNED]

        with open(os.path.join(ROOT, "app", "app", "Demo", "BitextSample.php"), encoding="utf-8") as handle:
            source = handle.read()
        size = re.findall(r"^\s*public const int PINNED_BYTES = (\d+);$", source, re.M)
        sha256 = re.findall(r"^\s*public const string PINNED_SHA256 = '([0-9a-f]{64})';$", source, re.M)

        self.assertEqual(size, [str(pinned["bytes"])])
        self.assertEqual(sha256, [pinned["sha256"]])


if __name__ == "__main__":
    unittest.main()
