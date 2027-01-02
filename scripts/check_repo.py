#!/usr/bin/env python3
"""Repository checks that need no toolchain: files, layout, agent guides, settings, CI, wording."""
import json
import os
import re
import subprocess
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))

REQUIRED_FILES = [
    "AGENTS.md",
    "CLAUDE.md",
    "README.md",
    "LICENSE",
    "CHANGELOG.md",
    ".gitignore",
    ".gitattributes",
    "compose.yaml",
    "docs/design.md",
    "scripts/check.sh",
    "scripts/check_app.sh",
    "scripts/check_repo.py",
    "scripts/tests/test_check_repo.py",
    ".github/workflows/ci.yml",
    "app/.env.example",
    "app/Dockerfile",
    "app/composer.json",
    "app/composer.lock",
    ".claude/settings.json",
    ".claude/skills/check/SKILL.md",
    ".claude/rules/app.md",
    ".claude/rules/web.md",
    ".claude/rules/analyst.md",
    ".claude/rules/packages.md",
    ".claude/rules/eval.md",
]

REQUIRED_DIRS = [
    "app",
    "web",
    "analyst",
    "packages/retrieval",
    "packages/themes",
    "packages/evaluation",
    "eval",
    "deploy",
    "docs",
    "scripts",
]

ATTRIBUTION = {"commit": "", "pr": "", "sessionUrl": False}
MAX_WORDING_HITS = 20

# The lookbehind keeps Compose mounts (./x:/data, vol:/data) and URL schemes out.
DRIVE_PATH = re.compile(r"(?<![A-Za-z0-9_./-])[A-Za-z]:[\\/](?![\\/])[^\s\\/]")
HOME_PATH = re.compile(r"/(?:Users|home)/[A-Za-z0-9_.-]+")
EM_DASH = chr(0x2014)
SHELL_TOOLS = ("Bash", "PowerShell")
# The options of `docker run` that take no value; after any other one comes its value.
DOCKER_FLAG = re.compile(r"--(?:rm|detach|init|interactive|tty|quiet|read-only|privileged)|-[ditq]+")
RULE_ENTRY = re.compile(r"^(Bash|PowerShell)\((.*)\)$", re.DOTALL)
JOB_HEADER = re.compile(r"""^  (?:"([^"]*)"|'([^']*)'|([^\s:#"'][^:]*?))\s*:""")
JOB_IF = re.compile(r"^    if:(.*)$")
TRAILING_COMMENT = re.compile(r"\s+#.*$")
PRIVATE_GUARD = "${{ !github.event.repository.private }}"
RULE_GLOBS = {
    "app.md": "app/**",
    "web.md": "web/**",
    "analyst.md": "analyst/**",
    "packages.md": "packages/**",
    "eval.md": "eval/**",
}
PATHS_ITEM = re.compile(r"^\s+-\s*(.*?)\s*$")
THEMES_LOCKS = [
    "packages/themes/requirements/core.txt",
    "packages/themes/requirements/bertopic.txt",
]
THEMES_DOCKERFILE = "packages/themes/check.Dockerfile"
WHEELS_ONLY = "--only-binary :all:"
PINNED = re.compile(r"^[A-Za-z0-9][A-Za-z0-9._-]*==[^\s=]+$")


def read_text(path):
    with open(path, encoding="utf-8") as handle:
        return handle.read()


def required_files_failures():
    failures = []
    for name in REQUIRED_FILES:
        if not os.path.isfile(name):
            failures.append(f"missing {name}")
        elif os.path.getsize(name) == 0:
            failures.append(f"empty {name}")
    return failures


def layout_failures():
    return [f"missing directory {name}" for name in REQUIRED_DIRS if not os.path.isdir(name)]


def agents_md_failures():
    failures = []
    try:
        lines = read_text("AGENTS.md").splitlines()
        if len(lines) > 100:
            failures.append(f"AGENTS.md has {len(lines)} lines, at most 100 allowed")
    except OSError as err:
        failures.append(f"cannot read AGENTS.md: {err}")
    try:
        first = read_text("CLAUDE.md").splitlines()[:1]
        if first != ["@AGENTS.md"]:
            failures.append("first line of CLAUDE.md is not exactly @AGENTS.md")
    except OSError as err:
        failures.append(f"cannot read CLAUDE.md: {err}")
    return failures


def unquote(value):
    if len(value) >= 2 and value[0] == value[-1] and value[0] in "\"'":
        return value[1:-1]
    return value


