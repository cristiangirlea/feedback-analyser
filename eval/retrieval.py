"""Prepare Ask inputs and score the product's ranked lists."""
import io
import json
import math
import tarfile
from bisect import bisect_left
from fractions import Fraction

import questions
from experiments import check_split, reviews
from files import ROOT, ExperimentError, items_hash, jsonl, lines, publish_new, read, write
from public_data import digest, source
from questions.build import SPLIT_FILE
from questions.prepare import review_hash, select
from questions.verify import verified_split

SEED = "feedback-retrieval-408"
DESIGN = ROOT / "retrieval/questions.json"
SYSTEMS = tuple(system["name"] for system in read(DESIGN)["systems"])
FIXTURES = ROOT / "fixtures/retrieval"
SHARE = "no_answer_returned_share"


def fixture_archive():
    buffer = io.BytesIO()
    with tarfile.open(fileobj=buffer, mode="w:gz") as archive:
        for name in ("corpus", "claims_train", "claims_dev"):
            raw = (FIXTURES / f"{name}.jsonl").read_bytes()
            info = tarfile.TarInfo(f"data/{name}.jsonl")
            info.size = len(raw)
            archive.addfile(info, io.BytesIO(raw))
    return buffer.getvalue()


def scifact(raw, part):
    with tarfile.open(fileobj=io.BytesIO(raw), mode="r:gz") as archive:
        def rows(name):
            member = archive.getmember(f"data/{name}.jsonl")
            if not member.isfile():
                raise ExperimentError("invalid archive member")
            with archive.extractfile(member) as file:
                yield from map(json.loads, file)

        texts = [dict(id=str(row["doc_id"]), text=row["title"] + "\n" + " ".join(row["abstract"]))
                 for row in rows("corpus")]
        split = "train" if part == "development" else "dev"
        claims = [dict(id=str(row["id"]), text=row["claim"], relevant=list(row["evidence"]))
                  for row in rows("claims_" + split) if row["evidence"]]
    return texts, claims


def question_rows(rows, key=None):
    return [dict(id=questions.mac(key, questions.canonical(row)) if key else row["id"],
                 text=row["question"], relevant=row["relevant"]) for row in rows]


def review_set(args, *, for_answers=False):
    if args.fixture:
        fixture = ROOT / "fixtures/answers" if for_answers else FIXTURES
        rows = lines(fixture / "questions.jsonl")
        return lines(fixture / "texts.jsonl"), rows, rows
    try:
        private = questions.private_folder(args.private) if args.private else None
        if private and any((private / name).is_symlink() for name in (questions.HELD, SPLIT_FILE)):
            raise questions.Invalid
        development, manifest, held, key, overlaps = verified_split(questions.DEFAULT_OUT, private)
        if overlaps or bool(private) != (args.part == "held-out"):
            raise questions.Invalid
    except Exception:
        raise ExperimentError("question verification failed") from None
    source(args.data, "amazon-polarity/test-00000-of-00001.parquet", False)
    texts = select(reviews(args.data))[:2000]
    if review_hash(texts) != manifest["corpus"]:
        raise ExperimentError("review corpus hash differs")
    if for_answers:
        return texts, development, development
    dev = question_rows(development)
    return texts, question_rows(held, key) if private else dev, dev


def manifests(folder):
    """The records a fetch leaves beside real model files, for a worker that has none."""
    for name in ("redact", "redact-uncased", "embed", "rerank"):
        path = folder / name
        path.mkdir(parents=True)
        write(path / "manifest.json", dict(repository="fixture/demo", revision="0" * 40, files={
            file: dict(sha256="0" * 64) for file in ("model.onnx", "tokenizer.json")}))


def prepare(args):
    texts, rows, development = review_set(args)
    raw = fixture_archive() if args.fixture else source(args.data, "scifact/data.tar.gz", False)
    if args.fixture:
        manifests(args.work / "models")
    groups = {"questions": (texts, rows), "claims": scifact(raw, args.part)}
    for group, (corpus, items) in groups.items():
        corpus.sort(key=lambda row: digest(SEED, row["id"]))
        ids = {row["id"] for row in corpus}
        if (not items or len(ids) != len(corpus) or len({r["id"] for r in items}) != len(items)
                or any(not set(item["relevant"]) <= ids for item in items)):
            raise ExperimentError("invalid retrieval ids")
        folder = args.work / group
        folder.mkdir(parents=True)
        jsonl(folder / "texts.jsonl", corpus)
        jsonl(folder / "input.jsonl", (dict(id=r["id"], text=r["text"]) for r in items))
        jsonl(folder / "reference.jsonl", (dict(id=r["id"], relevant=r["relevant"]) for r in items))
        notes = dict(group=group, part=args.part, experiment="retrieval", texts=len(ids), items=len(items),
                     corpus=items_hash(corpus), questions=items_hash(items))
        if group == "questions":
            notes["development"] = items_hash(development)
            if args.held_out:
                published(args, notes)
        write(folder / "notes.json", notes)
        print(group)


