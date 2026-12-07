# Bekukan agen Python menjadi folder extras/agim-agent untuk installer NativePHP.
#
# Jalankan dari folder gmail-agent:  powershell -ExecutionPolicy Bypass -File build_agent.ps1
# Syarat: .venv sudah dibuat dan credentials.json (OAuth client Desktop) ada di folder ini.
# Hasilnya ikut terpasang di laptop pengguna; kunci LLM dan .env TIDAK ikut.
$ErrorActionPreference = 'Stop'
Set-Location $PSScriptRoot

$python = Join-Path $PSScriptRoot '.venv\Scripts\python.exe'
if (-not (Test-Path $python)) { throw '.venv belum ada. Buat dulu: py -3.13 -m venv .venv' }
if (-not (Test-Path 'credentials.json')) { throw 'credentials.json (OAuth client Desktop) belum ada di folder gmail-agent.' }

& $python -m pip install --quiet -r requirements-build.txt
if ($LASTEXITCODE -ne 0) { throw 'pip install gagal.' }

$dist = Join-Path $PSScriptRoot '..\extras'
$work = Join-Path $PSScriptRoot 'build\pyinstaller'

& $python -m PyInstaller agim_agent.py `
    --noconfirm --clean --onedir --noconsole `
    --name agim-agent `
    --distpath $dist --workpath $work --specpath $work `
    --collect-submodules uvicorn `
    --collect-submodules keyring `
    --hidden-import win32ctypes.core `
    --exclude-module streamlit `
    --exclude-module pytest
if ($LASTEXITCODE -ne 0) { throw 'PyInstaller gagal.' }

Copy-Item credentials.json (Join-Path $dist 'agim-agent\credentials.json') -Force
Write-Host "Selesai: $(Resolve-Path (Join-Path $dist 'agim-agent'))"
