"""Fixture bersama untuk semua tes agen."""
from __future__ import annotations

import os

import pytest

# Pengaturan provider berurutan (app/config.py). Nilainya bisa masuk ke os.environ lewat
# load_dotenv() dari gmail-agent/.env pengembang, atau dari .env Laravel di folder induk bila
# gmail-agent/.env tidak ada (nama variabelnya sama). Tes yang membutuhkannya mengisi sendiri.
_PROVIDER_PREFIXES = ("LLM_SENOPATI_", "LLM_OLLAMA_")


@pytest.fixture(autouse=True)
def _tanpa_provider_dari_env_lokal(monkeypatch):
    monkeypatch.delenv("LLM_PROVIDERS", raising=False)
    for key in list(os.environ):
        if key.startswith(_PROVIDER_PREFIXES):
            monkeypatch.delenv(key, raising=False)
