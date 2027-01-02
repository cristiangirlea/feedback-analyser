"""Measure Ask's answers and prepare a private sheet for a reader."""
import argparse
import csv
import io
import re
import statistics
import sys
from collections import Counter, defaultdict
from pathlib import Path

import questions
import retrieval
from experiments import check_split, set_owner
from files import ROOT, ExperimentError, checked, jsonl, lines, read, write
from public_data import digest
from questions.sheets import cell, table_bytes
from retrieval import number

DESIGN = ROOT / "answers/design.json"
SEED = "feedback-answers-402"
ROUNDS = (1, 2, 3)
INPUTS = ("texts", "questions", "references")
OUTPUTS = {"corpus": "answers.jsonl.corpus", "masked": "answers.jsonl.references", "answers": "answers.jsonl"}
REFUSALS = ("nothing_found", "below_threshold", "no_claims")
FAILURES = ("model_slow", "model_refused", "model_invalid_answer")
DROPS = ("invalid_quote", "blank_claim", "no_citation", "unknown_key")
HEADER = ["row", "part", "question", "statement", "evidence", "verdict", "note"]
PARTS = {"supported": "faithfulness", "stated": "answer_correctness"}
KEPT = ("design.json", "corpus.jsonl", "reference.jsonl", "shown.jsonl", "written.jsonl")
PRIVATE = (*KEPT, "hand.csv", "key.json", "hand.jsonl")
# A full stop after this title does not end a sentence.
SENTENCE_END = re.compile(r"(?<=[.!?])(?<!\bSt\.)\s+")


def references(rows):
    for row in rows:
        answer = row["answer"]
        if answer:
            claims = SENTENCE_END.split(answer.strip()) if row["kind"] == "several" else [answer]
            for place, text in enumerate(claims):
                yield dict(id=f"{row['id']}:{place}", text=text)


def hashes(folder, names):
    return {name: questions.sha((folder / name).read_bytes()) for name in names}


def prepare(args):
    if args.part != "development" or args.held_out or args.private:
        raise ExperimentError("answers requires development questions")
    texts, rows, _ = retrieval.review_set(args, for_answers=True)
    texts.sort(key=lambda row: digest(retrieval.SEED, row["id"]))
    folder = args.work / "answers"
    folder.mkdir(parents=True)
    if args.fixture:
        retrieval.manifests(folder / "models")
    jsonl(folder / "texts.jsonl", texts)
    jsonl(folder / "questions.jsonl", (dict(id=r["id"], text=r["question"]) for r in rows))
    jsonl(folder / "references.jsonl", references(rows))
    write(folder / "notes.json", dict(part=args.part, experiment="answers", group="answers",
                                      inputs=hashes(folder, [name + ".jsonl" for name in INPUTS])))
    print("answers")


def validate_record(meta, args, counts, sha):
    settings, models, seconds = meta["settings"], meta["models"], meta["seconds"]
    writer = models["writer"]
    if (meta.keys() != {"stage", "date", "items", "texts", "references", "sha256", "settings", "models", "seconds"}
            or meta["stage"] != "answer" or not re.fullmatch(r"\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z", meta["date"])
            or meta["sha256"] != sha or any(type(meta[k]) is not int or meta[k] != v for k, v in counts.items())
            or seconds.keys() != {"load", "rounds"} or len(seconds["rounds"]) != len(ROUNDS)
            or any(not number(t) or t < 0 for t in (seconds["load"], *seconds["rounds"]))
            or settings.keys() != {"search", "threshold", "limit", "prompt", "answer_timeout_ms"}
            or settings["search"] != "vector" or not number(settings["threshold"]) or settings["limit"] != 10
            or not re.fullmatch(r"ask-v[0-9]+", settings["prompt"])
            or type(settings["answer_timeout_ms"]) is not int or settings["answer_timeout_ms"] <= 0
            or models.keys() != {"mask", "embed", "writer"}
            or f"{writer['name']}@{writer['revision']}:{writer['file_hash']}" != args.writer
            or not re.fullmatch(r"[a-zA-Z0-9._-]+@[0-9a-f]{40}:[0-9a-f]{64}", args.writer)):
        raise ExperimentError("invalid answer record")
    for model in models.values():
        if (model.keys() != {"name", "revision", "file_hash"}
                or any(not re.fullmatch(r"[\w.-][\w.,@:/+-]*", value) or ".." in value or ":/" in value
                       for value in model.values())):
            raise ExperimentError("invalid answer model")


