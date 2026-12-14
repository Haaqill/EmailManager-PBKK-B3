"""Skema request dan response server agen."""
from __future__ import annotations

from typing import Literal

from pydantic import BaseModel, ConfigDict, Field, StrictBool, StrictInt


class _RequestModel(BaseModel):
    model_config = ConfigDict(extra="forbid")


class BatchFilters(_RequestModel):
    max_results: StrictInt = Field(default=10, ge=1, le=10)


class StartBatchRequest(_RequestModel):
    filters: BatchFilters = Field(default_factory=BatchFilters)


ItemAction = Literal["label_only", "archive", "draft_reply", "trash"]


class ExecuteDecision(_RequestModel):
    item_id: str = Field(min_length=1)
    decision: Literal["approve", "reject"]
    edited_draft_body: str | None = Field(default=None, max_length=10_000)
    confirmed_trash: StrictBool | None = None
    # Aksi pengganti pilihan pengguna (hanya untuk approve). Tanpa field ini, aksi usulan
    # agen yang dijalankan.
    action: ItemAction | None = None
    # Hanya untuk action draft_reply: arsipkan thread setelah draf dibuat.
    also_archive: StrictBool | None = None


class ExecuteBatchRequest(_RequestModel):
    plan_version: StrictInt = Field(ge=1)
    decisions: list[ExecuteDecision]


class BeginLoginRequest(_RequestModel):
    # Alamat yang disarankan ke Google agar akun itu langsung terpilih. Hanya petunjuk:
    # pengguna tetap bisa memilih akun lain di halaman Google.
    login_hint: str | None = Field(
        default=None, max_length=254, pattern=r"^[^@\s]+@[^@\s]+$"
    )


class AuthStatusResponse(BaseModel):
    status: Literal["connected", "not_connected", "expired"]
    # Hanya saat connected dan alamatnya diketahui; dipakai Laravel untuk tautan "Buka di Gmail".
    email: str | None = None


class BeginLoginResponse(BaseModel):
    auth_url: str