def number(value):
    return type(value) in (float, int) and math.isfinite(value)


def predictions(args, group):
    folder = args.work / group
    check_split(folder, args.part, "retrieval", group)
    notes = read(folder / "notes.json")
    reference = lines(folder / "reference.jsonl")
    corpus = lines(folder / "texts.jsonl")
    ids = {row["id"] for row in corpus}
    inputs = lines(folder / "input.jsonl")
    if (items_hash(corpus) != notes["corpus"] or [r["id"] for r in inputs] != [r["id"] for r in reference]
            or items_hash(dict(**r, relevant=ref["relevant"]) for r, ref in zip(inputs, reference)) != notes["questions"]):
        raise ExperimentError("prepared inputs changed")
    runs = []
    for i in (1, 2, 3):
        path = folder / f"search-{i}.jsonl"
        meta = read(path.with_suffix(".jsonl.json"))
        if (meta["stage"] != "search" or meta["items"] != len(reference) or meta["texts"] != len(ids)
                or meta["settings"]["limit"] != 10 or not meta["settings"]["first_window"]
                or not number(meta["seconds"]) or meta["seconds"] < 0
                or meta["slowest_ms"].keys() != set(SYSTEMS)):
            raise ExperimentError("invalid search record")
        runs.append(dict(date=path.with_suffix(".date").read_text().strip(),
                         sha256=questions.sha(path.read_bytes()), **meta))
    if any(run[field] != runs[0][field] for run in runs for field in ("sha256", "settings", "models")):
        raise ExperimentError("search repeats differ")
    answers = {name: [] for name in SYSTEMS}
    for row in lines(folder / "search-1.jsonl"):
        ranked, score = row["ranked"], row["score"]
        if (not isinstance(ranked, list) or not set(ranked) <= ids or len(set(ranked)) != len(ranked)
                or len(ranked) > 10 or (score is not None and (not ranked or not number(score)))):
            raise ExperimentError("invalid ranked list")
        answers[row["system"]].append(row)
    for system, rows in answers.items():
        if [r["id"] for r in rows] != [r["id"] for r in reference]:
            raise ExperimentError("search prediction ids differ")
        if system in ("fused", "fused-first"):
            if [r["score"] for r in rows] != [r["score"] for r in answers[system.replace("fused", "vector")]]:
                raise ExperimentError("fusion decision differs")
        elif any(r["ranked"] and r["score"] is None for r in rows):
            raise ExperimentError("missing deciding score")
    return reference, answers, dict(inputs=notes, repeats=runs, identical=True)


def ranked(row, threshold):
    if threshold is None or (row["score"] is not None and row["score"] >= threshold):
        return row["ranked"]
    return []


def threshold(rows, reference):
    from scorefiles import hit_at_k

    pairs = list(zip(rows, reference, strict=True))
    negatives = [r for r, ref in pairs if not ref["relevant"]]
    positives = [(r, ref["relevant"]) for r, ref in pairs if ref["relevant"]]
    scores = sorted({r["score"] for r in rows if r["score"] is not None})
    if not scores or not positives or not negatives:
        raise ExperimentError("insufficient development scores")
    for value in [*scores, math.nextafter(scores[-1], math.inf)]:
        returned = sum(bool(ranked(r, value)) for r in negatives)
        if math.isfinite(value) and 3 * returned <= len(negatives):
            hits = sum(int(hit_at_k(ranked(r, value), dict.fromkeys(ids, 1), 10)) for r, ids in positives)
            return dict(threshold=value, hits=hits, answerable=len(positives), hit_rate=hits / len(positives),
                        returned=returned, no_answer=len(negatives), returned_share=returned / len(negatives))
    raise ExperimentError("no finite threshold")


