"""Run the experiments script with a docker that records calls."""
import ast
import os
import re
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

from test_check_app import BASH, ROOT, STUB

SETS = ("sentences.jsonl", "sentences.json", "reviews.jsonl", "reviews.json")


class ThemeRequestTest(unittest.TestCase):
    def test_request_limits(self):
        php = Path(ROOT, "app/app/Themes/ThemeRequest.php").read_text(encoding="utf-8")
        module = ast.parse(Path(ROOT, "eval/grouping.py").read_text(encoding="utf-8"))
        constants = {node.targets[0].id: node.value.value for node in module.body
                     if isinstance(node, ast.Assign) and isinstance(node.value, ast.Constant)}
        self.assertIn("$budget = self::BUDGET_BYTES - 512;", php)
        for name in ("BUDGET_BYTES", "CANDIDATES", "VECTOR_BYTES", "ENTRY_BYTES", "TEXT_CHARS"):
            value = re.search(rf"const int {name} = ([0-9]+);", php)
            self.assertEqual(constants[name], int(value[1]))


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
      *"experiments.py prepare retrieval"*) echo questions claims ;;
      *"experiments.py prepare themes"*) case "$*" in
        *--held-out*) echo held-out ;;
        *) echo "tuning comparison" ;;
      esac ;;
      *"experiments.py tune themes"*) case "$*" in
        *"--bounds /results/tuning.json"*) echo saved > eval/results/themes/tuning.json ;;
      esac ;;
      *"experiments.py score themes"*)
        if [ "${STUB_SCORE:-0}" != 0 ]; then exit "$STUB_SCORE"; fi
        if [[ "$*" != *"--held-out"* ]]; then
          mkdir -p eval/results/themes/comparison
          if [[ "$*" == *"--reuse"* ]]; then
            cp eval/results/themes/tuning.json eval/results/themes/comparison/tuning.json
          fi
          echo "{}" > eval/results/themes/comparison/record.json
        fi ;;
      *"experiments.py check-language"*) exit "${STUB_LANGUAGE:-0}" ;;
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
            stub = stub.replace('  ps)', """  ps)
    if [ "$fail_cleanup" = 0 ] && [ ! -f "$STUB_LOG.ps" ]; then
      touch "$STUB_LOG.ps"
      echo container-id
      exit 0
    fi""")
            stub = stub.replace("  exec)", """  exec)
    case "$*" in
      *"; truncate "*) if [ "${STUB_RESET:-0}" != 0 ]; then exit 1; fi ;;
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
            (checkout / "eval/fixtures/answers").mkdir(parents=True)
            shutil.copy(Path(ROOT, "eval/fixtures/answers/chat.json"), checkout / "eval/fixtures/answers")
            for name in ("bridge.sh", "search.sh", "investigations.sh", "run_experiments.sh", "check_experiments.sh"):
                shutil.copy(Path(ROOT, "scripts", name), checkout / "scripts")
            shutil.copy(Path(ROOT, "compose.yaml"), checkout)
            (checkout / "app/database").mkdir(parents=True)
            shutil.copy(Path(ROOT, "app/database/roles.sql"), checkout / "app/database")
            if settings.get("STUB_PRIVATE"):
                (folder / "private/nested").mkdir(parents=True)
                if settings.get("STUB_MOUNTED"):
                    env[settings["STUB_MOUNTED"]] = (folder / "private").as_posix()
                (checkout / "inside").mkdir()
                (checkout / ".git").touch()
            if settings.get("STUB_KEEP"):
                keep = folder / "keep folder"
                keep.mkdir()
                if settings["STUB_KEEP"] == "full":
                    (keep / ".hidden").touch()
                elif settings["STUB_KEEP"] == "checkout":
                    (folder / ".git").touch()
                elif settings["STUB_KEEP"] == "mounted":
                    env["CHECK_LLM_MODELS"] = folder.as_posix()
                args = (*args, "--keep", keep.as_posix())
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
                if existing in ("investigations", "answers"):
                    (checkout / "eval/results" / existing).mkdir()
            if settings.get("STUB_BOUNDS"):
                for name in ("themes", "retrieval"):
                    published = checkout / "eval/results" / name / "comparison"
                    published.mkdir(parents=True)
                    (published / "tuning.json").write_text("saved")
                    (published / "record.json").write_text("{}")
                (checkout / "bounds.json").write_text("saved")
                (checkout / "eval/results/themes/tuning.json").write_text("saved")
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
            self.saved = (checkout / "eval/results/themes/tuning.json").exists()
            if settings.get("STUB_SCORE") == "2" and args == ("themes",):
                saved = checkout / "eval/results/themes/tuning.json"
                self.assertEqual(saved.read_text().strip(), "saved")
                env["STUB_SCORE"] = "0"
                retry = subprocess.run([BASH, script, "themes", "--bounds", "eval/results/themes/tuning.json"],
                                       cwd=checkout, env=env, capture_output=True, text=True, timeout=60)
                self.assertEqual(retry.returncode, 0, retry.stderr)
                self.assertIn("wrote eval/results/themes/comparison", retry.stdout)
                self.assertTrue(saved.exists())
                held = subprocess.run([BASH, script, "themes", "--held-out"], cwd=checkout, env=env,
                                      capture_output=True, text=True, timeout=60)
                self.assertEqual(held.returncode, 0, held.stderr)
            return result, calls

    def test_fixture(self):
        result, calls = self.run_check(CHECK_EXPERIMENT_APP="stale-image")
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertTrue(any("build" in call and "--build-context retrieval=" in call for call in calls))
        self.assertFalse(any("stale-image" in call for call in calls))
        self.assertEqual(sum("evaluation:predict" in call for call in calls), 27)
        self.assertEqual(sum("evaluation:search" in call for call in calls), 6)
        scores = [call for call in calls if "experiments.py score" in call]
        self.assertEqual(len(scores), 7)
        self.assertEqual(sum("evaluation:answer" in call for call in calls), 1)
        self.assertEqual(sum("python scripted_model.py" in call for call in calls), 1)
        # One volume serves every experiment, so none may meet another's results.
        for call in scores:
            name = re.search("score ([a-z]+)", call)[1]
            target = "/work/results" if name in ("investigations", "answers") else f"/work/results/{name}"
            self.assertIn(f"--results {target} ", call)
        self.assertFalse(any(" fetch" in call or "scripts/fetch_data.py" in call or
                             call.startswith("host-python ") for call in calls))
        self.assertTrue(any("volume rm" in call for call in calls))
        self.assertTrue(any("network rm" in call for call in calls))
        self.assertEqual(sum("image rm" in call for call in calls), 5)

    def test_answers(self):
        for real in (False, True):
            with self.subTest(real=real):
                args = ("answers",) if real else ("answers", "--fixture")
                result, calls = self.run_check(real=real, args=args, STUB_KEEP="empty" if real else "")
                self.assertEqual(result.returncode, 0, result.stderr)
                stages = [c for c in calls if "experiments.py" in c or "artisan" in c]
                self.assertEqual(len(stages), 4)
                copied = next((i for i, c in enumerate(calls) if "/keep/rounds" in c), None)
                self.assertEqual(copied is not None, real)
                if real:
                    self.assertIn("umask 077 && mkdir", calls[copied])
                    self.assertIn('cp "$1"/answers.jsonl* /keep/rounds/', calls[copied])
                    self.assertLess(calls.index(stages[2]), copied)
                    self.assertLess(copied, calls.index(stages[3]))
                self.assertIn("prepare answers", stages[0])
                self.assertIn("artisan migrate", stages[1])
                for flag in ("evaluation:answer --scratch", "-e LLM_MODEL -e LLM_API_KEY", "-e LLM_BASE_URL=",
                             "MASK_MODEL_MANIFEST_DIR=", "DB_HOST=", "--references=/work/answers/references.jsonl"):
                    self.assertIn(flag, stages[2])
                self.assertNotIn("RETRIEVAL_", stages[2])
                self.assertIn("score answers --group answers", stages[3])
                self.assertEqual([c for c in calls if ":/keep" in c], [calls[copied], stages[3]] if real else [])
                self.assertIn(f"--model-threads {4 if real else 1} ", stages[3])
                self.assertEqual("--keep /keep" in stages[3], real)
                self.assertEqual(any("python scripted_model.py" in c for c in calls), not real)
                self.assertEqual(any("LLM_MODEL_FILE=" in c for c in calls), real)
                self.assertEqual(any("--only amazon-polarity" in c for c in calls), real)
                self.assertFalse(any("scifact" in c for c in calls))

    def test_answer_options(self):
        for args in (("answers",), ("all",), ("answers", "--keep"), ("answers", "--keep", "../private"),
                     ("retrieval", "--keep", "empty"), ("answers", "--fixture", "--keep", "empty")):
            with self.subTest(args=args):
                result, calls = self.run_check(real=True, args=args, STUB_PRIVATE="1")
                self.assertEqual((result.returncode, calls), (2, []))
                self.assertIn("--keep", result.stderr)
        for option in (("--held-out",), ("--language", "labels"), ("--bounds", "file"),
                       ("--sample", "standard"), ("--private", "file")):
            result, calls = self.run_check(real=True, args=("answers", *option), STUB_KEEP="empty")
            self.assertEqual((result.returncode, calls), (2, []))
        for choice in ("answers", "all"):
            for keep, settings, message in (("full", {}, "empty"), ("checkout", {}, "checkout"),
                                            ("mounted", {}, "model or data"),
                                            ("empty", {"existing": "answers"}, "existing answer results"),
                                            ("empty", {"CHECK_LLM_MODELS": "relative"}, "absolute path")):
                with self.subTest(choice=choice, keep=keep, message=message):
                    result, calls = self.run_check(real=True, args=(choice,), STUB_KEEP=keep, **settings)
                    self.assertEqual((result.returncode, calls), (2, []))
                    self.assertIn(message, result.stderr)

    def test_investigations(self):
        for failure in ("", "evaluation:investigate"):
            with self.subTest(failure=failure):
                result, calls = self.run_check(args=("investigations", "--fixture"), STUB_FAIL_STEP=failure)
                self.assertEqual(result.returncode, int(bool(failure)), result.stderr)
                self.assertFalse(any("start_bridge" in c or ":bridge" in c or "llama-server" in c for c in calls))
                self.assertTrue(any("python scripted_model.py" in c for c in calls))
                self.assertTrue(any("Caddyfile.tools" in c for c in calls))
                self.assertTrue(any("-e ANALYST_TOKEN" in c and "psql" in c for c in calls))
                self.assertTrue(any("evaluation:investigate --scratch" in c for c in calls))
                self.assertEqual(any("score investigations" in c for c in calls), not failure)
                analyst = next(c for c in calls if "ANALYST_TOOLS_URL" in c)
                for flag in ("--read-only", "--ipc none", "--cap-drop ALL", "--memory 512m",
                             "--security-opt no-new-privileges:true", "--pids-limit 128", "--tmpfs /dev/mqueue:ro"):
                    self.assertIn(flag, analyst)
                for call in (c for c in calls if c.startswith("run ")):
                    self.assertIn("--label feedback-analyser.check=fa-experiments-", call)
                    self.assertIn("--name fa-experiments-", call)
                    self.assertNotIn(" -p ", call)
                    self.assertNotIn("--publish", call)
                for command in ("rm -fv container-id", "volume rm volume-id", "network rm network-id"):
                    self.assertIn(command, calls)
                self.assertEqual(sum("image rm" in c for c in calls), 4)

    def test_bundled_model(self):
        stack = Path(ROOT, "compose.yaml").read_text(encoding="utf-8")
        result, calls = self.run_check(real=True, args=("investigations",), CHECK_LLM_MODELS="")
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertFalse(any("fetch_data.py" in c or "scripted_model" in c for c in calls))
        fetch = next(c for c in calls if "-fetch-llm " in c)
        for key in ("LLM_MODEL_FILE", "LLM_MODEL_URL", "LLM_MODEL_SHA256", "LLM_MODEL_BYTES"):
            self.assertIn(key + "=" + re.search(rf'^  {key}: "?([^"\n]+)', stack, re.M)[1], fetch)
        self.assertIn("-llm:/models", fetch)
        self.assertTrue(any("sha256sum -c" in c for c in calls))
        self.assertTrue(any("-llm:/models:ro" in c and "-e LLM_API_KEY " in c for c in calls))
        score = next(c for c in calls if "score investigations" in c)
        self.assertIn(re.search(r"^x-llm-image: &llm-image (\S+)", stack, re.M)[1], score)
        self.assertIn("--results /results", score)
        with tempfile.TemporaryDirectory() as cache:
            result, calls = self.run_check(real=True, args=("investigations",), CHECK_LLM_MODELS=cache)
            self.assertEqual(result.returncode, 0, result.stderr)
            mount = next(c for c in calls if "-fetch-llm " in c)
            self.assertIn(Path(cache).name + ":/models", mount)
            self.assertFalse(any(c.startswith("volume create") and c.endswith("-llm") for c in calls))

    def test_investigation_options(self):
        for option in (("--language", "labels"), ("--held-out",), ("--private", "missing"),
                       ("--sample", "standard"), ("--bounds", "file")):
            result, calls = self.run_check(real=True, args=("investigations", *option))
            self.assertEqual(result.returncode, 2)
            self.assertEqual(calls, [])
        for choice in ("investigations", "all"):
            result, calls = self.run_check(real=True, args=(choice,), existing="investigations")
            self.assertEqual((result.returncode, calls), (2, []))
            self.assertIn("existing investigation results", result.stderr)
        result, calls = self.run_check(real=True, args=("investigations",), CHECK_LLM_MODELS="volume")
        self.assertEqual(result.returncode, 2)
        self.assertEqual(calls, [])

    def test_bridge_settings(self):
        stack = Path(ROOT, "compose.yaml").read_text(encoding="utf-8")
        _, calls = self.run_check()
        bridge = next(call for call in calls if "-bridge" in call and "BRIDGE_TRUST_NETWORK" in call)
        for name in ("BRIDGE_RETENTION_SECONDS", "BRIDGE_RESULT_CAPACITY"):
            value = re.search(rf'{name}: "([0-9]+)"', stack)[1]
            self.assertIn(f"--env {name}={value} ", bridge)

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

    def test_themes(self):
        result, calls = self.run_check(real=True, args=("themes",), STUB_SCORE="2")
        self.assertEqual(result.returncode, 2, result.stderr)
        stages = [call for call in calls if "evaluation:predict" in call or "experiments.py tune" in call
                  or "experiments.py score" in call]
        self.assertEqual(len(stages), 8)
        self.assertTrue(all("evaluation:predict" in call for call in stages[:6]))
        self.assertIn("tune themes", stages[6])
        self.assertIn("score themes", stages[7])
        self.assertTrue(all("--extra" in call for call in stages[6:]))
        self.assertIn("eval/results/themes:/results", stages[6])
        self.assertIn("--bounds /results/tuning.json", stages[7])

    def test_tuning_moved(self):
        result, calls = self.run_check(real=True, args=("themes",))
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("--commit fixture", next(call for call in calls if "experiments.py tune" in call))
        self.assertFalse(self.saved)

    def test_bounds(self):
        result, calls = self.run_check(real=True, args=("themes", "--bounds", "bounds.json", "--sample", "layer-own"),
                                       STUB_BOUNDS="1")
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertFalse(any("experiments.py tune" in call for call in calls))
        score = next(call for call in calls if "experiments.py score" in call)
        self.assertIn("bounds.json:/bounds:ro", score)
        self.assertIn("--bounds /bounds", score)
        self.assertIn("--reuse", score)
        sample = next(call for call in calls if "experiments.py sample" in call)
        self.assertIn("--results /results/comparison", sample)
        self.assertIn("--system layer-own", sample)
        self.assertGreater(calls.index(sample), calls.index(score))

    def test_themes_held_out(self):
        args = ("themes", "--held-out")
        result, calls = self.run_check(real=True, args=args)
        self.assertEqual(result.returncode, 2)
        self.assertIn("missing tuning", result.stderr)
        self.assertEqual(calls, [])
        result, calls = self.run_check(real=True, args=args, STUB_BOUNDS="1")
        self.assertEqual(result.returncode, 0, result.stderr)
        score = next(call for call in calls if "experiments.py score" in call)
        self.assertIn("themes/comparison/tuning.json:/bounds:ro", score)
        self.assertIn("--held-out", score)
        self.assertFalse(any("experiments.py tune" in call for call in calls))
        for options in (args, ("themes", "--fixture"), ("aspects",)):
            result, calls = self.run_check(real=True, args=(*options, "--bounds", "bounds.json"), STUB_BOUNDS="1")
            self.assertEqual(result.returncode, 2)
            self.assertEqual(calls, [])

    def test_retrieval(self):
        result, calls = self.run_check(real=True, args=("retrieval",))
        self.assertEqual(result.returncode, 0, result.stderr)
        stages = [call for call in calls if "evaluation:search" in call or "artisan migrate" in call
                  or "experiments.py" in call]
        self.assertEqual([re.search(r"(?:experiments.py|artisan) ([a-z:]+)", call)[1] for call in stages],
                         ["prepare", "migrate", *["evaluation:search"] * 6, "tune", "score"])
        # Statistics of an undone repeat would slow the next, so each starts from empty tables.
        for index, call in enumerate(calls):
            if "evaluation:search" in call:
                self.assertRegex(calls[index - 1], r"^exec fa-experiments-[0-9a-f]+-db psql .*-v ON_ERROR_STOP=1 "
                                 r".*truncate users, workspaces, models, jobs restart identity cascade$")
        self.assertTrue(any("autovacuum=off" in call for call in calls))
        self.assertIn("score retrieval --group comparison", stages[-1])
        self.assertIn("eval/results/retrieval:/results", stages[-1])
        fetched = next(call for call in calls if "scripts/fetch_data.py fetch" in call)
        self.assertIn("--only amazon-polarity --only scifact", fetched)
        self.assertFalse(any("/private" in call or "/bounds" in call for call in calls))

    def test_retrieval_reset_failure(self):
        result, calls = self.run_check(real=True, args=("retrieval",), STUB_RESET="1")
        self.assertNotEqual(result.returncode, 0)
        self.assertFalse(any("evaluation:search" in call for call in calls))

    def test_retrieval_held_out(self):
        args = ("retrieval", "--held-out")
        given = (*args, "--private", "../private")
        result, calls = self.run_check(real=True, args=given, STUB_PRIVATE="1")
        self.assertEqual(result.returncode, 2)
        self.assertIn("missing tuning", result.stderr)
        self.assertEqual(calls, [])
        result, calls = self.run_check(real=True, args=given, STUB_PRIVATE="1", STUB_BOUNDS="1")
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertFalse(any("experiments.py tune" in call for call in calls))
        private = [call for call in calls if "/private" in call]
        self.assertEqual(len(private), 1)
        self.assertIn("experiments.py prepare retrieval", private[0])
        self.assertIn("/private:/private:ro", private[0])
        for call in (private[0], next(call for call in calls if "experiments.py score" in call)):
            self.assertIn("retrieval/comparison/tuning.json:/bounds:ro", call)
            self.assertIn("--bounds /bounds --comparison-record /comparison-record", call)
        self.assertTrue(any("eval/results/retrieval/held-out:/results" in call for call in calls))
        for options, reason in ((args, "requires --private"), ((*args, "--private", "missing"), "requires --private"),
                                ((*args, "--private", "inside"), "inside a checkout"),
                                (("retrieval", "--private", "../private"), "requires held-out retrieval"),
                                (("themes", "--held-out", "--private", "../private"), "requires held-out retrieval")):
            with self.subTest(options=options):
                result, calls = self.run_check(real=True, args=options, STUB_PRIVATE="1", STUB_BOUNDS="1")
                self.assertEqual(result.returncode, 2)
                self.assertIn(reason, result.stderr)
                self.assertEqual(calls, [])

    def test_private_folder_inside_mounted_folder(self):
        for name in ("CHECK_BRIDGE_MODELS", "FEEDBACK_DATA_DIR"):
            for private in ("../private", "../private/nested"):
                with self.subTest(name=name, private=private):
                    result, calls = self.run_check(real=True, args=("retrieval", "--held-out", "--private", private),
                                                   STUB_PRIVATE="1", STUB_BOUNDS="1", STUB_MOUNTED=name)
                    self.assertEqual(result.returncode, 2)
                    self.assertIn("inside the model or data folder", result.stderr)
                    self.assertEqual(calls, [])

    def test_language_before_prediction(self):
        for experiment, labels in (("aspects", ("aspects.jsonl", "aspects.json")),
                                   ("sentiment", SETS)):
            result, calls = self.run_check(real=True, args=(experiment, "--language", "labels"),
                                           labels=labels, STUB_LANGUAGE="2")
            self.assertEqual(result.returncode, 2, result.stderr)
            self.assertTrue(any("experiments.py check-language" in call for call in calls))
            self.assertFalse(any("evaluation:predict" in call for call in calls))

    def test_aspect_holdout(self):
        result, calls = self.run_check(real=True, args=("aspects", "--held-out", "--language", "labels"),
                                       labels=("aspects.jsonl", "aspects.json"))
        self.assertEqual(result.returncode, 0, result.stderr)
        check = next(call for call in calls if "experiments.py check-language" in call)
        self.assertIn("--held-out", check)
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
                                       labels=SETS)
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
                self.assertIn(f"labels/{group}.json:/language-record:ro", call)
                self.assertIn("--language /language --language-record /language-record", call)

    def test_both_language(self):
        for choice in ((), ("both",)):
            result, calls = self.run_check(real=True, args=(*choice, "--language", "labels"),
                                           labels=SETS)
            self.assertEqual(result.returncode, 0, result.stderr)
            checks = [call for call in calls if "experiments.py check-language" in call]
            self.assertEqual(len(checks), 2)
            self.assertTrue(all("sentiment" in call for call in checks))
            masking = next(call for call in calls if "experiments.py score masking" in call)
            self.assertNotIn("--language", masking)

    def test_missing_labels(self):
        cases = [SETS[2:], SETS[:2], SETS[:3], (*SETS[:2], "reviews.jsonl/", "reviews.json")]
        if os.name != "nt":
            cases.append((*SETS[:2], "link", "reviews.json"))
        for labels in cases:
            with self.subTest(labels=labels):
                result, calls = self.run_check(real=True, args=("sentiment", "--language", "labels"), labels=labels)
                self.assertEqual(result.returncode, 2)
                self.assertIn("plain .jsonl and .json files", result.stderr)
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

