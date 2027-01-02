"""The publishing steps, run against a stand-in registry and release page kept in files."""
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
NAMES = ("app", "web", "analyst", "proxy", "backup")

# $STUB/release-<tag> holds "true" while a release is a draft, $STUB/files-<tag> its files and
# $STUB/tag-<name>-<tag> a digest. The call that STUB_FAILS names is refused; STUB_READS is a token
# that only reads, which sees no draft.
GH = r"""#!/usr/bin/env bash
echo "gh $*" >> "$STUB/calls"
if [ -n "${STUB_FAILS:-}" ] && [[ "gh $*" == *"$STUB_FAILS"* ]]; then echo "HTTP 502" >&2; exit 1; fi
case "$2" in
  view)
    if [ ! -f "$STUB/release-$3" ] || { [ -n "${STUB_READS:-}" ] && grep -q true "$STUB/release-$3"; }; then echo "release not found" >&2; exit 1; fi
    cat "$STUB/release-$3" ;;
  create) if [[ "$*" == *" --draft "* ]]; then echo true; else echo false; fi > "$STUB/release-$3" ;;
  upload)
    touch "$STUB/files-$3"
    for file in "$4" "$5"; do
      [ -f "$file" ] || exit 1
      if grep -Fxq "${file##*/}" "$STUB/files-$3"; then
        [[ "$*" == *" --clobber"* ]] || { echo "asset under the same name already exists" >&2; exit 1; }
      else
        echo "${file##*/}" >> "$STUB/files-$3"
      fi
    done ;;
  edit) echo false > "$STUB/release-$3" ;;
  list) for file in "$STUB"/release-*; do if grep -q false "$file"; then echo "${file##*/release-}"; fi; done ;;
esac
"""
DOCKER = r"""#!/usr/bin/env bash
echo "docker $*" >> "$STUB/calls"
if [ -n "${STUB_FAILS:-}" ] && [[ "docker $*" == *"$STUB_FAILS"* ]]; then echo "denied" >&2; exit 1; fi
metadata="$5"; target="$7"; shift 7
if [ "$#" -eq 1 ]; then digest="${1##*@}"; else digest="sha256:$(printf '%s' "$*" | sha256sum | cut -c1-64)"; fi
digest="${STUB_DIGEST:-$digest}"
name="${target##*/}"
echo "$digest" > "$STUB/tag-${name/:/-}"
printf '{\n  "containerimage.descriptor": {\n    "digest": "%s",\n    "size": 1\n  }\n}\n' "$digest" > "$metadata"
"""


def find_bash():
    """A bash that shares this file system and PATH, or None."""
    bash = shutil.which("bash")
    if bash and os.name == "nt":
        try:
            kernel = subprocess.run([bash, "-c", "uname -s"], capture_output=True, text=True, timeout=30).stdout
        except (OSError, subprocess.SubprocessError):
            return None
        return bash if kernel.startswith(("MINGW", "MSYS")) else None
    return bash


BASH = find_bash()


def pairs(digit):
    return [f"{name}=sha256:{digit * 63}{i}" for i, name in enumerate(NAMES)]