def validate_row(row, ids, meta):
    outcome, failure, read_ids = row["outcome"], row["failure"], row["read"]
    settings = meta["settings"]
    asked = outcome in ("answered", "no_claims")
    writer = meta["models"]["writer"]["name"] + " / " + settings["prompt"]
    score = row["score"]
    drops = {} if row["dropped"] == [] else row["dropped"]
    if (outcome not in (*REFUSALS, "answered", "failed")
            or (failure not in FAILURES if outcome == "failed" else failure is not None)
            or row["writer"] != (writer if asked else None)
            or type(row["ms"]) is not int or row["ms"] < 0
            or not isinstance(read_ids, list) or not set(read_ids) <= ids or len(set(read_ids)) != len(read_ids)
            or len(read_ids) > settings["limit"] or (outcome != "failed" and bool(read_ids) != asked)
            or (score is not None and not number(score))
            or (outcome == "nothing_found") != (score is None)
            or (score is not None and (score < settings["threshold"]) != (outcome == "below_threshold"))
            or not isinstance(row["written"], list) or not isinstance(row["shown"], list)
            or (row["written"] and not asked) or bool(row["shown"]) != (outcome == "answered")
            or not isinstance(drops, dict) or not drops.keys() <= set(DROPS)
            or any(type(n) is not int or n <= 0 for n in drops.values())
            or len(row["written"]) != len(row["shown"]) + sum(drops.values())):
        raise ExperimentError("invalid answer prediction")
    remaining = iter(row["written"])
    if any(claim not in remaining for claim in row["shown"]):
        raise ExperimentError("shown claims differ from written claims")


def predictions(args):
    folder = args.work / "answers"
    check_split(folder, "development", "answers", "answers")
    names = [name + ".jsonl" for name in INPUTS]
    inputs = hashes(folder, names)
    if inputs != read(folder / "notes.json")["inputs"]:
        raise ExperimentError("prepared answer inputs changed")
    texts, queries, refs = [lines(folder / name) for name in names]
    meta = read(folder / "answers.jsonl.json")
    sha = {name: inputs[name + ".jsonl"] for name in INPUTS}
    sha.update({k: questions.sha((folder / v).read_bytes()) for k, v in OUTPUTS.items()})
    validate_record(meta, args, dict(texts=len(texts), items=len(queries), references=len(refs)), sha)
    corpus = checked(folder / OUTPUTS["corpus"], texts)
    masked = checked(folder / OUTPUTS["masked"], refs)
    by_query = defaultdict(list)
    for row in masked:
        identifier, place = row["id"].rsplit(":", 1)
        if place != str(len(by_query[identifier])):
            raise ExperimentError("invalid reference order")
        by_query[identifier].append(row["text"])
    reference = [dict(id=q["id"], question=q["text"], answerable=bool(by_query[q["id"]]),
                      reference_claims=by_query[q["id"]]) for q in queries]
    ids = {row["id"] for row in corpus}
    rounds = [[] for _ in ROUNDS]
    rows = lines(folder / OUTPUTS["answers"])
    if (len(by_query) != len(queries) or len(rows) != len(queries) * len(ROUNDS)
            or len({q["id"] for q in queries}) != len(queries)):
        raise ExperimentError("answer count differs")
    for index, row in enumerate(rows):
        cycle, position = divmod(index, len(queries))
        if (row["id"] != queries[position]["id"] or type(row["round"]) is not int
                or row["round"] != cycle + 1):
            raise ExperimentError("answer ids or rounds differ")
        validate_row(row, ids, meta)
        rounds[cycle].append(row)
    return corpus, reference, rounds, meta


def prediction(row, system):
    refused = row["outcome"] in REFUSALS and (system == "shown" or not row["written"])
    # Ask trims a blank claim to the empty string, which the scorer cannot read.
    claims = [dict(claim, text=" ") if claim["text"] == "" else claim for claim in row[system]]
    return dict(id=row["id"], refused=refused, retrieved=row["read"], claims=claims)


def sample(system):
    eligible = [r["id"] for r in system["items"] if any(c["check"] == "passed" for c in r["claims"])]
    return sorted(eligible, key=lambda identifier: digest(SEED, identifier))[:50]


def row_hash(cells):
    # An editor may save the whole file with other line ends.
    return questions.sha(questions.canonical([value.replace("\r\n", "\n") for value in cells]))


def row_name(answer, measure, index):
    return "r-" + questions.sha(questions.canonical(dict(answer=answer, measure=measure, index=index)))[:16]


