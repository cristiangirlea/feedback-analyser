"""Tests for scripts/fetch_data.py. Standard library only; no network."""

from __future__ import annotations

import contextlib
import copy
import hashlib
import importlib.util
import io
import json
import os
import tempfile
import unittest
from pathlib import Path
from unittest import mock

SCRIPT = Path(__file__).resolve().parents[1] / "fetch_data.py"
_spec = importlib.util.spec_from_file_location("fetch_data", SCRIPT)
fetch_data = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(fetch_data)

CONTENT = b"label\ttext\n1\tGood service.\n0\tSlow reply.\n"


def manifest_for(content: bytes = CONTENT) -> dict:
    return {
        "version": 1,
        "datasets": [
            {
                "id": "sample-set",
                "name": "Sample set",
                "use": ["E4"],
                "homepage": "https://example.invalid/sample",
                "licence": "CC-BY-4.0",
                "licence_source": "https://example.invalid/sample/licence",
                "licence_note": "The sample's own page states CC BY 4.0.",
                "status": "pinned",
                "files": [
                    {
                        "path": "sample-set/data.tsv",
                        "url": "https://example.invalid/sample/data.tsv",
                        "bytes": len(content),
                        "sha256": hashlib.sha256(content).hexdigest(),
                    }
                ],
            }
        ],
    }


class FakeResponse:
    """Stands in for the object open_url returns."""

    def __init__(self, body: bytes, status: int = 200, headers: dict | None = None,
                 url: str = "https://example.invalid/sample/data.tsv"):
        self.body = body
        self.offset = 0
        self.status = status
        self.headers = {"Content-Length": str(len(body))} if headers is None else headers
        self.url = url
        self.reads = 0

    def read(self, size: int = -1) -> bytes:
        self.reads += 1
        end = len(self.body) if size < 0 else self.offset + size
        chunk = self.body[self.offset:end]
        self.offset += len(chunk)
        return chunk

    def geturl(self) -> str:
        return self.url

    def __enter__(self):
        return self

    def __exit__(self, *exc_info) -> bool:
        return False


def serve(response: FakeResponse):
    return lambda url, timeout: response


def refuse_network(url, timeout):
    raise AssertionError(f"opened the network for {url}")


