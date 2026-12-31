# Targets: check (lint, types and tests, run with no network) and runtime (the default).
# The themes package comes from the build context `themes`: --build-context themes=packages/themes.
FROM python:3.12-slim-bookworm@sha256:44cf1793efa7c7a476bb0f2cff81443f4a072c90c1cb127e2924933daa3e8c64 AS base
ENV LANGSMITH_TRACING=false LANGCHAIN_TRACING=false LANGCHAIN_TRACING_V2=false LANGGRAPH_STRICT_MSGPACK=true
ENV PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1 PIP_DISABLE_PIP_VERSION_CHECK=1 PIP_ROOT_USER_ACTION=ignore

FROM base AS themes-wheel
WORKDIR /themes
COPY requirements-build.txt /tmp/
RUN python -m pip install --no-cache-dir --require-hashes --only-binary=:all: -r /tmp/requirements-build.txt
COPY --from=themes pyproject.toml README.md LICENSE ./
COPY --from=themes src ./src
# A wheel of the package alone; its dependencies are the service's locked ones.
RUN python -m pip wheel --no-cache-dir --no-deps --no-index --no-build-isolation --wheel-dir /wheels .

FROM base AS deps
COPY requirements.txt /tmp/
RUN python -m pip install --no-cache-dir --require-hashes --only-binary=:all: -r /tmp/requirements.txt
RUN --mount=type=bind,from=themes-wheel,source=/wheels,target=/wheels \
    python -m pip install --no-cache-dir --no-deps --no-index /wheels/*.whl \
    && python -m pip check

FROM deps AS check
WORKDIR /work
COPY requirements-dev.txt ./
RUN python -m pip install --no-cache-dir --require-hashes --only-binary=:all: -r requirements-dev.txt
COPY pyproject.toml README.md LICENSE ./
COPY src ./src
COPY tests ./tests
ENV PYTHONPATH=/work/src

FROM base AS build
WORKDIR /build
COPY src ./src
# Compiled here because the runtime file system is read-only; hashes keep it valid whatever the mtimes.
RUN python -m compileall -q --invalidation-mode unchecked-hash src

FROM deps AS runtime
RUN groupadd --gid 10001 analyst \
    && useradd --uid 10001 --gid 10001 --no-create-home --shell /usr/sbin/nologin analyst
COPY --from=build /build/src /app
ENV PYTHONPATH=/app ANALYST_HOST=0.0.0.0 ANALYST_PORT=8080
USER 10001:10001
WORKDIR /app
EXPOSE 8080
HEALTHCHECK --interval=10s --timeout=3s --start-period=5s --retries=3 \
  CMD ["python", "-m", "analyst.healthcheck"]
STOPSIGNAL SIGTERM
ENTRYPOINT ["python", "-m", "analyst"]
