"""Feed the package with app vectors and write grouping predictions."""
import base64
import csv
import gzip
import hashlib
import json
import re
import subprocess
import sys
import time
from pathlib import Path

import numpy as np
from analyst.grouping_run import AssignOnly, make_engine
from scorefiles import grouping_scores
from stable_themes import EngineRequest, Items, KMeansEngine, Settings, State, run, theme_keywords

from files import ROOT, ExperimentError, checked, items_hash, jsonl, lines, read, report_error, write
from public_data import THEMES, digest
from theme_edits import edit, held, repeatability, stability

BOUNDS = tuple(i / 100 for i in range(15, 71, 5))
CAP = 154
BUDGET_BYTES = 240000
CANDIDATES = 4
BUDGET = BUDGET_BYTES - 512
VECTOR_BYTES = 2048
ENTRY_BYTES = 64
ENTRY = VECTOR_BYTES + ENTRY_BYTES
TEXT_CHARS = 8192


def configurations(extra):
    engines = ["own", "plain"] + (["standard"] if extra else [])
    return [f"{mode}-{engine}" for mode in ("layer", "app") for engine in engines]


def data(folder):
    rows = lines(folder / "items.jsonl")
    answers = checked(folder / "embed-1.jsonl", rows)
    vectors = np.stack([np.frombuffer(base64.b64decode(a["vector"], validate=True), dtype="<f4")
                        for a in answers])
    if vectors.shape != (len(rows), 384):
        raise ExperimentError("invalid vector width")
    items = Items([r["id"] for r in rows], vectors)
    texts = {r["id"]: r["text"] for r in rows}
    gold = {r["id"]: r["group"] for r in rows}
    return items, texts, gold


def parts(items, once=False):
    ids = sorted(items.ids, key=lambda i: digest(THEMES + ":order", i))
    if once:
        return [ids]
    if len(ids) < 5:
        raise ExperimentError("too few feed items")
    return [list(part) for part in np.array_split(ids, 5)]


def request(waiting, items, texts, state, assign):
    vectors = items.rows(waiting)
    order = np.arange(len(waiting)) if assign else np.argsort(-(vectors @ vectors[0]), kind="stable")
    themes = [t for t in state.themes if t.takes_items]
    nearest = None
    if themes:
        centres = np.asarray([t.centre for t in themes])
        centres /= np.linalg.norm(centres, axis=1)[:, None]
        nearest = np.argsort(-(vectors @ centres.T), axis=1, kind="stable")[:, :CANDIDATES]
    remaining, sent, selected = BUDGET, [], set()
    for pos in order:
        item = waiting[pos]
        added = set() if nearest is None else {themes[j].id for j in nearest[pos]} - selected
        cost = ENTRY * (1 + len(added))
        if not assign:
            encoded = json.dumps(texts[item][:TEXT_CHARS], ensure_ascii=False)
            for code in (0x2028, 0x2029):
                encoded = encoded.replace(chr(code), chr(92) + f"u{code:04x}")
            cost += len(encoded.encode())
        if cost > remaining:
            break
        remaining -= cost
        sent.append(item)
        selected.update(added)
    if not sent:
        raise ExperimentError("request exceeds budget")
    return sent, selected


def app_pass(state, new, pending, items, texts, engine, settings):
    # The analyst builds its engine again for every request.
    for assign in (True, False):
        waiting = list(new if assign else pending)
        while waiting:
            sent, selected = request(waiting, items, texts, state, assign)
            subset = State(tuple(t for t in state.themes if t.id in selected))
            result = run(subset, Items(sent, items.rows(sent)), AssignOnly() if assign else make_engine(engine),
                         settings, groups=8, partial=True)
            updated = {t.id: t for t in state.themes}
            updated.update({t.id: t for t in result.state.themes})
            state = State(tuple(updated.values()), {**state.assignments, **dict(result.assigned)}, state.rules)
            state.validate()
            taken = set(sent)
            waiting = [i for i in waiting if i not in taken]
        pending = [i for i in pending if i not in state.assignments]
    return state


