"""The deploy check's own logic: its rules, its helpers, the scripts it starts, and the script itself
run against stand-ins that record every call."""
import copy
import importlib.util
import ipaddress
import json
import os
import random
import re
import shutil
import signal
import socket
import stat
import subprocess
import tempfile
import time
import unittest

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
SCRIPT = os.path.join(ROOT, "scripts", "check_deploy.sh")

_spec = importlib.util.spec_from_file_location("stack_rules", os.path.join(ROOT, "deploy", "stack_rules.py"))
rules = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(rules)


def find_bash():
    """A bash that can run the scripts from this checkout, or None."""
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


def read(*parts):
    with open(os.path.join(ROOT, *parts), encoding="utf-8") as handle:
        return handle.read()


def service(**changes):
    """A long-running service that keeps every rule of the production file."""
    base = {
        "restart": "unless-stopped",
        "healthcheck": {"test": ["CMD", "true"]},
        "mem_limit": "134217728",
        "pids_limit": 64,
        "read_only": True,
        "security_opt": ["no-new-privileges:true"],
        "cap_drop": ["ALL"],
        "logging": {"driver": "json-file", "options": {"max-size": "10m"}},
    }
    base.update(changes)
    return base


def one_off(**changes):
    base = service(restart="no")
    del base["healthcheck"]
    base.update(changes)
    return base


def good_config():
    return {
        "name": "feedback-analyser",
        "networks": {"front": {"ipam": {"config": [{"subnet": "10.0.0.0/24"}]}}, "public": {}},
        "services": {
            "proxy": service(ports=[{"target": 80, "published": "80"}], networks={"public": None, "front": None}),
            "web": service(networks={"front": None}),
            "app": service(
                command=["sh", "-c", "sh docker/settings-guard.sh || exit 1\nexec php-fpm"],
                environment={"TRUSTED_PROXIES": "10.0.0.0/24", "UPLOAD_ROOT": "/srv/uploads"},
                networks={"data": None},
                volumes=[{"type": "volume", "source": "uploads", "target": "/srv/uploads"}],
            ),
            "migrate": one_off(),
        },
    }