def rule_paths_failures(name, text):
    lines = text.splitlines()
    if not lines or lines[0].strip() != "---":
        return [f"{name}: no front matter block"]
    end = next((i for i, line in enumerate(lines[1:], 1) if line.strip() == "---"), None)
    if end is None:
        return [f"{name}: front matter block is not closed"]
    front = lines[1:end]
    start = next((i for i, line in enumerate(front) if TRAILING_COMMENT.sub("", line).rstrip() == "paths:"), None)
    if start is None:
        return [f"{name}: front matter has no paths: list"]
    globs = []
    for line in front[start + 1:]:
        if not line.strip() or line.strip().startswith("#"):
            continue
        match = PATHS_ITEM.match(line)
        if not match:
            break  # the next key ends the list
        value = TRAILING_COMMENT.sub("", " " + match.group(1)).strip()
        globs.append(unquote(value))
    if "" in globs:
        return [f"{name}: paths: list has an empty glob"]
    if not globs:
        return [f"{name}: paths: list is empty"]
    wanted = RULE_GLOBS.get(name)
    if wanted is not None and globs != [wanted]:
        return [f"{name}: paths: must be exactly [{wanted}], found {globs}"]
    return []


def rules_paths_failures():
    failures = []
    folder = os.path.join(".claude", "rules")
    if not os.path.isdir(folder):
        return [f"missing directory {folder}"]
    for name in sorted(os.listdir(folder)):
        if name.endswith(".md"):
            failures.extend(rule_paths_failures(name, read_text(os.path.join(folder, name))))
    return failures


def changelog_failures():
    try:
        lines = read_text("CHANGELOG.md").splitlines()
    except OSError as err:
        return [f"cannot read CHANGELOG.md: {err}"]
    if "## [Unreleased]" not in lines:
        return ["CHANGELOG.md has no line '## [Unreleased]'"]
    return []


def settings_failures(data):
    failures = []
    if not isinstance(data, dict):
        return ["settings are not a JSON object"]
    if data.get("attribution") != ATTRIBUTION:
        failures.append(f"attribution must equal {json.dumps(ATTRIBUTION)}")
    permissions = data.get("permissions")
    if not isinstance(permissions, dict):
        return failures + ["permissions is missing or not an object"]
    for key in ("allow", "ask", "deny"):
        entries = permissions.get(key)
        if not isinstance(entries, list) or not all(isinstance(e, str) for e in entries):
            failures.append(f"permissions.{key} must be a list of strings")
            continue
        present = set(entries)
        for entry in entries:
            if entry in SHELL_TOOLS:
                failures.append(f"permissions.{key}: bare {entry} rule matches every command")
                continue
            match = RULE_ENTRY.match(entry)
            if not match:
                continue
            # Nothing left after removing wildcards and colons means any command matches.
            if key == "allow" and not re.sub(r"[*:\s]", "", match.group(2)):
                failures.append(f"permissions.allow: {entry} allows every command")
            twin_tool = "PowerShell" if match.group(1) == "Bash" else "Bash"
            twin = f"{twin_tool}({match.group(2)})"
            if twin not in present:
                failures.append(f"permissions.{key}: {entry} has no twin {twin}")
    return failures


def settings_file_failures():
    path = os.path.join(".claude", "settings.json")
    try:
        data = json.loads(read_text(path))
    except (OSError, ValueError) as err:
        return [f"cannot parse {path}: {err}"]
    return settings_failures(data)


def ci_guard_failures(text, publish=False):
    lines = text.splitlines()
    start = next((i for i, line in enumerate(lines) if line.rstrip() == "jobs:"), None)
    if start is None:
        return ["no top-level jobs: line"]
    jobs = []  # (job id, lines of its block)
    for line in lines[start + 1:]:
        if line and not line.startswith((" ", "#")):
            break
        stripped = line.strip()
        if not stripped or stripped.startswith("#"):
            continue
        if line.startswith("  ") and not line.startswith("   "):
            match = JOB_HEADER.match(line)
            job_id = next((g for g in match.groups() if g is not None), "") if match else stripped
            jobs.append((job_id.strip(), []))
        elif jobs:
            jobs[-1][1].append(line)
    if not jobs:
        return ["no jobs found under jobs:"]
    failures = []
    if publish:
        failures.extend(publish_failures(lines, jobs))
    for job_id, block in jobs:
        # The guard must be the first key, so no earlier multi-line value can hide it.
        first = next((l for l in block if l.strip() and not l.strip().startswith("#")), "")
        match = JOB_IF.match(first)
        guards = [line for line in block if re.match(r'''^    ["']?if["']?\s*:''', line)]
        if len(guards) != 1 or not match or if_value(match.group(1)) != PRIVATE_GUARD:
            failures.append(f"job {job_id} needs if: {PRIVATE_GUARD} as its first key")
    return failures