def bands(rows, reference, threshold):
    """The edges of medium and high confidence, none unless the bands hold, and how often each was right."""
    returned = sorted((row["score"], bool(set(row["ranked"]) & set(ref["relevant"])))
                      for row, ref in zip(rows, reference, strict=True)
                      if row["score"] is not None and row["score"] >= threshold)
    scores = [score for score, _ in returned]
    edges = [next((s for s in scores if 3 * bisect_left(scores, s) >= part * len(scores)), None) for part in (1, 2)]
    if None in edges or edges[0] == edges[1]:
        return dict(edges=[None, None], questions=[], right=[], holds=False)
    cuts = [0, *(bisect_left(scores, edge) for edge in edges), len(scores)]
    groups = [[right for _, right in returned[a:b]] for a, b in zip(cuts, cuts[1:])]
    shares = [Fraction(sum(group), len(group)) for group in groups]
    holds = shares[0] <= shares[1] <= shares[2] and shares[0] < shares[2]
    return dict(edges=edges if holds else [None, None], questions=[len(group) for group in groups],
                right=[sum(group) for group in groups], holds=holds)


def band_page(found):
    page = ["## Confidence bands", "", "Questions each system returned something for, in thirds by its deciding score. "
            "Right means that a returned comment is a relevant one. Bands hold when a higher one was right at least "
            "as often, and high more often than low.", "",
            "| System | Medium from | High from | Low right | Medium right | High right | Holds |",
            "| --- | --- | --- | --- | --- | --- | --- |"]
    for name, row in found.items():
        shares = [f"{right} of {count}" for right, count in zip(row["right"], row["questions"])] or ["none"] * 3
        page.append("| " + " | ".join([name, *("none" if edge is None else str(edge) for edge in row["edges"]), *shares,
                                       "yes" if row["holds"] else "no"]) + " |")
    return "\n".join([*page, ""])


def tune(args):
    if args.part != "development":
        raise ExperimentError("only development questions can tune")
    reference, answers, run = predictions(args, "questions")
    first = run["repeats"][0]
    publish_new(args.work / "questions/tuning.json", dict(
        part=args.part, corpus=run["inputs"]["corpus"], development=run["inputs"]["development"],
        predictions=first["sha256"], settings=first["settings"], models=first["models"],
        systems={name: threshold(rows, reference) for name, rows in answers.items() if name != "keyword"}))
    return 0


def published(args, notes):
    if not args.bounds or not args.comparison_record or not args.bounds.is_file() or not args.comparison_record.is_file():
        raise ExperimentError("missing published development tuning")
    record = read(args.comparison_record)
    raw = args.bounds.read_bytes()
    if record["part"] != "development" or record["tuning_sha256"] != questions.sha(raw):
        raise ExperimentError("published tuning differs")
    tuning = json.loads(raw)
    first = record["runs"]["questions"]["repeats"][0]
    if (tuning["part"] != "development" or tuning["corpus"] != notes["corpus"]
            or tuning["development"] != notes["development"] or tuning["predictions"] != first["sha256"]
            or tuning["models"] != first["models"] or tuning["settings"] != first["settings"]
            or tuning["systems"].keys() != set(SYSTEMS) - {"keyword"}
            or any(not number(row["threshold"]) for row in tuning["systems"].values())
            # Fused search decides by the vector score, so its threshold is the same one.
            or any(tuning["systems"][a]["threshold"] != tuning["systems"][b]["threshold"]
                   for a, b in (("fused", "vector"), ("fused-first", "vector-first")))):
        raise ExperimentError("invalid development tuning")
    return raw


def measure(row, name):
    return next(m for m in row["measures"] if m["name"] == name)


def default_rule(questions_result, claims_result, system):
    def low(result):
        pair = next(p for p in result["comparisons"] if p["system"] == system and p["baseline"] == "vector")
        return measure(pair, "hit_rate@10")["interval"]["low"]

    systems = {s["name"]: s for s in questions_result["systems"]}
    q, c = low(questions_result), low(claims_result)
    returned, vector = (measure(systems[name], SHARE)["value"] for name in (system, "vector"))
    return dict(questions_low=q, claims_low=c, returned=returned, vector_returned=vector,
                hit_rate=measure(systems[system], "hit_rate@10")["value"],
                qualifies=q > 0 and c > 0 and returned <= vector)


def default_mode(rules):
    # max keeps the first of equals, so a tie goes to the mode without the rerank step.
    return max((name for name in ("fused", "fused-rerank") if rules[name]["qualifies"]),
               key=lambda name: rules[name]["hit_rate"], default="vector")