class FindingsTest(unittest.TestCase):
    def test_a_stack_that_keeps_every_rule_has_no_findings(self):
        self.assertEqual(rules.findings(good_config(), True), [])

    def test_a_service_without_a_health_check_is_named(self):
        config = good_config()
        del config["services"]["web"]["healthcheck"]
        self.assertEqual(rules.findings(config, False), ["web: no health check"])

    def test_the_one_off_steps_need_no_health_check_but_must_not_restart(self):
        config = good_config()
        self.assertEqual(rules.findings(config, False), [])
        config["services"]["migrate"]["restart"] = "unless-stopped"
        self.assertEqual(rules.findings(config, False), ['migrate: a one-off step must have restart: "no"'])

    def test_a_service_that_only_looks_like_a_one_off_still_needs_a_health_check(self):
        config = good_config()
        config["services"]["worker"] = service(restart="no")
        del config["services"]["worker"]["healthcheck"]
        self.assertIn("worker: no health check", rules.findings(config, False))

    def test_a_memory_limit_can_be_written_either_way(self):
        config = good_config()
        web = config["services"]["web"]
        del web["mem_limit"]
        self.assertEqual(rules.findings(config, False), ["web: no memory limit"])
        web["deploy"] = {"resources": {"limits": {"memory": "256M"}}}
        self.assertEqual(rules.findings(config, False), [])

    def test_a_one_off_step_needs_a_memory_limit_too(self):
        config = good_config()
        del config["services"]["migrate"]["mem_limit"]
        self.assertEqual(rules.findings(config, False), ["migrate: no memory limit"])

    def test_only_the_proxy_may_publish_a_port(self):
        config = good_config()
        config["services"]["web"]["ports"] = [{"target": 3000, "published": "3000"}]
        self.assertEqual(rules.findings(config, False), ["web: publishes a port; only proxy may"])

    def test_a_proxy_that_publishes_nothing_is_a_finding(self):
        config = good_config()
        del config["services"]["proxy"]["ports"]
        self.assertEqual(rules.findings(config, False), ["proxy: publishes nothing"])

    def test_a_file_without_services_is_a_finding(self):
        self.assertEqual(rules.findings({}, False), ["no services"])

    def test_the_hardening_rules_apply_to_the_production_file_only(self):
        for key, expected in (
            ("restart", "web: restart is not unless-stopped"),
            ("security_opt", "web: no-new-privileges is not set"),
            ("cap_drop", "web: capabilities are not all dropped"),
            ("read_only", "web: the root file system is not read-only"),
            ("pids_limit", "web: no process limit"),
            ("logging", "web: no log size limit"),
        ):
            config = good_config()
            config["services"]["web"].pop(key)
            self.assertEqual(rules.findings(copy.deepcopy(config), False), [], key)
            self.assertEqual(rules.findings(config, True), [expected], key)

    def test_a_partial_drop_of_capabilities_is_not_a_drop(self):
        config = good_config()
        config["services"]["web"]["cap_drop"] = ["NET_RAW"]
        self.assertEqual(rules.findings(config, True), ["web: capabilities are not all dropped"])

    def test_a_secret_may_be_held_only_where_it_is_used(self):
        for secret, holder in (("DB_MIGRATION_PASSWORD", "migrate"), ("BRIDGE_TOKEN", "app"), ("ANALYST_TOKEN", "app"), ("IMPORT_DEDUP_KEY", "app")):
            config = good_config()
            config["services"][holder].setdefault("environment", {})[secret] = "value"
            self.assertEqual(rules.findings(config, False), [], secret)
            config["services"]["web"]["environment"] = {secret: "value"}
            self.assertEqual(len(rules.findings(config, False)), 1, secret)
            self.assertIn(f"web: holds {secret}", rules.findings(config, False)[0])

    def test_the_dedup_key_is_not_held_by_the_scheduler_or_migrate(self):
        for holder in ("scheduler", "migrate"):
            config = good_config()
            config["services"].setdefault(holder, one_off())["environment"] = {"IMPORT_DEDUP_KEY": "value"}
            self.assertTrue(any(f"{holder}: holds IMPORT_DEDUP_KEY" in line for line in rules.findings(config, False)), holder)

    def test_the_uploads_volume_is_mounted_at_the_upload_root_by_its_users_only(self):
        mount = {"type": "volume", "source": "uploads", "target": "/srv/uploads"}
        config = good_config()
        config["services"]["migrate"]["volumes"] = [mount]
        self.assertEqual(rules.findings(config, False), ["migrate: mounts the uploads volume, which only app, scheduler, worker may"])
        config = good_config()
        config["services"]["app"]["volumes"] = []
        self.assertEqual(rules.findings(config, False), ["app: does not mount the uploads volume at UPLOAD_ROOT (/srv/uploads)"])
        config = good_config()
        config["services"]["app"]["environment"]["UPLOAD_ROOT"] = "/srv/app/storage/app/uploads"
        self.assertEqual(rules.findings(config, False), ["app: does not mount the uploads volume at UPLOAD_ROOT (/srv/uploads)"])
        config = good_config()
        config["services"]["scheduler"] = service(environment={"UPLOAD_ROOT": "/srv/uploads"})
        self.assertEqual(rules.findings(config, False), ["scheduler: does not mount the uploads volume at UPLOAD_ROOT (/srv/uploads)"])
        config["services"]["scheduler"]["volumes"] = [mount]
        self.assertEqual(rules.findings(config, False), [])

    def test_an_uploads_mount_that_is_read_only_or_elsewhere_is_a_finding(self):
        mount = {"type": "volume", "source": "uploads", "target": "/srv/uploads"}
        config = good_config()
        config["services"]["app"]["volumes"] = [dict(mount, read_only=True)]
        self.assertEqual(rules.findings(config, False), ["app: mounts the uploads volume read-only, so uploads cannot be stored or removed"])
        config = good_config()
        config["services"]["app"]["volumes"] = [mount, dict(mount, target="/srv/app/storage/app/uploads")]
        self.assertEqual(rules.findings(config, False), ["app: mounts the uploads volume somewhere other than /srv/uploads"])

    def test_the_app_and_the_worker_start_through_the_settings_guard(self):
        for name, command in (("app", ["php", "artisan", "serve"]), ("app", None), ("worker", "php artisan queue:work")):
            config = good_config()
            config["services"][name] = config["services"].get(name) or service()
            if command is None:
                config["services"][name].pop("command", None)
            else:
                config["services"][name]["command"] = command
            self.assertIn(f"{name}: does not start through docker/settings-guard.sh", rules.findings(config, False), command)

    def test_both_compose_files_start_the_app_and_the_worker_through_the_guard(self):
        for text in (read("compose.yaml"), read("compose.dev.yaml")):
            self.assertEqual(text.count("sh docker/settings-guard.sh"), 2)

    def test_the_bridge_and_the_analyst_may_not_share_a_network(self):
        config = good_config()
        config["services"]["bridge"] = service(networks={"models": None})
        config["services"]["analyst"] = service(networks={"models": None})
        self.assertEqual(rules.findings(config, False), ["bridge and analyst share a network: models"])
        config["services"]["analyst"]["networks"] = {"other": None}
        self.assertEqual(rules.findings(config, False), [])

    def test_the_bridge_keeps_the_admission_settings_of_the_design(self):
        config = good_config()
        config["services"]["bridge"] = service(environment={"BRIDGE_RETENTION_SECONDS": "120", "BRIDGE_RESULT_CAPACITY": "1024"})
        self.assertEqual(rules.findings(config, True), [])
        config["services"]["bridge"]["environment"] = {"BRIDGE_RESULT_CAPACITY": "384"}
        self.assertEqual(rules.findings(config, True), [
            "bridge: BRIDGE_RETENTION_SECONDS is not 120",
            "bridge: BRIDGE_RESULT_CAPACITY is not 1024",
        ])

    def test_the_real_compose_file_gives_the_bridge_the_admission_settings(self):
        compose = read("compose.yaml")
        self.assertEqual(re.findall(r'BRIDGE_RETENTION_SECONDS: "(\d+)"', compose), ["120"])
        self.assertEqual(re.findall(r'BRIDGE_RESULT_CAPACITY: "(\d+)"', compose), ["1024"])

    def test_only_the_fetch_writes_the_model_files(self):
        config = good_config()
        mount = {"type": "volume", "source": "bridge_models", "target": "/srv/bridge-models"}
        config["services"]["models"] = one_off(volumes=[dict(mount, target="/cache")])
        config["services"]["reader"] = service(volumes=[dict(mount, read_only=True)])
        self.assertEqual(rules.findings(config, False), [])
        config["services"]["reader"]["volumes"] = [mount]
        self.assertEqual(rules.findings(config, False), ["reader: mounts the bridge_models volume writable, which only models may"])

    def test_the_worker_reads_the_model_manifests_where_the_fetch_writes_them(self):
        compose = read("compose.yaml")
        self.assertEqual(re.findall(r"MASK_MODEL_MANIFEST_DIR: (\S+)", compose), ["/srv/bridge-models/models"])
        self.assertIn("      - bridge_models:/cache\n", compose)
        worker = compose.split("\n  worker:\n", 1)[1].split("\n\n", 1)[0]
        self.assertIn("        source: bridge_models\n        target: /srv/bridge-models\n        read_only: true\n", worker)

    def test_the_worker_mounts_the_model_volume_read_only_at_its_manifests(self):
        config = good_config()
        mount = {"type": "volume", "source": "bridge_models", "target": "/srv/bridge-models", "read_only": True}
        config["services"]["worker"] = service(environment={"MASK_MODEL_MANIFEST_DIR": "/srv/bridge-models/models"}, volumes=[mount])
        # The worker's other rules (its uploads mount, its guard) have their own tests.
        models = lambda: [f for f in rules.findings(config, False) if "bridge_models" in f or "MASK_" in f]
        self.assertEqual(models(), [])
        outside = ["worker: MASK_MODEL_MANIFEST_DIR is not inside a mount of the bridge_models volume"]
        for volumes in ([], [dict(mount, target="/srv/other")], [dict(mount, target="/srv/bridge")], [dict(mount, source="uploads")]):
            config["services"]["worker"]["volumes"] = volumes
            self.assertEqual(models(), outside, volumes)
        config["services"]["worker"]["volumes"] = [dict(mount, read_only=False)]
        self.assertEqual(models(), [
            "worker: mounts the bridge_models volume writable, which only models may",
            "worker: the bridge_models mount at MASK_MODEL_MANIFEST_DIR is not read-only",
        ])
        config["services"]["worker"]["volumes"] = [mount]
        # The review's path resolves outside the mount it starts with; the others are not in their plainest form.
        for folder in ("", "models", "/srv/bridge-models/../uploads", "/srv/bridge-models/./models", "/srv/bridge-models/models/", "/srv/bridge-models//models", "//srv/bridge-models/models"):
            config["services"]["worker"]["environment"] = {"MASK_MODEL_MANIFEST_DIR": folder}
            self.assertEqual(models(), ["worker: MASK_MODEL_MANIFEST_DIR is not a normalised absolute path"], folder)
        config["services"]["worker"]["environment"] = {}
        self.assertEqual(models(), ["worker: MASK_MODEL_MANIFEST_DIR is not a normalised absolute path"])
        # The whole stack the deploy check passes holds the rule too.
        self.assertEqual(rules.findings(CheckDeployScriptTest.passing_config(), True), [])

    def test_the_api_trusts_the_range_of_a_private_network_of_the_proxy_and_nothing_else(self):
        config = good_config()
        config["services"]["app"]["environment"]["TRUSTED_PROXIES"] = "10.9.9.0/24"
        found = rules.findings(config, False)
        self.assertIn("app: TRUSTED_PROXIES has 10.9.9.0/24, which is no network the proxy shares", found)
        config["services"]["app"]["environment"]["TRUSTED_PROXIES"] = ""
        self.assertEqual(rules.findings(config, False), ["app: TRUSTED_PROXIES names none of the proxy's private networks"])


