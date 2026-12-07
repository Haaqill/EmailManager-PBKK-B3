"""Titik masuk agen untuk aplikasi desktop (dibekukan dengan PyInstaller, lihat build_agent.ps1).

Konfigurasi datang dari environment yang diisi Laravel (App\Services\Agent\AgentProcess);
tidak ada .env di folder aplikasi terpasang.
"""
from __future__ import annotations

import os
import sys

# Build tanpa jendela konsol bisa berjalan tanpa stdout/stderr; logger uvicorn butuh keduanya.
for _name in ("stdout", "stderr"):
    if getattr(sys, _name) is None:
        setattr(sys, _name, open(os.devnull, "w", encoding="utf-8"))

from app.server.__main__ import main  # noqa: E402

if __name__ == "__main__":
    main()