class ValidateManifestTest(unittest.TestCase):
    def test_valid_manifest_has_no_errors(self):
        self.assertEqual(fetch_data.validate_manifest(manifest_for()), [])

    def test_licence_list_is_accepted(self):
        data = manifest_for()
        data["datasets"][0]["licence"] = ["CC-BY-4.0", "ODC-By-1.0"]
        self.assertEqual(fetch_data.validate_manifest(data), [])

    def test_null_pin_is_not_pinned(self):
        data = manifest_for()
        data["datasets"][0]["files"][0]["sha256"] = None
        errors = fetch_data.validate_manifest(data)
        self.assertTrue(any("not pinned" in error for error in errors), errors)
        # pin and table accept an empty pin.
        self.assertEqual(fetch_data.validate_manifest(data, require_pins=False), [])

    def test_malformed_pin_fails_even_without_require_pins(self):
        data = manifest_for()
        data["datasets"][0]["files"][0]["sha256"] = "ABC"
        self.assertTrue(fetch_data.validate_manifest(data, require_pins=False))

    def test_http_url_fails(self):
        data = manifest_for()
        data["datasets"][0]["files"][0]["url"] = "http://example.invalid/sample/data.tsv"
        errors = fetch_data.validate_manifest(data)
        self.assertTrue(any("https" in error for error in errors), errors)

    def test_path_with_parent_segment_fails(self):
        data = manifest_for()
        data["datasets"][0]["files"][0]["path"] = "sample-set/../outside.tsv"
        errors = fetch_data.validate_manifest(data)
        self.assertTrue(any("'..'" in error for error in errors), errors)

    def test_absolute_and_drive_paths_fail(self):
        for path in ("/sample-set/data.tsv", "C" + ":/sample-set/data.tsv", "sample-set\\data.tsv"):
            data = manifest_for()
            data["datasets"][0]["files"][0]["path"] = path
            self.assertTrue(fetch_data.validate_manifest(data), path)

    def test_licence_outside_allowlist_fails(self):
        data = manifest_for()
        data["datasets"][0]["licence"] = "CC-BY-NC-4.0"
        errors = fetch_data.validate_manifest(data)
        self.assertTrue(any("CC-BY-NC-4.0" in error for error in errors), errors)

    def test_duplicate_id_fails(self):
        data = manifest_for()
        twin = copy.deepcopy(data["datasets"][0])
        twin["files"][0]["path"] = "sample-set/other.tsv"
        data["datasets"].append(twin)
        errors = fetch_data.validate_manifest(data)
        self.assertTrue(any("duplicate id" in error for error in errors), errors)

    def test_duplicate_path_fails(self):
        data = manifest_for()
        data["datasets"][0]["files"].append(copy.deepcopy(data["datasets"][0]["files"][0]))
        errors = fetch_data.validate_manifest(data)
        self.assertTrue(any("duplicate path" in error for error in errors), errors)

    def test_unknown_status_and_version_fail(self):
        data = manifest_for()
        data["version"] = 2
        data["datasets"][0]["status"] = "maybe"
        self.assertEqual(len(fetch_data.validate_manifest(data)), 2)

    def test_unsafe_segments_fail(self):
        for path in ("sample-set/CON", "sample-set/nul.tsv", "sample-set/Com1.txt",
                     "sample-set/lpt9.tar.gz", "sample-set/aux", "sample-set/data.tsv.",
                     "sample-set/data.tsv ", "sample-set//data.tsv"):
            data = manifest_for()
            data["datasets"][0]["files"][0]["path"] = path
            self.assertTrue(fetch_data.validate_manifest(data), path)

    def test_superscript_and_console_names_fail(self):
        # Windows also reserves the superscript-digit ports and the console devices.
        for name in ("COM¹.csv", "LPT².xml", "com³", "CONIN$", "conout$.txt"):
            data = manifest_for()
            data["datasets"][0]["files"][0]["path"] = "sample-set/" + name
            errors = fetch_data.validate_manifest(data)
            self.assertTrue(any("reserves" in error for error in errors), name)

    def test_id_with_a_trailing_newline_fails(self):
        data = manifest_for()
        data["datasets"][0]["id"] = "sample-set\n"
        errors = fetch_data.validate_manifest(data)
        self.assertTrue(any("kebab-case" in error for error in errors), errors)

    def test_names_that_only_look_reserved_pass(self):
        data = manifest_for()
        data["datasets"][0]["files"][0]["path"] = "sample-set/console.tsv"
        self.assertEqual(fetch_data.validate_manifest(data), [])

    def test_unparseable_url_is_an_error_not_an_exception(self):
        data = manifest_for()
        data["datasets"][0]["files"][0]["url"] = "https://[broken/data.tsv"
        errors = fetch_data.validate_manifest(data)
        self.assertTrue(any("url must be an https URL" in error for error in errors), errors)


class CommandTestCase(unittest.TestCase):
    def setUp(self):
        self._tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self._tmp.cleanup)
        self.root = Path(self._tmp.name)
        self.manifest = self.root / "datasets.json"
        self.cache = self.root / "cache"
        self.write_manifest(manifest_for())

    def write_manifest(self, data: dict) -> None:
        self.manifest.write_text(json.dumps(data, indent=2), encoding="utf-8")

    @property
    def target(self) -> Path:
        return self.cache / "sample-set" / "data.tsv"

    def put(self, content: bytes) -> None:
        self.target.parent.mkdir(parents=True, exist_ok=True)
        self.target.write_bytes(content)

    def cached_files(self) -> list[Path]:
        if not self.cache.exists():
            return []
        return [path for path in self.cache.rglob("*") if path.is_file()]

    def unpinned(self) -> None:
        data = manifest_for()
        data["datasets"][0]["files"][0]["bytes"] = None
        data["datasets"][0]["files"][0]["sha256"] = None
        self.write_manifest(data)

    def run_offline(self, *args: str) -> tuple[int, str]:
        with mock.patch.object(fetch_data, "open_url", refuse_network):
            return self.run_main(*args)

    def assert_fails_cleanly(self, data: dict, expected: str) -> None:
        self.write_manifest(data)
        code, out = self.run_offline("verify")
        self.assertEqual(code, 1, out)
        self.assertIn(expected, out)
        self.assertNotIn("Traceback", out)

    def run_main(self, *args: str) -> tuple[int, str]:
        out = io.StringIO()
        with contextlib.redirect_stdout(out), contextlib.redirect_stderr(out):
            code = fetch_data.main(
                [*args, "--manifest", str(self.manifest), "--data-dir", str(self.cache)])
        return code, out.getvalue()


