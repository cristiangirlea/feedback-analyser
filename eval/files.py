import hashlib
import json
import sys
import traceback
from pathlib import Path

ROOT = Path(__file__).resolve().parent


class ExperimentError(ValueError):
    pass


def report_error(error):
    frame = traceback.extract_tb(error.__traceback__)[-1]
    print(f"{type(error).__name__} at {Path(frame.filename).name}:{frame.lineno}", file=sys.stderr)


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
    import tempfile

    if path.parent.is_symlink() or path.is_symlink() or path.exists():
        raise ExperimentError("output already exists")
    with tempfile.TemporaryDirectory(dir=path.parent) as temp:
        source = Path(temp) / "record"
        write(source, data)
        path.hardlink_to(source)
