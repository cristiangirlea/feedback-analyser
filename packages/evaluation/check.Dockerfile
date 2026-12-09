# The check image: the package alone, with the pinned tools. The build context is this folder.
# LOCK picks the requirements file: requirements-check.txt, or requirements-baseline.txt for the
# image with the baseline extra.
FROM python:3.12.16-slim@sha256:5b5fe805d367f8f5a359ded6ab2652b7f9a206453ee6ee789c0045ba6ec15016

ENV PIP_NO_CACHE_DIR=1 \
    PIP_DISABLE_PIP_VERSION_CHECK=1 \
    PIP_ROOT_USER_ACTION=ignore \
    PYTHONDONTWRITEBYTECODE=1 \
    RUFF_NO_CACHE=true \
    MYPY_CACHE_DIR=/dev/null \
    PYTEST_ADDOPTS="-p no:cacheprovider"

WORKDIR /work

# Wheels only, each checked against its hash; nothing is built from source.
ARG LOCK=requirements-check.txt
COPY ${LOCK} /tmp/requirements.txt
RUN pip install --require-hashes --only-binary :all: --no-deps -r /tmp/requirements.txt \
    && pip check

# The package itself is built from the copied folder with the tools above and no index.
COPY . .
RUN pip install --no-index --no-deps --no-build-isolation . && pip check