@unittest.skipIf(BASH is None, "no bash that can run the script here")
class PublishRelease(unittest.TestCase):
    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.folder = Path(folder.name)
        for name, text in (("gh", GH), ("docker", DOCKER)):
            (self.folder / name).write_text(text, encoding="utf-8", newline="\n")
            (self.folder / name).chmod(0o755)
        (self.folder / "stack.tar.gz").write_text("stack", encoding="utf-8")
        (self.folder / "bundle.json").write_text("signed", encoding="utf-8")

    def run_step(self, *args, tag="v1.2.3", ok=True, **settings):
        env = {**os.environ, "STUB": self.folder.as_posix(), "GITHUB_REF": f"refs/tags/{tag}", "GITHUB_RUN_ID": "77",
               "IMAGE": "ghcr.io/example/stack", "PATH": str(self.folder) + os.pathsep + os.environ["PATH"], **settings}
        (self.folder / "calls").write_text("", encoding="utf-8")
        result = subprocess.run([BASH, str(ROOT / "scripts" / "publish_release.sh"), *args], cwd=self.folder, env=env, capture_output=True, text=True, timeout=60)
        self.assertEqual(result.returncode == 0, ok, result.stderr)
        return result

    def release(self, **settings):
        return self.run_step("release", "stack.tar.gz", "bundle.json", **settings)

    def held(self, start):
        return {path.name.removeprefix(start): path.read_text(encoding="utf-8").strip() for path in self.folder.glob(start + "*")}

    def calls(self):
        return (self.folder / "calls").read_text(encoding="utf-8")

    def test_only_a_version_tag_is_accepted(self):
        for tag in ("v1.2.3", "v1.2.3-rc.1"):
            self.run_step("unpublished", tag=tag)
        for tag in ("v1", "1.2.3", "v1.2.3;id", "v1.2.3-", "v1.2.3\nx", "vx"):
            with self.subTest(tag=tag):
                self.assertIn("not a version tag", self.run_step("unpublished", tag=tag, ok=False).stderr)
                self.assertEqual(self.calls(), "")
        self.assertIn("not a version tag", self.run_step("unpublished", ok=False, GITHUB_REF="refs/heads/v1.2.3").stderr)

    def test_an_answer_that_is_not_plain_is_no_permission(self):
        self.assertIn("HTTP 502", self.run_step("unpublished", ok=False, STUB_FAILS="release view").stderr)
        (self.folder / "release-v1.2.3").write_text("maybe", encoding="utf-8")
        self.run_step("unpublished", ok=False)

    def test_a_whole_release(self):
        made = self.run_step("index", " ".join(pairs("a")), " ".join(pairs("b"))).stdout.split()
        self.assertEqual([pair.split("=")[0] for pair in made], list(NAMES))
        self.assertEqual(self.held("tag-"), {f"{name}-build-77": digest for name, digest in (pair.split("=") for pair in made)})
        for name, one, two in zip(NAMES, pairs("a"), pairs("b")):
            self.assertIn(f"ghcr.io/example/stack/{name}@{one.split('=')[1]} ghcr.io/example/stack/{name}@{two.split('=')[1]}\n", self.calls())
        self.run_step("tag", *made)
        self.release()
        self.assertEqual(self.held("release-"), {"v1.2.3": "false"})
        self.assertEqual(self.held("files-")["v1.2.3"].split(), ["stack.tar.gz", "stack.tar.gz.sigstore.json"])
        self.assertEqual((self.folder / "stack.tar.gz.sigstore.json").read_text(encoding="utf-8"), "signed")
        self.run_step("latest", *made)
        for name, digest in (pair.split("=") for pair in made):
            self.assertEqual(self.held("tag-" + name + "-"), {"build-77": digest, "1.2.3": digest, "latest": digest})

    def test_a_missing_or_double_digest_stops_before_the_registry(self):
        for bad in (pairs("a")[1:], pairs("a") + pairs("b"), ["app=sha256:abc"]):
            with self.subTest(bad=bad):
                self.assertIn("no digest for app", self.run_step("index", " ".join(bad), " ".join(pairs("b")), ok=False).stderr)
                self.run_step("tag", *bad, ok=False)
                self.assertNotIn("docker", self.calls())

    def test_a_tag_on_another_image_is_an_error(self):
        for step in ("tag", "latest"):
            self.assertIn("is not the attested image", self.run_step(step, *pairs("a"), ok=False, STUB_DIGEST="sha256:" + "f" * 64).stderr)
        self.assertIn("no digest", self.run_step("tag", *pairs("a"), ok=False, STUB_DIGEST="none").stderr)

    def test_a_release_is_public_only_with_its_files(self):
        for failing in ("release create", "release upload", "release edit"):
            with self.subTest(failing=failing):
                self.release(ok=False, STUB_FAILS=failing)
                self.assertNotIn("false", self.held("release-").values())
        # The first job's token sees no draft; the publishing one finds it, with both files in it.
        self.run_step("unpublished", STUB_READS="1")
        self.run_step("unpublished")
        self.release()
        self.assertEqual(self.held("release-"), {"v1.2.3": "false"})
        self.assertEqual(sorted(self.held("files-")["v1.2.3"].split()), ["stack.tar.gz", "stack.tar.gz.sigstore.json"])
        self.assertNotIn("release create", self.calls())
        self.run_step("unpublished", ok=False, STUB_READS="1")

    def test_a_public_release_never_changes(self):
        (self.folder / "release-v1.2.3").write_text("false", encoding="utf-8")
        for step in (["unpublished"], ["tag", *pairs("a")], ["release", "stack.tar.gz", "bundle.json"]):
            with self.subTest(step=step[0]):
                self.assertIn("never changes", self.run_step(*step, ok=False).stderr)
                self.assertEqual(self.calls().count("\n"), 1)
        self.assertEqual(self.held("tag-"), {})

    def test_latest_can_be_repaired_and_follows_the_newest_public_release(self):
        self.release()
        self.run_step("latest", *pairs("a"), ok=False, STUB_FAILS="/proxy:latest")
        self.run_step("latest", *pairs("a"))
        self.assertEqual(self.held("tag-proxy-")["latest"], pairs("a")[3].split("=")[1])
        # A draft of a later version does not hold it back, a public one does.
        (self.folder / "release-v1.10.0").write_text("true", encoding="utf-8")
        self.run_step("latest", *pairs("b"))
        self.assertEqual(self.held("tag-proxy-")["latest"], pairs("b")[3].split("=")[1])
        (self.folder / "release-v1.10.0").write_text("false", encoding="utf-8")
        self.assertIn("v1.10.0", self.run_step("latest", *pairs("c")).stdout)
        self.assertNotIn("docker", self.calls())

    def test_a_first_release_is_latest_and_a_trial_version_never(self):
        self.run_step("latest", *pairs("a"))
        self.assertIn("latest", self.held("tag-app-"))
        self.run_step("latest", *pairs("b"), tag="v2.0.0-rc.1")
        self.assertNotIn("docker", self.calls())
        self.release(tag="v2.0.0-rc.1")
        self.assertIn("--prerelease=true", self.calls())
        self.release()
        self.assertIn("--prerelease=false", self.calls())


if __name__ == "__main__":
    unittest.main()
