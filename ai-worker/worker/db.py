"""Postgres access (local container or Cloud SQL over the /cloudsql socket)."""
from __future__ import annotations

import logging
from pathlib import Path

from psycopg.rows import dict_row
from psycopg_pool import ConnectionPool

from .config import Settings

log = logging.getLogger(__name__)
_MIGRATION_LOCK = 4242_0001


def make_pool(s: Settings) -> ConnectionPool:
    pool = ConnectionPool(
        s.db_dsn, min_size=1, max_size=4, open=True, timeout=30,
        kwargs={"row_factory": dict_row, "autocommit": True},
    )
    return pool


def migrate(pool: ConnectionPool, sql_path: str) -> None:
    """Apply the idempotent schema under an advisory lock so concurrent
    Cloud Run instances don't race each other on cold start."""
    path = Path(sql_path)
    if not path.exists():
        log.warning("schema file %s not found, skipping migration", sql_path)
        return
    sql = path.read_text()
    with pool.connection() as conn:
        conn.execute("SELECT pg_advisory_lock(%s)", (_MIGRATION_LOCK,))
        try:
            conn.execute(sql)
            log.info("schema migration applied")
        finally:
            conn.execute("SELECT pg_advisory_unlock(%s)", (_MIGRATION_LOCK,))


def vec_literal(vec: list[float] | None) -> str | None:
    """pgvector text format: '[0.1,0.2,...]'"""
    if vec is None:
        return None
    return "[" + ",".join(f"{v:.7g}" for v in vec) + "]"
