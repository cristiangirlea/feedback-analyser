"""Check the real Bake targets without starting a build."""
import json
import os
from pathlib import Path
import shutil
import subprocess
import unittest

ROOT = Path(__file__).resolve().parents[2]
IMAGES = ("app", "web", "analyst", "proxy", "backup")
LABELS = {"SOURCE": "https://example.invalid/fork/project", "REVISION": "d" * 40, "VERSION": "1.2.3-rc.1"}


class ReleaseLabels(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        if not shutil.which("docker") or subprocess.run(["docker", "buildx", "version"], capture_output=True).returncode:
            if os.environ.get("CHECK_REQUIRE_DOCKER") == "1":
                raise RuntimeError("Docker Buildx is required")
            raise unittest.SkipTest("Docker Buildx is unavailable")

    def bake(self, release, **changes):
        args = ["docker", "buildx", "bake", "-f", "compose.yaml"]
        if release:
            args.extend(["-f", "deploy/release.hcl"])
        env = {**os.environ, **LABELS, **changes}
        return subprocess.run([*args, "--print", *IMAGES], cwd=ROOT, env=env, capture_output=True, text=True, timeout=60)

    def test_release_changes_only_the_labels_of_all_five_builds(self):
        ordinary = self.bake(False)
        release = self.bake(True)
        self.assertEqual(ordinary.returncode, 0, ordinary.stderr)
        self.assertEqual(release.returncode, 0, release.stderr)
        targets = json.loads(ordinary.stdout)["target"]
        self.assertEqual(set(targets), set(IMAGES))
        for target in targets.values():
            target["labels"] = {f"org.opencontainers.image.{key.lower()}": value for key, value in LABELS.items()}
        self.assertEqual(json.loads(release.stdout)["target"], targets)

    def test_each_empty_release_label_is_refused(self):
        for key in LABELS:
            with self.subTest(key=key):
                result = self.bake(True, **{key: ""})
                self.assertNotEqual(result.returncode, 0)
                self.assertIn(f"{key} is required", result.stderr)