def if_value(raw):
    value = TRAILING_COMMENT.sub("", raw.strip()).strip()
    return unquote(value)


# The jobs of the publishing workflow: what each waits for, may write, and has to run, in this order.
PUBLISH_JOBS = {
    "check": ("", set(), ["        run: bash scripts/publish_release.sh unpublished", "        run: bash scripts/check.sh"]),
    "build-amd64": ("[check]", {"packages: write"}, [
        "    steps: &build",
        """          bash scripts/check_release.sh "$IMAGE" "${GITHUB_REF_NAME#v}" "${digests[@]}\"""",
    ]),
    "build-arm64": ("[check]", {"packages: write"}, ["    steps: *build"]),
    "publish": ("[build-amd64, build-arm64]", {"contents: write", "packages: write", "id-token: write", "attestations: write"}, [
        """          digests="$(bash scripts/publish_release.sh index "$AMD64" "$ARM64")\"""",
        *(f"          subject-digest: ${{{{ steps.images.outputs.{name} }}}}" for name in ("app", "web", "analyst", "proxy", "backup")),
        "          subject-path: ${{ steps.bundle.outputs.path }}",
        """          bash scripts/publish_release.sh tag "${digests[@]}\"""",
        """        run: bash scripts/publish_release.sh release "$ARCHIVE" "$ATTESTATION\"""",
    ]),
    "latest": ("[publish]", {"packages: write"}, ["""          bash scripts/publish_release.sh latest "${digests[@]}\""""]),
}
# What changes a registry or a release belongs in the tested script, called by the lines above.
PUBLISHES = re.compile(r"publish_release\.sh|imagetools|docker push|gh release|gh api|--push\b")

# Another action could push an image or change a release by itself.
PUBLISH_ACTIONS = {"actions/checkout", "actions/attest-build-provenance", "docker/login-action", "docker/setup-buildx-action"}


def plain_lines(lines):
    return [TRAILING_COMMENT.sub("", line).rstrip() for line in lines if line.strip() and not line.lstrip().startswith("#")]


def key(name, line):
    return re.match(rf"""^\s*(?:- )?["']?{name}["']?\s*:""", line)


def publish_failures(lines, jobs):
    """Keep the trigger, the order of the jobs and their tests in one explicit, auditable form."""
    failures = []
    clean = plain_lines(lines)
    triggers = []
    for i, line in enumerate(clean):
        if key("on", line) and not line.startswith(" "):
            triggers.append(line)
            for child in clean[i + 1:]:
                if not child.startswith(" "):
                    break
                triggers.append(child)
    if triggers != ["on:", "  push:", "    tags: ['v*']"]:
        failures.append("publish trigger must be v* tag pushes only")
    if sorted(name for name, _ in jobs) != sorted(PUBLISH_JOBS):
        failures.append(f"publish jobs must be {', '.join(PUBLISH_JOBS)}, each once")
    for name, block in jobs:
        needs, _, runs = PUBLISH_JOBS.get(name, ("", set(), []))
        block = plain_lines(block)
        if [line for line in block if line.startswith("    ") and line[4] != " " and key("needs", line)] != ([f"    needs: {needs}"] if needs else []):
            failures.append(f"job {name} must wait for {needs or 'nothing'}")
        after = 0
        for line in runs:
            if line in block[after:]:
                after = block.index(line, after) + 1
            else:
                failures.append(f"job {name} must hold the line{' later' if line in block else ''}: {line.strip()}")
        for line in block:
            # The checks read one key per line.
            if re.match(r"\s*-(\s*$|\s{2}|\s*\{)", line):
                failures.append(f"job {name} has a step in another spelling: {line.strip()}")
            if key("uses", line) and if_value(line.split(":", 1)[1]).split("@")[0] not in PUBLISH_ACTIONS:
                failures.append(f"job {name} uses an unknown action: {line.strip()}")
            if PUBLISHES.search(line) and (line not in runs or block.count(line) > 1):
                failures.append(f"job {name} publishes by an unknown line: {line.strip()}")
        if any(key("continue-on-error", line) or (key("if", line) and line.startswith("     ")) for line in block):
            failures.append(f"job {name} has a step that can be skipped or can fail unseen")
    return failures


