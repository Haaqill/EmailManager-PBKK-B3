"""Antarmuka LLMClient (kontrak 1, final).

Implementasi nyata:
- app/llm/campus.py → CampusLLM (M1, A)
- app/llm/mock.py   → MockLLM   (M1, A)
"""
from __future__ import annotations

from typing import Protocol

from app.contracts import LLMResponse, LLMUnavailableError, LLMOutputError

__all__ = [
    "LLMClient",
    "LLMResponse",
    "LLMUnavailableError",
    "LLMOutputError",
    "make_llm",
]


class LLMClient(Protocol):
    """Protokol yang harus dipenuhi CampusLLM dan MockLLM.

    Kontrak:
    - Satu fungsi sync: call_llm(messages, tools) -> LLMResponse
    - Format internal selalu OpenAI Chat Completions
    - Raise LLMUnavailableError jika server mati setelah retry
    - Raise LLMOutputError jika output tetap rusak setelah 2 koreksi
    """

    def call_llm(
        self, messages: list[dict], tools: list[dict] | None = None
    ) -> LLMResponse: ...
    

def make_llm(config=None) -> LLMClient:
    """LLMClient sesuai LLM_BACKEND: campus → CampusLLM, mock → DatasetLLM (jawaban dari dataset)."""
    from app.config import get_config

    cfg = config or get_config()
    if cfg.llm_backend == "campus" and cfg.providers:
        return _make_fallback(cfg)
    if cfg.llm_backend == "campus":
        from app.llm.campus import CampusLLM

        return CampusLLM(cfg)
    from app.llm.mock import DatasetLLM

    return DatasetLLM(cfg.eval_dataset_path)


def _make_fallback(cfg) -> LLMClient:
    """Satu CampusLLM (klien OpenAI-compatible) per provider di LLM_PROVIDERS."""
    from dataclasses import replace

    from app.llm.campus import CampusLLM
    from app.llm.fallback import FallbackLLM

    chain = []
    for i, p in enumerate(cfg.providers):
        provider_cfg = replace(
            cfg, llm_base_url=p.base_url, llm_api_key=p.api_key, llm_model=p.model,
            llm_tool_mode=p.tool_mode, llm_timeout_s=p.timeout_s, providers=(),
        )
        chain.append((p.name, CampusLLM(
            provider_cfg, provider=p.name, retry_on_timeout=i == len(cfg.providers) - 1,
        )))
    return FallbackLLM(chain)
