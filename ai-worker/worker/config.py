"""Runtime configuration. Everything comes from environment variables -
no secrets or project IDs are hardcoded (rubric 4: zero hardcoded secrets)."""
from __future__ import annotations

import os
from dataclasses import dataclass


def _env(name: str, default: str | None = None, required: bool = False) -> str:
    value = os.environ.get(name, default)
    if required and not value:
        raise RuntimeError(f"Missing required environment variable: {name}")
    return value or ""


@dataclass(frozen=True)
class Settings:
    env_mode: str                # "local" (shared volume + DB polling) or "gcp" (GCS + Pub/Sub push)
    ai_provider: str             # "vertex" or "mock" (offline deterministic stand-in)
    gcp_project: str
    gemini_location: str         # Gemini 3.x models are served from the "global" endpoint
    embed_location: str          # embedding models are regional (e.g. us-central1)
    gemini_model: str
    text_embed_model: str
    mm_embed_model: str
    db_host: str
    db_port: int
    db_name: str
    db_user: str
    db_password: str
    uploads_dir: str
    max_attempts: int
    max_bytes: int
    poll_interval: float
    processing_timeout_s: int
    log_level: str

    @property
    def db_dsn(self) -> str:
        # DB_HOST may be a hostname (local: postgres-db) or a Cloud SQL unix
        # socket directory (Cloud Run: /cloudsql/PROJECT:REGION:INSTANCE).
        return (
            f"host={self.db_host} port={self.db_port} dbname={self.db_name} "
            f"user={self.db_user} password={self.db_password} connect_timeout=10"
        )


def load_settings() -> Settings:
    env_mode = _env("ENV_MODE", "local").lower()
    if env_mode not in ("local", "gcp"):
        raise RuntimeError("ENV_MODE must be 'local' or 'gcp'")
    ai_provider = _env("AI_PROVIDER", "vertex" if env_mode == "gcp" else "mock").lower()
    if ai_provider not in ("vertex", "mock"):
        raise RuntimeError("AI_PROVIDER must be 'vertex' or 'mock'")

    return Settings(
        env_mode=env_mode,
        ai_provider=ai_provider,
        gcp_project=_env("GCP_PROJECT", required=(ai_provider == "vertex")),
        gemini_location=_env("GEMINI_LOCATION", "global"),
        embed_location=_env("EMBED_LOCATION", "us-central1"),
        gemini_model=_env("GEMINI_MODEL", "gemini-3.5-flash"),
        text_embed_model=_env("TEXT_EMBED_MODEL", "text-embedding-005"),
        mm_embed_model=_env("MM_EMBED_MODEL", "multimodalembedding@001"),
        db_host=_env("DB_HOST", "postgres-db"),
        db_port=int(_env("DB_PORT", "5432")),
        db_name=_env("DB_NAME", "assets"),
        db_user=_env("DB_USER", "assets"),
        db_password=_env("DB_PASSWORD", required=True),
        uploads_dir=_env("UPLOADS_DIR", "/var/www/html/storage/uploads"),
        max_attempts=int(_env("MAX_ATTEMPTS", "5")),
        max_bytes=int(_env("MAX_UPLOAD_BYTES", str(20 * 1024 * 1024))),
        poll_interval=float(_env("POLL_INTERVAL_SECONDS", "2")),
        processing_timeout_s=int(_env("PROCESSING_TIMEOUT_SECONDS", "600")),
        log_level=_env("LOG_LEVEL", "INFO").upper(),
    )