class VariablesTest(unittest.TestCase):
    def test_every_variable_read_is_found_and_an_escaped_dollar_is_not(self):
        text = "a: ${ONE:-x}\nb: ${TWO}\nc: $${NOT_A_VARIABLE}\nd: \"$$HOME\"\n"
        self.assertEqual(rules.variables_read(text), {"ONE", "TWO"})

    def test_a_variable_missing_from_the_templates_is_reported(self):
        template = "# comment ONE=1\nONE=1\nOTHER=\n"
        self.assertEqual(rules.missing_from_templates(["a: ${ONE}\nb: ${TWO}\n"], [template]), ["TWO"])
        self.assertEqual(rules.missing_from_templates(["a: ${OTHER}\n"], [template]), [])
        self.assertEqual(rules.missing_from_templates(["a: ${TWO}\n"], [template, "TWO=2\n"]), [])

    def test_a_commented_out_key_is_not_a_setting(self):
        self.assertEqual(rules.template_keys("# ONE=1\n  TWO=2\nTHREE=3\n"), {"THREE"})

    def test_the_real_compose_files_read_nothing_the_template_lacks(self):
        templates = [read(".env.example")]
        self.assertEqual(rules.missing_from_templates([read("compose.yaml")], templates), [])

    def test_the_template_names_a_placeholder_for_every_secret_the_stack_needs(self):
        keys = {line.split("=")[0]: line.split("=", 1)[1] for line in read(".env.example").splitlines() if re.match(r"^[A-Z_]+=", line)}
        for secret in ("POSTGRES_PASSWORD", "DB_PASSWORD", "DB_MIGRATION_PASSWORD", "APP_KEY", "BRIDGE_TOKEN", "ANALYST_TOKEN", "IMPORT_DEDUP_KEY"):
            self.assertTrue(keys[secret].startswith("change-me"), secret)

    def test_nothing_falls_back_to_a_template_that_does_not_exist(self):
        for path in (("deploy", "generate-secrets.sh"), ("deploy", "stack_rules.py"), ("scripts", "check_deploy.sh")):
            self.assertNotIn("deploy/env.example", read(*path), path)
        self.assertFalse(os.path.exists(os.path.join(ROOT, "deploy", "env.example")))


class DocumentedStepsTest(unittest.TestCase):
    def test_the_fresh_host_steps_wait_for_the_database_and_import_the_archive_by_the_backup_image(self):
        readme = read("deploy", "README.md")
        steps = readme[readme.index("To restore on a new machine"):]
        steps = steps[:steps.index("```", steps.index("```sh") + 5)]
        self.assertIn("up -d --wait db", steps)
        self.assertLess(steps.index("up -d --wait db"), steps.index("db-init"))
        self.assertIn("import.sh", steps)
        self.assertLess(steps.index("import.sh"), steps.index("restore.sh"))
        self.assertNotIn("compose cp", steps)

    def test_the_drill_runs_the_documented_import_and_not_a_copy(self):
        script = read("scripts", "check_deploy.sh")
        self.assertIn("backup import.sh", script)
        self.assertNotIn('compose cp "$(native "$scratch")/$dump" "backup:', script)
        self.assertIn("backup import.sh", read("deploy", "README.md"))

    def test_the_backup_image_carries_the_import_command(self):
        self.assertIn("import.sh", read("deploy", "backup", "Dockerfile"))


class UploadLimitsTest(unittest.TestCase):
    """Each of the four limits is pinned: moving one alone fails here, so they are raised together."""

    def one(self, pattern, text):
        found = re.findall(pattern, text)
        self.assertEqual(len(found), 1, pattern)
        return found[0]

    def test_the_four_limits_are_the_documented_values(self):
        compose = read("compose.yaml")
        caddy = read("deploy", "proxy", "Caddyfile")
        php = read("app", "docker", "php.ini")
        # The file: the API's limit and the web handler's, 20 MiB.
        self.assertEqual(self.one(r'IMPORT_MAX_FILE_BYTES: "(\d+)"', compose), "20971520")
        self.assertEqual(self.one(r'UPLOAD_MAX_BYTES: "(\d+)"', compose), "20971520")
        # The proxy: 21 MiB on the upload routes, 1 MiB elsewhere.
        self.assertEqual(re.findall(r"max_size (\S+)", caddy), ["21MiB", "1MiB"])
        # PHP: 21M a file and 22M a request, above the proxy.
        self.assertEqual(self.one(r"(?m)^upload_max_filesize = (\S+)", php), "21M")
        self.assertEqual(self.one(r"(?m)^post_max_size = (\S+)", php), "22M")
        self.assertEqual(self.one(r"(?m)^export const DEFAULT_UPLOAD_MAX_BYTES = (.+);", read("web", "src", "lib", "upload.ts")), "20 * 1024 * 1024")

    def test_both_listeners_bound_bodies_and_neither_buffers_them(self):
        caddy = read("deploy", "proxy", "Caddyfile")
        self.assertEqual(caddy.count("import body_limits"), 2)
        # Bodies pass as they arrive: the web handler sends its upload with the length it checked.
        self.assertNotIn("request_buffers", caddy)
        self.assertIn("'Content-Length': String(options.length)", read("web", "src", "lib", "api.ts"))

    def test_php_writes_uploads_in_progress_to_the_volume(self):
        self.assertIn("upload_tmp_dir = ${PHP_UPLOAD_TMP_DIR}", read("app", "docker", "php.ini"))
        self.assertEqual(self.one(r"PHP_UPLOAD_TMP_DIR: (\S+)", read("compose.yaml")), "/srv/uploads/incoming")


@unittest.skipIf(BASH is None, "no shell that can run the guard here")
class SettingsGuardTest(unittest.TestCase):
    GUARD = os.path.join(ROOT, "app", "docker", "settings-guard.sh")

    def run_guard(self, **settings):
        env = {"PATH": os.environ.get("PATH", ""), "BRIDGE_TOKEN": "a" * 64, "ANALYST_TOKEN": "b" * 64, "IMPORT_DEDUP_KEY": "c" * 64}
        for name, value in settings.items():
            if value is None:
                env.pop(name)
            else:
                env[name] = value
        return subprocess.run([BASH, self.GUARD], env=env, capture_output=True, text=True, timeout=30)

    def test_good_settings_pass(self):
        done = self.run_guard()
        self.assertEqual((done.returncode, done.stderr), (0, ""))

    def test_a_missing_placeholder_or_short_key_is_refused(self):
        for value, reason in ((None, "empty or still change-me"), ("", "empty or still change-me"),
                              ("change-me", "empty or still change-me"), ("change-me-later" + "x" * 40, "empty or still change-me"),
                              ("x" * 31, "at least 32 characters")):
            done = self.run_guard(IMPORT_DEDUP_KEY=value)
            self.assertEqual(done.returncode, 1, value)
            self.assertIn(reason, done.stderr, value)
        self.assertEqual(self.run_guard(IMPORT_DEDUP_KEY="x" * 32).returncode, 0)

    def test_equal_or_missing_model_tokens_are_refused(self):
        for settings in ({"ANALYST_TOKEN": "a" * 64}, {"BRIDGE_TOKEN": None, "ANALYST_TOKEN": None}):
            done = self.run_guard(**settings)
            self.assertEqual(done.returncode, 1, settings)
            self.assertIn("must differ", done.stderr)


