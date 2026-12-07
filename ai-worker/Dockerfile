# syntax=docker/dockerfile:1.7
# ---------------------------------------------------------------------------
# ai-worker: multi-stage build -> Google Distroless (no shell, no package
# manager, runs as the built-in non-root user 65532).
# Build context is the REPO ROOT so the image can carry db/init.sql for
# startup migrations:  docker build -f ai-worker/Dockerfile .
# ---------------------------------------------------------------------------

# ---- Stage 1: build wheels/deps with a full toolchain ----------------------
# Python 3.11 on Debian 12 to match the distroless runtime's interpreter ABI.
FROM python:3.11-slim-bookworm AS builder
ENV PIP_NO_CACHE_DIR=1 PIP_DISABLE_PIP_VERSION_CHECK=1
WORKDIR /build
COPY ai-worker/requirements.txt .
RUN pip install --target=/deps -r requirements.txt \
 && mkdir -p /skel/var/www/html/storage/uploads

# ---- Stage 2: test gate (build fails if unit tests fail) --------------------
FROM builder AS test
RUN pip install --target=/deps pytest==9.2.0
COPY ai-worker/ /app/
COPY db/init.sql /app/db/init.sql
WORKDIR /app
RUN PYTHONPATH=/deps:/app DB_PASSWORD=unused python -m pytest -q tests \
 && touch /tests-passed

# ---- Stage 3: minimal runtime ----------------------------------------------
FROM gcr.io/distroless/python3-debian12:nonroot AS runtime
ENV PYTHONPATH=/deps:/app \
    PYTHONUNBUFFERED=1 \
    PYTHONDONTWRITEBYTECODE=1 \
    PORT=8080 \
    SCHEMA_PATH=/app/db/init.sql
COPY --from=builder /deps /deps
COPY --chown=65532:65532 ai-worker/worker /app/worker
COPY --chown=65532:65532 ai-worker/gunicorn.conf.py /app/gunicorn.conf.py
COPY db/init.sql /app/db/init.sql
# Shared uploads mount point for local mode (owned by the non-root uid so the
# named volume inherits the right ownership on first mount).
COPY --from=builder --chown=65532:65532 /skel/ /
# Forces BuildKit to run the test stage (unused stages are otherwise skipped).
COPY --from=test /tests-passed /tmp/.tests-passed
WORKDIR /app
USER 65532:65532
EXPOSE 8080
ENTRYPOINT ["python3", "-m", "gunicorn", "-c", "/app/gunicorn.conf.py", "worker.app:app"]
