"""Unit + integration tests. Integration tests need a Postgres with pgvector
(TEST_DB_PASSWORD set); they are skipped otherwise. CI runs them against a
pgvector service container."""
import json
import os
import uuid

import pytest

from worker.ai import MM_DIM, TEXT_DIM, MockProvider, TransientAIError, _hash_vector, mm_text
from worker.schemas import (
    SCHEMAS, FormCheck, ImageAnalysis, ProgramDigest, SchemaMismatch, gemini_json_schema, parse_payload,
)
from worker.sniff import kind_for, sniff_mime

PNG = b"\x89PNG\r\n\x1a\n" + b"\x00" * 64
PDF = b"%PDF-1.7\n" + b"x" * 64
MP3 = b"ID3\x04\x00" + b"\x00" * 64
EXE = b"MZ\x90\x00" + b"\x00" * 64


# ------------------------------------------------------------------ sniffing
@pytest.mark.parametrize("data,mime,kind", [
    (PNG, "image/png", "image"),
    (b"\xff\xd8\xff\xe0" + b"\x00" * 20, "image/jpeg", "image"),
    (b"RIFF\x00\x00\x00\x00WEBPVP8 ", "image/webp", "image"),
    (PDF, "application/pdf", "document"),
    (MP3, "audio/mpeg", "audio"),
    (b"RIFF\x00\x00\x00\x00WAVEfmt ", "audio/wav", "audio"),
    (EXE, None, None),
    (b"<?php system($_GET['c']);", None, None),
])
def test_sniff(data, mime, kind):
    assert sniff_mime(data) == mime
    assert kind_for(sniff_mime(data)) == kind


# ------------------------------------------------------------------ schemas
def test_parse_payload_tolerates_code_fences_and_cleans_tags():
    raw = '```json\n{"title":"Sunset","summary":"A beach.","tags":["Beach","#beach"," SUNSET "],"objects":[]}\n```'
    p = parse_payload(raw, ImageAnalysis)
    assert p.tags == ["beach", "sunset"]


def test_parse_payload_rejects_bad_json_and_bad_schema():
    with pytest.raises(SchemaMismatch):
        parse_payload("not json at all", ImageAnalysis)
    with pytest.raises(SchemaMismatch):
        parse_payload('{"title":"x","summary":"y","tags":[]}', ImageAnalysis)  # empty tags
    with pytest.raises(SchemaMismatch):
        parse_payload(json.dumps({"title": "t", "summary": "s", "tags": ["a"], "exercise": "squat",
                                  "form_score": 42, "injury_risk": "low", "coaching_cues": [],
                                  "is_exercise_photo": True}), FormCheck)  # score out of range


def test_gemini_schema_has_no_refs():
    for kinds in SCHEMAS.values():
        for model in kinds.values():
            js = gemini_json_schema(model)
            assert "$ref" not in json.dumps(js)
            assert {"title", "summary", "tags"} <= set(js["properties"]) <= set(js["properties"])
            assert set(js["required"]) <= set(js["properties"])
    sched = gemini_json_schema(ProgramDigest)["properties"]["schedule"]
    assert sched["items"]["properties"]["exercises"]["type"] == "array"


# ------------------------------------------------------------------ mock AI
def test_mock_provider_covers_every_service(tmp_path):
    from worker.config import load_settings
    os.environ.setdefault("DB_PASSWORD", "x")
    m = MockProvider(load_settings())
    for service, kinds in SCHEMAS.items():
        for kind in kinds:
            r = m.analyze(b"data", "x/y", kind, service, name_hint="Leg Day squat.png")
            assert r.payload.title and r.payload.tags
    assert len(m.text_embedding("hello")) == TEXT_DIM
    assert len(m.text_mm_embedding(mm_text("a", ["b"]))) == MM_DIM
    with pytest.raises(TransientAIError):
        m.analyze(b"d", "image/png", "image", "general", name_hint="ratelimit.png")


def test_hash_vectors_are_semantic_ish():
    a, b, c = (_hash_vector(t, 768) for t in ("barbell squat form", "squat form check", "tax invoice pdf"))
    dot = lambda x, y: sum(i * j for i, j in zip(x, y))  # noqa: E731
    assert dot(a, b) > dot(a, c)


# ------------------------------------------------------------------ integration
needs_db = pytest.mark.skipif(not os.environ.get("TEST_DB_PASSWORD"), reason="no test database")


