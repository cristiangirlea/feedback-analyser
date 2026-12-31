"""Build evaluation inputs and map the app's answers to classification files."""
import argparse
import ctypes
import os
import hashlib
import json
import random
import subprocess
import sys
import tempfile
import zipfile
from collections import Counter
from pathlib import Path

ROOT = Path(__file__).resolve().parent
SEED = "feedback-sentiment-401"
LABELS = ("negative", "positive")


def read(path):
    return json.loads(path.read_text(encoding="utf-8"))


def lines(path):
    with path.open(encoding="utf-8") as source:
        return [json.loads(line) for line in source]


def write(path, data):
    path.write_text(json.dumps(data, indent=2, ensure_ascii=False) + "\n", encoding="utf-8")


def jsonl(path, rows):
    with path.open("w", encoding="utf-8") as output:
        for row in rows:
            print(json.dumps(row, ensure_ascii=False), file=output)


def templates(fixture=False):
    spec = read(ROOT / "masking/templates.json")
    rng = random.Random(spec["seed"])
    for label, values in spec["values"].items():
        for index, template in enumerate(spec["templates"]):
            for repeat in range(1 if fixture else 5):
                value = rng.choice(values)
                start = template.index("{}")
                yield dict(id=f"{label}-{index}-{repeat}", text=template.format(value),
                           spans=[(start, start + len(value), label)])
    for index, text in enumerate(spec["ordinary"]):
        yield dict(id=f"ordinary-{index}", text=text, spans=[])


def names(path, group):
    for index, row in enumerate(read(path)["items"]):
        text = row["text"]
        spans = []
        for label, value in row["entities"]:
            if label == "PER":
                if text.count(value) != 1:
                    raise ValueError("ambiguous person")
                start = text.index(value)
                spans.append((start, start + len(value), "NAME"))
        yield dict(id=f"{group}-{index}", text=text, spans=sorted(spans))


def units(row, spans):
    text = row["text"]
    covered = set()
    for span in spans:
        start, end = span["start"], span["end"]
        if not 0 <= start < end <= len(text):
            raise ValueError("invalid mask offsets")
        covered.update(range(start, end))
    planted = set()
    for start, end, label in row["spans"]:
        planted.update(range(start, end))
        full = all(i in covered for i in range(start, end) if text[i].isalnum())
        yield label, label if full else "MISSED", text[start:end]
    start = None
    for index in range(len(text) + 1):
        if index < len(text) and index not in planted and text[index].isalnum():
            if start is None:
                start = index
        elif start is not None:
            replaced = any(i in covered for i in range(start, index))
            yield "WORD", "REPLACED" if replaced else "WORD", None
            start = None


def digest(item_id):
    return hashlib.sha256(f"{SEED}:{item_id}".encode()).digest()


def select(rows, limit, part="development", per_label=500):
    if part not in ("development", "held-out"):
        raise ValueError("unknown split")
    counts = Counter(duplicates=0, too_long=0, blank=0)
    candidates = {label: [] for label in LABELS}
    seen = set()
    for item_id, text, label in rows:
        key = digest(item_id)
        if (key[0] >= 128) != (part == "held-out"):
            continue
        if len(text) > limit:
            counts["too_long"] += 1
        elif not text.strip():
            counts["blank"] += 1
        elif text in seen:
            counts["duplicates"] += 1
        else:
            seen.add(text)
            candidates[label].append((key, item_id, text))
    selected = []
    for label, items in candidates.items():
        if len(items) < per_label:
            raise ValueError("too few items")
        for _, item_id, text in sorted(items)[:per_label]:
            selected.append(dict(id=item_id, text=text, label=label))
    return selected, dict(counts)


def sentences(data):
    with zipfile.ZipFile(data / "uci-sentiment-sentences/sentiment_labelled_sentences.zip") as archive:
        for source in ("amazon_cells", "imdb", "yelp"):
            path = f"sentiment labelled sentences/{source}_labelled.txt"
            for number, line in enumerate(archive.read(path).splitlines(), 1):
                if line:
                    text, label = line.decode().rsplit("\t", 1)
                    yield f"{source}-{number}", text, LABELS[int(label)]


