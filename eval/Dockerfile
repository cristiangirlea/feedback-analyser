FROM python:3.12.16-slim@sha256:5b5fe805d367f8f5a359ded6ab2652b7f9a206453ee6ee789c0045ba6ec15016
ENV PYTHONDONTWRITEBYTECODE=1 PIP_DISABLE_PIP_VERSION_CHECK=1 PIP_NO_CACHE_DIR=1 \
    OPENBLAS_NUM_THREADS=1 OMP_NUM_THREADS=1
WORKDIR /tool
COPY --from=evaluation requirements-check.txt scorefiles.txt
COPY requirements.txt .
RUN pip install --require-hashes --only-binary :all: --no-deps -r scorefiles.txt -r requirements.txt
COPY --from=evaluation . /package
RUN pip install --no-index --no-deps --no-build-isolation /package && pip check
COPY experiments.py test_experiments.py test_questions.py ./
COPY questions questions
COPY masking masking
COPY sentiment sentiment
COPY gold gold
COPY thresholds thresholds
