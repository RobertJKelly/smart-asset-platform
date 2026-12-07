"""AI providers.

VertexProvider  - real managed intelligence on Vertex AI:
    * Gemini (multimodal generate_content with structured JSON output) through
      the Google Gen AI SDK in Vertex mode (`genai.Client(vertexai=True)`).
      Google removed the old `vertexai.generative_models` module on
      2026-06-24 and names google-genai as the Vertex AI SDK replacement.
    * text-embedding-005 -> 768-dim text vectors
    * multimodalembedding@001 -> 1408-dim image/text vectors in ONE shared
      space (this is what makes cross-modal search work), called through the
      Vertex AI prediction endpoint with Application Default Credentials.
MockProvider    - deterministic offline stand-in so the whole pipeline can be
    developed and demoed with `docker compose up` and no cloud account.

Both raise TransientAIError (retry later: 429 rate limits, 5xx, timeouts) or
PermanentAIError (never retry: bad input, unsupported content).
"""
from __future__ import annotations

import base64
import hashlib
import logging
import math
import random
import re
import time
from typing import Callable, TypeVar

from .config import Settings
from .prompts import prompt_for
from .schemas import SchemaMismatch, gemini_json_schema, parse_payload, schema_for

log = logging.getLogger(__name__)
T = TypeVar("T")

TEXT_DIM = 768
MM_DIM = 1408
MM_TEXT_MAX_WORDS = 25   # multimodalembedding@001 text input is limited to ~32 tokens


class TransientAIError(Exception):
    """Rate limit / quota / server error. Safe to retry with backoff."""


class PermanentAIError(Exception):
    """Retrying will not help (invalid input, unsupported, policy block)."""


TRANSIENT_HTTP = {408, 429, 500, 502, 503, 504}


def with_backoff(fn: Callable[[], T], *, tries: int = 3, base: float = 1.5) -> T:
    """In-process retry with exponential backoff + jitter for short blips.
    Longer outages escalate to the queue-level retry (Pub/Sub / poller)."""
    for attempt in range(1, tries + 1):
        try:
            return fn()
        except TransientAIError as exc:
            if attempt == tries:
                raise
            delay = base ** attempt + random.uniform(0, 1)
            log.warning("transient AI error (%s), retry %d/%d in %.1fs", exc, attempt, tries, delay)
            time.sleep(delay)
    raise AssertionError("unreachable")


def mm_text(title: str, tags: list[str]) -> str:
    words = (title + " " + " ".join(tags)).split()
    return " ".join(words[:MM_TEXT_MAX_WORDS])


class AnalysisResult:
    def __init__(self, payload, model_name: str):
        self.payload = payload            # validated pydantic model
        self.model_name = model_name