def permission_failures(text, grants):
    """Every workflow reads only, except the jobs named in grants, which hold exactly those."""
    failures = []
    permissions = {}
    job = None
    in_jobs = False
    clean = plain_lines(text.splitlines())
    for i, line in enumerate(clean):
        if not line.startswith(" "):
            in_jobs = line == "jobs:"
            job = None
        elif in_jobs and (match := JOB_HEADER.match(line)):
            job = next(g for g in match.groups() if g is not None)
        if not key("permissions", line):
            continue
        indent = "    " if job else ""
        if line != indent + "permissions:" or job in permissions or in_jobs != bool(job):
            failures.append("unexpected permissions declaration")
            continue
        entries = []
        for child in clean[i + 1:]:
            if not child.startswith(indent + " "):
                break
            entries.append(child.removeprefix(indent + "  "))
        if len(set(entries)) != len(entries):
            failures.append("duplicate permissions entry")
        permissions[job] = set(entries)
    if permissions.pop(None, None) != {"contents: read"}:
        failures.append("workflow permissions must default to contents: read")
    for name, entries in permissions.items():
        if entries != grants.get(name, {"contents: read"}):
            failures.append(f"unexpected permissions for job {name}")
    for name in grants.keys() - permissions.keys():
        failures.append(f"missing permissions for job {name}")
    return failures


def action_failures(text):
    used = [if_value(line.split(":", 1)[1]) for line in plain_lines(text.splitlines()) if key("uses", line)]
    return [f"action {name} needs a full commit hash" for name in used
            if not name.startswith(("./", "docker://")) and not re.search(r"@[0-9a-f]{40}$", name)]


def ci_failures():
    folder = os.path.join(".github", "workflows")
    grants = {name: writes | ({"contents: read"} if "contents: write" not in writes else set())
              for name, (_, writes, _) in PUBLISH_JOBS.items() if writes}
    try:
        names = sorted(os.listdir(folder))
    except OSError as err:
        return [f"cannot read {folder}: {err}"]
    failures = [f"{folder}: only ci.yml and publish.yml belong here, found {name}" for name in names if name not in ("ci.yml", "publish.yml")]
    for name in ("ci.yml", "publish.yml"):
        path = os.path.join(folder, name)
        publish = name == "publish.yml"
        try:
            text = read_text(path)
        except OSError as err:
            failures.append(f"cannot read {path}: {err}")
            continue
        found = ci_guard_failures(text, publish) + permission_failures(text, grants if publish else {}) + action_failures(text)
        failures.extend(f"{path}: {msg}" for msg in found)
    return failures


def lock_entries(text):
    entries = []
    current = ""
    for line in text.splitlines():
        stripped = line.strip()
        if not current and (not stripped or stripped.startswith("#")):
            continue
        current = (current + " " + stripped.rstrip("\\").strip()).strip()
        if not stripped.endswith("\\"):
            entries.append(current)
            current = ""
    if current:
        entries.append(current)
    return entries


def lock_failures(name, text):
    failures = []
    entries = lock_entries(text)
    if WHEELS_ONLY not in entries:
        failures.append(f"{name}: no line {WHEELS_ONLY}")
    packages = [entry.split() for entry in entries if not entry.startswith("-")]
    if not packages:
        failures.append(f"{name}: no packages listed")
    for parts in packages:
        if not PINNED.match(parts[0]):
            failures.append(f"{name}: {parts[0]} is not pinned to one version with ==")
        elif not any(part.startswith("--hash=sha256:") for part in parts[1:]):
            failures.append(f"{name}: {parts[0]} has no sha256 hash")
    return failures


def lock_install_failures(name, text):
    # The hashes only count when the install that reads them demands them.
    installs = [line for line in text.splitlines() if "pip install" in line and " -r " in line]
    if not installs:
        return [f"{name}: no pip install from a requirements file"]
    failures = []
    for line in installs:
        for flag in ("--require-hashes", WHEELS_ONLY):
            if flag not in line:
                failures.append(f"{name}: the requirements install lacks {flag}")
    return failures