@pytest.fixture()
def stack(tmp_path, monkeypatch):
    monkeypatch.setenv("ENV_MODE", "local")
    monkeypatch.setenv("AI_PROVIDER", "mock")
    monkeypatch.setenv("DB_HOST", os.environ.get("TEST_DB_HOST", "127.0.0.1"))
    monkeypatch.setenv("DB_USER", os.environ.get("TEST_DB_USER", "assets"))
    monkeypatch.setenv("DB_NAME", os.environ.get("TEST_DB_NAME", "assets"))
    monkeypatch.setenv("DB_PASSWORD", os.environ.get("TEST_DB_PASSWORD", ""))
    monkeypatch.setenv("UPLOADS_DIR", str(tmp_path))
    monkeypatch.setenv("MAX_ATTEMPTS", "2")
    from worker.config import load_settings
    from worker.db import make_pool, migrate
    from worker.processor import Processor
    from worker.storage import Storage

    s = load_settings()
    pool = make_pool(s)
    migrate(pool, os.path.join(os.path.dirname(__file__), "..", "..", "db", "init.sql"))
    yield s, pool, Processor(s, pool, MockProvider(s), Storage(s)), tmp_path
    pool.close()


def _insert(pool, path, name, mime, kind, service="general"):
    aid = str(uuid.uuid4())
    with pool.connection() as conn:
        conn.execute(
            "INSERT INTO assets (id, original_name, mime_type, media_kind, size_bytes, sha256, storage_uri,"
            " service_code, status) VALUES (%s,%s,%s,%s,%s,'x',%s,%s,'queued')",
            (aid, name, mime, kind, os.path.getsize(path), f"file://{path}", service),
        )
    return aid


def _row(pool, aid):
    with pool.connection() as conn:
        return conn.execute("SELECT * FROM assets WHERE id=%s", (aid,)).fetchone()


@needs_db
def test_happy_path_and_idempotency(stack):
    s, pool, proc, d = stack
    f = d / "squat.png"
    f.write_bytes(PNG)
    aid = _insert(pool, str(f), "squat.png", "image/png", "image", "form_check")
    assert proc.process(aid).status == "completed"
    row = _row(pool, aid)
    assert row["status"] == "completed" and row["ai_result"]["exercise"]
    assert row["text_embedding"] is not None and row["mm_embedding"] is not None
    assert proc.process(aid).status == "skipped"     # duplicate Pub/Sub delivery is harmless


@needs_db
def test_spoofed_type_marked_unsupported(stack):
    s, pool, proc, d = stack
    f = d / "evil.png"
    f.write_bytes(EXE)
    aid = _insert(pool, str(f), "evil.png", "image/png", "image")
    assert proc.process(aid).status == "unsupported"


@needs_db
def test_rate_limit_retries_then_fails(stack):
    s, pool, proc, d = stack
    f = d / "ratelimit.png"
    f.write_bytes(PNG)
    aid = _insert(pool, str(f), "ratelimit.png", "image/png", "image")
    assert proc.process(aid).status == "retry"
    assert _row(pool, aid)["status"] == "retrying"
    assert proc.process(aid, honor_schedule=True).status == "retry"     # backoff not elapsed: don't ack
    assert proc.process(aid).status == "failed"                          # attempt 2 == MAX_ATTEMPTS
    assert "gave up" in _row(pool, aid)["error_message"]


@needs_db
def test_not_ready_when_row_missing(stack):
    _, _, proc, _ = stack
    assert proc.process(str(uuid.uuid4())).status == "not_ready"


@needs_db
def test_path_traversal_blocked(stack):
    s, pool, proc, d = stack
    aid = _insert(pool, __file__, "x.png", "image/png", "image")
    assert proc.process(aid).status == "failed"


@needs_db
def test_concurrent_duplicate_is_not_acked(stack):
    """A duplicate arriving mid-processing must ask Pub/Sub to retry, not ack,
    so a crash of the first worker can't strand the asset in 'processing'."""
    s, pool, proc, d = stack
    f = d / "dup.png"
    f.write_bytes(PNG)
    aid = _insert(pool, str(f), "dup.png", "image/png", "image")
    with pool.connection() as conn:
        conn.execute("UPDATE assets SET status='processing' WHERE id=%s", (aid,))
    assert proc.process(aid).status == "retry"
    with pool.connection() as conn:   # simulate the first worker dying 11 minutes ago
        conn.execute("ALTER TABLE assets DISABLE TRIGGER assets_touch_trg")
        conn.execute("UPDATE assets SET updated_at = now() - interval '11 minutes' WHERE id=%s", (aid,))
        conn.execute("ALTER TABLE assets ENABLE TRIGGER assets_touch_trg")
    assert proc.process(aid).status == "completed"   # stale row reclaimed by redelivery
