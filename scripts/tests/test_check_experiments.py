"""Run the experiments script with a docker that records calls."""
import os
import re
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

from test_check_app import BASH, ROOT, STUB


@unittest.skipIf(BASH is None, "no bash that can run the script here")
class ExperimentsScriptTest(unittest.TestCase):
    def run_check(self, real=False, args=(), existing=False, labels=(), **settings):
        with tempfile.TemporaryDirectory() as temp:
            folder = Path(temp)
            docker = folder / "docker"
            stub = STUB.replace("  run)", """  run)
    case "$*" in
      *"experiments.py prepare masking"*) echo synthetic ;;
      *"experiments.py prepare sentiment"*) case "$*" in
        *--fixture*) echo robustness ;;
        *) echo "robustness sentences reviews" ;;
      esac ;;
      *"experiments.py prepare aspects"*) echo aspects ;;
      *"experiments.py prepare themes"*) echo "tuning comparison" ;;
      *"experiments.py score masking"*) exit "${STUB_SCORE:-0}" ;;
    esac""")
            stub = stub.replace(
                '  network)', """  network)
    if [ "$2" = ls ] && [ "$fail_cleanup" = 0 ] && [ ! -f "$STUB_LOG.net" ]; then
      touch "$STUB_LOG.net"
      echo network-id
      exit 0
    fi""").replace(
                '  volume)', """  volume)
    if [ "$2" = inspect ]; then
      if [ "${STUB_FOREIGN:-0}" = 1 ]; then echo foreign; else echo "${3%-*}"; fi
      exit 0
    fi
    if [ "$2" = ls ] && [ "$fail_cleanup" = 0 ] && [ ! -f "$STUB_LOG.vol" ]; then
      touch "$STUB_LOG.vol"
      echo volume-id
      exit 0
    fi""").replace(
                '    if [ "$2" = "inspect" ]; then', """    if [ "$2" = "inspect" ]; then
      case "$3" in
        fa-*) echo "${3%:*}"; exit 0 ;;
      esac""")
            docker.write_text(stub, encoding="utf-8", newline="\n")
            docker.chmod(0o700)
            for name in ("python", "python3"):
                python = folder / name
                python.write_text("""#!/usr/bin/env bash
echo "host-python $0 $*" >> "$STUB_LOG"
if [ "$1" = -c ]; then
  [ "${0##*/}" = "${STUB_PYTHON:-python}" ]
  exit $?
fi
exit "${STUB_FETCH:-1}"
""", encoding="utf-8", newline="\n")
                python.chmod(0o700)
            log = folder / "calls"
            env = dict(os.environ, PATH=temp + os.pathsep + os.environ["PATH"], STUB_LOG=str(log))
            env.update(settings)
            checkout = folder / "checkout"
            (checkout / "scripts").mkdir(parents=True)
            (checkout / "eval/data").mkdir(parents=True)
            for name in ("bridge.sh", "run_experiments.sh", "check_experiments.sh"):
                shutil.copy(Path(ROOT, "scripts", name), checkout / "scripts")
            shutil.copy(Path(ROOT, "compose.yaml"), checkout)
            if real:
                (folder / "git").write_text("""#!/usr/bin/env bash
echo "git $*" >> "$STUB_LOG"
if [ "$1" = status ]; then
  if [ "$STUB_STATUS" = "?? eval/results/page.md" ] && [[ "$*" == *"(exclude)eval/results/"* ]]; then
    exit 0
  fi
  echo -n "$STUB_STATUS"
else
  echo fixture
fi
""", newline="\n")
                (folder / "git").chmod(0o700)
                env.setdefault("STUB_FETCH", "0")
            if existing:
                (checkout / "eval/results/sentiment/robustness").mkdir(parents=True)
            for name in labels:
                path = checkout / "labels" / name
                path.parent.mkdir(exist_ok=True)
                if name == "link":
                    (path.parent / "reviews.jsonl").symlink_to("sentences.jsonl")
                elif name.endswith("/"):
                    path.mkdir()
                else:
                    path.touch()
            script = "scripts/run_experiments.sh" if real or args else "scripts/check_experiments.sh"
            result = subprocess.run([BASH, script, *args], cwd=checkout, env=env,
                                    capture_output=True, text=True, timeout=60)
            calls = log.read_text().splitlines() if log.exists() else []
            return result, calls

    def test_fixture(self):
        result, calls = self.run_check(CHECK_EXPERIMENT_APP="stale-image")
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertTrue(any("build" in call and "--build-context retrieval=" in call for call in calls))
        self.assertFalse(any("stale-image" in call for call in calls))
        self.assertEqual(sum("evaluation:predict" in call for call in calls), 27)
        self.assertEqual(sum("experiments.py score" in call for call in calls), 4)
        self.assertFalse(any(" fetch" in call or "scripts/fetch_data.py" in call or
                             call.startswith("host-python ") for call in calls))
        self.assertTrue(any("volume rm" in call for call in calls))
        self.assertTrue(any("network rm" in call for call in calls))
        self.assertEqual(sum("image rm" in call for call in calls), 3)

    def test_development_files(self):
        for name in ("aspects", "themes"):
            result, calls = self.run_check(real=True, args=(name,))
            self.assertEqual(result.returncode, 0, result.stderr)
            fetched = [call for call in calls if "scripts/fetch_data.py fetch" in call]
            self.assertEqual(len(fetched), 1)
            self.assertIn("--file train.", fetched[0])
            self.assertNotIn("test.", fetched[0])
            self.assertNotIn("val.", fetched[0])
            verified = [call for call in calls if "scripts/fetch_data.py verify" in call]
            self.assertEqual(len(verified), 1)
            self.assertIn("--file train.", verified[0])
            self.assertFalse(any("--held-out" in call for call in calls))

    def test_aspect_holdout(self):
        result, calls = self.run_check(real=True, args=("aspects", "--held-out"))
        self.assertEqual(result.returncode, 0, result.stderr)
        prepared = [call for call in calls if "experiments.py segments" in call]
        self.assertEqual(len(prepared), 6)
        self.assertTrue(all("--held-out" in call for call in prepared))
        self.assertTrue(any("--file test.xml" in call for call in calls))

    def test_python_names(self):
        for name in ("python3", "python"):
            with self.subTest(name=name):
                result, calls = self.run_check(real=True, STUB_PYTHON=name, STUB_FETCH="1")
                self.assertEqual(result.returncode, 1)
                self.assertTrue(any(f"/{name} -B scripts/fetch_data.py fetch" in call for call in calls))

    def test_status(self):
        for status, modified in [("", False), ("?? eval/results/page.md", False), ("?? new.py", True)]:
            with self.subTest(status=status):
                result, calls = self.run_check(real=True, args=("masking",), STUB_STATUS=status)
                self.assertEqual(result.returncode, 0, result.stderr)
                check = next(call for call in calls if call.startswith("git status"))
                self.assertEqual(check.split(), ["git", "status", "--porcelain", "--untracked-files=all",
                                                 "--", ".", ":(exclude)eval/results/"])
                score = next(call for call in calls if "experiments.py score" in call)
                self.assertEqual("--modified" in score, modified)
                self.assertIn("modified=" + str(modified).lower(), result.stdout)

    def test_second_run(self):
        result, calls = self.run_check(real=True, args=("sentiment",), existing=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        score = next(call for call in calls if "score sentiment --group robustness" in call)
        path = re.search(r"eval/results/sentiment/(fa-experiments-[a-f0-9]+):/results", score)
        self.assertIsNotNone(path)
        self.assertIn(f"eval/results/sentiment/{path[1]}/robustness", result.stdout)

    def test_held_language(self):
        result, calls = self.run_check(real=True, args=("sentiment", "--held-out", "--language", "labels"),
                                       labels=("sentences.jsonl", "reviews.jsonl"))
        self.assertEqual(result.returncode, 0, result.stderr)
        prepare = next(call for call in calls if "experiments.py prepare sentiment" in call)
        self.assertIn("--part held-out", prepare)
        scores = [call for call in calls if "experiments.py score" in call]
        self.assertEqual(len(scores), 3)
        for group, call in zip(("robustness", "sentences", "reviews"), scores):
            self.assertIn("--part held-out", call)
            self.assertIn("eval/results/sentiment/held-out:/results", call)
            if group == "robustness":
                self.assertNotIn("--language", call)
            else:
                self.assertIn(f"labels/{group}.jsonl:/language:ro", call)
                self.assertIn("--language /language", call)

    def test_missing_labels(self):
        cases = [("reviews.jsonl",), ("sentences.jsonl",), ("sentences.jsonl", "reviews.jsonl/")]
        if os.name != "nt":
            cases.append(("sentences.jsonl", "link"))
        for labels in cases:
            with self.subTest(labels=labels):
                result, calls = self.run_check(real=True, args=("sentiment", "--language", "labels"), labels=labels)
                self.assertEqual(result.returncode, 2)
                self.assertIn("sentences.jsonl and reviews.jsonl", result.stderr)
                self.assertEqual(calls, [])

    def test_refused_options(self):
        for args, reason in [(("masking", "--held-out"), "held-out"),
                             (("both", "--held-out"), "held-out"),
                             (("--held-out",), "held-out"),
                             (("masking", "--language", "labels"), "language"),
                             (("--fixture", "--held-out"), "fixture"),
                             (("--fixture", "--language", "labels"), "fixture"),
                             (("--language",), "DIR")]:
            with self.subTest(args=args):
                result, calls = self.run_check(real=True, args=args)
                self.assertEqual(result.returncode, 2)
                self.assertIn(reason, result.stderr)
                self.assertEqual(calls, [])

    def test_missing_docker(self):
        result, calls = self.run_check(real=True, STUB_NO_DAEMON="1")
        self.assertEqual(result.returncode, 1)
        self.assertIn("docker", result.stderr)
        self.assertEqual(calls, ["info"])

    def test_failure(self):
        result, calls = self.run_check(STUB_FAIL_STEP="evaluation:predict", STUB_NO_BRIDGE_IMAGE="1")
        self.assertEqual(result.returncode, 1)
        self.assertTrue(any("volume rm" in call for call in calls))
        self.assertEqual(sum("image rm" in call for call in calls), 3)
        self.assertFalse(any("experiments.py score" in call for call in calls))

    def test_foreign_volume(self):
        result, calls = self.run_check(STUB_FOREIGN="1")
        self.assertEqual(result.returncode, 1)
        self.assertIn("refused volume", result.stderr)
        self.assertFalse(any("chown" in call or "evaluation:predict" in call for call in calls))

    def test_threshold(self):
        result, calls = self.run_check(real=True, STUB_SCORE="10")
        self.assertEqual(result.returncode, 1, result.stderr)
        self.assertIn("threshold missed", result.stderr)
        self.assertTrue(any("score sentiment" in call for call in calls))
        self.assertTrue(any("volume rm" in call for call in calls))

    def test_scoring_error(self):
        result, calls = self.run_check(real=True, STUB_SCORE="2")
        self.assertEqual(result.returncode, 2, result.stderr)
        self.assertNotIn("threshold missed", result.stderr)
        self.assertFalse(any("score sentiment" in call for call in calls))

    def test_leftovers(self):
        result, calls = self.run_check(STUB_FAIL_CLEANUP="1")
        self.assertEqual(result.returncode, 1)
        self.assertIn("left behind", result.stderr)
        self.assertTrue(any("volume ls" in call for call in calls))

