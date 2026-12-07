-- =====================================================================
-- Smart Asset Platform - database schema (PostgreSQL 16 + pgvector)
-- Idempotent: safe to run on every boot (the ai-worker runs it under an
-- advisory lock at startup, and postgres-db runs it on first init).
-- =====================================================================

CREATE EXTENSION IF NOT EXISTS vector;

-- ---------------------------------------------------------------------
-- FitVault service catalog (Extra Credit: commercial service offerings)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS service_catalog (
    code               TEXT PRIMARY KEY,
    name               TEXT NOT NULL,
    tagline            TEXT NOT NULL,
    description        TEXT NOT NULL,
    accepted_kinds     TEXT[] NOT NULL,          -- image | document | audio
    tier               TEXT NOT NULL,            -- starter | pro | studio
    price_cents_month  INTEGER NOT NULL,
    included_units     INTEGER NOT NULL,         -- assets / month included
    overage_cents      INTEGER NOT NULL,         -- per extra asset
    sort_order         INTEGER NOT NULL DEFAULT 0
);

INSERT INTO service_catalog
    (code, name, tagline, description, accepted_kinds, tier, price_cents_month, included_units, overage_cents, sort_order)
VALUES
    ('general', 'Smart Asset Core',
     'Auto-tag, summarize and transcribe any media',
     'The base platform: visual tagging for images, summaries for PDFs, transcripts for audio, plus semantic and cross-modal search.',
     ARRAY['image','document','audio'], 'starter', 0, 50, 5, 0),
    ('form_check', 'FormCheck AI',
     'Lift photo in, coaching cues out',
     'Members or coaches upload a photo of a lift. FormCheck identifies the exercise, scores visible form, flags injury-risk positions and returns three coaching cues.',
     ARRAY['image'], 'pro', 2900, 300, 8, 10),
    ('program_digest', 'Program Digest',
     'Turn any training-plan PDF into a structured weekly schedule',
     'Coaches upload a program PDF. Program Digest extracts goal, level, weekly split, and every exercise with sets and reps so it can be loaded into a member app.',
     ARRAY['document'], 'pro', 1900, 200, 6, 20),
    ('equipment_audit', 'Equipment Audit',
     'Snap a machine, get a maintenance ticket',
     'Front-desk or floor staff photograph gym equipment. Equipment Audit names the machine, rates its visible condition, lists hazards and drafts a maintenance ticket with a priority.',
     ARRAY['image'], 'studio', 4900, 500, 5, 30),
    ('coach_notes', 'Coach Voice Notes',
     'Talk after a session, get a client summary and action items',
     'Coaches record a voice memo after a session. Coach Voice Notes transcribes it and returns a client-ready summary, action items and the next-session focus.',
     ARRAY['audio'], 'pro', 1900, 200, 6, 40)
ON CONFLICT (code) DO UPDATE SET
    name = EXCLUDED.name, tagline = EXCLUDED.tagline, description = EXCLUDED.description,
    accepted_kinds = EXCLUDED.accepted_kinds, tier = EXCLUDED.tier,
    price_cents_month = EXCLUDED.price_cents_month, included_units = EXCLUDED.included_units,
    overage_cents = EXCLUDED.overage_cents, sort_order = EXCLUDED.sort_order;

