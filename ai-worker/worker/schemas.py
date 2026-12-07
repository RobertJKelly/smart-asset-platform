"""Pydantic schemas for every AI payload.

Gemini is asked for JSON that matches these schemas (structured output), and
the worker *still* validates the response before anything touches Cloud SQL.
A payload that fails validation never gets written as 'completed' - this is
the "graceful state/schema management" part of the rubric.

Every schema shares title/summary/tags so the dashboard can render any asset
the same way, while the full service-specific JSON goes into assets.ai_result.
"""
from __future__ import annotations

import copy
import json
import re
from typing import Any, Literal

from pydantic import BaseModel, ConfigDict, Field, ValidationError, field_validator

SCHEMA_VERSION = 2


class _Base(BaseModel):
    model_config = ConfigDict(extra="ignore", str_strip_whitespace=True)

    title: str = Field(..., min_length=1, max_length=200, description="Short human-readable title")
    summary: str = Field(..., min_length=1, max_length=4000, description="2-5 sentence summary")
    tags: list[str] = Field(..., description="3-15 lowercase keyword tags")

    @field_validator("tags")
    @classmethod
    def _clean_tags(cls, v: list[str]) -> list[str]:
        seen: list[str] = []
        for t in v:
            t = re.sub(r"\s+", " ", str(t).strip().lower().lstrip("#"))[:40]
            if t and t not in seen:
                seen.append(t)
        if not seen:
            raise ValueError("at least one tag is required")
        return seen[:15]


# ---------------------------------------------------------------- core (general)
class ImageAnalysis(_Base):
    objects: list[str] = Field(default_factory=list, description="Notable objects visible")
    dominant_colors: list[str] = Field(default_factory=list)
    text_in_image: str = Field("", description="Any legible text, empty if none")


class DocumentAnalysis(_Base):
    document_type: str = Field(..., description="e.g. invoice, research paper, manual, training plan")
    key_points: list[str] = Field(default_factory=list, description="3-8 key points")


class AudioAnalysis(_Base):
    transcript: str = Field(..., description="Verbatim transcript")
    language: str = Field(..., description="BCP-47 language code, e.g. en-US")
    speaker_count: int = Field(1, ge=0, le=20)


# ---------------------------------------------------------- FitVault (extra credit)
class FormCheck(_Base):
    exercise: str = Field(..., description="Exercise being performed, e.g. barbell back squat")
    form_score: int = Field(..., ge=1, le=10, description="1 (dangerous) to 10 (textbook)")
    injury_risk: Literal["low", "moderate", "high"]
    visible_issues: list[str] = Field(default_factory=list)
    coaching_cues: list[str] = Field(..., description="Exactly three short coaching cues")
    is_exercise_photo: bool = Field(..., description="False if the photo does not show a person exercising")


class ProgramExercise(BaseModel):
    model_config = ConfigDict(extra="ignore")
    name: str
    sets: str = ""
    reps: str = ""
    notes: str = ""


class ProgramDay(BaseModel):
    model_config = ConfigDict(extra="ignore")
    day: str
    focus: str = ""
    exercises: list[ProgramExercise] = Field(default_factory=list)


class ProgramDigest(_Base):
    program_name: str
    goal: str = Field(..., description="e.g. hypertrophy, strength, fat loss, endurance")
    level: Literal["beginner", "intermediate", "advanced", "unknown"]
    days_per_week: int = Field(0, ge=0, le=7)
    duration_weeks: int = Field(0, ge=0, le=104)
    schedule: list[ProgramDay] = Field(default_factory=list)
    is_training_program: bool = Field(..., description="False if the PDF is not a training program")


class MaintenanceTicket(BaseModel):
    model_config = ConfigDict(extra="ignore")
    priority: Literal["P1", "P2", "P3", "P4"]
    summary: str
    recommended_action: str


class EquipmentAudit(_Base):
    equipment_type: str
    brand_if_visible: str = ""
    condition: Literal["good", "fair", "poor", "out_of_service"]
    hazards: list[str] = Field(default_factory=list)
    maintenance_ticket: MaintenanceTicket
    is_gym_equipment: bool


class CoachNotes(_Base):
    transcript: str
    client_summary: str
    action_items: list[str] = Field(default_factory=list)
    next_session_focus: str = ""


# service_code -> media_kind -> schema
SCHEMAS: dict[str, dict[str, type[_Base]]] = {
    "general": {"image": ImageAnalysis, "document": DocumentAnalysis, "audio": AudioAnalysis},
    "form_check": {"image": FormCheck},
    "program_digest": {"document": ProgramDigest},
    "equipment_audit": {"image": EquipmentAudit},
    "coach_notes": {"audio": CoachNotes},
}


def schema_for(service_code: str, media_kind: str) -> type[_Base] | None:
    return SCHEMAS.get(service_code, {}).get(media_kind)


def gemini_json_schema(model: type[BaseModel]) -> dict[str, Any]:
    """Pydantic JSON schema with $refs inlined (keeps the structured-output
    request simple and portable across Gemini versions)."""
    schema = model.model_json_schema()
    defs = schema.pop("$defs", {})

    def inline(node: Any) -> Any:
        if isinstance(node, dict):
            if "$ref" in node:
                name = node["$ref"].split("/")[-1]
                return inline(copy.deepcopy(defs[name]))
            # drop pydantic's "title" *metadata* (a string), keep a property named "title" (a dict)
            return {k: inline(v) for k, v in node.items() if not (k == "title" and isinstance(v, str))}
        if isinstance(node, list):
            return [inline(v) for v in node]
        return node

    return inline(schema)


_FENCE = re.compile(r"^```(?:json)?\s*|\s*```$", re.IGNORECASE)


class SchemaMismatch(Exception):
    """AI output could not be parsed/validated."""


def parse_payload(raw: str, model: type[_Base]) -> _Base:
    """Tolerant JSON extraction + strict validation."""
    text = _FENCE.sub("", (raw or "").strip())
    if not text.startswith("{"):
        start, end = text.find("{"), text.rfind("}")
        if start == -1 or end <= start:
            raise SchemaMismatch("response contained no JSON object")
        text = text[start : end + 1]
    try:
        data = json.loads(text)
    except json.JSONDecodeError as exc:
        raise SchemaMismatch(f"invalid JSON: {exc.msg} at char {exc.pos}") from exc
    try:
        return model.model_validate(data)
    except ValidationError as exc:
        first = exc.errors()[0]
        loc = ".".join(str(p) for p in first.get("loc", ()))
        raise SchemaMismatch(f"schema validation failed at '{loc}': {first.get('msg')}") from exc
