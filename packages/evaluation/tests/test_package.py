from __future__ import annotations

import ast
import re
import subprocess
import sys
from importlib import metadata, resources
from pathlib import Path

import scorefiles
from scorefiles import baseline
from support import installed_command, run_cli

SOURCE = Path(__file__).parent.parent / "src" / "scorefiles"
ALLOWED = {"numpy", "sklearn", "scorefiles"}
# Only the adapter of the baseline extra imports the extra's libraries.
EXTRA_ONLY = {"_ragas.py": {"ragas", "langchain_core"}}


def test_the_package_imports_only_its_two_dependencies() -> None:
    files = sorted(SOURCE.glob("*.py"))
    assert len(files) > 10
    for file in files:
        for node in ast.walk(ast.parse(file.read_text(encoding="utf-8"))):
            names: list[str] = []
            if isinstance(node, ast.Import):
                names = [alias.name for alias in node.names]
            elif isinstance(node, ast.ImportFrom) and node.level == 0 and node.module:
                names = [node.module]
            for name in names:
                top = name.split(".")[0]
                allowed = ALLOWED | EXTRA_ONLY.get(file.name, set())
                assert top in allowed or top in sys.stdlib_module_names, f"{file.name}: {name}"


def test_the_installed_distribution_is_typed_and_versioned() -> None:
    assert metadata.version("scorefiles") == scorefiles.__version__
    assert resources.files("scorefiles").joinpath("py.typed").is_file()
    requires = metadata.requires("scorefiles") or []
    runtime = sorted(line.split(">")[0] for line in requires if "extra ==" not in line)
    assert runtime == ["numpy", "scikit-learn"]


def test_the_console_command_and_the_module_report_the_version() -> None:
    command = installed_command()
    done = subprocess.run([command, "--version"], capture_output=True, text=True, check=False)
    assert (done.returncode, done.stdout.strip()) == (0, scorefiles.__version__)
    assert run_cli("--version").stdout.strip() == scorefiles.__version__


def test_a_command_is_required() -> None:
    assert run_cli().returncode == 2
    assert run_cli("score").returncode == 2


def test_the_threshold_and_page_commands_load_no_scoring_library() -> None:
    code = (
        "import sys, scorefiles, scorefiles.cli, scorefiles.gate, scorefiles.page;"
        "print(sorted(m for m in ('numpy', 'sklearn', 'scipy') if m in sys.modules))"
    )
    done = subprocess.run([sys.executable, "-c", code], capture_output=True, text=True, check=False)
    assert (done.returncode, done.stdout.strip()) == (0, "[]"), done.stderr


def test_every_public_name_resolves() -> None:
    for name in scorefiles.__all__:
        assert getattr(scorefiles, name) is not None
    assert not hasattr(scorefiles, "no_such_name")


def test_the_check_image_is_pinned_by_digest_and_hash() -> None:
    package = Path(__file__).parent.parent
    dockerfile = (package / "check.Dockerfile").read_text(encoding="utf-8")
    bases = [line for line in dockerfile.splitlines() if line.startswith("FROM ")]
    assert len(bases) == 1
    assert re.fullmatch(r"FROM python:3\.12\.\d+-slim@sha256:[0-9a-f]{64}", bases[0])
    assert "ARG LOCK=requirements-check.txt" in dockerfile
    assert "--require-hashes --only-binary :all: --no-deps -r /tmp/requirements.txt" in dockerfile
    assert "--no-index --no-deps --no-build-isolation ." in dockerfile

    pins: dict[str, dict[str, str]] = {}
    for lock in ("requirements-check.txt", "requirements-baseline.txt"):
        text = (package / lock).read_text(encoding="utf-8")
        entries = [
            entry
            for entry in text.replace("\\\n", " ").splitlines()
            if entry.strip() and not entry.startswith("#")
        ]
        assert len(entries) >= 15
        pins[lock] = {}
        for entry in entries:
            requirement, *hashes = entry.split()
            assert re.fullmatch(r"[A-Za-z0-9_.-]+==[0-9][0-9a-z.]*", requirement), entry
            assert hashes, entry
            for value in hashes:
                assert re.fullmatch(r"--hash=sha256:[0-9a-f]{64}", value), entry
            name, version = requirement.split("==")
            pins[lock][re.sub(r"[-_.]+", "-", name).lower()] = version
    # The extra's image holds the default image's tools at the same versions.
    core, extra = pins["requirements-check.txt"], pins["requirements-baseline.txt"]
    assert {name: extra.get(name) for name in core} == core
    assert extra["ragas"] == baseline.RAGAS_VERSION


def test_the_extra_pins_the_adapters_ragas_version() -> None:
    package = Path(__file__).parent.parent
    manifest = (package / "pyproject.toml").read_text(encoding="utf-8")
    assert f'baseline = ["ragas=={baseline.RAGAS_VERSION}"]' in manifest
