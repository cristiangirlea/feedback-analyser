import importlib.util
import os
import re
import unittest
from unittest.mock import patch

SCRIPT = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "check_repo.py")
spec = importlib.util.spec_from_file_location("check_repo", SCRIPT)
check_repo = importlib.util.module_from_spec(spec)
spec.loader.exec_module(check_repo)

GOOD_ATTRIBUTION = {"commit": "", "pr": "", "sessionUrl": False}

GOOD_CI = """name: CI
on:
  push:
jobs:
  check:
    # a comment
    if: ${{ !github.event.repository.private }}
    runs-on: ubuntu-latest
  other:
    if: ${{ !github.event.repository.private }}
    runs-on: ubuntu-latest
"""

BAD_CI = """name: CI
jobs:
  check:
    if: ${{ !github.event.repository.private }}
    runs-on: ubuntu-latest
  other:
    runs-on: ubuntu-latest
"""


class SettingsTwins(unittest.TestCase):
    def test_pairs_pass(self):
        data = {
            "attribution": GOOD_ATTRIBUTION,
            "permissions": {
                "allow": ["Bash(git status)", "PowerShell(git status)"],
                "ask": [],
                "deny": ["Read(./.env)"],
            },
        }
        self.assertEqual(check_repo.settings_failures(data), [])

    def test_missing_twin_and_attribution_fail(self):
        data = {
            "attribution": {"commit": "x"},
            "permissions": {
                "allow": ["Bash(git status)"],
                "ask": ["PowerShell(git push)"],
                "deny": [],
            },
        }
        failures = check_repo.settings_failures(data)
        self.assertEqual(len(failures), 3)
        self.assertTrue(any("PowerShell(git status)" in f for f in failures))
        self.assertTrue(any("Bash(git push)" in f for f in failures))

    def test_bare_shell_tool_fails(self):
        data = {
            "attribution": GOOD_ATTRIBUTION,
            "permissions": {"allow": [], "ask": ["Bash", "PowerShell"], "deny": []},
        }
        failures = check_repo.settings_failures(data)
        self.assertEqual(len(failures), 2)
        self.assertTrue(all("bare" in f for f in failures))

    def test_wildcard_only_allow_fails(self):
        for inner in ("**", "* *", ":*"):
            data = {
                "attribution": GOOD_ATTRIBUTION,
                "permissions": {
                    "allow": [f"Bash({inner})", f"PowerShell({inner})"],
                    "ask": [],
                    "deny": [],
                },
            }
            failures = check_repo.settings_failures(data)
            self.assertEqual(len(failures), 2, inner)
            self.assertTrue(all("every command" in f for f in failures), inner)

    def test_allow_everything_fails(self):
        data = {
            "attribution": GOOD_ATTRIBUTION,
            "permissions": {"allow": ["Bash(*)", "PowerShell(*)"], "ask": [], "deny": []},
        }
        failures = check_repo.settings_failures(data)
        self.assertEqual(len(failures), 2)
        self.assertTrue(all("every command" in f for f in failures))


def one_job(header, guard_line):
    return "name: CI\njobs:\n" + header + "\n" + guard_line + "    runs-on: ubuntu-latest\n"


class CiGuard(unittest.TestCase):
    def test_all_jobs_guarded(self):
        self.assertEqual(check_repo.ci_guard_failures(GOOD_CI), [])

    def test_quoted_guard_with_comment_passes(self):
        text = one_job("  check:", "    if: \"${{ !github.event.repository.private }}\"  # public only\n")
        self.assertEqual(check_repo.ci_guard_failures(text), [])

    def test_unguarded_job_fails(self):
        failures = check_repo.ci_guard_failures(BAD_CI)
        self.assertEqual(len(failures), 1)
        self.assertIn("other", failures[0])

    def test_or_expression_fails(self):
        guard = "    if: ${{ !github.event.repository.private || true }}\n"
        self.assertEqual(len(check_repo.ci_guard_failures(one_job("  check:", guard))), 1)

    def test_guard_only_in_comment_fails(self):
        guard = "    if: true # ${{ !github.event.repository.private }}\n"
        self.assertEqual(len(check_repo.ci_guard_failures(one_job("  check:", guard))), 1)
        guard = "    # if: ${{ !github.event.repository.private }}\n"
        self.assertEqual(len(check_repo.ci_guard_failures(one_job("  check:", guard))), 1)

    def test_quoted_job_id_without_guard_fails(self):
        for header in ('  "build":', "  'x':"):
            failures = check_repo.ci_guard_failures(one_job(header, ""))
            self.assertEqual(len(failures), 1)
            self.assertIn(header.strip()[1:-2], failures[0])

    def test_header_with_inline_comment_without_guard_fails(self):
        failures = check_repo.ci_guard_failures(one_job("  build: # main job", ""))
        self.assertEqual(len(failures), 1)
        self.assertIn("build", failures[0])

    def test_guard_hidden_in_multiline_name_fails(self):
        block = '    name: "x\n    if: ${{ !github.event.repository.private }}"\n'
        self.assertEqual(len(check_repo.ci_guard_failures(one_job("  check:", block))), 1)

    def test_no_jobs_fails(self):
        self.assertTrue(check_repo.ci_guard_failures("name: CI\n"))


