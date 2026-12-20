"""Baca dan validasi .env. Gagal cepat dengan pesan jelas.

Dua pintu masuk:
- load_config() / get_config(): konfigurasi lengkap untuk aplikasi (6 variabel LLM_*).
- load_endpoint_config(): hanya endpoint (URL, key, model) untuk smoke_test_llm.py,
  karena LLM_API_STYLE dan LLM_TOOL_MODE justru ditentukan dari hasil smoke test.
"""
from __future__ import annotations
import logging
import math
import os
import re
from dataclasses import dataclass, field
from functools import lru_cache
from pathlib import Path
from typing import Literal
from urllib.parse import urlparse
from dotenv import load_dotenv

_env_before_dotenv = set(os.environ)
load_dotenv()
# Key yang ada di os.environ hanya karena load_dotenv() di atas, bukan environment asli.
# load_endpoint_config tidak boleh membiarkan key ini menimpa --env-file pilihan pemanggil.
_DOTENV_ONLY_KEYS = frozenset(set(os.environ) - _env_before_dotenv)

PROJECT_DIR = Path(__file__).resolve().parents[1]
DEFAULT_ENV_FILE = PROJECT_DIR / ".env"
LOOPBACK_HOSTS = ("localhost", "127.0.0.1", "::1")


class ConfigError(ValueError):
    """Konfigurasi tidak lengkap atau tidak valid."""

Backend = Literal["mock", "campus"]
ApiStyle = Literal["openai", "ollama"]
ToolMode = Literal["native", "json"]

PROVIDER_NAMES = ("senopati", "ollama")
OLLAMA_DEFAULT_URL = "http://127.0.0.1:11434/v1"
OLLAMA_DEFAULT_TIMEOUT_S = "300"   # model lokal di laptop jauh lebih lambat daripada gateway


@dataclass(frozen=True)
class ProviderConfig:
    """Satu provider di LLM_PROVIDERS. API key tidak pernah ikut tercetak."""

    name: str
    base_url: str
    api_key: str = field(repr=False)
    model: str
    tool_mode: ToolMode
    timeout_s: float


@dataclass(frozen=True)
class Config:
    llm_backend: Backend
    llm_api_style: ApiStyle
    llm_tool_mode: ToolMode
    llm_base_url: str
    llm_api_key: str
    llm_model: str
    eval_dataset_path: str
    llm_timeout_s: float = 120.0   # per permintaan; qwen3 bisa lambat saat gateway ramai
    # Kosong bila LLM_PROVIDERS tidak diisi (satu endpoint dari LLM_BASE_URL dkk.).
    providers: tuple[ProviderConfig, ...] = ()

def _require(name: str) -> str:
    v = os.getenv(name, "").strip()
    if not v:
        raise ConfigError(f"{name} kosong di .env. Lihat .env.example.")
    return v

def _timeout(raw: str) -> float:
    try:
        value = float(raw)
        if not math.isfinite(value) or value <= 0:
            raise ValueError
    except ValueError:
        raise ConfigError(f"LLM_TIMEOUT_S harus angka positif, bukan {raw!r}") from None
    return value

def _choice(name: str, allowed: set[str]) -> str:
    v = _require(name)
    if v not in allowed:
        raise ConfigError(f"{name}={v!r} tidak dikenal. Pilihan: {sorted(allowed)}")
    return v

def _env(*names: str, default: str = "") -> str:
    """Nilai pertama yang terisi dari `names`."""
    for name in names:
        value = os.getenv(name, "").strip()
        if value:
            return value
    return default


def _check_url(name: str, url: str) -> str:
    parsed = urlparse(url)
    if "@" in parsed.netloc:
        raise ConfigError(f"{name} tidak boleh berisi user:password@; taruh kredensial di kolom kunci.")
    if parsed.scheme not in ("http", "https") or not parsed.netloc:
        raise ConfigError(f"{name} bukan URL http(s) yang valid.")
    if parsed.scheme == "http" and parsed.hostname not in LOOPBACK_HOSTS:
        raise ConfigError(f"{name} memakai http tanpa enkripsi ke host non-lokal; pakai https.")
    return url


