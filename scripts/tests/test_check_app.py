"""The app check script, run against a stand-in docker that records every call."""
import os
import re
import shutil
import stat
import subprocess
import tempfile
import unittest

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
SCRIPT = os.path.join(ROOT, "scripts", "check_app.sh")

# Plays a docker that works, or one that fails where the STUB_* variables say.
STUB = r"""#!/usr/bin/env bash
echo "$*" >> "$STUB_LOG"
fail_cleanup="${STUB_FAIL_CLEANUP:-0}"
case "$1" in
  info)
    [ "${STUB_NO_DAEMON:-0}" = "1" ] && exit 1
    exit 0 ;;
  build)
    exit 0 ;;
  network)
    case "$2" in
      create) echo "network-id" ;;
      rm) [ "$fail_cleanup" = "1" ] && exit 1 ;;
      ls) [ "$fail_cleanup" = "1" ] && echo "left-network" ;;
    esac
    exit 0 ;;
  run)
    case " $* " in
      *" --detach "*) echo "container-id"; exit 0 ;;
    esac
    if [ -n "${STUB_FAIL_STEP:-}" ]; then
      case "$*" in
        *"$STUB_FAIL_STEP"*) echo "step failed on purpose" >&2; exit 1 ;;
      esac
    fi
    exit 0 ;;
  exec)
    case "$*" in
      *cgi-fcgi*)
        if [ "${STUB_BAD_HEALTH:-0}" = "1" ]; then
          printf 'Status: 503 Service Unavailable\r\n\r\n{"status":"unavailable"}'
        else
          printf 'Content-Type: application/json\r\n\r\n{"status":"ok"}'
        fi ;;
      *"select count"*) echo "5" ;;
    esac
    exit 0 ;;
  ps)
    [ "$fail_cleanup" = "1" ] && echo "left-container"
    exit 0 ;;
  images)
    [ "$fail_cleanup" = "1" ] && echo "left-image"
    exit 0 ;;
  rm|image)
    [ "$fail_cleanup" = "1" ] && exit 1
    exit 0 ;;
  logs)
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


BASH = find_bash()


@unittest.skipIf(BASH is None, "no bash that can run the script here")
class CheckAppScriptTest(unittest.TestCase):
    def setUp(self):
        self.folder = tempfile.mkdtemp(prefix="check-app-test-")
        self.addCleanup(shutil.rmtree, self.folder, True)
        stub = os.path.join(self.folder, "docker")
        with open(stub, "w", encoding="utf-8", newline="\n") as handle:
            handle.write(STUB)
        os.chmod(stub, os.stat(stub).st_mode | stat.S_IXUSR | stat.S_IXGRP | stat.S_IXOTH)
        self.log = os.path.join(self.folder, "calls.log")

    def run_script(self, **settings):
        env = dict(os.environ)
        for name in list(env):
            if name.startswith("STUB_") or name in ("CHECK_REQUIRE_DOCKER", "CHECK_APP_WAIT_SECONDS"):
                del env[name]
        env["PATH"] = self.folder + os.pathsep + env.get("PATH", "")
        env["STUB_LOG"] = self.log
        env["CHECK_APP_WAIT_SECONDS"] = "1"
        env.update(settings)
        if os.path.exists(self.log):
            os.remove(self.log)
        done = subprocess.run([BASH, SCRIPT], cwd=ROOT, env=env, capture_output=True, text=True, timeout=300)
        calls = []
        if os.path.exists(self.log):
            with open(self.log, encoding="utf-8") as handle:
                calls = [line.rstrip("\n") for line in handle]
        return done, calls

    @staticmethod
    def created(calls):
        """Every name the run gave to something it created."""
        names = set()
        for call in calls:
            words = call.split()
            if words[:2] == ["network", "create"]:
                names.add(words[-1])
            if words[0] == "run" and "--name" in words:
                names.add(words[words.index("--name") + 1])
            if words[0] == "build" and "--tag" in words:
                names.add(words[words.index("--tag") + 1])
        return names

    @staticmethod
    def removed(calls):
        """Every target of a removal."""
        targets = []
        for call in calls:
            words = call.split()
            if words[0] == "rm" or words[:2] in (["network", "rm"], ["image", "rm"]):
                targets.extend(word for word in words[1:] if not word.startswith("-") and word != "rm")
        return targets

    def test_a_passing_run_exits_zero_and_removes_exactly_what_it_created(self):
        done, calls = self.run_script()
        self.assertEqual(done.returncode, 0, done.stdout + done.stderr)
        self.assertIn("-- app: passed", done.stdout)
        created = self.created(calls)
        self.assertEqual(len(created), 5, created)
        self.assertEqual(sorted(self.removed(calls)), sorted(created))

    def test_every_name_carries_one_random_suffix_that_differs_between_runs(self):
        suffixes = []
        for _ in range(2):
            done, calls = self.run_script()
            self.assertEqual(done.returncode, 0, done.stdout + done.stderr)
            found = {re.match(r"fa-app-check-([0-9a-f]{12})(?:[:-]|$)", name) for name in self.created(calls)}
            self.assertNotIn(None, found)
            run_suffixes = {match.group(1) for match in found}
            self.assertEqual(len(run_suffixes), 1, run_suffixes)
            suffixes.append(run_suffixes.pop())
        self.assertNotEqual(suffixes[0], suffixes[1])

    def test_everything_created_is_labelled_and_looked_up_by_that_label(self):
        done, calls = self.run_script()
        self.assertEqual(done.returncode, 0, done.stdout + done.stderr)
        creating = [c for c in calls if c.startswith(("build ", "network create ", "run "))]
        labels = set()
        for call in creating:
            match = re.search(r"--label (feedback-analyser\.check=fa-app-check-[0-9a-f]{12})(?: |$)", call)
            self.assertIsNotNone(match, call)
            labels.add(match.group(1))
        self.assertEqual(len(labels), 1)
        label = labels.pop()
        for listing in ("ps -aq", "network ls -q", "images -q"):
            self.assertTrue(any(c.startswith(listing) and c.endswith(f"label={label}") for c in calls), listing)

    def test_no_port_is_published_and_nothing_is_mounted_from_the_host(self):
        _, calls = self.run_script()
        for call in calls:
            words = call.split()
            for flag in ("-p", "--publish", "-P", "--publish-all", "-v", "--volume", "--mount"):
                if words[0] == "run":
                    self.assertNotIn(flag, words, call)

    def test_a_failing_step_exits_non_zero_and_still_cleans_up(self):
        done, calls = self.run_script(STUB_FAIL_STEP="vendor/bin/pest")
        self.assertNotEqual(done.returncode, 0)
        self.assertNotIn("-- app: passed", done.stdout)
        self.assertFalse(any("production" in c for c in calls if c.startswith("build ")), "went on after the failure")
        self.assertEqual(sorted(self.removed(calls)), sorted(self.created(calls)))

    def test_the_tests_run_with_every_fail_on_flag(self):
        _, calls = self.run_script()
        pest = [c for c in calls if "vendor/bin/pest" in c]
        self.assertEqual(len(pest), 1)
        for flag in ("--fail-on-skipped", "--fail-on-incomplete", "--fail-on-risky", "--fail-on-warning"):
            self.assertIn(flag, pest[0])
        self.assertIn("DB_DATABASE=feedback_test", pest[0])

    def test_a_production_image_that_does_not_answer_fails_the_run(self):
        done, calls = self.run_script(STUB_BAD_HEALTH="1")
        self.assertNotEqual(done.returncode, 0)
        self.assertIn("did not answer 200", done.stderr)
        self.assertEqual(sorted(self.removed(calls)), sorted(self.created(calls)))

    def test_the_production_image_is_built_booted_and_probed(self):
        done, calls = self.run_script()
        self.assertEqual(done.returncode, 0, done.stdout + done.stderr)
        builds = [c for c in calls if c.startswith("build ")]
        self.assertEqual(len(builds), 2)
        self.assertIn("--target check", builds[0])
        self.assertNotIn("--target", builds[1])
        boot = [c for c in calls if c.startswith("run ") and "MIGRATE_ON_START=1" in c]
        self.assertEqual(len(boot), 1)
        self.assertIn("APP_ENV=production", boot[0])
        self.assertIn("DB_DATABASE=feedback_boot_test", boot[0])
        probes = [c for c in calls if "cgi-fcgi" in c]
        self.assertTrue(any("REQUEST_URI=/readyz" in c for c in probes))
        self.assertTrue(any("REQUEST_URI=/healthz" in c for c in probes))

    def test_a_failed_clean_up_after_a_pass_is_reported_and_fails_the_run(self):
        done, _ = self.run_script(STUB_FAIL_CLEANUP="1")
        self.assertEqual(done.returncode, 1, done.stdout + done.stderr)
        self.assertIn("-- app: passed", done.stdout)
        self.assertIn("left behind", done.stderr)
        for leftover in ("left-container", "left-network", "left-image"):
            self.assertIn(leftover, done.stderr)

    def test_a_failed_clean_up_keeps_the_status_of_a_failed_check(self):
        done, _ = self.run_script(STUB_FAIL_CLEANUP="1", STUB_FAIL_STEP="vendor/bin/pint")
        self.assertNotEqual(done.returncode, 0)
        self.assertIn("left behind", done.stderr)

    def test_without_docker_the_step_is_skipped_unless_required(self):
        done, calls = self.run_script(STUB_NO_DAEMON="1")
        self.assertEqual(done.returncode, 0)
        self.assertIn("skipped: docker not found", done.stdout)
        self.assertEqual(calls, ["info"])

        done, _ = self.run_script(STUB_NO_DAEMON="1", CHECK_REQUIRE_DOCKER="1")
        self.assertEqual(done.returncode, 1)
        self.assertIn("CHECK_REQUIRE_DOCKER=1", done.stderr)


class AppBuildFilesTest(unittest.TestCase):
    def read(self, *parts):
        with open(os.path.join(ROOT, *parts), encoding="utf-8") as handle:
            return handle.read()

    def test_the_build_context_leaves_out_storage_content_and_local_settings(self):
        lines = [line.strip() for line in self.read("app", ".dockerignore").splitlines()]
        self.assertIn("storage/**", lines)
        self.assertIn("!storage/**/.gitignore", lines)
        self.assertIn(".env*", lines)
        self.assertIn("!.env.example", lines)
        # A negation must come after the pattern it carves out of.
        self.assertLess(lines.index("storage/**"), lines.index("!storage/**/.gitignore"))
        self.assertLess(lines.index(".env*"), lines.index("!.env.example"))

    def test_the_database_image_is_the_pinned_one(self):
        self.assertIn('POSTGRES_IMAGE="pgvector/pgvector:0.8.7-pg16"', self.read("scripts", "check_app.sh"))

    def test_the_manifest_requires_a_php_the_lock_file_can_install(self):
        self.assertIn('"php": "^8.4.1"', self.read("app", "composer.json"))


if __name__ == "__main__":
    unittest.main()