class PublishWorkflow(unittest.TestCase):
    guard = "    if: " + check_repo.PRIVATE_GUARD
    ci = GOOD_CI.replace("jobs:", "permissions:\n  contents: read\njobs:")

    @classmethod
    def setUpClass(cls):
        with open(os.path.join(os.path.dirname(SCRIPT), "..", ".github", "workflows", "publish.yml"), encoding="utf-8") as file:
            cls.workflow = file.read()

    def findings(self, publish=None, ci=None, files=("ci.yml", "publish.yml")):
        texts = {"ci.yml": ci or self.ci, "publish.yml": publish or self.workflow}
        with patch.object(check_repo.os, "listdir", return_value=list(files)), \
                patch.object(check_repo, "read_text", side_effect=lambda path: texts[os.path.basename(path)]):
            return check_repo.ci_failures()

    def edited(self, before, after, count=1):
        self.assertIn(before, self.workflow)
        return self.findings(self.workflow.replace(before, after, count))

    def refused(self, edits, word):
        for before, after in edits:
            with self.subTest(before=before, after=after):
                self.assertTrue(any(word in e and "publish.yml" in e for e in self.edited(before, after)))

    def test_the_real_workflow_passes_and_harmless_edits_too(self):
        self.assertEqual(self.findings(), [])
        for before, after in (("timeout-minutes: 30", "timeout-minutes: 40"), ("name: Publish", "name: Publish images"),
                              ("    needs: [check]", "    needs: [check]  # tested first")):
            self.assertEqual(self.edited(before, after), [])

    def test_every_publish_job_needs_one_private_guard(self):
        for job in check_repo.PUBLISH_JOBS:
            for bad in ("    if: true", self.guard + "\n    if: true", "    name: first\n" + self.guard):
                with self.subTest(job=job, guard=bad):
                    errors = self.edited(f"  {job}:\n{self.guard}", f"  {job}:\n{bad}")
                    self.assertTrue(any(f"job {job} needs if:" in e for e in errors))

    def test_only_version_tags_trigger_publish(self):
        self.refused([
            ("tags: ['v*']", "tags: ['*']"),
            ("tags: ['v*']", "tags: ['v*']\n    branches: [main]"),
            ("tags: ['v*']", "tags: ['v*']\n  workflow_dispatch:"),
            ("tags: ['v*']", "tags: ['v*']\n  pull_request:"),
            ("on:\n", "on: [push]\non:\n"),
        ], "trigger")

    def test_nothing_gets_a_version_before_its_attestation(self):
        steps = re.split(r"(?m)^(?=      - )", self.workflow[self.workflow.index("\n  publish:"):self.workflow.index("\n  # A job of its own")])
        tag, release, image, bundle = (next(step for step in steps if word in step) for word in (
            "publish_release.sh tag", "publish_release.sh release", "outputs.backup }}", "subject-path"))
        for early, late in ((tag, image), (tag, bundle), (release, tag)):
            with self.subTest(early=early, late=late):
                errors = self.findings(self.workflow.replace(early, "", 1).replace(late, early + late, 1))
                self.assertTrue(any("must hold the line later" in e for e in errors), errors)
        attested = [step for step in steps if "attest-build-provenance" in step]
        self.assertEqual(len(attested), 6)
        for step in attested:
            self.assertTrue(any("must hold the line" in e for e in self.edited(step, "")))

    def test_only_the_known_lines_publish(self):
        for job, line in (("check", 'gh release create "$TAG"'), ("publish", 'docker buildx imagetools create -t "$IMAGE/app:1" x'),
                          ("latest", "docker push x"), ("publish", 'bash scripts/publish_release.sh tag "${digests[@]}"')):
            with self.subTest(job=job, line=line):
                at = self.workflow.index("    steps:\n", self.workflow.index(f"\n  {job}:")) + len("    steps:\n")
                errors = self.findings(self.workflow[:at] + f"      - run: |\n          {line}\n" + self.workflow[at:])
                self.assertTrue(any(f"job {job} publishes by an unknown line" in e for e in errors), errors)

    def test_only_the_known_actions_are_used(self):
        pinned = "docker/build-push-action@" + "a" * 40
        for bad in (f"      - uses: {pinned}\n        with:\n          push: true\n", f"      - name: x\n        'uses': '{pinned}'\n"):
            for job in check_repo.PUBLISH_JOBS:
                if job == "build-arm64":
                    continue
                with self.subTest(job=job, bad=bad):
                    at = self.workflow.index("      - ", self.workflow.index(f"\n  {job}:"))
                    errors = self.findings(self.workflow[:at] + bad + self.workflow[at:])
                    self.assertTrue(any(f"job {job} uses an unknown action" in e for e in errors), errors)

    def test_a_step_in_another_spelling_is_refused(self):
        pinned = "docker/build-push-action@" + "a" * 40
        at = self.workflow.index("      - ", self.workflow.index("\n  publish:"))
        for bad in (f"      - {{uses: {pinned}, with: {{push: true}}}}\n", f"      -  uses: {pinned}\n", f"      -\n        uses: {pinned}\n"):
            with self.subTest(bad=bad):
                self.assertTrue(any("another spelling" in e for e in self.findings(self.workflow[:at] + bad + self.workflow[at:])))

    def test_nothing_is_published_before_the_tests(self):
        build, both = "    needs: [check]\n", "    needs: [build-amd64, build-arm64]\n"
        self.refused([(build, ""), (both, ""), (both, "    needs: [build-amd64]\n"), ("    needs: [publish]\n", "")], "must wait for")
        self.refused([("run: bash scripts/check.sh", "run: 'true'"), ("          bash scripts/check_release.sh", "          echo"),
                      ("steps: *build", "steps: []")], "must hold the line")
        self.refused([("      - name: Check\n", "      - name: Check\n        continue-on-error: true\n"),
                      ("      - name: Start the stack", "      - if: false\n        name: Start the stack")], "skipped")
        self.assertTrue(any("must wait for" in e for e in self.findings(self.workflow[::-1].replace(build[::-1], "", 1)[::-1])))

    def test_the_jobs_are_the_known_ones_each_once(self):
        job = f"\n  check:\n{self.guard}\n    runs-on: ubuntu-latest\n"
        for text in (self.workflow + job, self.workflow + job.replace("check", "extra")):
            self.assertTrue(any("each once" in e for e in self.findings(text)))

    def test_default_permissions_cannot_write_or_be_implicit(self):
        default = "permissions:\n  contents: read\n"
        for bad in ("", "permissions: write-all\n", "permissions: {contents: write}\n", default + "  packages: write\n", default + "  contents: read\n"):
            with self.subTest(permissions=bad):
                self.assertTrue(any("permissions" in e for e in self.edited(default, bad)))
                self.assertTrue(any("ci.yml" in e and "permissions" in e for e in self.findings(ci=self.ci.replace(default, bad))))
        self.assertTrue(self.findings(ci=self.ci + "    permissions:\n      packages: write\n"))

    def test_writes_are_confined_to_the_named_jobs_and_scopes(self):
        self.refused([
            ("    timeout-minutes: 60", "    permissions:\n      packages: write"),
            ("    timeout-minutes: 60", "    permissions: write-all"),
            ("    timeout-minutes: 60", "    'permissions': {contents: write}"),
            ("packages: write", "packages: write\n      id-token: write"),
            ("attestations: write", "attestations: write\n      issues: write"),
            ("build-arm64:\n", "other:\n"),
            ("id-token: write", "id-token: read"),
        ], "permissions")

    def test_every_action_is_pinned_to_a_commit(self):
        self.refused([("actions/checkout@3d3c42e5aac5ba805825da76410c181273ba90b1", "actions/checkout@v7"),
                      ("      - name: Make the", "      - uses: someone/thing@main\n      - name: Make the")], "commit hash")
        self.assertTrue(any("ci.yml" in e for e in self.findings(ci=self.ci + "    steps:\n      - uses: actions/checkout@v7\n")))

    def test_another_workflow_file_is_refused(self):
        for name in ("other.yml", "other.yaml"):
            self.assertTrue(any(name in e for e in self.findings(files=("ci.yml", name, "publish.yml"))))


