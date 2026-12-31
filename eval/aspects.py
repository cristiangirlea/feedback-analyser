"""Join aspect offsets to the app's segments and labels."""
from statistics import median

from files import ExperimentError, checked, jsonl, lines, read, write
from public_data import POLARITIES


def segments(rows, cuts):
    items = []
    for row, answer in zip(rows, cuts, strict=True):
        text, start = row["text"], 0
        for number, span in enumerate(answer["segments"], 1):
            end = span["end"]
            if span["start"] != start or not start < end <= len(text):
                raise ExperimentError("invalid segment offsets")
            item = f"{row['id']}:{number}"
            if not text[start:end].strip().replace("\u180e", "").strip():
                raise ExperimentError(f"blank segment {item}")
            items.append(dict(id=item, text=text[start:end]))
            start = end
        if start != len(text):
            raise ExperimentError("incomplete segments")
    return items


def map_aspects(rows, cuts, labels):
    predictions, reference = [], []
    crossing = eligible = separated = 0
    for row, answer in zip(rows, cuts, strict=True):
        places = {label: set() for label in POLARITIES}
        for number, aspect in enumerate(row["aspects"], 1):
            item = f"{row['id']}#{number}"
            index, span = next((i, span) for i, span in enumerate(answer["segments"], 1)
                               if span["start"] <= aspect["start"] < span["end"])
            crossing += aspect["end"] > span["end"]
            gold = aspect["label"]
            places[gold].add(index)
            reference.append(dict(id=item, label=gold))
            predictions.append(dict(id=item, label=labels[f"{row['id']}:{index}"]))
        if places["positive"] and places["negative"]:
            eligible += 1
            separated += len(places["positive"] | places["negative"]) > 1
    return reference, predictions, dict(crossing=crossing, eligible=eligible, separated=separated,
                                        share=separated / eligible if eligible else None)


def prepare_segments(folder, name, number):
    rows = lines(folder / "items.jsonl")
    cuts = checked(folder / f"{name}-segment-{number}.jsonl", rows)
    jsonl(folder / f"{name}-{number}-input.jsonl", segments(rows, cuts))


def score(args, folder, rows, result, record, design):
    from experiments import prediction_runs

    separation, cost = {}, {}
    for name in ("clauses", "sentences"):
        cuts = prediction_runs(args, folder, rows, record, name + "-segment")
        inputs = [lines(folder / f"{name}-{i}-input.jsonl") for i in range(1, 4)]
        for i, batch in enumerate(inputs, 1):
            cuts_i = checked(folder / f"{name}-segment-{i}.jsonl", rows)
            if batch != segments(rows, cuts_i):
                raise ExperimentError("segment inputs differ")
        labels = prediction_runs(args, folder, inputs[0], record, name, inputs)
        reference, mapped, separation[name] = map_aspects(rows, cuts, {a["id"]: a["label"] for a in labels})
        jsonl(folder / f"{name}.jsonl", mapped)
        times = [(a["seconds"] + b["seconds"]) * 1000 / len(rows) for a, b in zip(
            record["runs"][name + "-segment"]["repeats"], record["runs"][name]["repeats"], strict=True)]
        cost[name] = dict(first=times[0], median=median(times))
    if args.language:
        supplied = lines(args.language)
        if any(set(row) != {"id", "label"} or not isinstance(row["label"], str) for row in supplied):
            raise ExperimentError("invalid language label")
        if sorted(row["id"] for row in supplied) != sorted(row["id"] for row in reference):
            raise ExperimentError("language ids differ from inputs")
        for row in supplied:
            if row["label"] not in POLARITIES:
                row["label"] = "none"
        jsonl(folder / "language.jsonl", supplied)
        design["systems"].append(dict(name="language-model", predictions="language.jsonl"))
        design["comparisons"].append(dict(system="clauses", baseline="language-model"))
        from language import checked_record
        record["language"] = checked_record(args.language_record, args.language, folder / "items.jsonl", len(rows))
        cost["language-model"] = dict(first=record["language"]["seconds"] * 1000 / len(rows), median=None)
        record["counts"]["outside_label_set"] = sum(row["label"] not in POLARITIES for row in supplied)
    else:
        record["counts"]["language-model"] = "absent"
    write(result / "separation.json", separation)
    hardware = dict(processors=args.processors, memory_bytes=args.memory)
    write(result / "cost.json", dict(bridge=hardware, seconds_per_1000=cost))
    table = ["| System | First | Median |", "| --- | ---: | ---: |"]
    for name, times in cost.items():
        values = [f"{value:.3f}" if value is not None else "" for value in times.values()]
        table.append(f"| {name} | {' | '.join(values)} |")
    table.extend(["", "| Processors | Memory (bytes) |", "| ---: | ---: |",
                  f"| {args.processors} | {args.memory} |"])
    (result / "cost.md").write_text("\n".join(table) + "\n", encoding="utf-8")
    if args.fixture and (separation["clauses"]["separated"] != len(rows)
                         or separation["sentences"]["separated"] != 0
                         or [r["label"] for r in lines(folder / "clauses.jsonl")] != [r["label"] for r in reference]):
        raise ExperimentError("fixture aspect mapping differs")
    return reference
