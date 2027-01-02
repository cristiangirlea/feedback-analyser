"""Write the release bundle: the stack of compose.yaml with every image by digest, and the files it mounts.

    python deploy/release_bundle.py --version 1.2.3 --out DIR app=sha256:... web=sha256:... (one per image)

Prints the path of the archive. The same inputs give the same bytes.
"""
import argparse
import gzip
import io
import os
import re
import sys
import tarfile

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
REGISTRY = "ghcr.io/cristiangirlea/feedback-analyser"
IMAGES = ("analyst", "app", "backup", "proxy", "web")
# What an operator needs besides the files the stack mounts.
EXTRAS = (".env.example", "LICENSE", "deploy/README.md", "deploy/generate-secrets.sh")
# A fixed time, so the archive depends on its content alone.
MODIFIED = 1_000_000_000

DIGEST = re.compile(r"sha256:[0-9a-f]{64}")
VERSION = re.compile(r"\d+\.\d+\.\d+(-[0-9A-Za-z][0-9A-Za-z.-]*)?")
NAME = re.compile(r"[a-z0-9.-]+(:\d+)?(/[a-z0-9]+([._-]+[a-z0-9]+)*)+")
BUILD = re.compile(r"\s+build: \{.*\}")
LOCAL_IMAGE = re.compile(r"(\s+image: )\$\{IMAGE_PREFIX:-feedback-analyser\}/([a-z]+):local")
INTRO = "# compose.dev.yaml is an override for development; deploy/README.md covers running it for real."


class BundleError(Exception):
    pass


def parsed_digests(pairs):
    digests = {}
    for pair in pairs:
        name, _, digest = pair.partition("=")
        if name not in IMAGES or name in digests:
            raise BundleError(f"unknown or repeated image: {name}")
        if not DIGEST.fullmatch(digest):
            raise BundleError(f"{name} needs a sha256 digest")
        digests[name] = digest
    missing = sorted(set(IMAGES) - digests.keys())
    if missing:
        raise BundleError(f"missing image: {', '.join(missing)}")
    return digests


def released(source, registry, version, digests):
    """The Compose file with each build replaced by its published image; any other shape is an error."""
    lines = []
    used = set()
    building = False
    for line in source.splitlines():
        if BUILD.fullmatch(line):
            if building:
                raise BundleError("a build without an image")
            building = True
            # This comment explains the build that goes.
            if lines and lines[-1].lstrip().startswith("#") and "build context" in lines[-1]:
                lines.pop()
            continue
        match = LOCAL_IMAGE.fullmatch(line)
        if bool(match) != building:
            raise BundleError(f"a build and its image must be on consecutive lines: {line.strip()}")
        if match:
            indent, name = match.groups()
            if name not in digests:
                raise BundleError(f"no digest for the image {name}")
            line = f"{indent}{registry}/{name}@{digests[name]} # {version}"
            used.add(name)
            building = False
        elif line == INTRO:
            line = f"# Release {version}: every image is pinned by digest. deploy/README.md covers running it."
        lines.append(line)
    text = "\n".join(lines) + "\n"
    if used != set(digests):
        raise BundleError(f"the stack does not use: {', '.join(sorted(set(digests) - used))}")
    if f"# Release {version}:" not in text:
        raise BundleError("the introduction of compose.yaml has changed")
    return text


def check_images(text):
    """Refuse a build or an image that is not named by digest."""
    for line in text.splitlines():
        code = re.sub(r"(^|\s)#.*", "", line)
        # The checks read plain keys, so a quoted one could hide an image or a mount from them.
        if re.search(r"""(["'])(build|image|volumes|x-[\w-]*image)\1\s*:""", code):
            raise BundleError(f"a quoted key: {line.strip()}")
        if re.search(r"(^|[\s{,])build\s*:", code):
            raise BundleError(f"a build is left: {line.strip()}")
        for value in re.findall(r"(?:^\s*|[\s{,])(?:image|x-[\w-]*image)\s*:\s*(.*)", code):
            if not re.fullmatch(r"\*[\w-]+", value) and not re.fullmatch(r"(&[\w-]+ )?[\w./:-]+@sha256:[0-9a-f]{64}", value):
                raise BundleError(f"an image without a digest: {line.strip()}")