def _provider(name: str, tool_mode: ToolMode) -> ProviderConfig:
    if name == "senopati":
        # LLM_BASE_URL dkk. tetap dibaca agar .env lama tidak perlu ditulis ulang.
        url = _env("LLM_SENOPATI_URL", "LLM_BASE_URL")
        key = _env("LLM_SENOPATI_KEY", "LLM_API_KEY")
        model = _env("LLM_SENOPATI_MODEL", "LLM_MODEL")
        missing = [n for n, v in (("LLM_SENOPATI_URL", url), ("LLM_SENOPATI_KEY", key),
                                  ("LLM_SENOPATI_MODEL", model)) if not v]
        if missing:
            raise ConfigError(f"Provider senopati belum lengkap: {', '.join(missing)}")
        return ProviderConfig(
            name=name, base_url=_check_url("LLM_SENOPATI_URL", url), api_key=key,
            model=model, tool_mode=tool_mode,
            timeout_s=_timeout(_env("LLM_SENOPATI_TIMEOUT_S", "LLM_TIMEOUT_S", default="120")),
        )

    model = _env("LLM_OLLAMA_MODEL")
    if not model:
        raise ConfigError("Provider ollama belum lengkap: LLM_OLLAMA_MODEL")
    mode = _env("LLM_OLLAMA_TOOL_MODE", default="native")
    if mode not in ("native", "json"):
        raise ConfigError(f"LLM_OLLAMA_TOOL_MODE={mode!r} tidak dikenal.")
    return ProviderConfig(
        name=name,
        base_url=_check_url("LLM_OLLAMA_URL", _env("LLM_OLLAMA_URL", default=OLLAMA_DEFAULT_URL)),
        api_key="ollama",   # Ollama tidak memeriksa kunci; nilai ini bukan rahasia
        model=model,
        tool_mode=mode,
        timeout_s=_timeout(_env("LLM_OLLAMA_TIMEOUT_S", default=OLLAMA_DEFAULT_TIMEOUT_S)),
    )


def _providers(tool_mode: ToolMode) -> tuple[ProviderConfig, ...]:
    names = [n.strip().lower() for n in os.getenv("LLM_PROVIDERS", "").split(",") if n.strip()]
    unknown = [n for n in names if n not in PROVIDER_NAMES]
    if unknown:
        raise ConfigError(f"LLM_PROVIDERS memuat nama tidak dikenal: {', '.join(unknown)}. "
                          f"Pilihan: {', '.join(PROVIDER_NAMES)}")
    valid: list[ProviderConfig] = []
    skipped: list[tuple[str, ConfigError]] = []
    for name in dict.fromkeys(names):
        try:
            valid.append(_provider(name, tool_mode))
        except ConfigError as exc:
            skipped.append((name, exc))
    if not valid and skipped:
        raise skipped[0][1]
    # Provider yang belum lengkap (mis. Senopati tanpa kunci) dilewati selama masih ada provider
    # lain, supaya Ollama tetap menjadi cadangan alih-alih seluruh rantai gagal.
    for name, exc in skipped:
        logging.getLogger("gmail_agent.config").warning("Provider %s dilewati: %s", name, exc)
    return tuple(valid)