class SubnetAndPortsTest(unittest.TestCase):
    def test_a_subnet_never_overlaps_one_in_use(self):
        # Every second octet from 100 to 250 is taken but 200, and in that one only 10.200.64.0/18.
        used = [f"10.{second}.0.0/16" for second in range(100, 251) if second != 200] + ["10.200.64.0/18"]
        for seed in range(20):
            picked = ipaddress.ip_network(rules.pick_subnet(used, random.Random(seed)))
            self.assertTrue(picked.subnet_of(ipaddress.ip_network("10.200.0.0/16")), picked)
            self.assertFalse(picked.overlaps(ipaddress.ip_network("10.200.64.0/18")), picked)

    def test_a_larger_network_that_covers_it_counts_as_overlap(self):
        self.assertIsNone(rules.pick_subnet(["10.0.0.0/8"], random.Random(1)))

    def test_ipv6_and_junk_are_ignored(self):
        picked = rules.pick_subnet(["fd00::/8", "not a network", ""], random.Random(1))
        self.assertRegex(picked, r"^10\.(1[0-9][0-9]|2[0-4][0-9]|250)\.\d+\.0/24$")

    def test_a_port_held_for_tcp_or_for_udp_is_skipped(self):
        held_tcp = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
        held_udp = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
        spare = []
        try:
            held_tcp.bind(("127.0.0.1", 0))
            held_udp.bind(("127.0.0.1", 0))
            while len(spare) < 2:
                probe = socket.socket()
                probe.bind(("127.0.0.1", 0))
                port = probe.getsockname()[1]
                probe.close()
                # Free for both protocols, which the test then expects the function to agree on.
                if port not in spare and rules.port_is_free(port):
                    spare.append(port)
            tcp_port = held_tcp.getsockname()[1]
            udp_port = held_udp.getsockname()[1]
            self.assertFalse(rules.port_is_free(tcp_port))
            self.assertFalse(rules.port_is_free(udp_port))
            picked = rules.free_ports(2, candidates=[tcp_port, udp_port, spare[0], spare[0], spare[1]])
            self.assertEqual(picked, spare)
        finally:
            held_tcp.close()
            held_udp.close()

    def test_asking_for_more_ports_than_there_are_fails(self):
        held = socket.socket()
        try:
            held.bind(("127.0.0.1", 0))
            with self.assertRaises(RuntimeError):
                rules.free_ports(1, candidates=[held.getsockname()[1]])
        finally:
            held.close()

    def test_ports_from_the_system_are_distinct(self):
        ports = rules.free_ports(4)
        self.assertEqual(len(set(ports)), 4)


@unittest.skipIf(BASH is None, "no bash that can run the scripts here")
class GenerateSecretsTest(unittest.TestCase):
    def setUp(self):
        self.folder = tempfile.mkdtemp(prefix="generate-secrets-test-")
        self.addCleanup(shutil.rmtree, self.folder, True)
        self.target = os.path.join(self.folder, "settings")
        self.template = os.path.join(self.folder, "template")
        with open(self.template, "w", encoding="utf-8", newline="\n") as handle:
            handle.write(read(".env.example"))

    def run_script(self, *arguments):
        done = subprocess.run(
            [BASH, os.path.join(ROOT, "deploy", "generate-secrets.sh"), *(arguments or (self.target, self.template))],
            capture_output=True, text=True, timeout=60,
        )
        return done

    def values(self):
        done = self.run_script()
        self.assertEqual(done.returncode, 0, done.stdout + done.stderr)
        with open(self.target, encoding="utf-8") as handle:
            return dict(line.rstrip("\n").split("=", 1) for line in handle if re.match(r"^[A-Z_]+=", line))

    def test_every_secret_is_replaced_and_nothing_else(self):
        values = self.values()
        for name in ("POSTGRES_PASSWORD", "DB_PASSWORD", "DB_MIGRATION_PASSWORD", "BRIDGE_TOKEN", "ANALYST_TOKEN", "IMPORT_DEDUP_KEY"):
            self.assertRegex(values[name], r"^[0-9a-f]{64}$", name)
        self.assertRegex(values["APP_KEY"], r"^base64:[A-Za-z0-9+/]{43}=$")
        self.assertEqual(len(set(values[name] for name in values if re.search("PASSWORD|TOKEN|KEY$", name))), 7)
        self.assertEqual(values["SITE_ORIGIN"], "http://localhost")
        self.assertFalse(any(value.startswith("change-me") for value in values.values()))

    def test_a_second_run_changes_nothing(self):
        first = self.values()
        self.assertEqual(first, self.values())

    def test_a_value_somebody_chose_is_kept(self):
        self.values()
        with open(self.target, encoding="utf-8") as handle:
            text = handle.read()
        text = re.sub(r"^DB_PASSWORD=.*$", "DB_PASSWORD=chosen-by-a-person", text, flags=re.M)
        text = re.sub(r"^BRIDGE_TOKEN=.*$", "BRIDGE_TOKEN=change-me", text, flags=re.M)
        with open(self.target, "w", encoding="utf-8", newline="\n") as handle:
            handle.write(text)
        values = self.values()
        self.assertEqual(values["DB_PASSWORD"], "chosen-by-a-person")
        self.assertRegex(values["BRIDGE_TOKEN"], r"^[0-9a-f]{64}$")

    def test_a_secret_the_settings_lack_is_added_with_its_comment(self):
        # A settings file from before the dedup key, with every other secret already chosen.
        first = self.values()
        with open(self.target, encoding="utf-8") as handle:
            lines = handle.read().splitlines()
        at = next(i for i, line in enumerate(lines) if line.startswith("IMPORT_DEDUP_KEY="))
        start = at
        while start > 0 and lines[start - 1].startswith("#"):
            start -= 1
        comment = lines[start:at]
        self.assertTrue(comment, "the template has no comment above IMPORT_DEDUP_KEY")
        with open(self.target, "w", encoding="utf-8", newline="\n") as handle:
            handle.write("\n".join(lines[:start] + lines[at + 1:]) + "\n")
        done = self.run_script()
        self.assertEqual(done.returncode, 0, done.stderr)
        self.assertIn("0 secret(s) written and 1 added", done.stdout)
        with open(self.target, encoding="utf-8") as handle:
            text = handle.read()
        self.assertEqual(len(re.findall(r"(?m)^IMPORT_DEDUP_KEY=[0-9a-f]{64}$", text)), 1)
        self.assertIn("\n".join(comment) + "\nIMPORT_DEDUP_KEY=", text)
        after = self.values()
        del first["IMPORT_DEDUP_KEY"]
        self.assertEqual({name: after[name] for name in first}, first)
        self.assertIn("0 secret(s) written and 0 added", self.run_script().stdout)

    def test_a_key_is_present_however_it_is_spaced_and_never_assigned_twice(self):
        self.values()
        with open(self.target, encoding="utf-8") as handle:
            filled = handle.read()
        chosen = "d" * 64
        for form in (f"IMPORT_DEDUP_KEY={chosen}", f"IMPORT_DEDUP_KEY = {chosen}", f"IMPORT_DEDUP_KEY= {chosen}",
                     f"IMPORT_DEDUP_KEY ={chosen}", f"  IMPORT_DEDUP_KEY={chosen}", f"\tIMPORT_DEDUP_KEY =  {chosen}",
                     "IMPORT_DEDUP_KEY="):
            text = re.sub(r"(?m)^IMPORT_DEDUP_KEY=.*$", lambda _: form, filled)
            with open(self.target, "w", encoding="utf-8", newline="\n") as handle:
                handle.write(text)
            done = self.run_script()
            self.assertEqual(done.returncode, 0, done.stderr)
            self.assertIn("and 0 added", done.stdout, repr(form))
            with open(self.target, encoding="utf-8") as handle:
                after = handle.read()
            self.assertEqual(len(re.findall(r"(?m)^\s*IMPORT_DEDUP_KEY\s*=", after)), 1, repr(form))
            self.assertIn(form + "\n", after, repr(form))

    def test_a_fresh_file_gets_nothing_twice(self):
        done = self.run_script()
        self.assertIn("and 0 added", done.stdout)
        with open(self.target, encoding="utf-8") as handle:
            names = [line.split("=")[0] for line in handle if re.match(r"^[A-Z_]+=", line)]
        self.assertEqual(len(names), len(set(names)))

    def test_a_missing_template_is_an_error_and_not_a_guess(self):
        done = self.run_script(self.target, os.path.join(self.folder, "missing"))
        self.assertEqual(done.returncode, 1)
        self.assertIn("no template", done.stderr)
        self.assertFalse(os.path.exists(self.target))