def sheet(selected, reference, shown):
    questions_by_id = {q["id"]: q for q in reference}
    claims = {r["id"]: r["claims"] for r in shown}
    rows, key = [], {}
    for identifier in selected:
        query = questions_by_id[identifier]
        answer = claims[identifier]
        evidence = "\n\n".join(c["text"] for c in answer)
        for part, statements in (("supported", answer), ("stated", query["reference_claims"])):
            for index, claim in enumerate(statements):
                entry = dict(answer=identifier, measure=PARTS[part], index=index)
                alias = row_name(**entry)
                if alias in key:
                    raise ExperimentError("duplicate sheet row")
                if part == "supported":
                    statement = claim["text"]
                    quotes = "\n\n".join(c["quote"] for c in claim["citations"])
                else:
                    statement, quotes = claim, evidence
                row = [alias, part, query["question"], statement, quotes]
                rows.append([*row, "", ""])
                key[alias] = dict(**entry, sha256=row_hash(map(cell, row)))
    return table_bytes(HEADER, rows), key


def keep(folder, first, selected):
    data = {folder / name: (first / name).read_bytes() for name in KEPT}
    csv_data, key = sheet(selected, lines(first / "reference.jsonl"), lines(first / "shown.jsonl"))
    inputs = {path.name: questions.sha(raw) for path, raw in data.items()}
    data[folder / "hand.csv"] = csv_data
    data[folder / "key.json"] = questions.canonical(dict(inputs=inputs, rows=key))
    questions.publish(data)
    for path in data:
        set_owner(path, folder.stat())
    print("sample", len(selected), "rows", len(key))


def hand(folder):
    target = folder / "hand.jsonl"
    questions.available([target])
    key = read(folder / "key.json")
    expected = key["rows"]
    for name in KEPT:
        path = folder / name
        if (path.is_symlink() or not path.is_file()
                or questions.sha(path.read_bytes()) != key["inputs"].get(name)):
            raise questions.Invalid(f"input files changed for all rows ({name})")
    source = io.StringIO((folder / "hand.csv").read_bytes().decode("utf-8-sig"), newline="")
    delimiter = ";" if ";" in source.readline() else ","
    source.seek(0)
    reader = csv.reader(source, delimiter=delimiter, strict=True)
    if next(reader, None) != HEADER:
        raise questions.Invalid("hand.csv line 1")
    scores = {}
    for number, row in enumerate(reader, 2):
        if not any(row):
            continue
        # A spreadsheet may leave out the empty cells at the end of a row.
        row.extend([""] * (len(HEADER) - len(row)))
        alias = row[0]
        if alias not in expected:
            raise questions.Invalid(f"unknown row at line {number}")
        if alias in scores:
            raise questions.Invalid(f"repeated row {alias}")
        entry = expected[alias]
        if row_name(entry["answer"], entry["measure"], entry["index"]) != alias:
            raise questions.Invalid(f"changed key for row {alias}")
        if len(row) != len(HEADER) or row_hash(row[:5]) != entry["sha256"]:
            raise questions.Invalid(f"changed row {alias}")
        verdict = row[5].strip().casefold()
        if verdict not in ("supported", "not supported", "cannot tell"):
            raise questions.Invalid(f"invalid verdict on row {alias}")
        scores[alias] = dict(id=alias, answer=entry["answer"], measure=entry["measure"],
                             index=entry["index"], verdict=verdict)
    for missing in expected.keys() - scores.keys():
        raise questions.Invalid(f"missing row {missing}")
    questions.publish({target: questions.jsonl(scores.values())})
    print("answers", len({s["answer"] for s in scores.values()}), "rows", len(scores))


def figures(system, intervals):
    counts = system["counts"]
    correct = sum(row["refused"] and not row["answerable"] for row in system["items"])
    ratios = {"citation_validity": (counts["passing_claims"], counts["claims"]),
              "refusal_precision": (correct, counts["refused"]),
              "refusal_recall": (correct, counts["answers"] - counts["answerable"])}
    result = {}
    for measure in system["measures"]:
        name = measure["name"]
        numerator, denominator = ratios[name]
        entry = dict(value=measure["value"], numerator=numerator, denominator=denominator)
        if entry["value"] is None:
            entry["reason"] = measure["reason"]
        elif intervals:
            entry["interval"] = measure["interval"]
        result[name] = entry
    return result


def round_record(rows, data, first):
    outcomes = Counter(r["outcome"] for r in rows)
    failures = Counter(r["failure"] for r in rows)
    dropped = Counter()
    for row in rows:
        dropped.update(row["dropped"])
    times = [r["ms"] for r in rows]
    return dict(systems={s["name"]: figures(s, first) for s in data["systems"]},
                answered=outcomes["answered"], refusals={k: outcomes[k] for k in REFUSALS},
                failures={k: failures[k] for k in FAILURES}, written=sum(len(r["written"]) for r in rows),
                dropped={k: dropped[k] for k in DROPS}, affected=sum(bool(r["dropped"]) for r in rows),
                median_ms=statistics.median(times), largest_ms=max(times))


