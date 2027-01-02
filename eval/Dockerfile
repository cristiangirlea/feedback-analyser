FROM python:3.12.16-slim@sha256:5b5fe805d367f8f5a359ded6ab2652b7f9a206453ee6ee789c0045ba6ec15016
ENV PYTHONDONTWRITEBYTECODE=1 PIP_DISABLE_PIP_VERSION_CHECK=1 PIP_NO_CACHE_DIR=1 \
    OPENBLAS_NUM_THREADS=1 OMP_NUM_THREADS=1
WORKDIR /tool
COPY --from=evaluation requirements-check.txt scorefiles.txt
COPY requirements.txt .
RUN pip install --require-hashes --only-binary :all: --no-deps -r scorefiles.txt -r requirements.txt
COPY --from=evaluation . /package
RUN pip install --no-index --no-deps --no-build-isolation /package && pip check
ARG LOCK=core
COPY --from=themes requirements/${LOCK}.txt /tmp/themes.txt
RUN pip install --require-hashes --only-binary :all: --no-deps -r /tmp/themes.txt
COPY --from=themes . /themes
RUN pip install --no-index --no-deps --no-build-isolation /themes && pip check
ENV HF_HUB_OFFLINE=1 TRANSFORMERS_OFFLINE=1 NUMBA_NUM_THREADS=1
COPY --from=analyst src/analyst/__init__.py src/analyst/grouping.py src/analyst/grouping_run.py analyst/
COPY *.py ./
COPY pins/datasets.json pins/
COPY aspects aspects
COPY themes themes
COPY fixtures fixtures
COPY questions questions
COPY masking masking
COPY sentiment sentiment
COPY gold gold
COPY thresholds thresholds
COPY retrieval/questions.json retrieval/
COPY answers/design.json answers/