# Stands in for pg_dump, pg_restore and psql. It keeps what psql was told, so a test can read the SQL.
PG_STUB = r"""#!/bin/sh
case "$(basename "$0")" in
  pg_dump)
    for argument in "$@"; do
      case "$argument" in --file=*) printf 'dump' > "${argument#--file=}" ;; esac
    done ;;
  pg_restore)
    case " $* " in
      *" --list "*)
        [ -n "${STUB_BAD_DUMP:-}" ] && exit 1
        printf '%s\n' '1; 1259 1 TABLE public users owner' '2; 1259 2 TABLE public migrations owner' '3; 0 0 TABLE DATA public users owner'
        exit 0 ;;
    esac
    if [ -n "${STUB_RESTORE_FAILS:-}" ]; then
      echo 'pg_restore: error: could not execute query: ERROR:  duplicate key' >&2
      echo 'DETAIL:  Failing row contains (SECRETROW-4711).' >&2
      echo 'pg_restore: from TOC entry 99; 0 1 TABLE DATA public users owner' >&2
      exit 1
    fi
    echo "restored into: $*" >> "$STUB_SQL"
    exit 0 ;;
  psql)
    case " $* " in
      *" -c "* | *" --command "*)
        echo "COMMAND: $*" >> "$STUB_SQL"
        case "$*" in
          *"pg_tables"*) echo "${STUB_FOUND:-2}" ;;
          *"from migrations"*) echo "${STUB_ROWS:-5}" ;;
        esac ;;
      *)
        input="$(cat)"
        printf 'SQL: %s\n' "$input" >> "$STUB_SQL"
        case "$input" in *pg_stat_activity*) echo "${STUB_OTHERS:-0}" ;; esac
        case "$input" in *"create database"*) if [ -n "${STUB_CREATE_FAILS:-}" ]; then exit 1; fi ;; esac ;;
    esac ;;
esac
"""


