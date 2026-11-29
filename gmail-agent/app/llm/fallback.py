"""FallbackLLM: mencoba provider LLM berurutan (mis. Senopati lalu Ollama).

Hanya LLMUnavailableError yang memicu perpindahan. Output rusak (LLMOutputError) berarti
server hidup, jadi tidak dipindah.

Perpindahan bersifat menetap selama objek ini hidup (satu objek per batch di server agen),
sehingga provider yang mati tidak ditunggu lagi untuk setiap email.
"""
from __future__ import annotations

import logging
from typing import Any, Sequence

from app.contracts import LLMClient, LLMResponse, LLMUnavailableError

logger = logging.getLogger("gmail_agent.llm.fallback")


class FallbackLLM:
    """LLMClient di atas daftar (nama_provider, klien), sesuai urutan prioritas."""

    def __init__(self, providers: Sequence[tuple[str, LLMClient]]) -> None:
        if not providers:
            raise ValueError("Minimal satu provider LLM.")
        self._providers = list(providers)
        self._current = 0
        self._used: dict[tuple[str, str, bool], None] = {}

    @property
    def used_models(self) -> list[dict[str, Any]]:
        return [{"provider": p, "model": m, "fallback": f} for p, m, f in self._used]

    def call_llm(
        self, messages: list[dict], tools: list[dict] | None = None
    ) -> LLMResponse:
        failures: list[str] = []
        index = self._current
        while True:
            name, client = self._providers[index]
            try:
                response = client.call_llm(messages, tools)
            except LLMUnavailableError as exc:
                failures.append(f"{name}: {exc}")
                if index + 1 >= len(self._providers):
                    raise LLMUnavailableError(
                        "Semua provider LLM tidak tersedia. " + " | ".join(failures)
                    ) from None
                index += 1
                self._current = index
                logger.warning("Provider %s tidak tersedia; pindah ke %s.",
                               name, self._providers[index][0])
                continue
            self._used[(name, response.usage.model, index > 0)] = None
            return response