class VerifyCommandTest(CommandTestCase):
    def test_one_pinned_file(self):
        data = manifest_for()
        files = data["datasets"][0]["files"]
        files.append(dict(files[0], path="sample-set/held-out.tsv"))
        self.write_manifest(data)
        self.put(CONTENT)
        for command in ("fetch", "verify"):
            code, out = self.run_offline(command, "--only", "sample-set", "--file", "data.tsv")
            self.assertEqual(code, 0, out)
            self.assertNotIn("held-out.tsv", out)
            self.assertEqual(self.run_offline(command, "--only", "sample-set", "--file", "../data.tsv")[0], 1)
            self.assertEqual(self.run_offline(command, "--file", "data.tsv")[0], 1)

    def test_matching_file_passes(self):
        self.put(CONTENT)
        code, out = self.run_main("verify", "--require-all")
        self.assertEqual(code, 0, out)
        self.assertIn("ok", out)

    def test_one_changed_byte_fails(self):
        self.put(b"X" + CONTENT[1:])
        code, out = self.run_main("verify")
        self.assertEqual(code, 1, out)
        self.assertIn("MISMATCH sha256", out)

    def test_wrong_size_fails(self):
        self.put(CONTENT + b"extra\n")
        code, out = self.run_main("verify")
        self.assertEqual(code, 1, out)
        self.assertIn("MISMATCH size", out)

    def test_absent_passes_without_require_all(self):
        code, out = self.run_main("verify")
        self.assertEqual(code, 0, out)
        self.assertIn("absent", out)

    def test_absent_fails_with_require_all(self):
        code, out = self.run_main("verify", "--require-all")
        self.assertEqual(code, 1, out)
        self.assertIn("absent", out)

    def test_null_pin_fails(self):
        data = manifest_for()
        data["datasets"][0]["files"][0]["bytes"] = None
        self.write_manifest(data)
        code, out = self.run_main("verify")
        self.assertEqual(code, 1, out)
        self.assertIn("not pinned", out)

    def test_unknown_only_id_is_a_message(self):
        code, out = self.run_main("verify", "--only", "no-such-set")
        self.assertEqual(code, 1, out)
        self.assertIn("unknown dataset", out)

    def test_broken_manifest_is_a_message(self):
        self.manifest.write_text("{not json", encoding="utf-8")
        code, out = self.run_main("verify")
        self.assertEqual(code, 1, out)
        self.assertIn("not valid JSON", out)
        self.assertNotIn("Traceback", out)

    def test_value_error_from_the_parser_is_a_message(self):
        # Patched so the test does not depend on the interpreter's integer digit limit.
        with mock.patch.object(fetch_data.json, "loads", side_effect=ValueError("too many digits")):
            code, out = self.run_offline("verify")
        self.assertNotEqual(code, 0, out)
        self.assertIn("not valid JSON", out)
        self.assertNotIn("Traceback", out)

    def test_verify_never_opens_the_network(self):
        self.put(CONTENT)
        code, out = self.run_offline("verify", "--require-all")
        self.assertEqual(code, 0, out)

    def test_empty_dataset_list_fails(self):
        self.assert_fails_cleanly({"version": 1, "datasets": []}, "datasets must be a non-empty list")

    def test_empty_file_list_fails(self):
        data = manifest_for()
        data["datasets"][0]["files"] = []
        self.assert_fails_cleanly(data, "files must be a non-empty list")

    def test_digest_with_trailing_newline_fails(self):
        data = manifest_for()
        data["datasets"][0]["files"][0]["sha256"] += "\n"
        self.assert_fails_cleanly(data, "sha256 must be 64 lowercase hex characters")

    def test_path_ending_in_a_dot_fails(self):
        data = manifest_for()
        data["datasets"][0]["files"][0]["path"] = "sample-set/data.tsv."
        self.assert_fails_cleanly(data, "ends with a dot or a space")

    def test_reserved_name_fails(self):
        data = manifest_for()
        data["datasets"][0]["files"][0]["path"] = "sample-set/nul.tsv"
        self.assert_fails_cleanly(data, "reserves")

    def test_non_string_licence_fails_without_a_traceback(self):
        data = manifest_for()
        data["datasets"][0]["licence"] = ["CC-BY-4.0", {"name": "MIT"}]
        self.assert_fails_cleanly(data, "licence[1] must be a string")

    def test_manifest_that_is_not_utf8_fails_without_a_traceback(self):
        self.manifest.write_bytes(b'{"version": 1, "datasets": ["\xff"]}')
        code, out = self.run_offline("verify")
        self.assertEqual(code, 1, out)
        self.assertIn("not valid UTF-8", out)
        self.assertNotIn("Traceback", out)