@unittest.skipIf(BASH is None, "no bash that can run the scripts here")
class BackupScriptsTest(unittest.TestCase):
    def setUp(self):
        self.folder = tempfile.mkdtemp(prefix="backup-test-")
        self.addCleanup(shutil.rmtree, self.folder, True)
        self.bin = os.path.join(self.folder, "bin")
        self.dumps = os.path.join(self.folder, "dumps")
        self.lock = os.path.join(self.folder, "lock")
        self.sql = os.path.join(self.folder, "sql.log")
        os.makedirs(self.bin)
        os.makedirs(self.dumps)
        for name in ("pg_dump", "pg_restore", "psql"):
            path = os.path.join(self.bin, name)
            with open(path, "w", encoding="utf-8", newline="\n") as handle:
                handle.write(PG_STUB)
            os.chmod(path, os.stat(path).st_mode | stat.S_IXUSR | stat.S_IXGRP | stat.S_IXOTH)

    def run_script(self, name, *arguments, input=None, **settings):
        env = dict(os.environ)
        env.update({
            "PATH": self.bin + os.pathsep + env.get("PATH", ""),
            "BACKUP_DIR": self.dumps,
            "BACKUP_LOCK": self.lock,
            "TMPDIR": self.folder,
            "PGDATABASE": "feedback",
            "DB_OWNER": "feedback_owner",
            "STUB_SQL": self.sql,
        })
        env.update(settings)
        return subprocess.run(
            [BASH, os.path.join(ROOT, "deploy", "backup", name), *arguments],
            capture_output=True, text=True, env=env, timeout=60, input=input,
        )

    def sql_log(self):
        if not os.path.exists(self.sql):
            return ""
        with open(self.sql, encoding="utf-8") as handle:
            return handle.read()

    def make_dumps(self, count):
        names = []
        for number in range(count):
            name = f"feedback-2026120{number + 1}T031500Z.dump"
            path = os.path.join(self.dumps, name)
            with open(path, "w", encoding="utf-8") as handle:
                handle.write("dump")
            # Older names get older times, as real dumps do.
            os.utime(path, (1_700_000_000 + number * 100, 1_700_000_000 + number * 100))
            names.append(name)
        return names

    def listing(self):
        return sorted(os.listdir(self.dumps))

    def test_a_backup_writes_one_dump_and_never_leaves_a_partial_one(self):
        done = self.run_script("backup.sh")
        self.assertEqual(done.returncode, 0, done.stdout + done.stderr)
        names = self.listing()
        self.assertEqual(len(names), 1, names)
        self.assertRegex(names[0], r"^feedback-\d{8}T\d{6}Z\.dump$")
        self.assertFalse(os.path.exists(self.lock), "the lock is released")

    @unittest.skipIf(os.name == "nt", "file modes are not kept on Windows; the check reads them in the container")
    def test_a_dump_is_readable_by_its_owner_alone(self):
        done = self.run_script("backup.sh")
        self.assertEqual(done.returncode, 0, done.stdout + done.stderr)
        mode = subprocess.run([BASH, "-c", f'stat -c %a "{self.dumps}"/*.dump'], capture_output=True, text=True).stdout.strip()
        self.assertEqual(mode, "600")

    def test_a_dump_that_cannot_be_read_back_is_not_kept_and_its_partial_is_removed(self):
        done = self.run_script("backup.sh", STUB_BAD_DUMP="1")
        self.assertNotEqual(done.returncode, 0)
        self.assertEqual(self.listing(), [])
        self.assertFalse(os.path.exists(self.lock), "the lock is released after a failure")

    def test_a_partial_from_a_killed_run_is_removed_by_the_next(self):
        stale = os.path.join(self.dumps, "feedback-20260101T000000Z.dump.partial")
        with open(stale, "w", encoding="utf-8") as handle:
            handle.write("half")
        done = self.run_script("backup.sh")
        self.assertEqual(done.returncode, 0, done.stdout + done.stderr)
        self.assertFalse(any(name.endswith(".partial") for name in self.listing()))

    def test_the_oldest_beyond_the_count_are_removed(self):
        names = self.make_dumps(5)
        done = self.run_script("backup.sh", BACKUP_KEEP="3")
        self.assertEqual(done.returncode, 0, done.stdout + done.stderr)
        kept = [name for name in self.listing() if name.endswith(".dump")]
        self.assertEqual(len(kept), 3, kept)
        for gone in names[:3]:
            self.assertNotIn(gone, kept)
        self.assertIn(names[4], kept)

    def test_a_count_below_one_or_not_a_plain_whole_number_is_refused_and_deletes_nothing(self):
        names = self.make_dumps(2)
        for value in ("0", "00", "000", "-1", "two", "1.5", "01"):
            done = self.run_script("backup.sh", BACKUP_KEEP=value)
            self.assertNotEqual(done.returncode, 0, value)
        self.assertEqual(self.listing(), names)

    def test_a_backup_does_not_start_while_another_holds_the_lock(self):
        os.makedirs(self.lock)
        done = self.run_script("backup.sh")
        self.assertEqual(done.returncode, 75, done.stderr)
        self.assertEqual(self.listing(), [])
        self.assertTrue(os.path.exists(self.lock), "a lock held by another is not released by this run")

    def test_the_schedule_must_be_a_time_of_day(self):
        for value in ("25:00", "3:15", "03:60", "0315", "noon"):
            done = self.run_script("loop.sh", BACKUP_AT=value)
            self.assertEqual(done.returncode, 1, value)
            self.assertIn("BACKUP_AT", done.stderr)

    def test_restore_lists_the_newest_first(self):
        names = self.make_dumps(3)
        done = self.run_script("restore.sh")
        self.assertEqual(done.returncode, 0, done.stderr)
        self.assertEqual(done.stdout.split(), list(reversed(names)))

    def test_restore_refuses_a_dump_that_does_not_exist(self):
        done = self.run_script("restore.sh", "feedback-missing.dump", "--replace=feedback")
        self.assertEqual(done.returncode, 1)
        self.assertIn("no such dump", done.stderr)

    def test_a_filename_alone_restores_nothing(self):
        name = self.make_dumps(1)[0]
        for arguments in ((name,), (name, "--replace=other"), (name, "feedback"), (name, "--replace=feedback", "x")):
            done = self.run_script("restore.sh", *arguments)
            self.assertEqual(done.returncode, 2, arguments)
        self.assertEqual(self.sql_log(), "", "no statement ran")

    def test_restore_refuses_while_something_else_is_connected(self):
        name = self.make_dumps(1)[0]
        done = self.run_script("restore.sh", name, "--replace=feedback", STUB_OTHERS="2")
        self.assertEqual(done.returncode, 1)
        self.assertIn("2 other connection(s)", done.stderr)
        log = self.sql_log()
        self.assertNotIn("create database", log.lower())
        self.assertNotIn("restored into", log)

    def test_restore_refuses_while_a_backup_holds_the_lock(self):
        name = self.make_dumps(1)[0]
        os.makedirs(self.lock)
        done = self.run_script("restore.sh", name, "--replace=feedback")
        self.assertEqual(done.returncode, 1)
        self.assertIn("backup", done.stderr)
        self.assertEqual(self.sql_log(), "")

    def test_restore_builds_a_new_database_and_swaps_it_in_without_dropping_the_original(self):
        name = self.make_dumps(1)[0]
        done = self.run_script("restore.sh", name, "--replace=feedback")
        self.assertEqual(done.returncode, 0, done.stdout + done.stderr)
        log = self.sql_log()
        create = log.index("create database")
        restored = log.index("restored into")
        verified = log.index("pg_tables")
        swap = log.index("rename to")
        self.assertLess(create, restored)
        self.assertLess(restored, verified)
        self.assertLess(verified, swap)
        self.assertRegex(log, r'create database :"db" owner :"owner"')
        self.assertRegex(log, r'alter database :"db" rename to :"old";\s+alter database :"fresh" rename to :"db";')
        self.assertIn("begin;", log)
        self.assertNotIn("drop database", log.lower().replace('drop database if exists "feedback_restore_', ""))
        self.assertIn("kept as feedback_replaced_", done.stdout)
        self.assertFalse(os.path.exists(self.lock))

    def test_restore_can_drop_the_replaced_database_when_told_to(self):
        name = self.make_dumps(1)[0]
        done = self.run_script("restore.sh", name, "--replace=feedback", RESTORE_DROP_OLD="1")
        self.assertEqual(done.returncode, 0, done.stdout + done.stderr)
        self.assertRegex(self.sql_log(), r'drop database "feedback_replaced_\d+" with \(force\)')

    def test_a_restore_that_fails_leaves_the_original_and_removes_the_new_database(self):
        name = self.make_dumps(1)[0]
        done = self.run_script("restore.sh", name, "--replace=feedback", STUB_RESTORE_FAILS="1")
        self.assertEqual(done.returncode, 1)
        self.assertIn("feedback is unchanged", done.stderr)
        log = self.sql_log()
        self.assertNotIn("rename to", log)
        self.assertRegex(log, r'drop database if exists "feedback_restore_\d+" with \(force\)')
        self.assertFalse(os.path.exists(self.lock))

    def test_what_a_failed_restore_says_holds_object_names_and_no_row(self):
        name = self.make_dumps(1)[0]
        done = self.run_script("restore.sh", name, "--replace=feedback", STUB_RESTORE_FAILS="1")
        output = done.stdout + done.stderr
        self.assertNotIn("SECRETROW", output)
        self.assertNotIn("DETAIL", output)
        self.assertIn("failed object: TABLE DATA public users owner", output)

    def test_a_restore_that_does_not_verify_is_not_swapped_in(self):
        name = self.make_dumps(1)[0]
        done = self.run_script("restore.sh", name, "--replace=feedback", STUB_FOUND="1")
        self.assertEqual(done.returncode, 1)
        self.assertIn("feedback is unchanged", done.stderr)
        self.assertNotIn("rename to", self.sql_log())
        done = self.run_script("restore.sh", name, "--replace=feedback", STUB_ROWS="0")
        self.assertEqual(done.returncode, 1)
        self.assertIn("migration record is empty", done.stderr)

    def test_a_database_name_too_long_for_its_staging_names_is_refused_before_anything_is_made(self):
        name = self.make_dumps(1)[0]
        done = self.run_script("restore.sh", name, "--replace=" + "d" * 40, PGDATABASE="d" * 40)
        self.assertEqual(done.returncode, 2, done.stdout + done.stderr)
        self.assertIn("longer than 39", done.stderr)
        self.assertEqual(self.sql_log(), "")
        self.assertFalse(os.path.exists(self.lock))
        done = self.run_script("restore.sh", name, "--replace=" + "d" * 39, PGDATABASE="d" * 39)
        self.assertEqual(done.returncode, 0, done.stdout + done.stderr)

    def test_a_database_this_run_did_not_make_is_never_dropped_by_it(self):
        name = self.make_dumps(1)[0]
        done = self.run_script("restore.sh", name, "--replace=feedback", STUB_CREATE_FAILS="1")
        self.assertNotEqual(done.returncode, 0)
        self.assertNotIn("drop database", self.sql_log().lower())
        self.assertFalse(os.path.exists(self.lock))

    def test_import_writes_the_archive_and_lists_it(self):
        done = self.run_script("import.sh", "feedback-20260101T000000Z.dump", input="archive")
        self.assertEqual(done.returncode, 0, done.stdout + done.stderr)
        self.assertEqual(self.listing(), ["feedback-20260101T000000Z.dump"])
        with open(os.path.join(self.dumps, "feedback-20260101T000000Z.dump"), encoding="utf-8") as handle:
            self.assertEqual(handle.read(), "archive")
        listing = self.run_script("restore.sh")
        self.assertEqual(listing.stdout.split(), ["feedback-20260101T000000Z.dump"])

    @unittest.skipIf(os.name == "nt", "file modes are not kept on Windows; the check restores the import as the restore user")
    def test_an_imported_archive_is_readable_by_its_owner_alone(self):
        self.run_script("import.sh", "a.dump", input="archive")
        mode = subprocess.run([BASH, "-c", f'stat -c %a "{self.dumps}/a.dump"'], capture_output=True, text=True).stdout.strip()
        self.assertEqual(mode, "600")

    def test_import_refuses_what_it_should_and_leaves_nothing_behind(self):
        for name in ("", "../x.dump", ".hidden.dump", "a b.dump", "plain", "a.dump.partial"):
            done = self.run_script("import.sh", name, input="archive")
            self.assertEqual(done.returncode, 2, name)
        self.run_script("import.sh", "a.dump", input="archive")
        done = self.run_script("import.sh", "a.dump", input="other")
        self.assertEqual(done.returncode, 1)
        self.assertIn("already exists", done.stderr)
        done = self.run_script("import.sh", "empty.dump", input="")
        self.assertEqual(done.returncode, 1)
        done = self.run_script("import.sh", "bad.dump", input="not an archive", STUB_BAD_DUMP="1")
        self.assertEqual(done.returncode, 1)
        self.assertIn("not a readable archive", done.stderr)
        self.assertEqual(self.listing(), ["a.dump"])

    def test_restore_needs_the_owning_role_and_plain_names(self):
        name = self.make_dumps(1)[0]
        done = self.run_script("restore.sh", name, "--replace=feedback", DB_OWNER="")
        self.assertNotEqual(done.returncode, 0)
        done = self.run_script("restore.sh", name, "--replace=feedback", DB_OWNER='x"; drop database y; --')
        self.assertEqual(done.returncode, 2)
        self.assertEqual(self.sql_log(), "")


