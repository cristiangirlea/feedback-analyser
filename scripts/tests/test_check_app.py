"""The app check script, run against a stand-in docker that records every call."""
import os
import re
import shutil
import stat
import subprocess
import tempfile
import time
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
    case "$*" in
      *"php tests/Support/export_fixture.php") echo "${STUB_ARCHIVE-fixture}" ;;
    esac
    exit 0 ;;
  exec)
    case "$*" in
      *cgi-fcgi*)
        if [ "${STUB_BAD_HEALTH:-0}" = "1" ]; then
          printf 'Status: 503 Service Unavailable\r\n\r\n{"status":"unavailable"}'
        else
          printf 'Content-Type: application/json\r\n\r\n{"status":"ok"}'
        fi ;;
      *"/proc/1/environ"*) echo "${STUB_KEPT-0}" ;;
      *healthcheck.sh*) [ "${STUB_UNHEALTHY:-0}" = "1" ] && exit 1 ;;
      *"from jobs"*)
        # Slow: the last job is still in the queue the first time it is counted.
        if [ "${STUB_JOBS_SLOW:-0}" = "1" ] && [ ! -e "$STUB_LOG.counted" ]; then
          : > "$STUB_LOG.counted"
          echo "1"
        else
          echo "${STUB_JOBS_LEFT:-0}"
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
  image)
    if [ "$2" = "inspect" ]; then
      [ "${STUB_NO_BRIDGE_IMAGE:-0}" = "1" ] && exit 1
      exit 0
    fi
    [ "$fail_cleanup" = "1" ] && exit 1
    exit 0 ;;
  rm)
    [ "$fail_cleanup" = "1" ] && exit 1
    exit 0 ;;
  volume)
    case "$2" in
      create) echo "$5" ;;
      rm) [ "$fail_cleanup" = "1" ] && exit 1 ;;
      ls) [ "$fail_cleanup" = "1" ] && echo "left-volume" ;;
    esac
    exit 0 ;;
  pull)
    exit 0 ;;
  logs)
    # What a worker writes once it has run the two probe jobs.
    if [ "${STUB_BAD_WORKER:-0}" = "1" ]; then
      echo "production.INFO: workspace probe: workspace=none members=1 rows=1"
    else
      echo "production.INFO: workspace probe: workspace=1 members=1 rows=1"
      echo "production.INFO: workspace probe: workspace=none members=0 rows=0"
    fi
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
        reader = os.path.join(self.folder, "archive-reader")
        with open(reader, "w", encoding="utf-8", newline="\n") as handle:
            handle.write("""#!/usr/bin/env bash
[ "$1" = scripts/tests/read_workspace_export.py ] && [ "$(cat)" = fixture ]
""")
        os.chmod(reader, 0o700)
        self.log = os.path.join(self.folder, "calls.log")

    def run_script(self, **settings):
        # Nothing of the calling check's own settings: CHECK_BRIDGE=1 there must not change these runs.
        env = {name: value for name, value in os.environ.items() if not name.startswith(("STUB_", "CHECK_"))}
        env["PATH"] = self.folder + os.pathsep + env.get("PATH", "")
        env["STUB_LOG"] = self.log
        env["PY"] = "archive-reader"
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
            if words[0] == "rm" or words[:2] in (["network", "rm"], ["image", "rm"], ["volume", "rm"]):
                targets.extend(word for word in words[1:] if not word.startswith("-") and word != "rm")
        return targets

    def test_a_passing_run_exits_zero_and_removes_exactly_what_it_created(self):
        done, calls = self.run_script()
        self.assertEqual(done.returncode, 0, done.stdout + done.stderr)
        self.assertIn("-- app: passed", done.stdout)
        created = self.created(calls)
        self.assertEqual(len(created), 6, created)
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

    def test_a_bad_workspace_archive_fails_the_check_and_still_cleans_up(self):
        done, calls = self.run_script(STUB_ARCHIVE="incomplete")
        self.assertNotEqual(done.returncode, 0)
        exports = [call for call in calls if "php tests/Support/export_fixture.php" in call]
        self.assertEqual(len(exports), 1)
        self.assertIn("DB_DATABASE=feedback_test ", exports[0])
        self.assertNotIn("DB_MIGRATION", exports[0])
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

    def test_the_app_never_connects_as_the_administrator_or_the_owning_role(self):
        done, calls = self.run_script()
        self.assertEqual(done.returncode, 0, done.stdout + done.stderr)
        database = [c for c in calls if c.startswith("run ") and "POSTGRES_USER=" in c]
        self.assertEqual(len(database), 1)
        self.assertIn("POSTGRES_USER=check_admin", database[0])
        connecting = [c for c in calls if c.startswith("run ") and "DB_USERNAME=" in c]
        self.assertEqual(len(connecting), 4, connecting)
        for call in connecting:
            self.assertIn("DB_USERNAME=feedback_test ", call)
        roles = [c for c in calls if c.startswith("exec ") and "--file=-" in c]
        self.assertEqual(len(roles), 1)
        self.assertIn("--set=owner=feedback_owner_test", roles[0])
        # The file reads the passwords from the environment; none is handed to psql as an argument.
        self.assertNotIn("password=", roles[0].split(" psql ")[1])
        self.assertIn("--set=app=feedback_test", roles[0])
        self.assertIn("--username check_admin", roles[0])
        # The roles exist before the tests, which migrate as the owning one.
        self.assertLess(calls.index(roles[0]), next(i for i, c in enumerate(calls) if "vendor/bin/pest" in c))
        pest = [c for c in calls if "vendor/bin/pest" in c][0]
        self.assertIn("DB_MIGRATION_USERNAME=feedback_owner_test", pest)

    def test_the_production_image_is_booted_once_more_as_a_queue_worker(self):
        done, calls = self.run_script()
        self.assertEqual(done.returncode, 0, done.stdout + done.stderr)
        self.assertIn("queue worker: ran a job in its workspace, a job without one read no rows, health check passes", done.stdout)
        self.assertTrue(any(c.startswith("exec ") and c.endswith("-worker sh docker/healthcheck.sh") for c in calls))
        workers = [c for c in calls if c.startswith("run ") and "queue:work" in c]
        self.assertEqual(len(workers), 1)
        # Started as the README says to start one, stop grace included.
        self.assertIn(" --stop-timeout 90 ", workers[0])
        boot = [c for c in calls if c.startswith("run ") and "MIGRATE_ON_START=1" in c][0]
        image = re.search(r"(fa-app-check-[0-9a-f]{12}:production)", boot).group(1)
        self.assertTrue(workers[0].endswith(f"{image} php artisan queue:work --tries=3"), workers[0])
        self.assertIn("APP_ENV=production", workers[0])
        self.assertIn("DB_DATABASE=feedback_boot_test", workers[0])
        # A worker gets no way to migrate: neither the switch nor the owning role.
        self.assertNotIn("MIGRATE_ON_START", workers[0])
        self.assertNotIn("DB_MIGRATION", workers[0])
        probes = [c for c in calls if c.startswith("exec ") and "workspace:probe" in c]
        self.assertEqual(len(probes), 2)
        self.assertTrue(probes[0].endswith("php artisan workspace:probe --workspace=1"), probes[0])
        self.assertTrue(probes[1].endswith("php artisan workspace:probe --workspace=1 --without-context"), probes[1])
        self.assertLess(calls.index(workers[0]), calls.index(probes[0]))
        self.assertTrue(any(c.startswith("logs ") and c.endswith("-worker") for c in calls))

    def test_a_worker_that_reads_rows_without_a_workspace_fails_the_run(self):
        done, calls = self.run_script(STUB_BAD_WORKER="1")
        self.assertNotEqual(done.returncode, 0)
        self.assertNotIn("-- app: passed", done.stdout)
        self.assertIn("did not run both jobs", done.stderr)
        self.assertEqual(sorted(self.removed(calls)), sorted(self.created(calls)))

    def test_the_queue_is_given_time_to_empty_after_the_last_log_line(self):
        done, calls = self.run_script(STUB_JOBS_SLOW="1", CHECK_APP_WAIT_SECONDS="3")
        self.assertEqual(done.returncode, 0, done.stdout + done.stderr)
        self.assertEqual(len([c for c in calls if "from jobs" in c]), 2)

    def test_credentials_of_the_owning_role_kept_after_migrating_fail_the_run(self):
        done, calls = self.run_script()
        self.assertEqual(done.returncode, 0, done.stdout + done.stderr)
        boot = [c for c in calls if c.startswith("run ") and "MIGRATE_ON_START=1" in c][0]
        owner_password = re.search(r"DB_MIGRATION_PASSWORD=(\S+)", boot).group(1)
        self.assertNotEqual(owner_password, re.search(r"DB_PASSWORD=(\S+)", boot).group(1))
        looked = [c for c in calls if c.startswith("exec ") and "/proc/1/environ" in c]
        # Once after the first start and once after the same container was started again.
        self.assertEqual(len(looked), 2)
        for look in looked:
            self.assertIn("bootstrap/cache/config.php", look)
            # Each file is read once, into a variable, and a failed read is reported instead of counted.
            self.assertIn('config="$(cat bootstrap/cache/config.php)" || { echo "cannot read the configuration cache"; exit 0; }', look)
            self.assertIn('< /proc/1/environ)" || { echo "cannot read the environment of the server"; exit 0; }', look)
            self.assertTrue(look.endswith(owner_password), look)
        restarts = [c for c in calls if c.startswith("restart ")]
        self.assertEqual(len(restarts), 1)
        self.assertTrue(restarts[0].endswith("-app"), restarts[0])
        first, second = [i for i, c in enumerate(calls) if c.startswith("exec ") and "/proc/1/environ" in c]
        self.assertLess(first, calls.index(restarts[0]))
        self.assertLess(calls.index(restarts[0]), second)
        self.assertIn("owning role dropped, also after a restart", done.stdout)

        # What cannot be read is not taken for clean.
        done, calls = self.run_script(STUB_KEPT="cannot read the environment of the server")
        self.assertNotEqual(done.returncode, 0)
        self.assertIn("could not be looked for (first start): cannot read the environment of the server", done.stderr)
        done, _ = self.run_script(STUB_KEPT="")
        self.assertNotEqual(done.returncode, 0)
        self.assertIn("no answer", done.stderr)

        done, calls = self.run_script(STUB_KEPT="2")
        self.assertNotEqual(done.returncode, 0)
        self.assertIn("kept the owning role's credentials", done.stderr)
        self.assertFalse(any("queue:work" in c for c in calls), "went on after the failure")

    def test_a_running_worker_whose_health_check_fails_fails_the_run(self):
        done, calls = self.run_script(STUB_UNHEALTHY="1")
        self.assertNotEqual(done.returncode, 0)
        self.assertIn("health check of a running queue worker failed", done.stderr)
        self.assertEqual(sorted(self.removed(calls)), sorted(self.created(calls)))

    def test_a_job_left_in_the_queue_fails_the_run(self):
        done, calls = self.run_script(STUB_JOBS_LEFT="1")
        self.assertNotEqual(done.returncode, 0)
        self.assertIn("left 1 job(s) in the queue", done.stderr)
        self.assertEqual(sorted(self.removed(calls)), sorted(self.created(calls)))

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

    def bridge_image(self):
        with open(os.path.join(ROOT, "compose.yaml"), encoding="utf-8") as handle:
            return re.search(r"image: (ghcr\.io/\S+-worker-onnx@sha256:[0-9a-f]{64})", handle.read()).group(1)

    def test_the_settings_of_the_calling_check_do_not_reach_the_runs(self):
        os.environ["CHECK_BRIDGE"] = "1"
        self.addCleanup(os.environ.pop, "CHECK_BRIDGE", None)
        done, calls = self.run_script()
        self.assertEqual(done.returncode, 0, done.stdout + done.stderr)
        self.assertNotIn("the real bridge", done.stdout)
        self.assertFalse(any(" fetch" in c for c in calls))

    def test_the_real_bridge_runs_in_a_volume_of_its_own_that_goes_with_the_run(self):
        done, calls = self.run_script(CHECK_BRIDGE="1")
        self.assertEqual(done.returncode, 0, done.stdout + done.stderr)
        self.assertIn("-- app: the real bridge (CHECK_BRIDGE=1)", done.stdout)
        volumes = [c.split()[-1] for c in calls if c.startswith("volume create ")]
        self.assertEqual(len(volumes), 1)
        self.assertRegex(volumes[0], r"^fa-app-check-[0-9a-f]{12}-models$")
        self.assertTrue(any(c.startswith("volume create --label feedback-analyser.check=") for c in calls))
        self.assertIn(volumes[0], self.removed(calls))
        bridge = [c for c in calls if c.startswith("run ") and "--name" in c and c.split()[c.split().index("--name") + 1].endswith("-bridge")]
        self.assertEqual(len(bridge), 1)
        self.assertIn(bridge[0].split()[bridge[0].split().index("--name") + 1], self.removed(calls))
        # The image was here already: it is not pulled, and not removed.
        self.assertFalse(any(c.startswith("pull ") for c in calls))
        self.assertNotIn(self.bridge_image(), self.removed(calls))
        # The masking test reads the manifests from the models, read-only.
        masking = [c for c in calls if "tests/Bridge" in c]
        self.assertEqual(len(masking), 1)
        self.assertIn(f"--volume {volumes[0]}:/bridge-models:ro", masking[0])
        self.assertIn("MASK_MODEL_MANIFEST_DIR=/bridge-models/models", masking[0])

    def test_an_image_the_run_pulled_is_removed_with_it_even_when_the_run_fails(self):
        for failing in ("", "tests/Bridge"):
            done, calls = self.run_script(CHECK_BRIDGE="1", STUB_NO_BRIDGE_IMAGE="1", STUB_FAIL_STEP=failing)
            self.assertEqual(done.returncode != 0, failing != "", done.stdout + done.stderr)
            self.assertIn(f"pull --quiet {self.bridge_image()}", calls)
            self.assertIn(self.bridge_image(), self.removed(calls))
            self.assertTrue(any(c.startswith("volume rm ") for c in calls))

    def test_a_models_folder_must_be_an_absolute_path(self):
        for name in ("bridge-check-typo", "models/cache", "./models"):
            done, calls = self.run_script(CHECK_BRIDGE="1", CHECK_BRIDGE_MODELS=name)
            self.assertEqual(done.returncode, 2, done.stdout + done.stderr)
            self.assertIn("CHECK_BRIDGE_MODELS must be an absolute path", done.stderr)
            # Refused before anything was made.
            self.assertFalse(any(c.startswith(("build ", "run ", "volume create ", "network create ")) for c in calls), calls)

    def test_an_absolute_models_folder_is_used_as_it_is_and_no_volume_is_made(self):
        folder = "/srv/models-cache"
        done, calls = self.run_script(CHECK_BRIDGE="1", CHECK_BRIDGE_MODELS=folder)
        self.assertEqual(done.returncode, 0, done.stdout + done.stderr)
        self.assertFalse(any(c.startswith("volume ") and " create " in f" {c} " for c in calls))
        self.assertTrue(any(f"--volume {folder}:/cache " in c and c.endswith(" fetch") for c in calls))
        self.assertTrue(any(f"--volume {folder}:/bridge-models:ro" in c for c in calls if "tests/Bridge" in c))
        self.assertNotIn(folder, self.removed(calls))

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

    def test_the_roles_file_makes_three_roles_that_row_security_binds(self):
        statements = [line for line in self.read("app", "database", "roles.sql").splitlines() if not line.startswith("--")]
        attributes = [line for line in statements if line.startswith("alter role") and "superuser" in line]
        self.assertEqual([line.split()[2] for line in attributes], [':"owner"', ':"app"', ':"analyst"'])
        for line in attributes:
            # Every attribute the application checks at the start of a session, set on every run.
            for attribute in ("nosuperuser", "nobypassrls", "noreplication", "nocreatedb", "nocreaterole"):
                self.assertIn(attribute, line)

    def test_the_roles_file_gives_a_password_only_in_a_statement_that_cannot_fail_for_an_ordinary_reason(self):
        statements = [line for line in self.read("app", "database", "roles.sql").splitlines() if not line.startswith("--")]
        with_password = [line.strip() for line in statements if "_password'" in line]
        self.assertEqual(with_password, [
            "alter role :\"owner\" password :'owner_password';",
            "alter role :\"app\" password :'app_password';",
            "alter role :\"analyst\" login password :'analyst_password';",
        ])
        creating = [line for line in statements if "create role" in line]
        self.assertEqual(len(creating), 3, creating)
        for line in creating:
            # Made only when missing, so running the file again fails nowhere.
            self.assertIn("where not exists (select 1 from pg_roles", line)
            self.assertNotIn("password", line)
        # Each role exists, with its attributes, before its password is sent.
        self.assertLess(statements.index(creating[1]), statements.index(with_password[0]))
        attributes = next(line for line in statements if line.startswith("alter role :\"analyst\" nologin"))
        self.assertLess(statements.index(creating[2]), statements.index(attributes))
        self.assertLess(statements.index(attributes), statements.index("    " + with_password[2]))

    def test_the_roles_file_takes_its_passwords_from_the_environment(self):
        text = self.read("app", "database", "roles.sql")
        self.assertIn(r"\getenv owner_password DB_MIGRATION_PASSWORD", text)
        self.assertIn(r"\getenv app_password DB_PASSWORD", text)
        self.assertIn(r"\getenv service_token ANALYST_TOKEN", text)
        self.assertNotIn("--set=service_token", text)
        self.assertNotIn("--set=owner_password", text)
        self.assertNotIn("--set=app_password", text)

    def test_the_entrypoint_drops_the_owning_role_before_it_caches_or_serves(self):
        lines = [line.strip() for line in self.read("app", "docker", "entrypoint.sh").splitlines()]
        migrate = lines.index("php artisan migrate --database=migration --force")
        drop = lines.index("unset DB_MIGRATION_URL DB_MIGRATION_USERNAME DB_MIGRATION_PASSWORD")
        cache = lines.index("php artisan config:cache")
        serve = lines.index('exec "$@"')
        self.assertLess(migrate, drop)
        self.assertLess(drop, cache)
        self.assertLess(cache, serve)
        # A cache from an earlier start of the container is gone before the migration reads its settings.
        # At the path the framework will read: a setting can move each cache.
        clear = next(i for i, line in enumerate(lines) if line.startswith('rm -f "${APP_CONFIG_CACHE:-bootstrap/cache/config.php}"'))
        self.assertIn('"${APP_ROUTES_CACHE:-bootstrap/cache/routes-v7.php}"', lines[clear])
        self.assertIn('"${APP_EVENTS_CACHE:-bootstrap/cache/events.php}"', lines[clear])
        self.assertLess(clear, lines.index('if [ "${MIGRATE_ON_START:-0}" = "1" ]; then'))
        # So is a heartbeat from a worker that ran here before.
        stale = lines.index('rm -f "${QUEUE_HEARTBEAT_FILE:-/tmp/feedback-worker-heartbeat}"')
        self.assertLess(stale, serve)

    def test_the_check_cleans_up_when_its_terminal_goes_away(self):
        script = self.read("scripts", "check_app.sh")
        self.assertIn("trap 'exit 129' HUP", script)
        self.assertIn("trap - EXIT HUP INT TERM", script)

    def test_the_image_migrates_as_the_owning_role_and_checks_its_health_by_what_it_runs(self):
        self.assertIn("php artisan migrate --database=migration --force", self.read("app", "docker", "entrypoint.sh"))
        self.assertIn('CMD ["sh", "docker/healthcheck.sh"]', self.read("app", "Dockerfile"))
        self.assertIn("php-fpm*)", self.read("app", "docker", "healthcheck.sh"))

    def test_the_manifest_requires_a_php_the_lock_file_can_install(self):
        self.assertIn('"php": "^8.4.1"', self.read("app", "composer.json"))


