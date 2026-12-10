"""HTTP surface of the ai-worker.

POST /pubsub/push       Pub/Sub push endpoint (Cloud Run). Authenticated by
                        Cloud Run IAM: only the pubsub-invoker service account
                        (OIDC token) can call it - the service is deployed with
                        --no-allow-unauthenticated.
POST /v1/embed-query    Turns a search query (text or image) into vectors for
                        the app-processor. Same IAM protection in the cloud.
GET  /health            Liveness / readiness. (Not /healthz: Cloud Run's front end
                        reserves paths ending in "z" and answers them with its own 404.)
"""
from __future__ import annotations

import base64
import binascii
import json
import logging
import os
import re
import sys

from flask import Flask, jsonify, request

from .ai import PermanentAIError, TransientAIError, build_provider
from .config import load_settings
from .db import make_pool, migrate
from .processor import ACK_OUTCOMES, NOT_READY, Processor
from .sniff import sniff_mime
from .storage import Storage

UUID_RE = re.compile(r"^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$")


class _JsonFormatter(logging.Formatter):
    """Structured logs -> Cloud Logging picks up 'severity' automatically."""

    def format(self, record):
        return json.dumps({"severity": record.levelname, "message": record.getMessage(),
                           "logger": record.name})


def _setup_logging(level: str) -> None:
    h = logging.StreamHandler(sys.stdout)
    h.setFormatter(_JsonFormatter())
    logging.basicConfig(level=level, handlers=[h], force=True)


settings = load_settings()
_setup_logging(settings.log_level)
log = logging.getLogger("ai-worker")

pool = make_pool(settings)
migrate(pool, os.environ.get("SCHEMA_PATH", "/app/db/init.sql"))
ai = build_provider(settings)
processor = Processor(settings, pool, ai, Storage(settings))

app = Flask(__name__)
app.config["MAX_CONTENT_LENGTH"] = 12 * 1024 * 1024  # query images / push envelopes


@app.get("/health")
@app.get("/healthz")  # local/compose only; unreachable on Cloud Run
def healthz():
    with pool.connection() as conn:
        missing = conn.execute("SELECT to_regclass('public.assets') IS NULL AS m").fetchone()["m"]
    if missing:  # e.g. fresh database: (re)apply the idempotent schema
        migrate(pool, os.environ.get("SCHEMA_PATH", "/app/db/init.sql"))
    return jsonify(ok=True, env_mode=settings.env_mode, ai_provider=settings.ai_provider)


def _asset_id_from_message(msg: dict) -> str | None:
    """Supports GCS notifications (objectId = uploads/<uuid>/<file>) and
    direct messages carrying an 'asset_id' attribute (reprocess requests)."""
    attrs = msg.get("attributes") or {}
    if attrs.get("asset_id"):
        return attrs["asset_id"]
    object_id = attrs.get("objectId", "")
    parts = object_id.split("/")
    if len(parts) >= 3 and parts[0] == "uploads":
        return parts[1]
    return None


@app.post("/pubsub/push")
def pubsub_push():
    envelope = request.get_json(silent=True) or {}
    msg = envelope.get("message") or {}
    attrs = msg.get("attributes") or {}

    event = attrs.get("eventType")
    if event and event != "OBJECT_FINALIZE":
        return ("", 204)  # deletes/metadata updates: ack and ignore

    asset_id = _asset_id_from_message(msg)
    if not asset_id or not UUID_RE.match(asset_id):
        log.warning("ack malformed message %s (attributes=%s)", msg.get("messageId"), attrs)
        return ("", 204)  # poison message: ack so it doesn't loop forever

    outcome = processor.process(asset_id)
    log.info("asset=%s outcome=%s %s", asset_id, outcome.status, outcome.detail)
    if outcome.status in ACK_OUTCOMES:
        return ("", 204)
    # Non-2xx => Pub/Sub redelivers using the subscription's exponential
    # retry policy; after max delivery attempts it goes to the dead-letter topic.
    code = 503 if outcome.status == NOT_READY else 429
    return jsonify(status=outcome.status, detail=outcome.detail), code


@app.post("/v1/embed-query")
def embed_query():
    body = request.get_json(silent=True) or {}
    text = (body.get("text") or "").strip()[:2000]
    image_b64 = body.get("image_b64")
    try:
        if image_b64:
            try:
                data = base64.b64decode(image_b64, validate=True)
            except (binascii.Error, ValueError):
                return jsonify(error="image_b64 is not valid base64"), 400
            mime = sniff_mime(data[:64])
            if mime not in ("image/jpeg", "image/png", "image/webp"):
                return jsonify(error="query image must be JPEG, PNG or WebP"), 415
            return jsonify(text_embedding=None,
                           mm_embedding=ai.image_mm_embedding(data, name_hint=body.get("name", "")))
        if not text:
            return jsonify(error="provide 'text' or 'image_b64'"), 400
        return jsonify(
            text_embedding=ai.text_embedding(text, query=True),
            mm_embedding=ai.text_mm_embedding(" ".join(text.split()[:25])),
        )
    except TransientAIError as exc:
        return jsonify(error=f"AI temporarily unavailable: {exc}"), 429
    except PermanentAIError as exc:
        return jsonify(error=str(exc)), 422