class RulePaths(unittest.TestCase):
    def test_own_glob_passes(self):
        text = '---\npaths:\n  - "app/**"\n---\nRules.\n'
        self.assertEqual(check_repo.rule_paths_failures("app.md", text), [])
        text = "---\npaths:\n  - web/**\n---\n"
        self.assertEqual(check_repo.rule_paths_failures("web.md", text), [])

    def test_empty_list_fails(self):
        text = "---\npaths:\n---\nRules.\n"
        self.assertEqual(len(check_repo.rule_paths_failures("eval.md", text)), 1)

    def test_wrong_part_fails(self):
        text = '---\npaths:\n  - "web/**"\n---\n'
        self.assertEqual(len(check_repo.rule_paths_failures("app.md", text)), 1)

    def test_no_front_matter_fails(self):
        self.assertEqual(len(check_repo.rule_paths_failures("app.md", "Rules.\n")), 1)

    def test_comment_between_globs_still_reports_extra_glob(self):
        text = "---\npaths:\n  - app/**\n  # note\n  - web/**\n---\n"
        failures = check_repo.rule_paths_failures("app.md", text)
        self.assertEqual(len(failures), 1)
        self.assertIn("web/**", failures[0])

    def test_inline_comment_after_glob_passes(self):
        text = '---\npaths:\n  - "app/**"  # the app\n---\n'
        self.assertEqual(check_repo.rule_paths_failures("app.md", text), [])


    def test_comment_after_paths_header_passes(self):
        text = '---\npaths: # app scope\n  - "app/**"\n---\n'
        self.assertEqual(check_repo.rule_paths_failures("app.md", text), [])

    def test_empty_item_next_to_a_glob_fails(self):
        for item in ('- ""', "- ''", "-"):
            text = f"---\npaths:\n  - app/**\n  {item}\n---\n"
            failures = check_repo.rule_paths_failures("app.md", text)
            self.assertEqual(len(failures), 1, item)
            self.assertIn("empty glob", failures[0])


