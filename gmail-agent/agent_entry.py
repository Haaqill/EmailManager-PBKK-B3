"""Titik masuk agen untuk PyInstaller (agim-agent.exe)."""
from multiprocessing import freeze_support

from app.server.__main__ import main

if __name__ == "__main__":
    freeze_support()
    main()