# Plays a docker that works, or one that fails or hangs where the STUB_* variables say.
DOCKER_STUB = r"""#!/usr/bin/env bash
echo "$*" >> "$STUB_LOG"
case "$1" in
  info) [ "${STUB_NO_DAEMON:-0}" = "1" ] && exit 1; exit 0 ;;
  network)
    case "$2" in
      inspect) echo "10.150.1.0/24 172.17.0.0/16" ;;
      ls)
        case "$*" in *"label=feedback-analyser.check="*) [ "${STUB_LEFTOVER_OWN_LABEL:-0}" = "1" ] && echo "deadbeefnet1" ;; esac ;;
    esac
    exit 0 ;;
  ps)
    # Leftovers that survive every removal, as a Docker that cannot remove them would show.
    [ "${STUB_LEFTOVERS:-0}" = "1" ] && echo "deadbeef0001"
    # One that only the check's own label finds, as a header-test container would be.
    case "$*" in *"label=feedback-analyser.check="*) [ "${STUB_LEFTOVER_OWN_LABEL:-0}" = "1" ] && echo "deadbeef0002" ;; esac
    exit 0 ;;
  compose)
    case " $* " in
      *" version "*) exit 0 ;;
      *" run "*)
        echo "POSTGRES_PASSWORD is empty or still change-me: set it in the settings file" >&2
        exit 1 ;;
      *" --format json "*)
        case " $* " in
          *" compose.dev.yaml "*) sed 's/"name": "feedback-analyser"/"name": "feedback-analyser-dev"/' "$STUB_CONFIG" ;;
          *) cat "$STUB_CONFIG" ;;
        esac
        exit 0 ;;
      *" up "*)
        [ "${STUB_HANG_UP:-0}" = "1" ] && exec sleep 120
        [ "${STUB_FAIL_UP:-0}" = "1" ] && { echo "up failed on purpose" >&2; exit 1; }
        exit 0 ;;
      *" down "*)
        [ "${STUB_SLOW_DOWN:-0}" = "1" ] && { echo "down started" >> "$STUB_LOG"; sleep 4; echo "down finished" >> "$STUB_LOG"; }
        exit 0 ;;
    esac
    exit 0 ;;
esac
exit 0
"""


@unittest.skipIf(BASH is None or shutil.which("curl") is None or shutil.which("timeout") is None,
                 "no bash, curl or timeout that can run the script here")
