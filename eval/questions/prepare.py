import json
import re
from pathlib import Path
from urllib.parse import urlsplit

from experiments import reviews
from . import RECIPES, SEED, Invalid, canonical, jsonl, publish, sha


def select(rows):
    seen = set()
    eligible = []
    for review, text, _ in rows:
        if 200 <= len(text) <= 1000 and text.strip() and text not in seen:
            seen.add(text)
            eligible.append((sha(f"{SEED}:{review}".encode()), review, text))
    if len(eligible) < 2200:
        raise Invalid(f"eligible reviews {len(eligible)}, need 2200")
    return [dict(id=review, text=text) for _, review, text in sorted(eligible)[:2200]]


def corpus(args):
    chosen = select(reviews(args.data))
    groups = {"corpus": chosen[:2000], "left-out": chosen[2000:]}
    files = {args.private / f"{name}.jsonl": jsonl(rows) for name, rows in groups.items()}
    publish(files)
    for name, rows in groups.items():
        print(name, len(rows), sha(files[args.private / f"{name}.jsonl"]))


def model(values, endpoint):
    name, digest, family = values
    url = urlsplit(endpoint)
    if (not name.strip() or not re.fullmatch(r"[a-fA-F0-9]{64}", digest)
            or not re.fullmatch(r"[a-zA-Z0-9_-]+", family)
            or url.scheme not in ("http", "https") or not url.hostname
            or url.username is not None or any(c in endpoint for c in "?#")
            or any(c.isspace() for c in endpoint)):
        raise Invalid("invalid model or endpoint")
    return dict(id=name, file_sha256=digest.lower(), family=family)


def recipes(args):
    generator = model(args.generator, args.endpoint)
    judge = model(args.judge, args.judge_endpoint)
    if any(generator[field].casefold() == judge[field].casefold() for field in generator):
        raise Invalid("generator and judge must differ")
    template = json.loads(Path(__file__).with_name("recipe.json").read_bytes())
    template["judge"].update(endpoint=args.judge_endpoint, model=judge)
    files = {}
    for kind, (source, count) in RECIPES.items():
        recipe = dict(template, name=kind, endpoint=args.endpoint, model=generator,
                      corpus=source + ".jsonl", count=count, seed=403)
        if kind == "invented":
            recipe["unanswerable"] = dict(share=1, documents=4)
        files[args.private / f"{kind}.json"] = canonical(recipe)
    publish(files)