class FetchCommandTest(CommandTestCase):
    def fetch_with(self, response: FakeResponse, *args: str) -> tuple[int, str]:
        with mock.patch.object(fetch_data, "open_url", serve(response)):
            return self.run_main("fetch", *args)

    def test_matching_body_is_stored(self):
        code, out = self.fetch_with(FakeResponse(CONTENT))
        self.assertEqual(code, 0, out)
        self.assertEqual(self.target.read_bytes(), CONTENT)
        self.assertEqual(self.cached_files(), [self.target])

    def test_changed_byte_leaves_nothing(self):
        code, out = self.fetch_with(FakeResponse(b"X" + CONTENT[1:]))
        self.assertEqual(code, 1, out)
        self.assertIn("differ from the pinned", out)
        self.assertEqual(self.cached_files(), [])

    def test_declared_length_over_the_pin_fails_before_reading(self):
        response = FakeResponse(CONTENT + b"more\n")
        code, out = self.fetch_with(response)
        self.assertEqual(code, 1, out)
        self.assertIn("declares", out)
        self.assertEqual(response.reads, 0)
        self.assertEqual(self.cached_files(), [])

    def test_oversized_body_without_a_length_fails(self):
        code, out = self.fetch_with(FakeResponse(CONTENT + b"more\n", headers={}))
        self.assertEqual(code, 1, out)
        self.assertIn("more than", out)
        self.assertEqual(self.cached_files(), [])

    def test_truncated_body_fails(self):
        response = FakeResponse(CONTENT[:-5], headers={"Content-Length": str(len(CONTENT))})
        code, out = self.fetch_with(response)
        self.assertEqual(code, 1, out)
        self.assertIn("truncated", out)
        self.assertEqual(self.cached_files(), [])

    def test_partial_content_status_fails(self):
        code, out = self.fetch_with(FakeResponse(CONTENT, status=206))
        self.assertEqual(code, 1, out)
        self.assertIn("206", out)
        self.assertEqual(self.cached_files(), [])

    def test_redirect_to_plain_http_fails(self):
        code, out = self.fetch_with(FakeResponse(CONTENT, url="http://example.invalid/data.tsv"))
        self.assertEqual(code, 1, out)
        self.assertIn("non-https", out)
        self.assertEqual(self.cached_files(), [])

    def test_failed_rename_leaves_no_part_file(self):
        with mock.patch.object(fetch_data.os, "replace", side_effect=OSError("refused by the test")):
            code, out = self.fetch_with(FakeResponse(CONTENT))
        self.assertEqual(code, 1, out)
        self.assertIn("cannot move", out)
        self.assertEqual(self.cached_files(), [])


