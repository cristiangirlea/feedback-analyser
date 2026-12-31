import hashlib
import json
import sys
import traceback
from pathlib import Path

ROOT = Path(__file__).resolve().parent


class ExperimentError(ValueError):
    pass


def report_error(error):
    frames = traceback.extract_tb(error.__traceback__)
    ours = [frame for frame in frames
            if not frame.filename.startswith("<") and Path(frame.filename).resolve().parent == ROOT]
    places = [f"{Path(frame.filename).name}:{frame.lineno}" for frame in ((ours or frames)[-1], frames[-1])]
    inner = f" ({places[1]})" if places[1] != places[0] else ""
    print(f"{type(error).__name__} at {places[0]}{inner}", file=sys.stderr)


def read(path):
    return json.loads(path.read_text(encoding="utf-8"))


def lines(path):
    with path.open(encoding="utf-8") as source:
        return [json.loads(line) for line in source]


def write(path, data):
    path.write_text(json.dumps(data, indent=2, ensure_ascii=False) + "\n", encoding="utf-8")


def jsonl(path, rows):
    with path.open("w", encoding="utf-8", newline=chr(10)) as output:
        for row in rows:
            print(json.dumps(row, ensure_ascii=False), file=output)


def items_hash(rows):
    digest = hashlib.sha256()
    for row in rows:
        digest.update((json.dumps(row, ensure_ascii=False) + "\n").encode())
    return digest.hexdigest()


def checked(path, rows):
    answers = lines(path)
    ids = [row["id"] for row in rows]
    if len(set(ids)) != len(ids) or [a["id"] for a in answers] != ids:
        raise ExperimentError("prediction ids differ from inputs")
    return answers


def publish_new(path, data):
    if path.parent.is_symlink() or path.is_symlink() or path.exists():
        raise ExperimentError("output already exists")
    with path.open("x", encoding="utf-8") as output:
        output.write(json.dumps(data, indent=2, ensure_ascii=False) + "\n")