class PlanInputs(unittest.TestCase):
    def test_listed_files_fail(self):
        failures = check_repo.plan_inputs_decision(0, ".hrn-in/a\0.hrn-in/b\0")
        self.assertEqual(len(failures), 2)

    def test_non_zero_exit_fails(self):
        failures = check_repo.plan_inputs_decision(128, "", detail="not a repository")
        self.assertEqual(len(failures), 1)
        self.assertIn("128", failures[0])

    def test_empty_output_passes(self):
        self.assertEqual(check_repo.plan_inputs_decision(0, ""), [])

    def test_missing_git_is_skipped(self):
        self.assertEqual(check_repo.plan_inputs_decision(None, "", FileNotFoundError("git")), [])

    def test_other_os_error_fails(self):
        failures = check_repo.plan_inputs_decision(None, "", PermissionError("denied"))
        self.assertEqual(len(failures), 1)
        self.assertIn("denied", failures[0])


GOOD_LOCK = "\n".join(
    [
        "# a comment",
        "--extra-index-url https://example.invalid/whl",
        "--only-binary :all:",
        "",
        "one-package==1.2.3 \\",
        "    --hash=sha256:aaaa \\",
        "    --hash=sha256:bbbb",
        "other_package==2.0+cpu \\",
        "    --hash=sha256:cccc",
        "    # via one-package",
        "",
    ]
)

GOOD_INSTALL = "RUN pip install --require-hashes --only-binary :all: -r /tmp/lock.txt\n"