def changes(before, after):
    def texts(row):
        return [c["text"] for c in row["shown"]]

    pairs = list(zip(before, after, strict=True))
    return dict(outcome=sum(a["outcome"] != b["outcome"] for a, b in pairs),
                text=sum(texts(a) != texts(b) for a, b in pairs))


def figure(entry):
    count = f" ({entry['numerator']}/{entry['denominator']})"
    if entry["value"] is None:
        return "absent, " + entry["reason"] + count
    value = f"{entry['value']:.6f}"
    if "interval" in entry:
        interval = entry["interval"]
        value += f" [{interval['low']:.6f}, {interval['high']:.6f}]"
    return value + count


def summary(record):
    run, hardware = record["run"], record["hardware"]
    dataset = "invented" if record["fixture"] else "amazon_polarity test"
    settings = run["settings"]
    page = ["# Ask answers", "",
            f"Measured on {run['items']} development questions about {run['texts']} {dataset} product reviews. "
            f"Three rounds used one loaded corpus, {settings['search']} search at {settings['threshold']} "
            f"and the writer {run['models']['writer']['name']}. "
            "Round one gives 95% bootstrap intervals. Each fraction gives the numerator and denominator.", "",
            f"The writer used {hardware['model_threads']} threads and had a memory limit of "
            f"{hardware['model_memory']} bytes. The bridge could use {hardware['processors']} processors and had a "
            f"limit of {hardware['bridge_memory']} bytes.", "",
            "| Round | System | Citation validity | Refusal precision | Refusal recall |",
            "| --- | --- | --- | --- | --- |"]
    for i, row in enumerate(record["rounds"], 1):
        for name, measures in row["systems"].items():
            page.append(f"| {i} | {name} | " + " | ".join(map(figure, measures.values())) + " |")
    page.extend(["", "## Reader outcomes and claims", "",
                 "Times include search and cover answers, refusals and failures. Affected answers lost at least "
                 "one claim that would have reached the reader with checks off.", "",
                 "| Round | Answers shown | Claims written | Affected answers | Median ms | Largest ms |",
                 "| --- | --- | --- | --- | --- | --- |"])
    for i, row in enumerate(record["rounds"], 1):
        page.append(f"| {i} | {row['answered']} | {row['written']} | {row['affected']} | "
                    f"{row['median_ms']} | {row['largest_ms']} |")
    page.extend(["", "| Count | Reason | Round 1 | Round 2 | Round 3 |", "| --- | --- | --- | --- | --- |"])
    for label, title in (("refusals", "Refusals"), ("failures", "Failures"), ("dropped", "Claims dropped")):
        for reason in record["rounds"][0][label]:
            counts = " | ".join(str(row[label][reason]) for row in record["rounds"])
            page.append(f"| {title} | {reason} | {counts} |")
    page.extend(["", "| Rounds | Changed outcome | Changed shown text |", "| --- | --- | --- |"])
    for pair, change in record["changes"].items():
        page.append(f"| {pair} | {change['outcome']} | {change['text']} |")
    return "\n".join(page) + "\n\n"