class PinCommandTest(CommandTestCase):
    def entry_on_disk(self) -> dict:
        return json.loads(self.manifest.read_text(encoding="utf-8"))["datasets"][0]["files"][0]

    def test_pin_fills_null_fields_with_lf_endings(self):
        self.unpinned()
        with mock.patch.object(fetch_data, "open_url", serve(FakeResponse(CONTENT))):
            code, out = self.run_main("pin")
        self.assertEqual(code, 0, out)
        raw = self.manifest.read_bytes()
        self.assertNotIn(b"\r\n", raw)
        self.assertTrue(raw.endswith(b"}\n"))
        entry = self.entry_on_disk()
        self.assertEqual(entry["bytes"], len(CONTENT))
        self.assertEqual(entry["sha256"], hashlib.sha256(CONTENT).hexdigest())
        self.assertEqual(self.target.read_bytes(), CONTENT)

    def test_pin_never_overwrites_a_filled_pin(self):
        before = self.manifest.read_bytes()
        code, out = self.run_offline("pin")
        self.assertEqual(code, 0, out)
        self.assertIn("nothing new to pin", out)
        self.assertEqual(self.manifest.read_bytes(), before)

    def test_pin_keeps_a_pin_written_meanwhile(self):
        self.unpinned()
        other = "f" * 64

        def open_after_another_run(url, timeout):
            data = manifest_for()
            data["datasets"][0]["files"][0]["sha256"] = other
            self.write_manifest(data)
            return FakeResponse(CONTENT)

        with mock.patch.object(fetch_data, "open_url", open_after_another_run):
            code, out = self.run_main("pin")
        self.assertEqual(code, 1, out)
        self.assertIn("kept the pin on disk", out)
        entry = self.entry_on_disk()
        self.assertEqual(entry["sha256"], other)
        self.assertEqual(entry["bytes"], len(CONTENT))

    def two_unpinned(self) -> dict:
        data = manifest_for()
        data["datasets"][0]["files"][0]["bytes"] = None
        data["datasets"][0]["files"][0]["sha256"] = None
        second = copy.deepcopy(data["datasets"][0]["files"][0])
        second["path"] = "sample-set/other.tsv"
        data["datasets"][0]["files"].append(second)
        return data

    def test_two_stale_runs_both_keep_their_pin(self):
        self.write_manifest(self.two_unpinned())
        # Each run started from the same stale copy; the lock plus the re-read keeps both pins.
        fetch_data.record_pin(self.manifest, "sample-set/data.tsv", 11, "a" * 64)
        fetch_data.record_pin(self.manifest, "sample-set/other.tsv", 22, "b" * 64)
        files = json.loads(self.manifest.read_text(encoding="utf-8"))["datasets"][0]["files"]
        self.assertEqual([(f["bytes"], f["sha256"]) for f in files],
                         [(11, "a" * 64), (22, "b" * 64)])
        self.assertFalse(Path(str(self.manifest) + ".lock").exists())

    def test_held_lock_fails_once_the_wait_runs_out(self):
        self.write_manifest(self.two_unpinned())
        before = self.manifest.read_bytes()
        lock = Path(str(self.manifest) + ".lock")
        lock.write_text("", encoding="utf-8")
        with self.assertRaises(fetch_data.Failure) as caught:
            fetch_data.record_pin(self.manifest, "sample-set/data.tsv", 11, "a" * 64, wait=0.2)
        self.assertIn("lock", str(caught.exception))
        self.assertEqual(self.manifest.read_bytes(), before)
        self.assertTrue(lock.exists())

    def test_empty_body_is_refused(self):
        self.unpinned()
        with mock.patch.object(fetch_data, "open_url", serve(FakeResponse(b""))):
            code, out = self.run_main("pin")
        self.assertEqual(code, 1, out)
        self.assertIn("empty", out)
        entry = self.entry_on_disk()
        self.assertIsNone(entry["bytes"])
        self.assertIsNone(entry["sha256"])
        self.assertEqual(self.cached_files(), [])


class WriterTest(CommandTestCase):
    def test_failed_replace_leaves_no_temporary_file(self):
        before = self.manifest.read_bytes()
        with mock.patch.object(fetch_data.os, "replace", side_effect=OSError("refused by the test")):
            with self.assertRaises(fetch_data.Failure):
                fetch_data.write_manifest(self.manifest, manifest_for())
        self.assertEqual(self.manifest.read_bytes(), before)
        self.assertEqual([p.name for p in self.root.iterdir()], ["datasets.json"])