def themes_locks_failures():
    failures = []
    for name in THEMES_LOCKS:
        try:
            failures.extend(lock_failures(name, read_text(name)))
        except OSError as err:
            failures.append(f"cannot read {name}: {err}")
    try:
        failures.extend(lock_install_failures(THEMES_DOCKERFILE, read_text(THEMES_DOCKERFILE)))
    except OSError as err:
        failures.append(f"cannot read {THEMES_DOCKERFILE}: {err}")
    if len(failures) > MAX_WORDING_HITS:
        extra = len(failures) - MAX_WORDING_HITS
        failures = failures[:MAX_WORDING_HITS] + [f"... and {extra} more"]
    return failures


def docker_images(text):
    """Yield (line, image) for each `docker pull`, `run` or `create` of a script."""
    lines = text.splitlines()
    for number, line in enumerate(lines, 1):
        if line.lstrip().startswith("#"):
            continue
        starts = list(re.finditer(r"(?:^|[\s;&|(])docker\s+(?:image\s+|container\s+)?(?:pull|run|create)\s", line))
        if not starts:
            continue
        command, after = line, number
        while command.endswith("\\") and after < len(lines):
            command = command[:-1] + lines[after]
            after += 1
        # A quoted part is one word, whatever it holds.
        for start in starts:
            words = iter(re.findall(r"""(?:"(?:\\.|[^"\\])*"|'[^']*'|[^\s"'])+""", command[start.end():]))
            for word in words:
                # An array holds options; its images are found where a variable gets them.
                if re.match(r'"?\$\{\w+\[@\]', word):
                    continue
                if not word.startswith("-"):
                    yield number, word.strip("\"'").rstrip(";)")
                    break
                if "=" not in word and not DOCKER_FLAG.fullmatch(word):
                    next(words, None)


def image_references(path_name, text, contexts=()):
    """Yield (line, reference, tag) for each image a file pulls or builds from."""
    base = os.path.basename(path_name)
    lines = text.splitlines()
    found = []
    if "Dockerfile" in base:
        stages = {"scratch", *contexts}
        for number, line in enumerate(lines, 1):
            syntax = re.match(r"#\s*syntax\s*=\s*(\S+)", line, re.I)
            start = re.match(r"\s*FROM\s+(?:--\S+\s+)*(\S+)(?:\s+AS\s+(\S+))?", line, re.I)
            if syntax:
                found.append((number, syntax[1]))
            elif start:
                if start[1].lower() not in stages:
                    found.append((number, start[1]))
                stages.add((start[2] or "").lower())
            elif not line.lstrip().startswith("#"):
                for name in re.findall(r"(?:--|[\s,])from=([^\s,]+)", line):
                    if name.lower() not in stages and not name.isdigit():
                        found.append((number, name))
    elif base.endswith((".yaml", ".yml")):
        for number, line in enumerate(lines, 1):
            image = re.match(r"\s*(?:-\s+)?(?:image|container|x-[\w-]*image):\s*(?:&\S+\s+)?[\"']?([^\s\"'#]+)", line)
            action = re.match(r"\s*(?:-\s+)?uses:\s*[\"']?docker://([^\s\"'#]+)", line)
            # A variable names an image the stack builds itself; an alias points at a line read here.
            if (image or action) and not (image or action)[1].startswith(("$", "*")):
                found.append((number, (image or action)[1]))
    elif base.endswith(".sh"):
        for number, line in enumerate(lines, 1):
            if not line.lstrip().startswith("#"):
                found += [(number, name) for _, name in re.findall(r"\b\w*image=([\"'])([a-z][\w./:@-]*)\1", line, re.I)]
                found += [(number, name) for name in re.findall(r"\b\w*image=([a-z][\w.-]*[/:@][\w./:@-]*|[a-z]+(?=\s|$))", line, re.I)]
        found += [(number, name) for number, name in docker_images(text) if "$" not in name]
    for number, reference in found:
        comment = lines[number - 1].partition(" #")[2].split()
        # A word without a digit is an explanation, not a tag.
        yield number, reference, comment[0] if comment and re.search(r"\d", comment[0]) else None


def image_pin_failures(files):
    """Every image by digest with its tag beside it, and one digest for one tag. `files` is a list of (path, text)."""
    failures = []
    known = {}
    contexts = set()
    for _, text in files:
        contexts.update(re.findall(r"--build-context[ =]([\w-]+)=", text))
        for group in re.findall(r"additional_contexts:\s*\{([^}]*)\}", text):
            contexts.update(re.findall(r"([\w-]+):\s", group))
    for path_name, text in files:
        for number, reference, tag in image_references(path_name, text, contexts):
            name, _, digest = reference.partition("@")
            if not re.fullmatch(r"sha256:[0-9a-f]{64}", digest):
                failures.append(f"{path_name}:{number}: {reference} has no digest")
                continue
            repository, inline = re.fullmatch(r"(.*?)(?::([^:/]+))?", name).groups()
            tag = inline or tag
            if not tag:
                failures.append(f"{path_name}:{number}: {repository} has no tag beside its digest")
                continue
            first = known.setdefault((repository, tag), (digest, f"{path_name}:{number}"))
            if first[0] != digest:
                failures.append(f"{path_name}:{number}: {repository} {tag} has another digest than {first[1]}")
    return failures