class ThemesLocks(unittest.TestCase):
    def test_pinned_and_hashed_passes(self):
        self.assertEqual(check_repo.lock_failures("lock", GOOD_LOCK), [])

    def test_a_package_without_a_hash_fails(self):
        text = GOOD_LOCK.replace(" \\\n    --hash=sha256:cccc", "")
        failures = check_repo.lock_failures("lock", text)
        self.assertEqual(failures, ["lock: other_package==2.0+cpu has no sha256 hash"])

    def test_a_version_range_fails(self):
        text = GOOD_LOCK.replace("one-package==", "one-package>=")
        failures = check_repo.lock_failures("lock", text)
        self.assertEqual(len(failures), 1)
        self.assertIn("not pinned", failures[0])

    def test_a_bare_name_fails(self):
        failures = check_repo.lock_failures("lock", GOOD_LOCK + "third\n")
        self.assertEqual(failures, ["lock: third is not pinned to one version with =="])

    def test_source_builds_allowed_fails(self):
        text = GOOD_LOCK.replace("--only-binary :all:\n", "")
        failures = check_repo.lock_failures("lock", text)
        self.assertEqual(failures, ["lock: no line --only-binary :all:"])

    def test_an_empty_lock_fails(self):
        failures = check_repo.lock_failures("lock", "--only-binary :all:\n# nothing\n")
        self.assertEqual(failures, ["lock: no packages listed"])

    def test_install_that_demands_hashes_passes(self):
        self.assertEqual(check_repo.lock_install_failures("file", GOOD_INSTALL), [])

    def test_install_without_require_hashes_fails(self):
        text = GOOD_INSTALL.replace("--require-hashes ", "")
        failures = check_repo.lock_install_failures("file", text)
        self.assertEqual(failures, ["file: the requirements install lacks --require-hashes"])

    def test_install_that_may_build_from_source_fails(self):
        text = GOOD_INSTALL.replace("--only-binary :all: ", "")
        failures = check_repo.lock_install_failures("file", text)
        self.assertEqual(failures, ["file: the requirements install lacks --only-binary :all:"])

    def test_no_requirements_install_fails(self):
        failures = check_repo.lock_install_failures("file", "RUN pip install .\n")
        self.assertEqual(failures, ["file: no pip install from a requirements file"])


class ImagePins(unittest.TestCase):
    A = "sha256:" + "a" * 64
    B = "sha256:" + "b" * 64

    def failures(self, name, text):
        return check_repo.image_pin_failures([(name, text)])

    def test_the_repository_passes(self):
        here = os.getcwd()
        self.addCleanup(os.chdir, here)
        os.chdir(check_repo.ROOT)
        self.assertEqual(check_repo.image_pins_failures(), [])

    def test_images_with_a_digest_pass(self):
        dockerfile = (
            f"# syntax=docker/dockerfile:1@{self.A}\nFROM --platform=linux/amd64 php:8@{self.A} AS Base\n"
            f"FROM base\nFROM scratch\nCOPY --from=base a b\nCOPY --from=BASE a b\nCOPY --from=0 a b\nCOPY --from=tool/box:2@{self.A} a b\n"
            "RUN --mount=type=cache,from=base true\nCOPY --from=package . .\nCOPY --from=other . .\n"
        )
        stack = (
            "    build: { context: ./a, additional_contexts: { package: ./p } }\n"
            f"x-llm-image: &llm ghcr.io/o/llm@{self.A} # 1\n    image: *llm\n    image: ${{PREFIX:-a}}/app:local\n"
            f"      - uses: docker://alpine:3@{self.A}\n    container:\n      - uses: actions/checkout@{'c' * 40} # v7\n"
        )
        script = (
            f'DB_IMAGE="o/db@{self.A}" # 1.2\nimage="check:run-$id"\ntried_image=1 run_image=name-3\n'
            "docker build --build-context other=packages/other .\n"
            'docker run --rm --name "$name" ${more[@]+"${more[@]}"} -v "$data:/data" \\\n  --env "A=b c" -e X=1 "$DB_IMAGE" curl host:8080\n'
            f"docker pull --quiet redis:7@{self.A}\n# docker run o/db:1.2\necho 'use alpine:3.20 here'\ndocker container rm a:1\n"
        )
        files = [("app/check.Dockerfile", dockerfile), ("compose.yaml", stack), ("scripts/a.sh", script)]
        self.assertEqual(check_repo.image_pin_failures(files), [])

    def test_an_image_without_a_digest_or_its_tag_fails(self):
        for name, line in (
            ("a/Dockerfile", "# syntax=docker/dockerfile:1"),
            ("a/Dockerfile", "FROM php:8.4 AS base"),
            ("a/check.Dockerfile", "from --platform=linux/amd64 php"),
            ("a/Dockerfile", "COPY --from=composer:2 /a /b"),
            ("a/Dockerfile", "COPY --from=composer /a /b"),
            ("a/Dockerfile", "RUN --mount=type=bind,from=o/tool,target=/t true"),
            ("a/Dockerfile", f"FROM o/db@{self.A}"),
            ("compose.yaml", "    image: o/db:1"),
            ("compose.yaml", '    image: "redis"'),
            ("compose.yaml", "x-db-image: &db o/db:1"),
            ("compose.yaml", "    image: o/db@sha256:abc # 1"),
            ("compose.yaml", f"    image: o/db@{self.A}"),
            (".github/workflows/ci.yml", "      - image: o/db:1"),
            (".github/workflows/ci.yml", "    container: node:22"),
            (".github/workflows/ci.yml", "      - uses: docker://alpine:3.20"),
            ("scripts/a.sh", 'DB_IMAGE="postgres"'),
            ("scripts/a.sh", "  local image=postgres:16"),
            ("scripts/a.sh", "docker run --rm redis:7"),
            ("scripts/a.sh", "docker run --rm redis"),
            ("scripts/a.sh", "DB_IMAGE=postgres"),
            ("scripts/a.sh", f"docker pull alpine:3@{self.A} && docker run redis:7"),
            ("scripts/a.sh", f"docker pull alpine@{self.A} # pinned by digest"),
            ("scripts/a.sh", "if ! docker pull alpine:latest; then"),
            ("scripts/a.sh", 'out="$(docker run --name "a b" --env=X=1 -d o/db:1.2-pg16 true)"'),
            ("scripts/a.sh", "docker container create --network none \\\n  alpine:3.20 true"),
            ("scripts/a.sh", f'DB_IMAGE="o/db@{self.A}"'),
        ):
            with self.subTest(name=name, line=line):
                failures = self.failures(name, "\n" + line + "\n")
                self.assertEqual(len(failures), 1, failures)
                self.assertTrue(failures[0].startswith(f"{name}:2: "), failures)

    def test_the_image_of_a_docker_command_is_found_among_its_options(self):
        for command, image in (
            ("docker run --env=X=1 o/db:1 true", "o/db:1"),
            ("docker run --rm -d o/db:1 true", "o/db:1"),
            ("docker run --network none -v cache:/b o/db:1 true", "o/db:1"),
            ('docker run ${more[@]+"${more[@]}"} "${less[@]}" o/db:1 true', "o/db:1"),
            ('docker run --name "a b" "$IMAGE" o/db:1', "$IMAGE"),
            ("(docker pull o/db:1)", "o/db:1"),
            ("docker image pull o/db:1; true", "o/db:1"),
            ("docker run -dit o/db:1 sh", "o/db:1"),
        ):
            with self.subTest(command=command):
                self.assertEqual(list(check_repo.docker_images(command)), [(1, image)])

    def test_one_tag_has_one_digest_everywhere(self):
        first = ("compose.yaml", f"    image: o/db@{self.A} # 1-pg16\n")
        for name, text in (
            ("scripts/a.sh", f'DB_IMAGE="o/db@{self.B}" # 1-pg16\n'),
            ("a/Dockerfile", f"FROM o/db:1-pg16@{self.B}\n"),
        ):
            with self.subTest(name=name):
                self.assertEqual(len(check_repo.image_pin_failures([first, (name, text)])), 1)
                self.assertEqual(check_repo.image_pin_failures([first, (name, text.replace(self.B, self.A))]), [])
                self.assertEqual(check_repo.image_pin_failures([first, (name, text.replace("1-pg16", "2-pg16"))]), [])


