"""Local-mode delivery: a background loop that claims due work from Postgres.

This is the local stand-in for Pub/Sub. The app-processor never calls the
worker during an upload - it just commits a 'queued' row and returns, so the
request path stays non-blocking in both modes.
"""
from __future__ import annotations

import logging
import threading
import time

log = logging.getLogger("poller")

DUE_SQL = """
    SELECT id FROM assets
     WHERE (status IN ('queued','retrying') AND (next_attempt_at IS NULL OR next_attempt_at <= now()))
        OR (status = 'processing' AND updated_at < now() - make_interval(secs => %s))
     ORDER BY created_at
     LIMIT 5
"""


def _loop(processor, pool, interval: float, stale_s: int, stop: threading.Event) -> None:
    log.info("local poller started (interval=%.1fs)", interval)
    while not stop.is_set():
        try:
            with pool.connection() as conn:
                ids = [str(r["id"]) for r in conn.execute(DUE_SQL, (stale_s,)).fetchall()]
            for asset_id in ids:
                outcome = processor.process(asset_id, honor_schedule=True)
                log.info("asset=%s outcome=%s %s", asset_id, outcome.status, outcome.detail)
        except Exception:  # noqa: BLE001 - keep the loop alive (DB restarts, etc.)
            log.exception("poller iteration failed")
            stop.wait(5)
        stop.wait(interval)


def start(processor, pool, interval: float, stale_s: int) -> threading.Event:
    stop = threading.Event()
    threading.Thread(target=_loop, args=(processor, pool, interval, stale_s, stop),
                     name="asset-poller", daemon=True).start()
    return stop