def image_pins_failures():
    files = []
    for name in project_files():
        base = os.path.basename(name)
        # The tests name invented images.
        if os.path.isfile(name) and not name.startswith("scripts/tests/") and ("Dockerfile" in base or base.endswith((".yaml", ".yml", ".sh"))):
            files.append((name, read_text(name)))
    return image_pin_failures(files)


def wording_hits(path_name, text):
    hits = []
    for number, line in enumerate(text.splitlines(), 1):
        reasons = []
        if DRIVE_PATH.search(line):
            reasons.append("Windows drive path")
        if HOME_PATH.search(line):
            reasons.append("home folder path")
        if "Co-Authored-By:" in line or "Generated with [" in line:
            reasons.append("attribution line")
        if EM_DASH in line:
            reasons.append("em dash")
        for reason in reasons:
            hits.append(f"{path_name}:{number}: {reason}")
    return hits


def project_files():
    try:
        out = subprocess.run(
            ["git", "ls-files", "-z", "--cached", "--others", "--exclude-standard"],
            capture_output=True,
            check=True,
        ).stdout.decode("utf-8", errors="replace")
        return sorted(set(name for name in out.split("\0") if name))
    except (OSError, subprocess.CalledProcessError):
        found = []
        for folder, dirs, files in os.walk("."):
            dirs[:] = [d for d in dirs if d != ".git"]
            for name in files:
                found.append(os.path.relpath(os.path.join(folder, name), ".").replace(os.sep, "/"))
        return sorted(found)


def public_wording_failures():
    hits = []
    for name in project_files():
        if name == "scripts/check_repo.py" or name.startswith(".hrn-in/"):
            continue
        if not os.path.isfile(name):
            continue
        try:
            with open(name, "rb") as handle:
                text = handle.read().decode("utf-8")
        except (OSError, UnicodeDecodeError):
            continue
        hits.extend(wording_hits(name, text))
    if len(hits) > MAX_WORDING_HITS:
        extra = len(hits) - MAX_WORDING_HITS
        hits = hits[:MAX_WORDING_HITS] + [f"... and {extra} more"]
    return hits


def plan_inputs_decision(code, out, error=None, detail=""):
    if isinstance(error, FileNotFoundError):
        return []  # no git here, so nothing can be tracked
    if error is not None:
        return [f"cannot run git: {error}"]
    if code != 0:
        return [f"git ls-files exited {code}: {detail.strip()}"]
    return [f"tracked local input file {name}" for name in out.split("\0") if name]


def plan_inputs_failures():
    try:
        done = subprocess.run(["git", "ls-files", "-z", "--cached", "--", ".hrn-in"], capture_output=True)
    except OSError as err:
        return plan_inputs_decision(None, "", err)
    return plan_inputs_decision(
        done.returncode,
        done.stdout.decode("utf-8", errors="replace"),
        detail=done.stderr.decode("utf-8", errors="replace"),
    )


CHECKS = [
    ("required-files", required_files_failures),
    ("layout", layout_failures),
    ("agents-md", agents_md_failures),
    ("rules-paths", rules_paths_failures),
    ("changelog", changelog_failures),
    ("settings", settings_file_failures),
    ("ci-private-guard", ci_failures),
    ("themes-locks", themes_locks_failures),
    ("image-pins", image_pins_failures),
    ("public-wording", public_wording_failures),
    ("no-plan-inputs", plan_inputs_failures),
]


def main():
    os.chdir(ROOT)
    failed = False
    for name, check in CHECKS:
        try:
            failures = check()
        except Exception as err:  # a crashing check must still count as a failure
            failures = [f"check crashed: {err!r}"]
        if failures:
            failed = True
            print(f"FAIL {name}: {failures[0]}")
            for extra in failures[1:]:
                print(f"     {extra}")
        else:
            print(f"ok   {name}")
    if failed:
        return 1
    print("repository checks passed")
    return 0


if __name__ == "__main__":
    sys.exit(main())
