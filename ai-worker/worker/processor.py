"""The asset state machine. Shared by both delivery paths:
   gcp   : GCS OBJECT_FINALIZE -> Pub/Sub -> push -> /pubsub/push -> process()
   local : poller thread claims 'queued' rows -> process()
"""
from __future__ import annotations

import json
import logging
from dataclasses import dataclass
from datetime import timedelta

from psycopg_pool import ConnectionPool

from .ai import MM_DIM, PermanentAIError, TransientAIError, mm_text
from .config import Settings
from .db import vec_literal
from .schemas import SCHEMA_VERSION, SchemaMismatch
from .sniff import kind_for, sniff_mime
from .storage import Storage, StorageError

log = logging.getLogger(__name__)

# Outcomes. The HTTP layer maps them to Pub/Sub ack (2xx) vs. redeliver (non-2xx).
COMPLETED, FAILED, UNSUPPORTED, SKIPPED, RETRY, NOT_READY = (
    "completed", "failed", "unsupported", "skipped", "retry", "not_ready",
)
ACK_OUTCOMES = {COMPLETED, FAILED, UNSUPPORTED, SKIPPED}


@dataclass
class Outcome:
    status: str
    detail: str = ""


class Processor:
    def __init__(self, s: Settings, pool: ConnectionPool, ai, storage: Storage):
        self.s, self.pool, self.ai, self.storage = s, pool, ai, storage

    # ------------------------------------------------------------ claiming
    def _claim(self, asset_id: str, *, honor_schedule: bool) -> dict | None:
        """Atomically move a row into 'processing'. Returns None if another
        worker owns it, it's already done, or it isn't due yet. Stale
        'processing' rows (worker crashed mid-flight) can be reclaimed."""
        sql = """
            UPDATE assets
               SET status = 'processing', attempts = attempts + 1, error_message = NULL
             WHERE id = %(id)s
               AND (
                     (status IN ('queued','retrying')
                       AND (%(sched)s = false OR next_attempt_at IS NULL OR next_attempt_at <= now()))
                  OR (status = 'processing' AND updated_at < now() - make_interval(secs => %(stale)s))
                   )
         RETURNING id, original_name, mime_type, media_kind, size_bytes, storage_uri,
                   service_code, attempts
        """
        with self.pool.connection() as conn:
            return conn.execute(
                sql, {"id": asset_id, "sched": honor_schedule, "stale": self.s.processing_timeout_s}
            ).fetchone()

    def current_status(self, asset_id: str) -> str | None:
        with self.pool.connection() as conn:
            row = conn.execute("SELECT status FROM assets WHERE id = %s", (asset_id,)).fetchone()
        return row["status"] if row else None

    # ------------------------------------------------------------ main entry
    def process(self, asset_id: str, *, honor_schedule: bool = False) -> Outcome:
        row = self._claim(asset_id, honor_schedule=honor_schedule)
        if row is None:
            status = self.current_status(asset_id)
            if status in (None, "uploading"):
                # The upload's DB row isn't committed yet (or the GCS event beat it).
                return Outcome(NOT_READY, f"asset {asset_id} not ready (status={status})")
            if status in ("processing", "queued", "retrying"):
                # Another delivery owns it right now, or its backoff hasn't elapsed.
                # Do NOT ack: if that worker crashes, only a later redelivery can
                # reclaim the stale row. Acking here would strand it in 'processing'.
                return Outcome(RETRY, f"asset {asset_id} is {status}; try again later")
            return Outcome(SKIPPED, f"asset {asset_id} already {status}")

        log.info("processing asset=%s kind=%s service=%s attempt=%d",
                 asset_id, row["media_kind"], row["service_code"], row["attempts"])
        try:
            data = self.storage.read(row["storage_uri"], self.s.max_bytes)

            # 1) Never trust the declared type: re-sniff the bytes.
            sniffed = sniff_mime(data[:64])
            if kind_for(sniffed) is None or kind_for(sniffed) != row["media_kind"]:
                return self._finish_unsupported(
                    asset_id, f"content sniffed as {sniffed or 'unknown'}; declared {row['mime_type']}"
                )

            # 2) Multimodal extraction tailored to the file type / service.
            result = self.ai.analyze(data, sniffed, row["media_kind"], row["service_code"],
                                     name_hint=row["original_name"])
            p = result.payload

            # 3) Embeddings: 768-d text vector + 1408-d shared image/text vector.
            text_vec = self.ai.text_embedding(_embedding_text(p))
            mm_vec = self._mm_embedding(data, row, p)

            self._finish_completed(asset_id, p, result.model_name, text_vec, mm_vec)
            return Outcome(COMPLETED)

        except TransientAIError as exc:
            return self._schedule_retry(asset_id, row["attempts"], f"rate limited / transient: {exc}")
        except SchemaMismatch as exc:
            return self._schedule_retry(asset_id, row["attempts"], f"AI output rejected: {exc}")
        except (PermanentAIError, StorageError) as exc:
            return self._finish_failed(asset_id, str(exc))
        except Exception as exc:  # noqa: BLE001 - unknown errors are retried, then failed
            log.exception("unexpected error on asset %s", asset_id)
            return self._schedule_retry(asset_id, row["attempts"], f"unexpected: {type(exc).__name__}: {exc}")

    def _mm_embedding(self, data: bytes, row: dict, p) -> list[float] | None:
        try:
            if row["media_kind"] == "image":
                return self.ai.image_mm_embedding(data, name_hint=row["original_name"])
            return self.ai.text_mm_embedding(mm_text(p.title, p.tags))
        except PermanentAIError as exc:
            # e.g. an image format the embedding model rejects: keep the analysis, skip the vector.
            log.warning("multimodal embedding skipped for %s: %s", row["id"], exc)
            return None

    # ------------------------------------------------------------ terminal writes
    def _finish_completed(self, asset_id, p, model_name, text_vec, mm_vec) -> None:
        if mm_vec is not None and len(mm_vec) != MM_DIM:
            mm_vec = None
        with self.pool.connection() as conn:
            conn.execute(
                """
                UPDATE assets SET status = 'completed', title = %s, summary = %s, tags = %s,
                       ai_result = %s::jsonb, ai_model = %s, schema_version = %s,
                       text_embedding = %s::vector, mm_embedding = %s::vector,
                       processed_at = now(), next_attempt_at = NULL, error_message = NULL
                 WHERE id = %s AND status = 'processing'
                """,
                (p.title, p.summary, p.tags, json.dumps(p.model_dump(mode="json")), model_name,
                 SCHEMA_VERSION, vec_literal(text_vec), vec_literal(mm_vec), asset_id),
            )
        log.info("asset %s completed", asset_id)

    def _finish_failed(self, asset_id: str, msg: str) -> Outcome:
        self._set(asset_id, "failed", msg)
        log.warning("asset %s failed: %s", asset_id, msg)
        return Outcome(FAILED, msg)

    def _finish_unsupported(self, asset_id: str, msg: str) -> Outcome:
        self._set(asset_id, "unsupported", msg)
        return Outcome(UNSUPPORTED, msg)

    def _schedule_retry(self, asset_id: str, attempts: int, msg: str) -> Outcome:
        if attempts >= self.s.max_attempts:
            return self._finish_failed(asset_id, f"gave up after {attempts} attempts - {msg}")
        backoff = timedelta(seconds=min(15 * 2 ** (attempts - 1), 600))
        with self.pool.connection() as conn:
            conn.execute(
                "UPDATE assets SET status='retrying', error_message=%s, next_attempt_at=now()+%s WHERE id=%s",
                (msg[:1000], backoff, asset_id),
            )
        log.warning("asset %s retrying in %s: %s", asset_id, backoff, msg)
        return Outcome(RETRY, msg)

    def _set(self, asset_id: str, status: str, msg: str) -> None:
        with self.pool.connection() as conn:
            conn.execute(
                "UPDATE assets SET status=%s, error_message=%s, next_attempt_at=NULL WHERE id=%s",
                (status, msg[:1000], asset_id),
            )


def _embedding_text(p) -> str:
    """What gets embedded for 768-d semantic search: the human-meaningful
    fields of any schema, plus the transcript/key points when present."""
    parts = [p.title, p.summary, " ".join(p.tags)]
    for field in ("key_points", "coaching_cues", "visible_issues", "hazards", "action_items"):
        val = getattr(p, field, None)
        if val:
            parts.append(" ".join(val))
    for field in ("exercise", "equipment_type", "goal", "document_type", "transcript"):
        val = getattr(p, field, None)
        if val:
            parts.append(str(val))
    return "\n".join(parts)[:8000]