def mounted(text):
    """The repository files the stack mounts, from its `volumes:` lists."""
    files = set()
    inside = None
    for line in text.splitlines():
        if not line.strip() or line.lstrip().startswith("#"):
            continue
        indent = len(line) - len(line.lstrip())
        # A list may start at the indent of its key.
        if inside is not None and (indent < inside or indent == inside and not line.lstrip().startswith("-")):
            inside = None
        if inside is None:
            # The top-level list declares volumes; only a service mounts one.
            if indent and re.fullmatch(r"\s+volumes\s*:.*", line):
                if line.strip() != "volumes:":
                    raise BundleError(f"cannot read a mount: {line.strip()}")
                inside = indent
            continue
        entry = line.strip()
        if entry == "-":
            raise BundleError("cannot read a mount that starts on the next line")
        # A long entry may only name a volume or a tmpfs, in plain words.
        if re.search(r"""\btype["']?\s*:(?!\s*(volume|tmpfs)$)""", entry):
            raise BundleError(f"cannot read a mount: {entry}")
        if not entry.startswith("- ") or re.match(r"- \w+: ", entry):
            continue
        source = entry[2:].strip("\"'").split(":")[0]
        if re.fullmatch(r"\w+", source):
            continue
        if not re.fullmatch(r"\./[\w.-]+(/[\w.-]+)*", source) or ".." in source.split("/"):
            raise BundleError(f"a mount from outside the bundle: {entry}")
        files.add(source[2:])
    return files


def read(root, path):
    source = os.path.join(root, *path.split("/"))
    # A link, at the end of the path or on the way, could lead out of the checkout.
    if os.path.realpath(source) != os.path.join(os.path.realpath(root), *path.split("/")) or not os.path.isfile(source):
        raise BundleError(f"not a file: {path}")
    with open(source, "rb") as file:
        return file.read()


def contents(root, registry, version, digests):
    """Every file of the bundle by its path."""
    if not VERSION.fullmatch(version):
        raise BundleError(f"not a version: {version}")
    if not NAME.fullmatch(registry):
        raise BundleError(f"not a registry name: {registry}")
    text = released(read(root, "compose.yaml").decode(), registry, version, digests)
    check_images(text)
    files = {"compose.yaml": text.encode()}
    for path in sorted({*EXTRAS, *mounted(text)}):
        if path not in EXTRAS and os.path.basename(path).startswith(".env"):
            raise BundleError(f"a settings file: {path}")
        files[path] = read(root, path)
    return files


def archived(folder, files):
    buffer = io.BytesIO()
    with gzip.GzipFile(filename="", mode="wb", fileobj=buffer, mtime=0) as packed:
        with tarfile.open(fileobj=packed, mode="w", format=tarfile.USTAR_FORMAT) as archive:
            for path in sorted(files):
                entry = tarfile.TarInfo(f"{folder}/{path}")
                entry.size = len(files[path])
                entry.mtime = MODIFIED
                entry.mode = 0o755 if path.endswith(".sh") else 0o644
                archive.addfile(entry, io.BytesIO(files[path]))
    return buffer.getvalue()


def main(argv):
    parser = argparse.ArgumentParser(description="Write the release bundle.")
    parser.add_argument("--version", required=True)
    parser.add_argument("--registry", default=REGISTRY)
    parser.add_argument("--out", required=True)
    parser.add_argument("images", nargs="+", metavar="name=digest")
    args = parser.parse_args(argv)
    try:
        files = contents(ROOT, args.registry, args.version, parsed_digests(args.images))
    except BundleError as error:
        print(f"release bundle: {error}", file=sys.stderr)
        return 1
    folder = f"feedback-analyser-{args.version}"
    path = os.path.join(args.out, folder + ".tar.gz")
    with open(path, "xb") as file:
        file.write(archived(folder, files))
    print(path)
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