class WordingHits(unittest.TestCase):
    def test_clean_text_passes(self):
        self.assertEqual(check_repo.wording_hits("a.md", "Plain text.\nRun scripts/check.sh.\n"), [])

    def test_each_rule_is_found(self):
        # Built from parts so this file does not trip the check it tests.
        text = "\n".join(
            [
                "see " + "C" + ":\\Users\\someone\\file",
                "see /" + "home/someone/file",
                "Co-Authored" + "-By: Someone",
                "a " + chr(0x2014) + " b",
            ]
        )
        hits = check_repo.wording_hits("a.md", text)
        self.assertEqual(len(hits), 4)
        self.assertTrue(hits[0].startswith("a.md:1:"))
        self.assertTrue(hits[3].startswith("a.md:4:"))

    def test_single_component_drive_path_is_found(self):
        for path in ("C" + ":\\worktree", "D" + ":/data"):
            hits = check_repo.wording_hits("a.md", "see " + path)
            self.assertEqual(len(hits), 1, path)
            self.assertIn("drive path", hits[0])

    def test_url_scheme_is_not_a_drive_path(self):
        self.assertEqual(check_repo.wording_hits("a.md", "see https://example.org/a"), [])

    def test_bracketed_drive_path_is_found(self):
        hits = check_repo.wording_hits("a.md", "see " + "C" + ":\\[worktree]")
        self.assertEqual(len(hits), 1)

    def test_compose_mounts_are_not_drive_paths(self):
        for mount in ("./x:/data", "vol:/data"):
            self.assertEqual(check_repo.wording_hits("a.md", "- " + mount), [], mount)


if __name__ == "__main__":
    unittest.main()