# =============================================================== Vertex AI
class VertexProvider:
    def __init__(self, s: Settings):
        from google import genai  # imported lazily so mock mode needs no GCP libs at runtime
        from google.genai import types
        import google.auth
        from google.auth.transport.requests import AuthorizedSession

        self.s = s
        self.types = types
        self.gen = genai.Client(vertexai=True, project=s.gcp_project, location=s.gemini_location)
        self.emb = genai.Client(vertexai=True, project=s.gcp_project, location=s.embed_location)
        creds, _ = google.auth.default(scopes=["https://www.googleapis.com/auth/cloud-platform"])
        self.session = AuthorizedSession(creds)
        self.mm_url = (
            f"https://{s.embed_location}-aiplatform.googleapis.com/v1/projects/{s.gcp_project}"
            f"/locations/{s.embed_location}/publishers/google/models/{s.mm_embed_model}:predict"
        )

    # ---- error mapping -------------------------------------------------
    @staticmethod
    def _map(exc: Exception) -> Exception:
        from google.genai import errors

        if isinstance(exc, errors.APIError):
            if exc.code in TRANSIENT_HTTP:
                return TransientAIError(f"Vertex AI {exc.code}: {exc.message or exc.status}")
            return PermanentAIError(f"Vertex AI {exc.code}: {exc.message or exc.status}")
        if isinstance(exc, (TimeoutError, ConnectionError)):
            return TransientAIError(f"network: {exc}")
        return exc

    # ---- multimodal analysis ---------------------------------------------
    def analyze(self, data: bytes, mime: str, media_kind: str, service_code: str, *, name_hint: str = "") -> AnalysisResult:
        model_cls = schema_for(service_code, media_kind)
        if model_cls is None:
            raise PermanentAIError(f"service '{service_code}' does not accept {media_kind} files")
        t = self.types
        config = t.GenerateContentConfig(
            temperature=0.2,
            response_mime_type="application/json",
            response_json_schema=gemini_json_schema(model_cls),
            max_output_tokens=8192,
        )
        contents = [t.Part.from_bytes(data=data, mime_type=mime), prompt_for(service_code, media_kind)]

        last_err: SchemaMismatch | None = None
        for _ in range(2):  # one re-ask if the model returns malformed JSON
            resp = with_backoff(lambda: self._generate(contents, config))
            if getattr(resp, "prompt_feedback", None) and getattr(resp.prompt_feedback, "block_reason", None):
                raise PermanentAIError(f"blocked by safety filters: {resp.prompt_feedback.block_reason}")
            try:
                return AnalysisResult(parse_payload(resp.text or "", model_cls), self.s.gemini_model)
            except SchemaMismatch as exc:
                last_err = exc
                log.warning("schema mismatch from Gemini, re-asking once: %s", exc)
        raise SchemaMismatch(str(last_err))

    def _generate(self, contents, config):
        try:
            return self.gen.models.generate_content(model=self.s.gemini_model, contents=contents, config=config)
        except Exception as exc:  # noqa: BLE001
            raise self._map(exc) from exc

    # ---- embeddings --------------------------------------------------------
    def text_embedding(self, text: str, *, query: bool = False) -> list[float]:
        t = self.types

        def call():
            try:
                r = self.emb.models.embed_content(
                    model=self.s.text_embed_model,
                    contents=[text[:8000]],
                    config=t.EmbedContentConfig(
                        task_type="RETRIEVAL_QUERY" if query else "RETRIEVAL_DOCUMENT",
                        output_dimensionality=TEXT_DIM,
                    ),
                )
            except Exception as exc:  # noqa: BLE001
                raise self._map(exc) from exc
            return list(r.embeddings[0].values)

        vec = with_backoff(call)
        _check_dim(vec, TEXT_DIM)
        return vec

    def _mm_predict(self, instance: dict, key: str) -> list[float]:
        def call():
            try:
                r = self.session.post(
                    self.mm_url,
                    json={"instances": [instance], "parameters": {"dimension": MM_DIM}},
                    timeout=60,
                )
            except Exception as exc:  # noqa: BLE001
                raise TransientAIError(f"multimodal embedding network error: {exc}") from exc
            if r.status_code in TRANSIENT_HTTP:
                raise TransientAIError(f"multimodal embedding HTTP {r.status_code}")
            if r.status_code >= 400:
                raise PermanentAIError(f"multimodal embedding HTTP {r.status_code}: {r.text[:200]}")
            return r.json()["predictions"][0][key]

        vec = with_backoff(call)
        _check_dim(vec, MM_DIM)
        return vec

    def image_mm_embedding(self, data: bytes, *, name_hint: str = "") -> list[float]:
        return self._mm_predict({"image": {"bytesBase64Encoded": base64.b64encode(data).decode()}}, "imageEmbedding")

    def text_mm_embedding(self, text: str) -> list[float]:
        return self._mm_predict({"text": text}, "textEmbedding")


# =============================================================== Mock
_WORD = re.compile(r"[a-z0-9]+")


