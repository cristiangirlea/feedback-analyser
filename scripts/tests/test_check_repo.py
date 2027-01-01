import importlib.util
import os
import unittest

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