@unittest.skipIf(BASH is None, "no bash that can run the script here")
class WorkerHealthCheckTest(unittest.TestCase):
    """The worker branch of the image's health check: the age of the heartbeat file decides."""

    def setUp(self):
        self.folder = tempfile.mkdtemp(prefix="healthcheck-test-")
        self.addCleanup(shutil.rmtree, self.folder, True)
        self.heartbeat = os.path.join(self.folder, "heartbeat")

    def check(self, max_age="120"):
        env = dict(os.environ)
        env.update(HEALTHCHECK_PROCESS="php", QUEUE_HEARTBEAT_FILE=self.heartbeat.replace(os.sep, "/"), QUEUE_HEARTBEAT_MAX_AGE=max_age)
        script = os.path.join(ROOT, "app", "docker", "healthcheck.sh")
        return subprocess.run([BASH, script], env=env, capture_output=True, text=True, timeout=60).returncode

    def touch(self, seconds_ago):
        with open(self.heartbeat, "w", encoding="utf-8"):
            pass
        then = time.time() - seconds_ago
        os.utime(self.heartbeat, (then, then))

    def test_a_worker_that_has_not_looped_yet_is_unhealthy(self):
        self.assertEqual(self.check(), 1)

    def test_a_fresh_heartbeat_is_healthy(self):
        self.touch(5)
        self.assertEqual(self.check(), 0)

    def test_a_heartbeat_older_than_the_stated_age_is_unhealthy(self):
        self.touch(300)
        self.assertEqual(self.check(), 1)
        self.assertEqual(self.check(max_age="600"), 0)
        self.touch(60)
        self.assertEqual(self.check(max_age="30"), 1)

    def test_a_heartbeat_from_the_future_is_unhealthy(self):
        # As after the clock was set back: such a file says nothing about the worker now.
        self.touch(-3600)
        self.assertEqual(self.check(), 1)


if __name__ == "__main__":
    unittest.main()
