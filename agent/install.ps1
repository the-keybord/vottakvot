# Install the TikTak global Antigravity skill on Windows
$ErrorActionPreference = "Stop"

$scriptDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$destDir = Join-Path $env:USERPROFILE ".gemini\config\skills\tiktak-deploy"
$destScripts = Join-Path $destDir "scripts"

New-Item -ItemType Directory -Force -Path $destScripts | Out-Null
Copy-Item -Force (Join-Path $scriptDir "SKILL.md") (Join-Path $destDir "SKILL.md")
Copy-Item -Force (Join-Path $scriptDir "tiktak.py") (Join-Path $destScripts "tiktak.py")

Write-Host "Installed TikTak global skill to: $destDir" -ForegroundColor Green
Write-Host ""
Write-Host "Next step (one-time login):" -ForegroundColor Cyan
Write-Host "  1. Open your TikTak Professor Dashboard -> click 'Agent API' -> Generate Key"
Write-Host "  2. Run:"
Write-Host "     python `"$destScripts\tiktak.py`" login --url https://tik.tak.md --key tk_live_YOUR_KEY"