def standard_step(engine, items, part, bound, held_ids):
    ordered = tuple(sorted(part))
    result = engine.group(EngineRequest(ordered, items.rows(ordered), None, bound, min_group_size=3))
    if not result.groups:
        return {}
    held_ids.extend(ordered)
    topics = engine.model.topics_
    if len(topics) != len(held_ids):
        raise ExperimentError("held model lost items")
    return {i: str(topic) if topic != -1 else None for i, topic in zip(held_ids, topics, strict=True)}


def count(labels):
    return len(set(labels.values()) - {None})


def feed(name, bound, items, texts, gold, sizes=None, once=False, edits=False):
    layered = name.startswith(("layer-", "app-"))
    state = State() if layered else None
    engine = KMeansEngine() if sizes is not None else make_engine(name.split("-")[-1])
    settings = Settings(bound=bound, min_group_size=3)
    history, seen, held_ids = [], [], []
    labels = {}
    for step, part in enumerate(parts(items, once)):
        seen.extend(part)
        waiting = [i for i in seen if labels.get(i) is None]
        if sizes is not None:
            # A zero count has no feasible non-empty partition.
            result = run(State(), Items(seen, items.rows(seen)), engine, Settings(bound, 1),
                         groups=max(1, sizes[step]))
            labels = dict(result.assigned)
        elif name == "standard":
            labels.update(standard_step(engine, items, part, bound, held_ids))
        elif name.startswith("app-"):
            state = app_pass(state, part, waiting, items, texts, name.split("-")[-1], settings)
            labels = dict(state.assignments)
        else:
            state = run(state, Items(waiting, items.rows(waiting)), engine, settings,
                        groups=8 * ((len(waiting) + 109) // 110)).state
            labels = dict(state.assignments)
        labels = {item: labels.get(item) for item in seen}
        history.append(labels.copy())
        if edits and step == 1:
            state, made, counts = edit(state, labels, gold, items)
    if edits:
        for kind, sides in made:
            counts[kind]["held"] += held(kind, sides, labels)
        return counts
    return history


def choose(trials):
    eligible = [row for row in trials if row["themes"] <= CAP]
    if eligible:
        return min(eligible, key=lambda row: (-row["v_measure"], row["bound"]))["bound"], False
    return min(trials, key=lambda row: (row["themes"], row["bound"]))["bound"], True


def tune(args):
    from experiments import check_split, prediction_runs, set_owner
    from files import publish_new

    folder = args.work / "tuning"
    check_split(folder, "development", "themes", "tuning")
    record = dict(runs={})
    args.group = "tuning"
    prediction_runs(args, folder, lines(folder / "items.jsonl"), record, "embed")
    if args.bounds is None:
        raise ExperimentError("tune requires an output file")
    items, texts, gold = data(folder)
    trials, chosen, fallback = {}, {}, []
    for name in configurations(args.extra):
        trials[name] = []
        for bound in BOUNDS:
            labels = feed(name, bound, items, texts, gold)[-1]
            scores = grouping_scores([gold[i] for i in items.ids], [labels[i] for i in items.ids])
            trials[name].append(dict(bound=bound, themes=count(labels), v_measure=scores.v_measure,
                                     purity=scores.purity, unassigned_share=scores.unassigned_share))
        chosen[name], missed = choose(trials[name])
        if missed:
            fallback.append(name)
    tuning = dict(trials=trials, chosen=chosen, fallback=fallback, runs=record["runs"],
                  source=dict(commit=args.commit, modified=args.modified, tool=args.tool),
                  counts=read(folder / "notes.json"),
                  input_sha256=hashlib.sha256((folder / "items.jsonl").read_bytes()).hexdigest(),
                  vectors_sha256=hashlib.sha256((folder / "embed-1.jsonl").read_bytes()).hexdigest())
    validate_tuning(tuning)
    publish_new(args.bounds, tuning)
    set_owner(args.bounds, args.bounds.parent.stat())
    return 0


def validate_tuning(tuning):
    def fields(obj, keys):
        if not isinstance(obj, dict) or set(obj) != set(keys.split()):
            raise ExperimentError("invalid tuning file")

    def numbers(values):
        if any(type(n) not in (int, float) or not 0 <= n < float("inf") for n in values):
            raise ExperimentError("invalid tuning figures")

    fields(tuning, "trials chosen fallback runs source counts input_sha256 vectors_sha256")
    source = tuning["source"]
    fields(source, "commit modified tool")
    if (not re.fullmatch(r"fixture|[0-9a-f]{40}", source["commit"]) or type(source["modified"]) is not bool
            or not re.fullmatch(r"sha256:[0-9a-f]{64}", source["tool"])):
        raise ExperimentError("invalid tuning source")
    fields(tuning["counts"], "items exclusions part experiment group")
    counts = tuning["counts"]
    fields(counts["exclusions"], "in_development duplicates too_long blank")
    numbers([counts["items"], *counts["exclusions"].values()])
    if (counts["part"], counts["experiment"], counts["group"]) != ("development", "themes", "tuning"):
        raise ExperimentError("invalid tuning split")
    fields(tuning["runs"], "embed")
    embed = tuning["runs"]["embed"]
    fields(embed, "identical repeats")
    if type(embed["identical"]) is not bool or len(embed["repeats"]) != 3:
        raise ExperimentError("invalid tuning repetitions")
    for run in embed["repeats"]:
        fields(run, "date sha256 seconds stage model items settings request_timeout_ms retries retry_base_ms retry_max_ms revision file_hash")
        fields(run["settings"], "window_chars batch_texts timeout")
        numbers([*run["settings"].values(), *(run[k] for k in ("seconds", "items", "request_timeout_ms",
                                                               "retries", "retry_base_ms", "retry_max_ms"))])
        if (run["stage"] != "embed" or run["items"] != counts["items"]
                or not re.fullmatch(r"[a-zA-Z0-9._+:-]+(?:/[a-zA-Z0-9._+:-]+)*", run["model"])
                or re.match(r"^[a-zA-Z]:/", run["model"])
                or set(run["model"].split("/")) & {".", ".."}
                or not re.fullmatch(r"demo|[a-zA-Z0-9._-]+/[a-zA-Z0-9._-]+@[0-9a-f]{40}", run["revision"])
                or set(run["revision"].partition("@")[0].split("/")) & {".", ".."}
                or not re.fullmatch(r"|embed/model.onnx:[0-9a-f]{64},embed/tokenizer.json:[0-9a-f]{64}", run["file_hash"])
                or not re.fullmatch(r"[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z", run["date"])):
            raise ExperimentError("invalid tuning provenance")
    hashes = [tuning["input_sha256"], tuning["vectors_sha256"], *(r["sha256"] for r in embed["repeats"])]
    if not all(re.fullmatch(r"[0-9a-f]{64}", value) for value in hashes):
        raise ExperimentError("invalid tuning hashes")
    if hashes[1] != hashes[2] or embed["identical"] != (len(set(hashes[2:])) == 1):
        raise ExperimentError("inconsistent tuning hashes")
    if set(tuning["trials"]) != set(tuning["chosen"]):
        raise ExperimentError("invalid tuning systems")
    for trials in tuning["trials"].values():
        for trial in trials:
            fields(trial, "bound themes v_measure purity unassigned_share")
            numbers(trial.values())
    if tuning["fallback"] != [name for name, trials in tuning["trials"].items() if choose(trials)[1]]:
        raise ExperimentError("invalid tuning fallback")


def load_bounds(args):
    if not args.bounds or args.bounds.is_symlink() or not args.bounds.is_file():
        raise ExperimentError("comparison requires tuning file")
    def unique_fields(pairs):
        fields = dict(pairs)
        if len(fields) != len(pairs):
            raise ExperimentError("duplicate tuning field")
        return fields

    tuning = json.loads(args.bounds.read_text(encoding="utf-8"), object_pairs_hook=unique_fields)
    validate_tuning(tuning)
    chosen = tuning["chosen"]
    if set(chosen) != set(configurations(args.extra)) or any(b not in BOUNDS for b in chosen.values()):
        raise ExperimentError("invalid tuning file")
    for name in chosen:
        trials = tuning["trials"][name]
        if [row["bound"] for row in trials] != list(BOUNDS) or choose(trials)[0] != chosen[name]:
            raise ExperimentError("invalid tuning file")
    if args.part == "held-out":
        if not args.comparison_record:
            raise ExperimentError("held-out requires published comparison")
        record = read(args.comparison_record)
        if (record["counts"]["group"] != "comparison"
                or record["tuning_sha256"] != hashlib.sha256(args.bounds.read_bytes()).hexdigest()):
            raise ExperimentError("published comparison tuning differs")
    else:
        from experiments import check_split
        folder = args.work / "tuning"
        check_split(folder, "development", "themes", "tuning")
        for field, name in (("input_sha256", "items.jsonl"), ("vectors_sha256", "embed-1.jsonl")):
            if tuning[field] != hashlib.sha256((folder / name).read_bytes()).hexdigest():
                raise ExperimentError("tuning input or vectors differ")
    return tuning


def same_model(tuning, record):
    models = {(run["model"], run["revision"], run["file_hash"])
              for runs in (tuning["runs"], record["runs"]) for run in runs["embed"]["repeats"]}
    if len(models) != 1:
        raise ExperimentError("tuning used another embedding model")


def baseline(name):
    if name == "standard":
        return "kmeans-standard-alone"
    return name.replace("layer-", "kmeans-").replace("app-", "kmeans-app-")


def warm_up(standard):
    rng = np.random.default_rng(42)
    vectors = np.eye(2)[np.arange(40) % 2] + rng.normal(0, 0.01, (40, 2))
    vectors /= np.linalg.norm(vectors, axis=1)[:, None]
    request = EngineRequest(tuple(f"item{i:02}" for i in range(40)), vectors, 2, 0.3, min_group_size=3)
    for name in ("own", "plain", "standard") if standard else ("own", "plain"):
        make_engine(name).group(request)
    KMeansEngine().group(request)


def all_feeds(dataset, chosen, once=False, edits=False):
    histories, times, sizes = {}, {}, {}
    systems = [*chosen, *(["standard"] if "layer-standard" in chosen else [])]
    if not once and not edits:
        warm_up("standard" in systems)
    for name in [*systems, *(baseline(name) for name in systems)]:
        if name.startswith("kmeans-") and edits:
            continue
        bound = chosen.get(name, chosen.get("layer-standard", BOUNDS[0]))
        started = time.monotonic()
        value = feed(name, bound, *dataset, sizes=sizes.get(name), once=once, edits=edits)
        times[name] = time.monotonic() - started
        histories[name] = value
        if name in systems and not edits:
            sizes[baseline(name)] = [count(labels) for labels in value]
    return histories, times


def repeat(folder, bounds, held_out=False):
    from experiments import check_split
    part, group = ("held-out", "held-out") if held_out else ("development", "comparison")
    check_split(folder, part, "themes", group)
    histories, _ = all_feeds(data(folder), read(bounds)["chosen"])
    write(folder / "repeat.json", {name: history[-1] for name, history in histories.items()})


def summary(result, histories, times, repeated, edits):
    detail = {}
    table = ["| System | Themes | Stability | Repeatability | Merges | Splits | Moves | Refused | Seconds |",
             "| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |"]
    for name, history in histories.items():
        stable = stability(history, name.startswith(("layer-", "app-")))
        same = repeatability(history[-1], repeated[name])
        detail[name] = dict(themes=count(history[-1]), stability=stable, repeatability=same, edits=edits[name],
                            seconds=times[name], counts=[count(labels) for labels in history])
        values = [f"{edit['held']}/{edit['made']}" for edit in edits[name].values()]
        refused = sum(edit["refused"] for edit in edits[name].values())
        rate = f"{stable:.3f}" if stable is not None else ""
        table.append(f"| {name} | {count(history[-1])} | {rate} | {same:.3f} | {' | '.join(values)} | {refused} | {times[name]:.3f} |")
    write(result / "feed.json", detail)
    (result / "feed.md").write_text("\n".join(table) + "\n", encoding="utf-8")


def run_repeat(args, folder):
    command = [sys.executable, __file__, str(folder), str(args.bounds)]
    if args.part == "held-out":
        command.append("--held-out")
    process = subprocess.run(command, capture_output=True)
    if process.returncode:
        for line in process.stderr.decode(errors="replace").splitlines():
            if re.fullmatch(r"[a-zA-Z_][a-zA-Z0-9_]* at [a-zA-Z0-9_.-]+:[0-9]+( [(]([a-zA-Z0-9_.-]+|<[a-zA-Z0-9_. ]+>):[0-9]+[)])?", line):
                print(line, file=sys.stderr)
        raise ExperimentError("repeat feed failed")


def score(args, folder, rows, result, record):
    from experiments import finish, prediction_runs

    tuning = load_bounds(args)
    chosen = tuning["chosen"]
    prediction_runs(args, folder, rows, record, "embed")
    same_model(tuning, record)
    dataset = data(folder)
    histories, times = all_feeds(dataset, chosen)
    run_repeat(args, folder)
    repeated = read(folder / "repeat.json")
    edits, _ = all_feeds(dataset, chosen, edits=True)
    for name, history in histories.items():
        if name.startswith("kmeans-"):
            edits[name] = feed(name, BOUNDS[0], *dataset, sizes=[count(labels) for labels in history], edits=True)
    summary(result, histories, times, repeated, edits)
    once, _ = all_feeds(dataset, chosen, once=True)
    record["bounds"] = chosen
    record["minimum_group_size"] = 3
    record["feed_parts"] = 5
    record["designs"] = {}
    if args.fixture:
        record["bootstrap"]["repeats"] = 10
    record["tuning_sha256"] = hashlib.sha256(args.bounds.read_bytes()).hexdigest()
    record["tuning_reused"] = args.reuse
    record["tuning_source"] = tuning["source"]
    record["input_sha256"] = hashlib.sha256((folder / "items.jsonl").read_bytes()).hexdigest()
    record["limit"] = args.limit
    (result / "tuning.json").write_bytes(args.bounds.read_bytes())
    table = ["| System | Bound | V-measure | Purity | Unassigned share | Themes | Selection |",
             "| --- | ---: | ---: | ---: | ---: | ---: | --- |"]
    for name, trials in tuning["trials"].items():
        for row in trials:
            selection = ""
            if row["bound"] == chosen[name]:
                selection = "Chosen (fallback)" if name in tuning["fallback"] else "Chosen"
            table.append(f"| {name} | {row['bound']:.2f} | {row['v_measure']:.3f} | {row['purity']:.3f} | "
                         f"{row['unassigned_share']:.3f} | {row['themes']} | {selection} |")
    (result / "tuning.md").write_text("\n".join(table) + "\n", encoding="utf-8")
    reference = [dict(id=r["id"], group=r["group"]) for r in rows]
    designs = (("feed", histories), ("once", once))
    columns, record["theme_ids"] = label_columns(designs)
    record["labels_sha256"] = publish_labels(result, rows, columns)
    for kind, predictions_by_name in designs:
        spec = read(ROOT / "themes" / f"{kind}.json")
        if args.fixture:
            spec["bootstrap"]["repeats"] = 10
        spec["systems"] = [s for s in spec["systems"] if s["name"] in predictions_by_name]
        spec["comparisons"] = [p for p in spec["comparisons"] if p["system"] in predictions_by_name and p["baseline"] in predictions_by_name]
        for name in predictions_by_name:
            labels = columns[f"{kind}-{name}"]
            jsonl(folder / f"{kind}-{name}.jsonl", (dict(id=r["id"], group=labels[r["id"]]) for r in rows))
        record["designs"][kind] = spec
        finish(folder, result, reference, spec, record, prefix=kind + "-")
        scores = result / f"{kind}-results.json"
        scored = read(scores)
        if args.fixture:
            for system in scored["systems"]:
                if [item["id"] for item in system["items"]] != [row["id"] for row in rows]:
                    raise ExperimentError("fixture lost grouping items")
            if any(len(history) != (5 if kind == "feed" else 1) for history in predictions_by_name.values()):
                raise ExperimentError("fixture feed length differs")
            if any(None in h[-1].values() for name, h in predictions_by_name.items() if name.startswith("kmeans-")):
                raise ExperimentError("fixture lost k-means items")
        # Page and gate validate every item, including the reference and group.
        compact = json.dumps(scored, ensure_ascii=False, separators=(",", ":")).encode()
        scores.with_suffix(".json.gz").write_bytes(gzip.compress(compact, mtime=0))
        scores.unlink()
    return 0


def label_columns(designs):
    columns = {f"{kind}-{name}": history[-1] for kind, systems in designs for name, history in systems.items()}
    theme_ids = {}
    for column, labels in columns.items():
        if column.split("-", 1)[1] != "standard":
            theme_ids[column] = sorted(set(labels.values()) - {None})
            codes = {label: str(n) for n, label in enumerate(theme_ids[column])}
            columns[column] = {i: codes.get(label) for i, label in labels.items()}
    return columns, theme_ids


def publish_labels(result, rows, columns):
    path = result / "labels.csv"
    with path.open("w", encoding="utf-8", newline="") as output:
        writer = csv.writer(output, lineterminator="\n")
        writer.writerow(["id", "category", *columns])
        for row in rows:
            item = row["id"]
            writer.writerow([item, row["group"], *(labels[item] for labels in columns.values())])
    return hashlib.sha256(path.read_bytes()).hexdigest()


def sample_page(labels, texts, gold, folder):
    from collections import Counter
    groups = sorted((g for g, n in Counter(labels.values()).items() if g is not None and n >= 20),
                    key=lambda g: digest(THEMES + ":sample", g))[:10]
    keywords = theme_keywords({i: g for i, g in labels.items() if g in groups}, texts, top=10, max_length=64)
    page = ["# Banking77", "",
            "Messages selected from Banking77 by Casanueva, Temčinas, Gerz, Henderson and Vulić, "
            "Efficient Intent Detection with Dual Sentence Encoders, NLP4ConvAI 2020.",
            "[Source](https://github.com/PolyAI-LDN/task-specific-datasets) "
            "[CC BY 4.0](https://creativecommons.org/licenses/by/4.0/)", ""]
    key = []
    for n, group in enumerate(groups, 1):
        terms = ", ".join(word.term for word in keywords.get(group, ()))
        page.extend([f"## {n}", "", terms, "", "About ____________________", "",
                     "| Item | Message | Yes | No |", "| --- | --- | --- | --- |"])
        members = sorted((i for i in labels if labels[i] == group),
                         key=lambda i: digest(THEMES + ":sample:item", i))[:20]
        for index, item in enumerate(members, 1):
            text = texts[item].replace("\n", " ").replace("\r", " ")
            text = "".join("\\" + c if c in "\\|\x60<>[]*_~" else c for c in text)
            page.append(f"| {index} | {text} | | |")
            key.append(dict(theme=n, number=index, id=item, group=group, category=gold[item]))
        page.append("")
    folder.mkdir(parents=True)
    (folder / "sample.md").write_text("\n".join(page), encoding="utf-8")
    jsonl(folder / "key.jsonl", key)


def sample(args):
    if args.part != "development" or args.group != "comparison":
        raise ExperimentError("sample requires comparison")
    if args.system not in {s["name"] for s in read(ROOT / "themes/feed.json")["systems"]}:
        raise ExperimentError("unknown sample configuration")
    from public_data import prepare

    record = read(args.results / "record.json")
    path = args.results / "labels.csv"
    rows, _ = prepare(args)["comparison"]
    if (record["counts"]["group"] != "comparison" or record["input_sha256"] != items_hash(rows)
            or record["labels_sha256"] != hashlib.sha256(path.read_bytes()).hexdigest()):
        raise ExperimentError("results differ from prepared comparison")
    column = "feed-" + args.system
    with path.open(encoding="utf-8", newline="") as source:
        reader = csv.DictReader(source)
        if column not in reader.fieldnames:
            raise ExperimentError("system missing from results")
        labels = list(reader)
    if [(a["id"], a["category"]) for a in labels] != [(r["id"], r["group"]) for r in rows]:
        raise ExperimentError("results differ from prepared comparison")
    groups = {a["id"]: a[column] or None for a in labels}
    if column in record["theme_ids"]:
        ids = record["theme_ids"][column]
        groups = {item: ids[int(code)] if code is not None else None for item, code in groups.items()}
    sample_page(groups, {r["id"]: r["text"] for r in rows},
                {r["id"]: r["group"] for r in rows}, args.results / "sample")
    return 0


if __name__ == "__main__":
    try:
        repeat(Path(sys.argv[1]), Path(sys.argv[2]), sys.argv[3:] == ["--held-out"])
    except Exception as error:
        report_error(error)
        sys.exit(2)
