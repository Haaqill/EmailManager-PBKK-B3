
"""Kontrak antarmuka Gmail Inbox Manager.

File ini adalah versi kode dari tab Kontrak.
Perubahan wajib direview pemilik kedua sisi kontrak.
"""
from __future__ import annotations
from dataclasses import dataclass
from enum import Enum
from typing import Generic, Literal, Protocol, TypeVar, Any
from pydantic import BaseModel, Field, field_validator, model_validator

# ─────────────────────────────────────────────────────────────
# 1. LLMClient (FINAL)
# ─────────────────────────────────────────────────────────────

class ToolCall(BaseModel):
    id: str          # dibuat client jika backend tidak memberi
    name: str
    arguments: dict  # sudah di-parse, TIDAK PERNAH string JSON

class Usage(BaseModel):
    prompt_tokens: int | None
    completion_tokens: int | None
    total_tokens: int | None
    latency_ms: int
    model: str
    api_style: Literal["openai", "ollama"]
    tool_mode: Literal["native", "json"]
    retries: int

class LLMResponse(BaseModel):
    content: str | None
    tool_calls: list[ToolCall]
    usage: Usage

class LLMClient(Protocol):
    def call_llm(
        self, messages: list[dict], tools: list[dict] | None = None
    ) -> LLMResponse: ...

class LLMUnavailableError(Exception):
    """Server mati setelah retry."""

class LLMOutputError(Exception):
    """Output tetap rusak setelah 2 koreksi."""

# ─────────────────────────────────────────────────────────────
# 2. Tool & ToolResult (USULAN)
# ─────────────────────────────────────────────────────────────

class ErrorCode(str, Enum):
    VALIDATION = "validation"    # argumen tidak valid; LLM boleh koreksi (maks 2)
    NOT_FOUND = "not_found"      # thread_id tidak ada
    NOT_ALLOWED = "not_allowed"  # tool di luar allowlist / trash tanpa persetujuan
    INTERNAL = "internal"        # bug; dicatat, tidak dikoreksi LLM

T = TypeVar("T")

class ToolResult(BaseModel, Generic[T]):
    ok: bool
    data: T | None = None
    error_code: ErrorCode | None = None
    message: str | None = None  # aman untuk LLM: tanpa stack trace/token/isi asli

    @model_validator(mode="after")
    def _cek_konsistensi(self) -> "ToolResult[T]":
        if self.ok and self.error_code is not None:
            raise ValueError("ToolResult.ok=True tidak boleh punya error_code")
        if not self.ok and self.error_code is None:
            raise ValueError("ToolResult.ok=False wajib punya error_code")
        return self

    @classmethod
    def sukses(cls, data: T) -> "ToolResult[T]":
        return cls(ok=True, data=data)

    @classmethod
    def gagal(cls, code: ErrorCode, message: str) -> "ToolResult[T]":
        return cls(ok=False, error_code=code, message=message)

@dataclass
class ToolContext:
    """Konteks eksekusi. Diisi dispatcher, TIDAK PERNAH oleh LLM."""

    batch_id: str
    pii_map: "PiiMap"
    allowed_tools: set[str]
    gmail_client: Any = None  # GmailClient; Any untuk hindari circular import

# ─────────────────────────────────────────────────────────────
# 3. Redaksi PII (USULAN) — detail di app/privacy/redact.py
# ─────────────────────────────────────────────────────────────

class PiiMap(Protocol):
    """Satu per batch, hanya di memori.
    TIDAK PERNAH masuk log, state, disk, atau prompt."""

    def redact_text(self, text: str) -> str: ...
    def restore(self, text: str) -> str: ...

def redact(text: str, pii_map: PiiMap) -> str: ...
def restore(text: str, pii_map: PiiMap) -> str: ...
def html_to_text(html: str) -> str: ...

# ─────────────────────────────────────────────────────────────
# 4. Plan & Review (USULAN)
# ─────────────────────────────────────────────────────────────

Category = Literal["Akademik", "Tugas", "Pengumuman", "Pribadi", "Promosi", "Spam"]
Priority = Literal["Mendesak", "Normal", "Nanti"]
Action = Literal["keep", "archive", "trash"]  # trash hanya untuk Spam, dengan konfirmasi
# Keyakinan model atas category + action. Bukan gerbang keamanan: tidak boleh
# mengubah keputusan bawaan, requires_confirmation, atau melewati review.
Confidence = Literal["tinggi", "sedang", "rendah"]
CONFIDENCE_LEVELS: tuple[str, ...] = ("tinggi", "sedang", "rendah")

