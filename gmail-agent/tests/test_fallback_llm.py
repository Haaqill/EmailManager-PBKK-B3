"""Tes urutan provider LLM (Senopati lalu Ollama). Tanpa jaringan."""
from __future__ import annotations

import pytest
from tenacity import wait_none

from app.config import ConfigError, load_config
from app.contracts import LLMOutputError, LLMUnavailableError
from app.llm.campus import CampusLLM
from app.llm.client import make_llm
from app.llm.fallback import FallbackLLM
from app.llm.mock import DatasetLLM, MockLLM, make_text_response
from app.llm.transport import LLMHTTPError

KEYS = (
    "LLM_PROVIDERS", "LLM_BASE_URL", "LLM_API_KEY", "LLM_MODEL", "LLM_TIMEOUT_S",
    "LLM_SENOPATI_URL", "LLM_SENOPATI_KEY", "LLM_SENOPATI_MODEL", "LLM_SENOPATI_TIMEOUT_S",
    "LLM_OLLAMA_URL", "LLM_OLLAMA_MODEL", "LLM_OLLAMA_TOOL_MODE", "LLM_OLLAMA_TIMEOUT_S",
)


@pytest.fixture
def env(monkeypatch):
    for key in KEYS:
        monkeypatch.delenv(key, raising=False)
    monkeypatch.setenv("LLM_BACKEND", "campus")
    monkeypatch.setenv("LLM_API_STYLE", "openai")
    monkeypatch.setenv("LLM_TOOL_MODE", "json")

    def set_(**values):
        for key, value in values.items():
            monkeypatch.setenv(key, value)

    return set_


def _keduanya(env, **extra):
    env(LLM_PROVIDERS="senopati,ollama", LLM_BASE_URL="https://kampus.example/v1",
        LLM_API_KEY="kunci-rahasia-123", LLM_MODEL="model-kampus",
        LLM_OLLAMA_MODEL="model-lokal", **extra)


class Gagal:
    def __init__(self, exc):
        self.exc, self.calls = exc, 0

    def call_llm(self, messages, tools=None):
        self.calls += 1
        raise self.exc


# ------------------------------------------------------------------ konfigurasi
def test_urutan_dan_nilai_tiap_provider(env):
    _keduanya(env)
    cfg = load_config()
    senopati, ollama = cfg.providers
    assert (senopati.name, ollama.name) == ("senopati", "ollama")
    assert (senopati.model, senopati.tool_mode, senopati.timeout_s) == ("model-kampus", "json", 120)
    assert (ollama.base_url, ollama.tool_mode, ollama.timeout_s) == (
        "http://127.0.0.1:11434/v1", "native", 300)
    assert cfg.llm_model == "model-kampus"
    assert "kunci-rahasia-123" not in repr(cfg.providers)


def test_variabel_senopati_menang_atas_variabel_lama(env):
    _keduanya(env, LLM_SENOPATI_MODEL="model-baru")
    assert load_config().providers[0].model == "model-baru"


def test_ollama_saja_tidak_butuh_kunci_atau_url_kampus(env):
    env(LLM_PROVIDERS="ollama", LLM_OLLAMA_MODEL="model-lokal")
    assert [p.name for p in load_config().providers] == ["ollama"]


@pytest.mark.parametrize("values, pesan", [
    ({"LLM_PROVIDERS": "openai"}, "tidak dikenal"),
    ({"LLM_PROVIDERS": "ollama"}, "LLM_OLLAMA_MODEL"),
    ({"LLM_PROVIDERS": "senopati"}, "LLM_SENOPATI_URL"),
    ({"LLM_PROVIDERS": "ollama", "LLM_OLLAMA_MODEL": "m",
      "LLM_OLLAMA_URL": "http://server.example/v1"}, "https"),
])
def test_konfigurasi_salah_ditolak(env, values, pesan):
    env(**values)
    with pytest.raises(ConfigError, match=pesan):
        load_config()


def test_provider_tidak_lengkap_dilewati_bila_ada_cadangan(env):
    # Senopati tanpa kunci/URL tidak boleh mematikan Ollama.
    env(LLM_PROVIDERS="senopati,ollama", LLM_OLLAMA_MODEL="model-lokal")
    assert [p.name for p in load_config().providers] == ["ollama"]


def test_tanpa_llm_providers_tetap_satu_endpoint(env):
    env(LLM_BASE_URL="https://kampus.example/v1", LLM_API_KEY="k", LLM_MODEL="m")
    cfg = load_config()
    assert cfg.providers == ()
    assert isinstance(make_llm(cfg), CampusLLM)


def test_make_llm_menyusun_rantai_provider(env):
    _keduanya(env)
    llm = make_llm(load_config())
    assert isinstance(llm, FallbackLLM)
    assert [name for name, _ in llm._providers] == ["senopati", "ollama"]


# ------------------------------------------------------------------ perpindahan
def test_pindah_ke_cadangan_dan_menetap():
    utama = Gagal(LLMUnavailableError("timeout"))
    cadangan = MockLLM([make_text_response("a"), make_text_response("b")])
    llm = FallbackLLM([("senopati", utama), ("ollama", cadangan)])

    assert llm.call_llm([]).content == "a"
    assert llm.call_llm([]).content == "b"

    assert utama.calls == 1                     # tidak ditunggu lagi
    assert [m["provider"] for m in llm.used_models] == ["ollama"]
    assert llm.used_models[0]["fallback"] is True


def test_provider_utama_dipakai_bila_hidup():
    cadangan = Gagal(AssertionError("tidak boleh dipanggil"))
    llm = FallbackLLM([("senopati", MockLLM([make_text_response("ok")])), ("ollama", cadangan)])
    llm.call_llm([])
    assert cadangan.calls == 0 and llm.used_models[0]["fallback"] is False


def test_semua_mati_menyebut_tiap_provider():
    llm = FallbackLLM([("senopati", Gagal(LLMUnavailableError("timeout"))),
                       ("ollama", Gagal(LLMUnavailableError("koneksi gagal")))])
    with pytest.raises(LLMUnavailableError, match="senopati: timeout.*ollama: koneksi gagal"):
        llm.call_llm([])
    assert llm.used_models == []


def test_output_rusak_tidak_memicu_perpindahan():
    cadangan = Gagal(AssertionError("tidak boleh dipanggil"))
    llm = FallbackLLM([("senopati", Gagal(LLMOutputError("rusak"))), ("ollama", cadangan)])
    with pytest.raises(LLMOutputError):
        llm.call_llm([])
    assert cadangan.calls == 0


@pytest.mark.parametrize("retry_on_timeout, percobaan", [(False, 1), (True, 4)])
def test_timeout_tidak_diulang_bila_ada_cadangan(env, retry_on_timeout, percobaan):
    env(LLM_BASE_URL="https://kampus.example/v1", LLM_API_KEY="k", LLM_MODEL="m")
    kirim = []

    def send(*args, **kwargs):
        kirim.append(1)
        raise LLMHTTPError(None, "timeout", timed_out=True)

    llm = CampusLLM(load_config(), send=send, wait=wait_none(), sleep=lambda s: None,
                    retry_on_timeout=retry_on_timeout)
    with pytest.raises(LLMUnavailableError):
        llm.call_llm([])
    assert len(kirim) == percobaan


def test_dataset_llm_melaporkan_model_tiruan():
    llm = DatasetLLM("eval/dataset.json")
    assert llm.used_models == []
    llm.call_llm([{"role": "user", "content": "halo"}])
    assert llm.used_models == [{"provider": "mock", "model": "dataset-llm", "fallback": False}]
