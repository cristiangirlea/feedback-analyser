# The check image: the package, its pinned tools and its tests, and nothing else from the
# repository. LOCK picks the requirements file: core, or bertopic for the optional extra.
FROM python:3.12.16-slim-trixie@sha256:5b5fe805d367f8f5a359ded6ab2652b7f9a206453ee6ee789c0045ba6ec15016

ENV PIP_NO_CACHE_DIR=1 \
    PIP_DISABLE_PIP_VERSION_CHECK=1 \
    PIP_ROOT_USER_ACTION=ignore \
    PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    HF_HUB_OFFLINE=1 \
    TRANSFORMERS_OFFLINE=1

WORKDIR /work

ARG LOCK=core
COPY requirements/${LOCK}.txt /tmp/lock.txt
# Every artefact must match a listed hash and be a wheel: nothing is built from source.
RUN pip install --require-hashes --only-binary :all: -r /tmp/lock.txt

COPY pyproject.toml README.md LICENSE ./
COPY src/ src/
# Installed, not on a path: the tests then prove the built package, typing marker included.
RUN pip install --no-deps --no-index --no-build-isolation . \
    && pip check \
    && rm -rf build src/*.egg-info

COPY tests/ tests/
