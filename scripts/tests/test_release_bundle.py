import contextlib
import importlib.util
import io
import os
import re
import tarfile
import tempfile
import unittest

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
spec = importlib.util.spec_from_file_location("release_bundle", os.path.join(ROOT, "deploy", "release_bundle.py"))
release_bundle = importlib.util.module_from_spec(spec)
spec.loader.exec_module(release_bundle)

REGISTRY = "registry.example.invalid/fork/project"
DIGESTS = {name: "sha256:" + str(i) * 64 for i, name in enumerate(release_bundle.IMAGES)}
PAIRS = [f"{name}={digest}" for name, digest in DIGESTS.items()]


def compose():
    with open(os.path.join(ROOT, "compose.yaml"), encoding="utf-8", newline="") as file:
        return file.read()


def released(text, digests=None):
    return release_bundle.released(text, REGISTRY, "1.2.3", digests or DIGESTS)


class Bundle(unittest.TestCase):
    def refused(self, message, call, *args):
        with self.assertRaisesRegex(release_bundle.BundleError, message):
            call(*args)

    def run_main(self, out, *args):
        output, errors = io.StringIO(), io.StringIO()
        with contextlib.redirect_stdout(output), contextlib.redirect_stderr(errors):
            status = release_bundle.main(["--version", "1.2.3", "--registry", REGISTRY, "--out", out, *args])
        return status, output.getvalue().strip(), errors.getvalue()

    def test_the_archive_holds_the_stack_and_what_it_mounts(self):
        with tempfile.TemporaryDirectory() as out:
            status, path, errors = self.run_main(out, *PAIRS)
            self.assertEqual((status, errors), (0, ""))
            with tarfile.open(path) as archive:
                files = {m.name.removeprefix("feedback-analyser-1.2.3/"): m.mode for m in archive.getmembers()}
        self.assertEqual(files, {
            ".env.example": 0o644, "LICENSE": 0o644, "compose.yaml": 0o644, "app/database/roles.sql": 0o644,
            "deploy/README.md": 0o644, "deploy/generate-secrets.sh": 0o755,
            "deploy/proxy/Caddyfile": 0o644, "deploy/proxy/Caddyfile.tools": 0o644,
        })

    def test_only_builds_images_and_the_introduction_change(self):
        before, after = compose().splitlines(), released(compose()).splitlines()
        gone = [line for line in before if line not in after]
        new = [line for line in after if line not in before]
        self.assertTrue(all("build" in line or ":local" in line or line == release_bundle.INTRO for line in gone), gone)
        images = [line.strip() for line in new if "image:" in line]
        self.assertEqual(len(images), len(new) - 1)
        self.assertEqual(set(images), {f"image: {REGISTRY}/{n}@{d} # 1.2.3" for n, d in DIGESTS.items()})
        self.assertNotIn("build context", "\n".join(after))

    def test_the_same_inputs_give_the_same_bytes(self):
        found = []
        for _ in range(2):
            with tempfile.TemporaryDirectory() as out:
                with open(self.run_main(out, *PAIRS)[1], "rb") as file:
                    found.append(file.read())
        self.assertEqual(found[0], found[1])
        # The time field of the gzip header.
        self.assertEqual(found[0][4:8], bytes(4))

    def test_an_existing_archive_is_not_overwritten(self):
        with tempfile.TemporaryDirectory() as out:
            self.run_main(out, *PAIRS)
            with self.assertRaises(FileExistsError):
                self.run_main(out, *PAIRS)

    def test_image_arguments(self):
        for pairs, message in (
            (PAIRS[1:], "missing image: analyst"),
            (PAIRS + ["other=" + DIGESTS["app"]], "unknown or repeated image: other"),
            (PAIRS + [PAIRS[0]], "unknown or repeated image: analyst"),
            (["app=latest"], "app needs a sha256 digest"),
            (["app=sha256:" + "A" * 64], "app needs a sha256 digest"),
            (["app"], "app needs a sha256 digest"),
        ):
            with self.subTest(pairs=pairs), tempfile.TemporaryDirectory() as out:
                status, output, errors = self.run_main(out, *pairs)
                self.assertEqual((status, output, os.listdir(out)), (1, "", []))
                self.assertIn(message, errors)

    def test_version_and_registry_names(self):
        for registry, version in (("ghcr.io/Fork/x", "1.2.3"), ("ghcr.io", "1.2.3"), ("ghcr.io/a/b:1", "1.2.3"),
                                  (REGISTRY, "v1.2.3"), (REGISTRY, "1.2"), (REGISTRY, "1.2.3\n# x")):
            with self.subTest(registry=registry, version=version):
                self.refused("not a ", release_bundle.contents, ROOT, registry, version, DIGESTS)
        self.assertIn("compose.yaml", release_bundle.contents(ROOT, "127.0.0.1:5000/x", "1.2.3-rc.1", DIGESTS))

    def test_another_shape_of_the_stack_is_an_error(self):
        text = compose()
        build = "    build: { context: ./web }\n"
        image = "    image: ${IMAGE_PREFIX:-feedback-analyser}/web:local\n"
        for before, after, message in (
            (build, "", "consecutive lines"),
            (image, "", "consecutive lines"),
            (build, build + "    user: app\n", "consecutive lines"),
            (build, build + build, "a build without an image"),
            (image, image.replace("/web:", "/extra:"), "no digest for the image extra"),
            (image, image.replace("/web:", "/app:"), "does not use: web"),
            (release_bundle.INTRO, "# Another introduction.", "introduction"),
        ):
            with self.subTest(after=after):
                self.assertIn(before, text)
                self.refused(message, released, text.replace(before, after, 1))

    def test_every_image_is_by_digest(self):
        good = released(compose())
        release_bundle.check_images(good)
        for extra in ("    build:\n      context: ./web\n", "    image: redis:7\n", "    image: ${IMAGE}\n",
                      "    image: redis@sha256:abc\n", "x-other-image: &other redis:7\n", "  x: { image: redis:7 }\n",
                      "    build: ./web\n"):
            with self.subTest(extra=extra):
                self.refused("a build is left|without a digest", release_bundle.check_images, good + extra)
        for extra in ('    "image": redis:7\n', "    'build': ./web\n", '    "volumes":\n      - ../x:/x\n', '  x: {"image": redis:7}\n'):
            with self.subTest(extra=extra):
                self.refused("a quoted key", release_bundle.check_images, good + extra)

    def test_mounts_stay_inside_the_bundle(self):
        service = "services:\n  one:\n    volumes:\n"
        self.assertEqual(release_bundle.mounted(service + "      - ./a/b.conf:/b:ro\n      - data:/data\n    tmpfs:\n      - /tmp:rw\nvolumes:\n  data:\n"), {"a/b.conf"})
        for entry in ("../x:/x", "/var/run/docker.sock:/s", "~/x:/x", "${HOME}/x:/x", "./a/../../x:/x", ".:/x"):
            with self.subTest(entry=entry):
                self.refused("outside the bundle", release_bundle.mounted, service + f"      - {entry}\n")
        self.assertEqual(release_bundle.mounted(service + "      - type: volume\n        source: data\n      - type: tmpfs\n"), set())
        for entry in ("type: bind", 'type: "bind"', "type: 'bind'", "type : bind", '"type": bind', "type: npipe", "type: *kind", "source: ../x\n        type: 'bind'"):
            with self.subTest(entry=entry):
                self.refused("cannot read a mount", release_bundle.mounted, service + f"      - {entry}\n        target: /x\n")
        self.refused("cannot read a mount", release_bundle.mounted, "services:\n  one:\n    volumes: [./x:/x]\n")
        for indent in ("    ", "      "):
            self.refused("cannot read a mount", release_bundle.mounted, service + f"{indent}-\n{indent}  ../x:/x\n")
        flush = service + "    - ./a.conf:/a\n    - ./b.conf:/b\n    image: x\n"
        self.assertEqual(release_bundle.mounted(flush), {"a.conf", "b.conf"})
        self.refused("cannot read a mount", release_bundle.mounted, flush.replace("- ./b.conf:/b", '- type: "bind"\n      source: ./b.conf'))

    def test_a_checkout_that_makes_no_bundle(self):
        for extra, message in (("", "not a file: .env.example"), ("x-other-image: redis:7\n", "without a digest")):
            with self.subTest(message=message), tempfile.TemporaryDirectory() as root:
                with open(os.path.join(root, "compose.yaml"), "w", encoding="utf-8", newline="") as file:
                    file.write(compose() + extra)
                self.refused(message, release_bundle.contents, root, REGISTRY, "1.2.3", DIGESTS)

    def test_no_settings_file_and_nothing_behind_a_link(self):
        mount = "      - ./deploy/proxy/Caddyfile:"
        text = compose()
        self.assertIn(mount, text)
        names = release_bundle.contents(ROOT, REGISTRY, "1.2.3", DIGESTS)
        for path, message in ((".env", "a settings file"), ("deploy/.env.local", "a settings file"), ("linked/file.conf", "not a file: linked")):
            with self.subTest(path=path), tempfile.TemporaryDirectory() as folder:
                root, outside = os.path.join(folder, "root"), os.path.join(folder, "outside")
                os.mkdir(outside)
                open(os.path.join(outside, "file.conf"), "w", encoding="utf-8").close()
                for name in (*names, ".env", "deploy/.env.local"):
                    os.makedirs(os.path.dirname(os.path.join(root, name)), exist_ok=True)
                    open(os.path.join(root, name), "w", encoding="utf-8").close()
                if path.startswith("linked/"):
                    try:
                        os.symlink(outside, os.path.join(root, "linked"), target_is_directory=True)
                    except OSError:
                        self.skipTest("links cannot be made here")
                with open(os.path.join(root, "compose.yaml"), "w", encoding="utf-8", newline="") as file:
                    file.write(text.replace(mount, f"      - ./{path}:", 1))
                self.refused(message, release_bundle.contents, root, REGISTRY, "1.2.3", DIGESTS)

    def test_a_linked_stack_is_refused(self):
        with tempfile.TemporaryDirectory() as root, tempfile.TemporaryDirectory() as outside:
            other = os.path.join(outside, "compose.yaml")
            with open(other, "w", encoding="utf-8", newline="") as file:
                file.write(compose())
            try:
                os.symlink(other, os.path.join(root, "compose.yaml"))
            except OSError:
                self.skipTest("links cannot be made here")
            self.refused("not a file: compose.yaml", release_bundle.contents, root, REGISTRY, "1.2.3", DIGESTS)


class GuideCommands(unittest.TestCase):
    def test_commands_for_a_bundle_name_only_its_files(self):
        with open(os.path.join(ROOT, "deploy", "README.md"), encoding="utf-8") as file:
            guide = file.read()
        files = release_bundle.contents(ROOT, REGISTRY, "1.2.3", DIGESTS)
        commands = 0
        for section in re.split(r"(?m)^##+ ", guide):
            if "checkout" in section.splitlines()[0]:
                continue
            for block in re.findall(r"```sh\n(.*?)```", section, re.S):
                for path in re.findall(r"(?<![\w./-])((?:deploy|scripts|app|web|analyst)/[\w./-]+|compose[\w.]*\.yaml)", block):
                    commands += 1
                    self.assertIn(path, files, block)
        self.assertGreater(commands, 1)


if __name__ == "__main__":
    unittest.main()