def _hash_vector(text: str, dim: int) -> list[float]:
    """Deterministic bag-of-words hashing embedding: texts that share words
    land close together, so semantic search is testable offline."""
    vec = [0.0] * dim
    for w in _WORD.findall(text.lower()):
        h = int(hashlib.sha256(w.encode()).hexdigest(), 16)
        vec[h % dim] += 1.0 if (h >> 8) & 1 else -1.0
    norm = math.sqrt(sum(v * v for v in vec)) or 1.0
    if norm == 1.0 and not any(vec):
        vec[0] = 1.0
    return [v / norm for v in vec]


class MockProvider:
    """No network. Lets you test states, retries and search locally."""

    def __init__(self, s: Settings):
        self.s = s

    def analyze(self, data: bytes, mime: str, media_kind: str, service_code: str, *, name_hint: str = "") -> AnalysisResult:
        model_cls = schema_for(service_code, media_kind)
        if model_cls is None:
            raise PermanentAIError(f"service '{service_code}' does not accept {media_kind} files")
        stem = re.sub(r"\.[a-z0-9]+$", "", name_hint.lower())
        words = [w for w in _WORD.findall(stem) if len(w) > 2][:6] or [media_kind]
        # Simulate a rate limit for files named *ratelimit* to exercise retry logic.
        if "ratelimit" in stem:
            raise TransientAIError("mock 429 RESOURCE_EXHAUSTED")
        base = {
            "title": " ".join(w.capitalize() for w in words),
            "summary": f"[mock analysis] {media_kind} asset '{name_hint}' ({len(data)} bytes, {mime}).",
            "tags": words + [media_kind, "mock"],
        }
        extra = {
            ("general", "image"): {"objects": words[:3], "dominant_colors": [], "text_in_image": ""},
            ("general", "document"): {"document_type": "unknown", "key_points": ["mock key point"]},
            ("general", "audio"): {"transcript": "[mock transcript]", "language": "en-US", "speaker_count": 1},
            ("form_check", "image"): {
                "exercise": "barbell back squat", "form_score": 7, "injury_risk": "moderate",
                "visible_issues": ["knees caving slightly"], "is_exercise_photo": True,
                "coaching_cues": ["Brace before you descend", "Push knees out", "Drive through mid-foot"],
            },
            ("program_digest", "document"): {
                "program_name": base["title"], "goal": "strength", "level": "intermediate",
                "days_per_week": 3, "duration_weeks": 8, "is_training_program": True,
                "schedule": [{"day": "Day 1", "focus": "Lower", "exercises": [{"name": "Squat", "sets": "5", "reps": "5"}]}],
            },
            ("equipment_audit", "image"): {
                "equipment_type": "cable crossover", "brand_if_visible": "", "condition": "fair",
                "hazards": ["frayed cable near pulley"], "is_gym_equipment": True,
                "maintenance_ticket": {"priority": "P2", "summary": "Frayed cable", "recommended_action": "Replace cable within 48h"},
            },
            ("coach_notes", "audio"): {
                "transcript": "[mock transcript]", "client_summary": "Great session today.",
                "action_items": ["Hit 8k steps daily"], "next_session_focus": "Hinge pattern",
            },
        }[(service_code, media_kind)]
        payload = model_cls.model_validate({**base, **extra})
        return AnalysisResult(payload, "mock")

    def text_embedding(self, text: str, *, query: bool = False) -> list[float]:
        return _hash_vector(text, TEXT_DIM)

    def image_mm_embedding(self, data: bytes, *, name_hint: str = "") -> list[float]:
        return _hash_vector(re.sub(r"\.[a-z0-9]+$", "", name_hint.lower()) or hashlib.sha256(data).hexdigest(), MM_DIM)

    def text_mm_embedding(self, text: str) -> list[float]:
        return _hash_vector(text, MM_DIM)


def _check_dim(vec: list[float], dim: int) -> None:
    if len(vec) != dim:
        raise PermanentAIError(f"embedding has {len(vec)} dims, expected {dim}")


def build_provider(s: Settings):
    return VertexProvider(s) if s.ai_provider == "vertex" else MockProvider(s)