def reviews(data):
    from pyarrow.parquet import ParquetFile

    source = ParquetFile(data / "amazon-polarity/test-00000-of-00001.parquet")
    number = 0
    for batch in source.iter_batches(batch_size=4096, columns=["label", "title", "content"]):
        for row in batch.to_pylist():
            number += 1
            yield f"review-{number}", row["title"] + "\n" + row["content"], LABELS[row["label"]]


def prepare(args):
    groups = {}
    if args.experiment == "masking":
        groups["synthetic"] = (list(templates(args.fixture)), {})
        if not args.fixture:
            for group, name in (("sample", "ner-sample"), ("development", "ner-dev")):
                path = args.data / f"bridge-ner-fixtures/{name}.json"
                groups[group] = (list(names(path, group)), {})
    else:
        groups["robustness"] = (lines(ROOT / "gold/sentiment-robustness.jsonl"), {})
        if not args.fixture:
            for group, source in (("sentences", sentences), ("reviews", reviews)):
                groups[group] = select(source(args.data), args.limit, args.part)
    for group, (rows, counts) in groups.items():
        folder = args.work / group
        folder.mkdir(parents=True)
        jsonl(folder / "items.jsonl", rows)
        jsonl(folder / "input.jsonl", (dict(id=r["id"], text=r["text"]) for r in rows))
        write(folder / "notes.json", dict(items=len(rows), exclusions=counts))
        print(group)


def checked(path, rows):
    answers = lines(path)
    ids = [row["id"] for row in rows]
    if len(set(ids)) != len(ids) or [a["id"] for a in answers] != ids:
        raise ValueError("prediction ids differ from inputs")
    return answers


def mapping(rows, answers, system, misses):
    reference, predictions = [], []
    for row, answer in zip(rows, answers, strict=True):
        for index, (gold, label, value) in enumerate(units(row, answer["spans"]), 1):
            item_id = f"{row['id']}#{index}"
            reference.append(dict(id=item_id, label=gold))
            predictions.append(dict(id=item_id, label=label))
            if label == "MISSED":
                misses.append(dict(id=item_id, system=system, type=gold, span=value))
    return reference, predictions


def publish(source, target):
    # Linux can refuse a competing destination even when it is an empty directory.
    at_cwd, no_replace = -100, 1
    rename = ctypes.CDLL(None, use_errno=True).renameat2
    if rename(at_cwd, os.fsencode(source), at_cwd, os.fsencode(target), no_replace):
        error = ctypes.get_errno()
        raise OSError(error, os.strerror(error))


def score(args):
    args.results.mkdir(parents=True, exist_ok=True)
    target = args.results / args.group
    if target.exists() or target.is_symlink():
        raise ValueError("results already exist")
    with tempfile.TemporaryDirectory(dir=args.results) as temp:
        result = Path(temp) / args.group
        result.mkdir()
        code = score_group(args, result)
        if code in (0, 10):
            publish(result, target)
        return code