-- ---------------------------------------------------------------------
-- Assets: one row per uploaded file, tracked through its lifecycle
--   uploading -> queued -> processing -> completed
--                                     -> retrying (rate limit / transient) -> processing ...
--                                     -> failed (after MAX_ATTEMPTS or bad AI output)
--             -> unsupported (type rejected by worker-side sniffing)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS assets (
    id               UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    original_name    TEXT NOT NULL,
    mime_type        TEXT NOT NULL,
    media_kind       TEXT NOT NULL CHECK (media_kind IN ('image','document','audio')),
    size_bytes       BIGINT NOT NULL CHECK (size_bytes > 0),
    sha256           TEXT NOT NULL,
    storage_uri      TEXT NOT NULL,                      -- file:///... or gs://bucket/...
    service_code     TEXT NOT NULL DEFAULT 'general' REFERENCES service_catalog(code),
    uploader_hash    TEXT,                               -- salted hash of client IP (rate limiting, no raw IPs stored)
    status           TEXT NOT NULL DEFAULT 'uploading'
                     CHECK (status IN ('uploading','queued','processing','retrying','completed','failed','unsupported')),
    attempts         INTEGER NOT NULL DEFAULT 0,
    next_attempt_at  TIMESTAMPTZ,
    error_message    TEXT,
    -- AI output: normalized columns for the UI + the full validated JSON payload
    title            TEXT,
    summary          TEXT,
    tags             TEXT[] NOT NULL DEFAULT '{}',
    ai_result        JSONB,
    ai_model         TEXT,
    schema_version   INTEGER,
    -- Vector space expansion
    text_embedding   vector(768),     -- text-embedding-005 over title+summary+tags
    mm_embedding     vector(1408),    -- multimodalembedding@001 (image pixels, or short text for non-images)
    created_at       TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at       TIMESTAMPTZ NOT NULL DEFAULT now(),
    processed_at     TIMESTAMPTZ
);

CREATE INDEX IF NOT EXISTS assets_status_idx        ON assets (status, next_attempt_at);
CREATE INDEX IF NOT EXISTS assets_created_idx       ON assets (created_at DESC);
CREATE INDEX IF NOT EXISTS assets_uploader_idx      ON assets (uploader_hash, created_at);
CREATE INDEX IF NOT EXISTS assets_service_idx       ON assets (service_code, created_at);
CREATE INDEX IF NOT EXISTS assets_tags_gin          ON assets USING gin (tags);

-- HNSW approximate-nearest-neighbour indexes (cosine distance) -------------
CREATE INDEX IF NOT EXISTS assets_text_embedding_hnsw
    ON assets USING hnsw (text_embedding vector_cosine_ops) WITH (m = 16, ef_construction = 64);
CREATE INDEX IF NOT EXISTS assets_mm_embedding_hnsw
    ON assets USING hnsw (mm_embedding vector_cosine_ops) WITH (m = 16, ef_construction = 64);

-- Audit trail of state transitions (drives the dashboard timeline) ---------
CREATE TABLE IF NOT EXISTS asset_events (
    id          BIGSERIAL PRIMARY KEY,
    asset_id    UUID NOT NULL REFERENCES assets(id) ON DELETE CASCADE,
    status      TEXT NOT NULL,
    detail      TEXT,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS asset_events_asset_idx ON asset_events (asset_id, created_at);

-- Sliding-window rate limiting (uploads, searches) keyed by salted IP hash --
CREATE TABLE IF NOT EXISTS rate_events (
    id          BIGSERIAL PRIMARY KEY,
    bucket      TEXT NOT NULL,          -- 'upload' | 'search'
    key_hash    TEXT NOT NULL,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS rate_events_lookup_idx ON rate_events (bucket, key_hash, created_at);

-- Keep updated_at honest and log every status change automatically ---------
CREATE OR REPLACE FUNCTION assets_touch() RETURNS trigger AS $$
BEGIN
    NEW.updated_at := now();
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE OR REPLACE FUNCTION assets_log_status() RETURNS trigger AS $$
BEGIN
    IF TG_OP = 'INSERT' OR NEW.status IS DISTINCT FROM OLD.status THEN
        INSERT INTO asset_events (asset_id, status, detail)
        VALUES (NEW.id, NEW.status, NEW.error_message);
    END IF;
    RETURN NULL;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS assets_touch_trg ON assets;
CREATE TRIGGER assets_touch_trg
    BEFORE UPDATE ON assets
    FOR EACH ROW EXECUTE FUNCTION assets_touch();

DROP TRIGGER IF EXISTS assets_log_status_trg ON assets;
CREATE TRIGGER assets_log_status_trg
    AFTER INSERT OR UPDATE ON assets
    FOR EACH ROW EXECUTE FUNCTION assets_log_status();