def summary(results, held, record):
    page = ["# Ask retrieval", "", "Measured on " + ("held-out" if held else "development") + " data.",
            "Fused uses the deciding score of vector, so both refuse the same questions.", "",
            "## Questions with refusal", "", "| System | Hit rate at 10 >= 0.72 | Returned share <= 1/3 | Bar met |",
            "| --- | --- | --- | --- |"]
    record["bar"] = dict(hit_rate=0.72, returned_share=1 / 3, met={})
    for system in results["questions"]["systems"]:
        name = system["name"]
        hit, share = (measure(system, key)["value"] for key in ("hit_rate@10", SHARE))
        met = hit >= 0.72 and share <= 1 / 3
        record["bar"]["met"][name] = met
        page.append(f"| {name} | {hit:.6f} | {share:.6f} | {'yes' if met else 'no'} |")
    page.extend(["", "## Slowest search", "", "Milliseconds for one question, the largest of the three runs.", "",
                 "| System | " + " | ".join(record["runs"]) + " |", "| --- |" + " --- |" * len(record["runs"])])
    for name in SYSTEMS:
        times = (max(r["slowest_ms"][name] for r in run["repeats"]) for run in record["runs"].values())
        page.append(f"| {name} | " + " | ".join(map(str, times)) + " |")
    if held and "claims" in results:
        page.extend(["", "Held-out questions cannot be rerun item by item from the published files.", "",
                     "## Default rule", "", "Hit rate at 10 uses the lower end of the paired 95% interval against vector.",
                     "", "| System | Questions > 0 | Claims > 0 | Returned share <= vector | Hit rate at 10 | Qualifies |",
                     "| --- | --- | --- | --- | --- | --- |"])
        record["defaults"] = {}
        for name in ("fused", "fused-rerank"):
            rule = default_rule(results["questions"], results["claims"], name)
            record["defaults"][name] = rule
            q, c, r, v = (rule[k] for k in ("questions_low", "claims_low", "returned", "vector_returned"))
            page.append(f"| {name} | {q} ({q > 0}) | {c} ({c > 0}) | {r} <= {v} ({r <= v}) "
                        f"| {rule['hit_rate']} | {'yes' if rule['qualifies'] else 'no'} |")
        record["default"] = default_mode(record["defaults"])
        page.extend(["", f"Default mode: {record['default']}. Of two that qualify, the higher hit rate wins "
                     "and a tie goes to fused.", "", "The rule was changed after the development results were seen "
                     "and before any held-out run; the design notes say how."])
    return "\n".join(page) + "\n"


def score(args, result):
    from scorefiles import build_page, run_design, to_json

    record = dict(commit=args.commit, modified=args.modified, part=args.part, seed=SEED, runs={},
                  images=dict(app=args.app, bridge=args.bridge, tool=args.tool), bootstrap=read(DESIGN)["bootstrap"])
    results = {}
    pages = []
    for group in ("questions", "claims"):
        folder = args.work / group
        reference, answers, run = predictions(args, group)
        record["runs"][group] = run
        first = run["repeats"][0]
        if group == "questions":
            raw = published(args, run["inputs"]) if args.held_out else (args.work / "questions/tuning.json").read_bytes()
            tuning = json.loads(raw)
            if not args.held_out and (tuning["predictions"] != first["sha256"]
                                      or tuning["development"] != run["inputs"]["questions"]
                                      or tuning["corpus"] != run["inputs"]["corpus"]):
                raise ExperimentError("tuning inputs changed")
            record["tuning_sha256"] = questions.sha(raw)
            if not args.held_out:
                record["bands"] = {name: bands(answers[name], reference, row["threshold"])
                                   for name, row in tuning["systems"].items()}
                pages.append(band_page(record["bands"]))
            (result / "tuning.json").write_bytes(raw)
        if first["models"] != tuning["models"] or first["settings"] != tuning["settings"]:
            raise ExperimentError("search settings changed")
        for name in (("questions", "ranking") if group == "questions" else ("claims",)):
            design = read(DESIGN)
            if name != "questions":
                design["name"] = group.capitalize() + " ranking alone"
            if group == "claims":
                design["measures"].remove(SHARE)
            for system in design["systems"]:
                key = system["name"]
                cut = tuning["systems"][key]["threshold"] if name == "questions" and key != "keyword" else None
                jsonl(folder / system["predictions"], (dict(id=row["id"], ranked=ranked(row, cut))
                                                        for row in answers[key]))
            path = folder / f"{name}.json"
            write(path, design)
            data = results[name] = run_design(path)
            if any([r["id"] for r in s["items"]] != [r["id"] for r in reference] for s in data["systems"]):
                raise ExperimentError("missing scored ids")
            (result / f"{name}-results.json").write_text(to_json(data), encoding="utf-8")
            pages.append(build_page(data))
        print(f"{group} search identical=True")
    page = summary(results, args.held_out, record)
    (result / "page.md").write_text("\n".join([page, *pages]), encoding="utf-8")
    write(result / "record.json", record)
    return 0