class CheckDeployScriptTest(unittest.TestCase):
    def setUp(self):
        self.folder = tempfile.mkdtemp(prefix="check-deploy-test-")
        self.addCleanup(shutil.rmtree, self.folder, True)
        stub = os.path.join(self.folder, "docker")
        with open(stub, "w", encoding="utf-8", newline="\n") as handle:
            handle.write(DOCKER_STUB)
        os.chmod(stub, os.stat(stub).st_mode | stat.S_IXUSR | stat.S_IXGRP | stat.S_IXOTH)
        self.log = os.path.join(self.folder, "calls.log")
        self.config = os.path.join(self.folder, "config.json")
        self.write_config(self.passing_config())

    @staticmethod
    def passing_config():
        config = good_config()
        for name in ("worker", "scheduler", "db", "backup", "analyst", "bridge"):
            config["services"][name] = service()
        config["services"]["worker"]["command"] = ["sh", "-c", "sh docker/settings-guard.sh && exec php artisan queue:work"]
        for name in ("worker", "scheduler"):
            config["services"][name]["environment"] = {"UPLOAD_ROOT": "/srv/uploads"}
            config["services"][name]["volumes"] = [{"type": "volume", "source": "uploads", "target": "/srv/uploads"}]
        config["services"]["worker"]["environment"]["MASK_MODEL_MANIFEST_DIR"] = "/srv/bridge-models/models"
        config["services"]["worker"]["volumes"].append({"type": "volume", "source": "bridge_models", "target": "/srv/bridge-models", "read_only": True})
        config["services"]["analyst"]["networks"] = {"analyst_net": None}
        config["services"]["bridge"]["networks"] = {"bridge_net": None}
        config["services"]["bridge"]["environment"] = dict(rules.BRIDGE_ADMISSION)
        for name in ("db-init", "models"):
            config["services"][name] = one_off()
        return config

    def write_config(self, config):
        with open(self.config, "w", encoding="utf-8") as handle:
            json.dump(config, handle)

    def start(self, **settings):
        env = dict(os.environ)
        for name in list(env):
            if name.startswith("STUB_") or name.startswith("CHECK_"):
                del env[name]
        env["PATH"] = self.folder + os.pathsep + env.get("PATH", "")
        env["STUB_LOG"] = self.log
        env["STUB_CONFIG"] = self.config
        env.update(settings)
        if os.path.exists(self.log):
            os.remove(self.log)
        return subprocess.Popen([BASH, SCRIPT], cwd=ROOT, env=env, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)

    def calls(self):
        if not os.path.exists(self.log):
            return []
        with open(self.log, encoding="utf-8") as handle:
            return [line.rstrip("\n") for line in handle]

    def run_script(self, **settings):
        process = self.start(**settings)
        out, err = process.communicate(timeout=300)
        done = subprocess.CompletedProcess(process.args, process.returncode, out, err)
        return done, self.calls()

    def test_without_docker_it_skips_and_with_the_requirement_it_fails(self):
        done, _ = self.run_script(STUB_NO_DAEMON="1")
        self.assertEqual(done.returncode, 0, done.stderr)
        self.assertIn("skipped: docker not found", done.stdout)
        done, _ = self.run_script(STUB_NO_DAEMON="1", CHECK_REQUIRE_DOCKER="1")
        self.assertEqual(done.returncode, 1)
        self.assertIn("CHECK_REQUIRE_DOCKER=1", done.stderr)

    def test_a_stack_that_does_not_start_fails_and_is_taken_down_with_everything_it_made(self):
        done, calls = self.run_script(STUB_FAIL_UP="1")
        self.assertEqual(done.returncode, 1, done.stdout + done.stderr)
        self.assertIn("did not start", done.stderr)
        self.assertNotIn("left behind", done.stderr)
        projects = set()
        for call in calls:
            match = re.search(r"--project-name (fa-deploy-check-[0-9a-f]{12}) ", call)
            if match:
                projects.add(match.group(1))
        self.assertEqual(len(projects), 1, projects)
        project = projects.pop()
        down = [call for call in calls if " down " in call]
        self.assertEqual(len(down), 1, calls)
        self.assertIn("--volumes", down[0])
        self.assertIn("--remove-orphans", down[0])
        for service_name in ("app", "web", "proxy", "analyst", "backup"):
            self.assertIn(f"image rm -f {project}/{service_name}:local", calls)
        for listing in ("ps -aq --filter label=com.docker.compose.project=" + project,
                        "network ls -q --filter label=com.docker.compose.project=" + project,
                        "volume ls -q --filter label=com.docker.compose.project=" + project):
            self.assertIn(listing, calls)

    def test_leftovers_that_survive_removal_are_found_and_fail_the_run(self):
        done, _ = self.run_script(STUB_FAIL_UP="1", STUB_LEFTOVERS="1")
        self.assertEqual(done.returncode, 1)
        self.assertRegex(done.stderr, r"clean-up of fa-deploy-check-[0-9a-f]{12} left behind: containers: deadbeef0001")

    def test_a_leftover_that_only_the_checks_own_label_finds_fails_the_run(self):
        done, _ = self.run_script(STUB_FAIL_UP="1", STUB_LEFTOVER_OWN_LABEL="1")
        self.assertEqual(done.returncode, 1)
        self.assertRegex(done.stderr, r"left behind: containers: deadbeef0002")
        self.assertIn("networks: deadbeefnet1", done.stderr)

    def test_a_run_that_would_pass_still_fails_when_something_is_left(self):
        # The check's own failure must not hide a leftover, and a leftover must not hide the failure.
        done, _ = self.run_script(STUB_FAIL_UP="1", STUB_LEFTOVERS="1")
        self.assertIn("did not start", done.stderr)
        self.assertIn("left behind", done.stderr)

    def test_every_run_has_a_project_of_its_own(self):
        names = []
        for _ in range(2):
            _, calls = self.run_script(STUB_FAIL_UP="1")
            names.append(re.search(r"--project-name (\S+)", next(c for c in calls if "--project-name" in c)).group(1))
        self.assertNotEqual(names[0], names[1])

    def test_the_stack_is_started_without_the_bridge_and_its_model_fetch(self):
        _, calls = self.run_script(STUB_FAIL_UP="1")
        up = next(call for call in calls if " up " in call)
        words = up.split()
        for left_out in ("bridge", "models"):
            self.assertNotIn(left_out, words)
        for started in ("proxy", "web", "app", "worker", "scheduler", "db", "backup", "analyst"):
            self.assertIn(started, words)

    def test_the_unmodified_template_is_run_against_the_placeholder_guard_before_the_stack_starts(self):
        _, calls = self.run_script(STUB_FAIL_UP="1")
        runs = [index for index, call in enumerate(calls) if " run --rm --no-deps -T db-init" in call]
        ups = [index for index, call in enumerate(calls) if " up " in call]
        self.assertEqual(len(runs), 1, calls)
        self.assertLess(runs[0], ups[0])
        self.assertIn("template.vars", calls[runs[0]])

    def test_a_guard_that_lets_the_template_through_stops_the_run(self):
        # A docker whose db-init succeeds: the guard is not there.
        with open(os.path.join(self.folder, "docker"), encoding="utf-8") as handle:
            text = handle.read()
        text = text.replace('echo "POSTGRES_PASSWORD is empty or still change-me: set it in the settings file" >&2\n        exit 1 ;;', "exit 0 ;;")
        with open(os.path.join(self.folder, "docker"), "w", encoding="utf-8", newline="\n") as handle:
            handle.write(text)
        done, calls = self.run_script()
        self.assertEqual(done.returncode, 1)
        self.assertIn("accepted the unmodified settings template", done.stderr)
        self.assertFalse(any(" up " in call for call in calls))

    def test_the_development_stack_must_have_a_project_of_its_own(self):
        config = self.passing_config()
        config["name"] = "feedback-analyser-dev"
        self.write_config(config)
        # The stub renames only a config that says "feedback-analyser", so both now say the dev name.
        with open(os.path.join(self.folder, "docker"), encoding="utf-8") as handle:
            text = handle.read()
        with open(os.path.join(self.folder, "docker"), "w", encoding="utf-8", newline="\n") as handle:
            handle.write(text.replace('sed \'s/"name": "feedback-analyser"/"name": "feedback-analyser-dev"/\' "$STUB_CONFIG"', 'cat "$STUB_CONFIG"'))
        done, calls = self.run_script()
        self.assertEqual(done.returncode, 1)
        self.assertIn("shares its project name", done.stderr)
        self.assertFalse(any(" up " in call for call in calls))

    def test_a_service_without_a_memory_limit_stops_the_run_before_anything_starts(self):
        config = self.passing_config()
        del config["services"]["analyst"]["mem_limit"]
        self.write_config(config)
        done, calls = self.run_script()
        self.assertEqual(done.returncode, 1, done.stdout + done.stderr)
        self.assertIn("analyst: no memory limit", done.stderr)
        self.assertFalse(any(" up " in call for call in calls))

    def test_a_service_that_publishes_a_port_stops_the_run_before_anything_starts(self):
        config = self.passing_config()
        config["services"]["db"]["ports"] = [{"target": 5432, "published": "5432"}]
        self.write_config(config)
        done, calls = self.run_script()
        self.assertEqual(done.returncode, 1, done.stdout + done.stderr)
        self.assertIn("db: publishes a port", done.stderr)
        self.assertFalse(any(" up " in call for call in calls))

    def test_a_service_without_a_health_check_stops_the_run_before_anything_starts(self):
        config = self.passing_config()
        del config["services"]["worker"]["healthcheck"]
        self.write_config(config)
        done, calls = self.run_script()
        self.assertEqual(done.returncode, 1, done.stdout + done.stderr)
        self.assertIn("worker: no health check", done.stderr)
        self.assertFalse(any(" up " in call for call in calls))

    def test_a_hung_call_ends_at_the_deadline_and_is_cleaned_up(self):
        began = time.monotonic()
        done, calls = self.run_script(STUB_HANG_UP="1", CHECK_DEPLOY_DEADLINE_SECONDS="8")
        elapsed = time.monotonic() - began
        self.assertNotEqual(done.returncode, 0, done.stdout + done.stderr)
        self.assertLess(elapsed, 60, "the hung call was not cut short")
        self.assertTrue(any(" down " in call for call in calls), "clean-up did not run")
        self.assertIn("image rm -f", "\n".join(calls))

    @unittest.skipIf(os.name == "nt", "a signal cannot be caught by a Windows process")
    def test_a_second_signal_during_clean_up_does_not_cut_it_short(self):
        process = self.start(STUB_FAIL_UP="1", STUB_SLOW_DOWN="1")
        deadline = time.monotonic() + 120
        while time.monotonic() < deadline and not any(call == "down started" for call in self.calls()):
            time.sleep(0.2)
        self.assertTrue(any(call == "down started" for call in self.calls()), "clean-up never began")
        process.send_signal(signal.SIGTERM)
        time.sleep(0.5)
        process.send_signal(signal.SIGTERM)
        process.communicate(timeout=120)
        calls = self.calls()
        self.assertIn("down finished", calls)
        self.assertTrue(any(call.startswith("image rm -f") for call in calls), "clean-up stopped before the images")


if __name__ == "__main__":
    unittest.main()