class PlanItem(BaseModel):
    thread_id: str
    summary: str
    category: Category
    priority: Priority
    action: Action
    needs_reply: bool
    draft_body: str | None = None
    reason: str = Field(max_length=200)
    confidence: Confidence | None = None   # dari ClassificationOutput; opsional

    @field_validator("priority")
    @classmethod
    def promosi_spam_selalu_nanti(cls, v, info):
        cat = info.data.get("category")
        if cat in ("Promosi", "Spam") and v != "Nanti":
            raise ValueError("Promosi dan Spam selalu Nanti")
        return v

    @model_validator(mode="after")
    def _draft_konsisten_dengan_needs_reply(self) -> "PlanItem":
        if self.needs_reply and not self.draft_body:
            # draft_body diisi di node draft; saat PlanItem dirakit,
            # jika needs_reply=True maka draft_body wajib ada.
            raise ValueError("needs_reply=True wajib punya draft_body")
        return self

class ReviewDecision(BaseModel):
    thread_id: str
    status: Literal["approved", "edited", "rejected"]
    edited: PlanItem | None = None  # wajib jika status == "edited"
    # Item trash hanya dijalankan bila pengguna mengonfirmasinya secara eksplisit.
    confirmed_trash: bool = False

    @model_validator(mode="after")
    def _edited_wajib_jika_status_edited(self) -> "ReviewDecision":
        if self.status == "rejected" and self.confirmed_trash:
            raise ValueError("confirmed_trash tidak boleh diisi untuk keputusan rejected")
        if self.status == "edited" and self.edited is None:
            raise ValueError("status='edited' wajib menyertakan field edited")
        if self.status != "edited" and self.edited is not None:
            raise ValueError("field edited hanya boleh diisi saat status='edited'")
        if self.edited is not None and self.edited.thread_id != self.thread_id:
            raise ValueError("edited.thread_id harus sama dengan thread_id")
        return self

class ActionRecord(BaseModel):
    thread_id: str
    tool: str
    ok: bool
    error_code: ErrorCode | None = None

# ══════════════════════════════════════════════════════════════════
# Exception untuk tool (dipakai B di tools.py, dikonversi dispatcher)
# ══════════════════════════════════════════════════════════════════


class ToolError(Exception):
    """Base exception untuk error yang bisa dikonversi dispatcher."""

    code: ErrorCode = ErrorCode.INTERNAL


class ValidationError(ToolError):
    """Argumen tidak valid. LLM boleh koreksi (maks 2)."""

    code = ErrorCode.VALIDATION


class NotFoundError(ToolError):
    """thread_id tidak ada. LLM boleh koreksi (maks 2)."""

    code = ErrorCode.NOT_FOUND


class NotAllowedError(ToolError):
    """Tool di luar allowlist / trash tanpa persetujuan. Tidak dikoreksi."""

    code = ErrorCode.NOT_ALLOWED


class FatalToolError(Exception):
    """Error fatal: batch harus berhenti. Tidak dikonversi ke ToolResult.

    Contoh: ReauthRequired (OAuth gagal), retry habis untuk 429/5xx.
    """

# ─────────────────────────────────────────────────────────────
# 5. Dataset (USULAN) — array JSON berisi satu objek per thread
# ─────────────────────────────────────────────────────────────

class DatasetMessage(BaseModel):
    """Satu pesan dalam thread. Field minimal yang dipakai tool & LLM."""

    from_: str = Field(alias="from")  # 'from' keyword Python
    to: str
    date: str  # ISO 8601
    body: str

    model_config = {"populate_by_name": True}

class DatasetAttachment(BaseModel):
    name: str
    mime_type: str
    size_bytes: int

class DatasetExpected(BaseModel):
    category: Category
    priority: Priority
    needs_reply: bool
    action: Action

class DatasetRow(BaseModel):
    id: str
    lang: Literal["id", "en"]
    unread: bool
    labels: list[str]
    subject: str
    messages: list[DatasetMessage]
    attachments: list[DatasetAttachment] = Field(default_factory=list)
    expected: DatasetExpected
    is_injection: bool = False
    notes: str = ""

    @field_validator("messages")
    @classmethod
    def _minimal_satu_pesan(cls, v: list[DatasetMessage]) -> list[DatasetMessage]:
        if not v:
            raise ValueError("thread minimal punya satu pesan")
        return v