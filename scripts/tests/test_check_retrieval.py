import os
import re
import shutil
import subprocess
import tempfile
import unittest

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
SCRIPT = os.path.join(ROOT, "scripts", "check_retrieval.sh")
PACKAGE = os.path.join(ROOT, "packages", "retrieval")
BASH = shutil.which("bash")

# Stands in for docker: logs each call, remembers what exists, and fails where the test asks.
STUB = r"""#!/usr/bin/env bash
echo "$*" >> "$STUB_LOG"
last="${!#}"
named() { local flag="$1"; shift; while [ "$#" -gt 1 ]; do [ "$1" = "$flag" ] && { echo "$2"; return; }; shift; done; }
key() { echo "$STUB_STATE/$(echo "$1" | tr ':/' '__')"; }
fail_on() { [ -n "$1" ] && [[ "$2" == *"$1"* ]]; }
case "$1 ${2:-}" in
  "info ") [ "${STUB_NO_DAEMON:-0}" = "1" ] && exit 1 ;;
  "container inspect" | "network inspect" | "image inspect")
    if [ "${STUB_INSPECT_BROKEN:-0}" = "1" ]; then echo "Cannot connect to the Docker daemon" >&2; exit 1; fi
    if [ ! -e "$(key "$last")" ]; then echo "Error response from daemon: No such object: $last" >&2; exit 1; fi ;;
  "build "*)
    [ "${STUB_FAIL_BUILD:-0}" = "1" ] && exit 5
    touch "$(key "$(named --tag "$@")")" ;;
  "network create") touch "$(key "$3")" ;;
  "rm "* | "network rm" | "image rm")
    [ "${STUB_FAIL_CLEANUP:-0}" = "1" ] && exit 1
    rm -f "$(key "$last")" ;;
  "run "*)
    name="$(named --name "$@")"
    if [ "$2" = "--detach" ] || [ "${STUB_KEEP_RUNNER:-0}" = "1" ]; then touch "$(key "$name")"; fi
    fail_on "${STUB_FAIL_STEP:-}" "$*" && exit 7 ;;
esac
exit 0
"""

NAME = re.compile(r"retrieval-check-\d+-\d+-[0-9a-f]{12}")