def fixture_check(record, folder, selected):
    expected = {"shown": (1, 2 / 3, 2 / 3), "written": (3 / 5, 1 / 2, 1 / 3)}
    for row in record["rounds"]:
        values = {s: tuple(m[k]["value"] for k in ("citation_validity", "refusal_precision", "refusal_recall"))
                  for s, m in row["systems"].items()}
        if (values != expected or row["answered"] != 2 or row["written"] != 5 or row["affected"] != 2
                or row["refusals"] != dict(nothing_found=0, below_threshold=1, no_claims=2)
                or row["failures"]["model_invalid_answer"] != 1 or row["dropped"]["invalid_quote"] != 2):
            raise ExperimentError("fixture answer figures differ")
    for system, measures in record["rounds"][0]["systems"].items():
        for name, value in measures.items():
            low = 1 if (system, name) == ("shown", "citation_validity") else 0
            if value["interval"] != dict(low=low, high=1):
                raise ExperimentError("fixture answer interval differs")
    if selected != ["desk", "handles"] or any(any(c.values()) for c in record["changes"].values()):
        raise ExperimentError("fixture sample or repeats differ")
    path = folder / "hand.csv"
    rows = list(csv.reader(io.StringIO(path.read_bytes().decode("utf-8-sig"))))
    key = read(folder / "key.json")["rows"]
    handles, desk = [r["question"] for r in lines(ROOT / "fixtures/answers/questions.jsonl")[:2]]
    both = "The red handle cracked.\n\nThe blue handle snapped."
    expected_rows = [
        ["supported", desk, "It arrived scratched.", "arrived scratched"],
        ["stated", desk, "The desk was scratched.", "It arrived scratched."],
        ["supported", handles, "The red handle cracked.", "red kettle handle cracked"],
        ["supported", handles, "The blue handle snapped.", "blue kettle handle snapped"],
        ["stated", handles, "The red handle cracked.", both],
        ["stated", handles, "The blue handle snapped.", both],
    ]
    if (rows[0] != HEADER or [r[1:] for r in rows[1:]] != [[*r, "", ""] for r in expected_rows]
            or [key[r[0]]["answer"] for r in rows[1:]] != ["desk"] * 2 + ["handles"] * 4):
        raise ExperimentError("fixture sheet differs")
    for row in rows[1:]:
        row[5] = "Supported"
    path.write_bytes(table_bytes(HEADER, rows[1:]))
    hand(folder)
    if lines(folder / "hand.jsonl") != [
            dict(id=r[0], answer=key[r[0]]["answer"], measure=PARTS[r[1]], index=i, verdict="supported")
            for r, i in zip(rows[1:], [0, 0, 0, 1, 0, 1], strict=True)]:
        raise ExperimentError("fixture verdicts differ")


def score(args, result):
    from scorefiles import build_page, run_design, to_json

    if args.part != "development" or args.held_out or args.private or bool(args.keep) == args.fixture:
        raise ExperimentError("answers requires development data and a private folder for real runs")
    if args.fixture:
        folder = args.work / "hand"
        folder.mkdir()
    else:
        if not args.keep.is_absolute() or args.keep.is_symlink():
            raise ExperimentError("invalid answer folder")
        folder = questions.private_folder(args.keep)
    questions.available([folder / name for name in PRIVATE])
    corpus, reference, rounds, meta = predictions(args)
    design = read(DESIGN)
    images = dict(app=args.app, tool=args.tool, model=args.model, bridge=args.bridge)
    hardware = dict(processors=args.processors, bridge_memory=args.memory, model_memory=args.model_memory,
                    model_threads=args.model_threads)
    if (any(type(n) is not int or n <= 0 for n in hardware.values())
            or not re.fullmatch(r"[a-zA-Z0-9._-]+", args.commit)
            or any(not re.fullmatch(r"fixture|(?:[\w.-]+(?:/[\w.-]+)*@)?sha256:[0-9a-f]{64}", value)
                   or ".." in value for value in images.values())):
        raise ExperimentError("invalid answer environment")
    record = dict(commit=args.commit, modified=args.modified, images=images, part=args.part, fixture=args.fixture,
                  hardware=hardware, bootstrap=design["bootstrap"], sample_seed=SEED, run=meta, rounds=[],
                  changes={f"{a} to {b}": changes(rounds[a - 1], rounds[b - 1])
                           for a, b in ((1, 2), (2, 3), (1, 3))})
    first = args.work / "answers/1"
    for i, rows in enumerate(rounds, 1):
        work = args.work / "answers" / str(i)
        work.mkdir()
        (work / "design.json").write_bytes(DESIGN.read_bytes())
        jsonl(work / "corpus.jsonl", corpus)
        jsonl(work / "reference.jsonl", reference)
        for system in design["systems"]:
            jsonl(work / system["predictions"], (prediction(row, system["name"]) for row in rows))
        data = run_design(work / "design.json")
        record["rounds"].append(round_record(rows, data, i == 1))
        if i == 1:
            scores = data
    selected = sample(next(s for s in scores["systems"] if s["name"] == "shown"))
    record["sample"] = len(selected)
    keep(folder, first, selected)
    if args.fixture:
        fixture_check(record, folder, selected)
    (result / "results.json").write_text(to_json(scores), encoding="utf-8")
    (result / "page.md").write_text(summary(record) + build_page(scores), encoding="utf-8")
    write(result / "record.json", record)
    return 0


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("action", choices=["hand"])
    parser.add_argument("--private", required=True, type=Path)
    args = parser.parse_args()
    try:
        hand(questions.private_folder(args.private))
        return 0
    except questions.Invalid as error:
        print(error, file=sys.stderr)
    except (OSError, ValueError, KeyError, TypeError, csv.Error):
        print("invalid sheet or input files", file=sys.stderr)
    return 1


if __name__ == "__main__":
    raise SystemExit(main())