def load_config() -> Config:
    backend = _choice("LLM_BACKEND", {"mock", "campus"})
    api_style = _choice("LLM_API_STYLE", {"openai", "ollama"})
    tool_mode = _choice("LLM_TOOL_MODE", {"native", "json"})

    eval_path = os.getenv("EVAL_DATASET_PATH", "eval/dataset.json").strip() or (
        "eval/dataset.json"
    )
    timeout_s = _timeout(os.getenv("LLM_TIMEOUT_S", "").strip() or "120")

    if backend == "campus":
        providers = _providers(tool_mode)
        if providers:
            first = providers[0]
            return Config(
                llm_backend=backend,
                llm_api_style=api_style,
                llm_tool_mode=first.tool_mode,
                llm_base_url=first.base_url,
                llm_api_key=first.api_key,
                llm_model=first.model,
                eval_dataset_path=eval_path,
                llm_timeout_s=first.timeout_s,
                providers=providers,
            )
        return Config(
            llm_backend=backend,
            llm_api_style=api_style,
            llm_tool_mode=tool_mode,
            llm_base_url=_require("LLM_BASE_URL"),
            llm_api_key=_require("LLM_API_KEY"),
            llm_model=_require("LLM_MODEL"),
            eval_dataset_path=eval_path,
            llm_timeout_s=timeout_s,
        )
    
    # backend=mock: URL/key/model boleh kosong
    return Config(
        llm_backend=backend,
        llm_api_style=api_style,
        llm_tool_mode=tool_mode,
        llm_base_url=os.getenv("LLM_BASE_URL", "").strip(),
        llm_api_key=os.getenv("LLM_API_KEY", "").strip(),
        llm_model=os.getenv("LLM_MODEL", "mock").strip() or "mock",
        eval_dataset_path=eval_path,
        llm_timeout_s=timeout_s,
    )

@lru_cache(maxsize=1)
def get_config() -> Config:
    """Versi cached dari load_config().

    Dipakai oleh modul yang butuh config berulang (mis. client).
    Di tes, panggil get_config.cache_clear() sebelum monkeypatch env.
    """
    return load_config()


# ---------- konfigurasi endpoint (smoke test, transport HTTP) ----------

_ENDPOINT_KEYS = ("LLM_BASE_URL", "LLM_API_KEY", "LLM_MODEL")

_EXPORT_RE = re.compile(r"^export\s+")


def _parse_value(value: str) -> str:
    """Nilai .env: `"..."` (escape \\" dan \\n diproses), `'...'` apa adanya, atau polos.
    Komentar ` #...` di belakang nilai diabaikan."""
    value = value.strip()
    if value[:1] in ("'", '"'):
        quote = value[0]
        out, i = [], 1
        while i < len(value):
            ch = value[i]
            if quote == '"' and ch == "\\" and i + 1 < len(value):
                nxt = value[i + 1]
                out.append({"n": "\n", "t": "\t"}.get(nxt, nxt))
                i += 2
                continue
            if ch == quote:
                return "".join(out)         # sisa baris (komentar) diabaikan
            out.append(ch)
            i += 1
        return value                         # kutip tidak ditutup: pakai apa adanya
    hash_pos = re.search(r"\s#", value)
    return value[:hash_pos.start()].rstrip() if hash_pos else value


def _parse_env_file(path: Path) -> dict[str, str]:
    """Parser .env minimal (KEY=VALUE, komentar #, kutip, `export` opsional, BOM, CRLF).

    Dipakai karena dotenv_values gagal pada .env ber-BOM (Notepad Windows)
    dan `export<TAB>KEY=...`.
    """
    values: dict[str, str] = {}
    if not path.is_file():
        return values
    for raw in path.read_text(encoding="utf-8-sig").splitlines():
        line = _EXPORT_RE.sub("", raw.strip())
        if not line or line.startswith("#") or "=" not in line:
            continue
        key, _, value = line.partition("=")
        key = key.strip()
        if key:
            values[key] = _parse_value(value)
    return values


def _mask(secret: str) -> str:
    if not secret:
        return "<kosong>"
    if len(secret) <= 8:
        return "****"
    return f"{secret[:3]}…{secret[-2:]} ({len(secret)} karakter)"


