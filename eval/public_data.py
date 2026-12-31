"""Public inputs for the two experiments. Only the requested files are opened."""
import csv
import hashlib
import io
import xml.etree.ElementTree as ET
from collections import Counter

from files import ROOT, ExperimentError, read

ASPECTS = "feedback-aspects-406"
THEMES = "feedback-themes-407"
POLARITIES = ("negative", "neutral", "positive")


def digest(seed, item):
    return hashlib.sha256(f"{seed}:{item}".encode()).digest()


def source(data, path, fixture):
    if fixture:
        return (ROOT / "fixtures" / path).read_bytes()
    pin = next(file for dataset in read(ROOT / "pins/datasets.json")["datasets"]
               for file in dataset["files"] if file["path"] == path)
    raw = (data / path).read_bytes()
    if len(raw) != pin["bytes"] or hashlib.sha256(raw).hexdigest() != pin["sha256"]:
        raise ExperimentError("dataset pin differs")
    return raw


def mams(raw, name):
    for number, sentence in enumerate(ET.fromstring(raw).findall("sentence"), 1):
        text = sentence.findtext("text") or ""
        aspects = []
        for term in sentence.findall("aspectTerms/aspectTerm"):
            start, end = int(term.get("from")), int(term.get("to"))
            label = term.get("polarity")
            if not 0 <= start < end <= len(text) or text[start:end] != term.get("term") or label not in POLARITIES:
                raise ExperimentError("invalid aspect offset or polarity")
            aspects.append(dict(start=start, end=end, label=label))
        yield dict(id=f"{name}-{number}", text=text, aspects=aspects)


def banking(raw, name):
    source = csv.DictReader(io.StringIO(raw.decode("utf-8-sig"), newline=""))
    if source.fieldnames != ["text", "category"]:
        raise ExperimentError("invalid banking columns")
    for number, row in enumerate(source, 1):
        yield dict(id=f"{name}-{number}", text=row["text"], group=row["category"])


def exclude(rows, limit, earlier):
    counts = Counter(in_development=0, duplicates=0, too_long=0, blank=0)
    selected, seen = [], set()
    for row in rows:
        text = row["text"]
        if text in earlier:
            counts["in_development"] += 1
        elif len(text) > limit:
            counts["too_long"] += 1
        elif not text.strip().replace("\u180e", "").strip():
            counts["blank"] += 1
        elif text in seen:
            counts["duplicates"] += 1
        else:
            seen.add(text)
            selected.append(row)
    return selected, dict(counts)


def prepare(args):
    aspects = args.experiment == "aspects"
    dataset, extension, parse = ("mams-atsa", "xml", mams) if aspects else ("banking77", "csv", banking)

    def load(name):
        return list(parse(source(args.data, f"{dataset}/{name}.{extension}", args.fixture), name))

    train = load("train")
    if args.part == "held-out":
        rows = load("test")
        earlier = {row["text"] for row in train}
    else:
        rows, earlier = train, set()
    if aspects:
        chosen, counts = exclude(rows, args.limit, earlier)
        chosen.sort(key=lambda row: digest(ASPECTS, row["id"]))
        if not chosen:
            raise ExperimentError("no eligible aspect sentences")
        counts["eligible"] = len(chosen)
        return {"aspects": (chosen[:1000], counts)}
    if args.part == "held-out":
        return {"held-out": exclude(rows, args.limit, earlier)}
    tuning = [row for row in train if digest(THEMES, row["id"])[0] < 128]
    comparison = [row for row in train if digest(THEMES, row["id"])[0] >= 128]
    return {"tuning": exclude(tuning, args.limit, set()),
            "comparison": exclude(comparison, args.limit, {row["text"] for row in tuning})}