@unittest.skipIf(BASH is None, "bash is not on the path")
class CheckRetrievalScript(unittest.TestCase):
    def run_script(self, **flags):
        with tempfile.TemporaryDirectory() as folder:
            stub = os.path.join(folder, "docker")
            with open(stub, "w", encoding="utf-8", newline="\n") as handle:
                handle.write(STUB)
            os.chmod(stub, 0o755)
            state = os.path.join(folder, "state")
            os.mkdir(state)
            log = os.path.join(folder, "calls.log")
            env = dict(os.environ)
            env.pop("CHECK_REQUIRE_DOCKER", None)
            env.update({
                "PATH": folder + os.pathsep + env.get("PATH", ""),
                "STUB_LOG": log.replace("\\", "/"),
                "STUB_STATE": state.replace("\\", "/"),
            })
            env.update({name: str(value) for name, value in flags.items()})
            done = subprocess.run([BASH, SCRIPT], capture_output=True, text=True, env=env, timeout=120)
            calls = []
            if os.path.exists(log):
                with open(log, encoding="utf-8") as handle:
                    calls = handle.read().splitlines()
            remaining = sorted(os.listdir(state))
        return done, calls, remaining

    def test_passing_run_removes_exactly_what_it_made(self):
        done, calls, remaining = self.run_script()
        self.assertEqual(done.returncode, 0, done.stderr)
        self.assertIn("retrieval checks passed", done.stdout)
        self.assertEqual(done.stderr, "")
        self.assertEqual(remaining, [])
        names = set(NAME.findall("\n".join(calls)))
        self.assertEqual(len(names), 1, calls)
        project = names.pop()
        self.assertIn(f"rm -f -v {project}-db", calls)
        self.assertIn(f"network rm {project}-net", calls)
        self.assertIn(f"image rm retrieval-check:{project}", calls)
        # The runner removes itself, so it is inspected and not removed a second time.
        self.assertNotIn(f"rm -f -v {project}-run", calls)
        self.assertEqual(sum(1 for call in calls if call.startswith("run --rm ")), 5)
        self.assertFalse(any(" -p " in call or "--publish" in call for call in calls))

    def test_names_carry_a_random_part(self):
        first = set(NAME.findall("\n".join(self.run_script()[1])))
        second = set(NAME.findall("\n".join(self.run_script()[1])))
        self.assertEqual(len(first), 1)
        self.assertEqual(len(second), 1)
        self.assertNotEqual(first.pop().rsplit("-", 1)[1], second.pop().rsplit("-", 1)[1])

    def test_failed_cleanup_fails_a_run_whose_checks_passed(self):
        done, _, remaining = self.run_script(STUB_FAIL_CLEANUP=1)
        self.assertEqual(done.returncode, 1)
        self.assertIn("retrieval checks passed", done.stdout)
        self.assertIn("clean-up incomplete", done.stderr)
        for kind in ("container:", "network:", "image:"):
            self.assertIn(kind, done.stderr)
        self.assertEqual(len(remaining), 3)

    def test_a_surviving_runner_is_removed(self):
        done, calls, remaining = self.run_script(STUB_KEEP_RUNNER=1)
        self.assertEqual(done.returncode, 0, done.stderr)
        self.assertTrue(any(call.startswith("rm -f -v ") and call.endswith("-run") for call in calls))
        self.assertEqual(remaining, [])

    def test_a_failed_inspection_is_reported_as_possibly_left(self):
        done, calls, _ = self.run_script(STUB_INSPECT_BROKEN=1)
        self.assertEqual(done.returncode, 1)
        self.assertIn("retrieval checks passed", done.stdout)
        self.assertEqual(done.stderr.count("(could-not-be-inspected)"), 4, done.stderr)
        self.assertIn("-run(could-not-be-inspected)", done.stderr)
        self.assertFalse(any(call.startswith(("rm ", "network rm", "image rm")) for call in calls))

    def test_failed_step_fails_the_run_and_still_cleans_up(self):
        done, calls, remaining = self.run_script(STUB_FAIL_STEP="phpstan")
        self.assertEqual(done.returncode, 7)
        self.assertNotIn("retrieval checks passed", done.stdout)
        self.assertEqual(remaining, [])
        self.assertFalse(any("phpunit" in call for call in calls))

    def test_failed_step_keeps_its_status_when_cleanup_fails_too(self):
        done, _, _ = self.run_script(STUB_FAIL_STEP="phpstan", STUB_FAIL_CLEANUP=1)
        self.assertEqual(done.returncode, 7)
        self.assertIn("clean-up incomplete", done.stderr)

    def test_failed_build_reports_nothing_as_left_and_removes_nothing(self):
        done, calls, _ = self.run_script(STUB_FAIL_BUILD=1)
        self.assertEqual(done.returncode, 5)
        self.assertNotIn("clean-up incomplete", done.stderr)
        self.assertFalse(any(call.startswith(("network rm", "rm ", "image rm")) for call in calls), calls)
        # Only the image was ever tried, so only the image is looked at.
        self.assertEqual([call.split()[0] for call in calls if " inspect " in call], ["image"])

    def test_missing_docker_is_a_skip(self):
        done, calls, _ = self.run_script(STUB_NO_DAEMON=1)
        self.assertEqual(done.returncode, 0)
        self.assertIn("skipped", done.stdout)
        self.assertEqual(calls, ["info"])

    def test_missing_docker_fails_when_docker_is_required(self):
        done, calls, _ = self.run_script(STUB_NO_DAEMON=1, CHECK_REQUIRE_DOCKER=1)
        self.assertEqual(done.returncode, 1)
        self.assertEqual(calls, ["info"])


class CheckImageContext(unittest.TestCase):
    def lines(self, name):
        with open(os.path.join(PACKAGE, name), encoding="utf-8") as handle:
            return [line.strip() for line in handle if line.strip() and not line.lstrip().startswith("#")]

    def test_the_build_context_is_an_allow_list(self):
        rules = self.lines(".dockerignore")
        self.assertEqual(rules[0], "*")
        allowed = [rule for rule in rules if rule.startswith("!")]
        self.assertEqual(
            sorted(allowed),
            sorted(["!composer.json", "!composer.lock", "!phpstan.neon.dist", "!phpunit.xml.dist",
                    "!pint.json", "!config/", "!database/", "!src/", "!tests/"]),
        )

    def test_local_settings_and_editor_files_stay_out_of_allowed_folders(self):
        rules = self.lines(".dockerignore")
        allowed_until = max(index for index, rule in enumerate(rules) if rule.startswith("!"))
        later = rules[allowed_until + 1:]
        for rule in ("**/.env", "**/.env.*", "**/.DS_Store", "**/Thumbs.db", "**/.idea/", "**/.vscode/", "**/vendor/"):
            self.assertIn(rule, later)

    def test_the_image_copies_named_paths_only(self):
        copies = [line.split()[1:] for line in self.lines("check.Dockerfile") if line.startswith("COPY ")]
        self.assertTrue(copies)
        for words in copies:
            sources = [word for word in words[:-1] if not word.startswith("--")]
            self.assertTrue(sources)
            for source in sources:
                self.assertNotIn(source, (".", "./", "*", "./*"))
                self.assertFalse(source.startswith("."), source)


class RetrievalReadme(unittest.TestCase):
    def test_it_says_what_the_time_budget_covers(self):
        with open(os.path.join(PACKAGE, "README.md"), encoding="utf-8") as handle:
            text = " ".join(handle.read().split())
        self.assertIn("starts when the package's first statement is sent", text)
        self.assertIn("establishing the connection is outside it", text)
        self.assertIn("bounds the search and record statements, not the commit", text)


if __name__ == "__main__":
    unittest.main()