@dataclass(frozen=True)
class LLMConfig:
    """Endpoint LLM saja. API key tidak pernah ikut tercetak (repr dimasking)."""

    base_url: str
    api_key: str = field(repr=False)
    model: str
    timeout_s: float = 60.0
    # Embedding (Fase 4) opsional; kosong berarti belum tersedia.
    embedding_model: str | None = None

    @property
    def chat_completions_url(self) -> str:
        """URL endpoint OpenAI-compatible.

        LLM_BASE_URL boleh diisi `https://host/v1` (gaya SDK OpenAI) atau
        langsung URL lengkap yang berakhir `/chat/completions`.
        """
        base = self.base_url.rstrip("/")
        if base.endswith("/chat/completions"):
            return base
        return f"{base}/chat/completions"

    @property
    def masked_key(self) -> str:
        return _mask(self.api_key)

    def describe(self) -> str:
        parsed = urlparse(self.base_url)
        host = parsed.hostname or self.base_url
        safe_url = self.base_url
        if parsed.username or parsed.password:   # jangan cetak user:password@ di URL
            safe_url = parsed._replace(netloc=parsed.netloc.rsplit("@", 1)[-1]).geturl()
        lines = [
            f"Base URL : {safe_url} (host: {host})",
            f"Endpoint : {self.chat_completions_url}",
            f"Model    : {self.model}",
            f"API key  : {self.masked_key}",
            f"Timeout  : {self.timeout_s:g} detik",
            f"Embedding: {self.embedding_model or '(belum diatur)'}",
        ]
        return "\n".join(lines)


def load_endpoint_config(env_file: str | os.PathLike | None = DEFAULT_ENV_FILE,
                         environ: dict[str, str] | None = None) -> LLMConfig:
    """Muat endpoint LLM. Variabel environment menimpa nilai dari file .env."""
    file_values = _parse_env_file(Path(env_file)) if env_file else {}
    if environ is None:
        env = {k: v for k, v in os.environ.items() if k not in _DOTENV_ONLY_KEYS}
    else:
        env = environ
    merged = {**file_values, **{k: v for k, v in env.items() if k.startswith("LLM_")}}

    missing = [k for k in _ENDPOINT_KEYS if not merged.get(k, "").strip()]
    if missing:
        raise ConfigError(
            "Konfigurasi LLM belum lengkap. Isi di .env (salin dari .env.example): "
            + ", ".join(missing)
        )

    base_url = merged["LLM_BASE_URL"].strip()
    parsed = urlparse(base_url)
    if "@" in parsed.netloc:
        raise ConfigError("LLM_BASE_URL tidak boleh berisi user:password@; taruh kredensial di LLM_API_KEY.")
    if parsed.scheme not in ("http", "https") or not parsed.netloc:
        raise ConfigError(f"LLM_BASE_URL bukan URL http(s) yang valid: {base_url!r}")
    if parsed.scheme == "http" and parsed.hostname not in LOOPBACK_HOSTS:
        raise ConfigError(
            "LLM_BASE_URL memakai http tanpa enkripsi ke host non-lokal. "
            "Gunakan https agar API key dan isi email tidak terkirim polos."
        )

    timeout_raw = merged.get("LLM_TIMEOUT_S", "").strip() or "60"
    try:
        timeout_s = float(timeout_raw)
        if not math.isfinite(timeout_s) or timeout_s <= 0:
            raise ValueError
    except ValueError:
        raise ConfigError(f"LLM_TIMEOUT_S harus angka positif, bukan {timeout_raw!r}") from None

    api_key = merged["LLM_API_KEY"].strip()
    if any(ord(c) < 32 or ord(c) > 126 for c in api_key):
        raise ConfigError("LLM_API_KEY berisi spasi tersembunyi, baris baru, atau karakter non-ASCII; "
                          "salin ulang key-nya.")

    return LLMConfig(
        base_url=base_url,
        api_key=api_key,
        model=merged["LLM_MODEL"].strip(),
        timeout_s=timeout_s,
        embedding_model=merged.get("LLM_EMBEDDING_MODEL", "").strip() or None,
    )


if __name__ == "__main__":
    try:
        print(load_endpoint_config().describe())
    except ConfigError as exc:
        raise SystemExit(f"[config] {exc}")
