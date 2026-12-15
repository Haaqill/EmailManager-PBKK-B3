# Bangun agen Python menjadi agent-dist/agim-agent/agim-agent.exe.
# Jalankan dari folder gmail-agent/ dengan venv aktif:  .\build_agent.ps1
$ErrorActionPreference = "Stop"
pip install pyinstaller

$out = Join-Path $PSScriptRoot "..\agent-dist"
if (Test-Path $out) { Remove-Item $out -Recurse -Force }

pyinstaller agent_entry.py `
  --name agim-agent `
  --onedir --noconfirm --console `
  --distpath $out `
  --workpath (Join-Path $env:TEMP "agim-agent-build") `
  --specpath (Join-Path $env:TEMP "agim-agent-build") `
  --paths $PSScriptRoot `
  --collect-submodules app `
  --collect-all langgraph `
  --collect-all langgraph_checkpoint `
  --collect-data googleapiclient `
  --collect-submodules uvicorn `
  --hidden-import keyring.backends.Windows `
  --hidden-import win32timezone `
  --exclude-module streamlit

# credentials.json (OAuth client "Desktop app") ikut diletakkan di samping exe.
$cred = Join-Path $PSScriptRoot "credentials.json"
if (-not (Test-Path $cred)) { throw "credentials.json tidak ada di gmail-agent/." }
Copy-Item $cred (Join-Path $out "agim-agent\credentials.json")

Write-Host "Selesai: $out\agim-agent\agim-agent.exe"