class ContainmentTest(CommandTestCase):
    def test_pin_refuses_a_symlinked_parent_pointing_outside(self):
        self.unpinned()
        before = self.manifest.read_bytes()
        outside = self.root / "outside"
        outside.mkdir()
        self.cache.mkdir()
        try:
            os.symlink(outside, self.cache / "sample-set", target_is_directory=True)
        except (OSError, NotImplementedError) as error:
            self.skipTest(f"this platform cannot create symlinks here: {error}")
        code, out = self.run_offline("pin")
        self.assertEqual(code, 1, out)
        self.assertIn("symlink", out)
        self.assertEqual(list(outside.iterdir()), [])
        self.assertEqual(self.manifest.read_bytes(), before)

    def test_symlinked_parent_pointing_outside_is_refused(self):
        outside = self.root / "outside"
        outside.mkdir()
        (outside / "data.tsv").write_bytes(CONTENT)
        self.cache.mkdir()
        try:
            os.symlink(outside, self.cache / "sample-set", target_is_directory=True)
        except (OSError, NotImplementedError) as error:
            self.skipTest(f"this platform cannot create symlinks here: {error}")
        code, out = self.run_offline("verify", "--require-all")
        self.assertEqual(code, 1, out)
        self.assertIn("symlink", out)
        code, out = self.run_offline("fetch", "--force")
        self.assertEqual(code, 1, out)
        self.assertIn("symlink", out)
        self.assertEqual(sorted(path.name for path in outside.iterdir()), ["data.tsv"])


class TableTest(CommandTestCase):
    DOC = "# Data\n\n<!-- pins:start -->\nplaceholder\n<!-- pins:end -->\n\nAfter.\n"

    def test_render_shows_not_pinned_for_null(self):
        data = manifest_for()
        data["datasets"][0]["files"][0]["sha256"] = None
        table = fetch_data.render_table(data)
        self.assertIn("not pinned", table)
        self.assertIn("`sample-set/data.tsv`", table)

    def test_replace_block_round_trip(self):
        table = fetch_data.render_table(manifest_for())
        once = fetch_data.replace_block(self.DOC, table)
        self.assertIn(table.strip(), once)
        self.assertNotIn("placeholder", once)
        self.assertTrue(once.startswith("# Data\n"))
        self.assertTrue(once.endswith("<!-- pins:end -->\n\nAfter.\n"))
        self.assertEqual(fetch_data.replace_block(once, table), once)

    def test_replace_block_without_markers_is_an_error(self):
        with self.assertRaises(fetch_data.Failure):
            fetch_data.replace_block("# Data\n\nNo markers here.\n", "| a |\n")

    def test_check_detects_drift(self):
        doc = self.root / "data.md"
        doc.write_text(self.DOC, encoding="utf-8")
        code, out = self.run_main("table", "--check", str(doc))
        self.assertEqual(code, 1, out)
        self.assertIn("--write", out)

        code, out = self.run_main("table", "--write", str(doc))
        self.assertEqual(code, 0, out)
        code, out = self.run_main("table", "--check", str(doc))
        self.assertEqual(code, 0, out)

        # Line endings alone are not drift.
        doc.write_bytes(doc.read_bytes().replace(b"\n", b"\r\n"))
        code, out = self.run_main("table", "--check", str(doc))
        self.assertEqual(code, 0, out)

        data = manifest_for(b"changed content\n")
        self.write_manifest(data)
        code, out = self.run_main("table", "--check", str(doc))
        self.assertEqual(code, 1, out)

    def check_after(self, field: str, value: str) -> None:
        doc = self.root / "data.md"
        doc.write_text(self.DOC, encoding="utf-8")
        code, out = self.run_main("table", "--write", str(doc))
        self.assertEqual(code, 0, out)
        data = manifest_for()
        data["datasets"][0][field] = value
        self.write_manifest(data)
        code, out = self.run_main("table", "--check", str(doc))
        self.assertEqual(code, 1, out)

    def test_check_fails_when_only_the_licence_changes(self):
        self.check_after("licence", "MIT")

    def test_check_fails_when_only_the_status_changes(self):
        self.check_after("status", "open")

    def test_document_that_is_not_utf8_is_a_message(self):
        doc = self.root / "data.md"
        doc.write_bytes(b"\xff" + self.DOC.encode("utf-8"))
        code, out = self.run_main("table", "--check", str(doc))
        self.assertEqual(code, 1, out)
        self.assertIn("not valid UTF-8", out)
        self.assertNotIn("Traceback", out)


if __name__ == "__main__":
    unittest.main()