def score_group(args, result):
    folder = args.work / args.group
    rows = lines(folder / "items.jsonl")
    design = read(ROOT / args.experiment / (args.group + ".json"))
    notes = read(folder / "notes.json")
    record = dict(commit=args.commit, images=dict(app=args.app, bridge=args.bridge, tool=args.tool),
                  seed=SEED if args.experiment == "sentiment" else read(ROOT / "masking/templates.json")["seed"],
                  bootstrap=design["bootstrap"], part=args.part, counts=notes, runs={})
    misses = []
    reference = []
    for system in design["systems"]:
        name = system["name"]
        runs = []
        for number in range(1, 4):
            path = folder / f"{name}-{number}.jsonl"
            answers = checked(path, rows)
            metadata = read(Path(str(path) + ".json"))
            if metadata["items"] != len(rows):
                raise ValueError("prediction count differs")
            if args.experiment == "sentiment" and metadata["settings"]["text_chars"] != args.limit:
                raise ValueError("sentiment limit differs")
            runs.append(dict(date=(folder / f"{name}-{number}.date").read_text().strip(),
                             sha256=hashlib.sha256(path.read_bytes()).hexdigest(), **metadata))
        identical = len({run["sha256"] for run in runs}) == 1
        print(f"{args.group} {name} identical={identical}", flush=True)
        record["runs"][name] = dict(identical=identical, repeats=runs)
        answers = lines(folder / f"{name}-1.jsonl")
        if args.experiment == "masking":
            reference, predictions = mapping(rows, answers, name, misses)
        else:
            reference = [dict(id=r["id"], label=r["label"]) for r in rows]
            predictions = answers
        jsonl(folder / system["predictions"], predictions)
    if args.experiment == "masking":
        jsonl(result / "missed.jsonl", misses)
    elif args.group == "robustness":
        kinds = Counter(r["kind"] for r in rows)
        right = Counter(r["kind"] for r, a in zip(rows, answers, strict=True) if r["label"] == a["label"])
        write(result / "kinds.json", {key: dict(right=right[key], total=count) for key, count in kinds.items()})
    elif args.language:
        design["systems"].append(dict(name="language-model", predictions="language.jsonl"))
        supplied = lines(args.language)
        if any(set(row) != {"id", "label"} or row["label"] not in (*LABELS, "neutral")
               for row in supplied):
            raise ValueError("invalid language label")
        if sorted(row["id"] for row in supplied) != sorted(row["id"] for row in rows):
            raise ValueError("language ids differ from inputs")
        jsonl(folder / "language.jsonl", supplied)
    else:
        notes["language-model"] = "absent"
    jsonl(folder / "reference.jsonl", reference)
    write(folder / "design.json", design)
    scores = result / "results.json"
    subprocess.run(["scorefiles", "run", folder / "design.json", "--out", scores], check=True)
    subprocess.run(["scorefiles", "page", scores, "--out", result / "page.md"], check=True)
    record["scored"] = len(reference)
    write(result / "record.json", record)
    if args.fixture:
        fixture_check(result, reference)
    elif args.group == "synthetic":
        code = subprocess.run(["scorefiles", "gate", scores, ROOT / "thresholds/masking.json"]).returncode
        if code == 1:
            return 10
        return code
    return 0


def fixture_check(result, reference):
    scores = result / "results.json"
    data = read(scores)
    ids = [row["id"] for row in reference]
    for system in data["systems"]:
        if [item["id"] for item in system["items"]] != ids:
            raise ValueError("fixture lost scored items")
    if not (result / "page.md").stat().st_size:
        raise ValueError("missing fixture page")
    if result.name != "synthetic":
        if len(ids) != 40:
            raise ValueError("missing robustness items")
        return
    if not any(row["type"] == "NAME" for row in lines(result / "missed.jsonl")):
        raise ValueError("missing planted leak")
    thresholds = result / "fixture.json"
    for value, expected in ((0, 0), (1, 1)):
        write(thresholds, dict(format=1, thresholds=[
            dict(system="default", measure="recall:NAME", comparison=">=", value=value)]))
        gate = subprocess.run(["scorefiles", "gate", scores, thresholds], capture_output=True)
        if gate.returncode != expected:
            raise ValueError("unexpected fixture gate status")
    print("fixture gate passed and failed as expected")


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("action", choices=["prepare", "score"])
    parser.add_argument("experiment", choices=["masking", "sentiment"])
    parser.add_argument("--group")
    parser.add_argument("--part", choices=["development", "held-out"], default="development")
    parser.add_argument("--limit", type=int, default=1020)
    parser.add_argument("--fixture", action="store_true")
    parser.add_argument("--data", type=Path, default=Path("/data"))
    parser.add_argument("--work", type=Path, default=Path("/work"))
    parser.add_argument("--results", type=Path, default=Path("/results"))
    parser.add_argument("--language", type=Path)
    for name in ("commit", "app", "bridge", "tool"):
        parser.add_argument("--" + name)
    args = parser.parse_args()
    if args.action == "prepare":
        prepare(args)
        return 0
    return score(args)


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except (ValueError, KeyError, TypeError, OSError, subprocess.CalledProcessError):
        print("experiment input or scoring failed", file=sys.stderr)
        raise SystemExit(2) from None
