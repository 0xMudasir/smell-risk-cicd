<#
.SYNOPSIS
  Build the Smell Risk Dashboard Docker image and start it as a container.

.DESCRIPTION
  1. Checks that Docker is running.
  2. Builds the image from ./Dockerfile (Angular UI + Flask ML API).
  3. Removes any old container with the same name.
  4. Starts a new container on port 5000 and waits until /api/health answers.

  Then open http://localhost:5000 (dashboard) or http://localhost:5000/api/health.

.EXAMPLE
  .\docker-run.ps1            # build the image + create and start the container
  .\docker-run.ps1 -NoBuild   # reuse the last built image, recreate the container
  .\docker-run.ps1 -Stop      # stop and remove the container
#>
param(
    [switch]$NoBuild,
    [switch]$Stop
)

# Not 'Stop': docker writes build progress to stderr, which Windows PowerShell 5.1
# would turn into a terminating error. Exit codes are checked explicitly instead.
$ErrorActionPreference = 'Continue'

$Image     = 'smell-risk-dashboard:latest'
$Container = 'smell-risk-dashboard'
# Fixed: the production Angular build calls the API at http://localhost:5000.
$Port      = 5000

Set-Location -Path $PSScriptRoot

function Stop-WithError([string]$Message) {
    Write-Host $Message -ForegroundColor Red
    exit 1
}

function Remove-OldContainer {
    $existing = docker ps -a --filter "name=^/$Container$" --format '{{.ID}}'
    if ($existing) {
        Write-Host "Removing old container '$Container'..."
        docker rm -f $Container | Out-Null
    }
}

# --- Docker available? -------------------------------------------------------
if (-not (Get-Command docker -ErrorAction SilentlyContinue)) {
    Stop-WithError 'Docker is not installed or not on PATH. Install Docker Desktop first.'
}
docker info > $null 2>&1
if ($LASTEXITCODE -ne 0) {
    Stop-WithError 'Docker is not running. Start Docker Desktop, wait until it says "running", then run this script again.'
}

if ($Stop) {
    Remove-OldContainer
    Write-Host 'Container stopped and removed.'
    exit 0
}

# --- 1. Build the image ------------------------------------------------------
if (-not $NoBuild) {
    Write-Host "Building image '$Image' (the first build takes a few minutes)..." -ForegroundColor Cyan
    docker build -t $Image .
    if ($LASTEXITCODE -ne 0) { Stop-WithError 'docker build failed (see the output above).' }
}

# --- 2. Replace any old container --------------------------------------------
Remove-OldContainer

if (Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue) {
    Stop-WithError "Port $Port is already in use (maybe 'python backend/app.py' is still running). Stop it, then run this script again."
}

# --- 3. Create and start the container ---------------------------------------
Write-Host "Starting container '$Container' on port $Port..." -ForegroundColor Cyan
docker run -d --name $Container -p "${Port}:5000" --restart unless-stopped $Image | Out-Null
if ($LASTEXITCODE -ne 0) { Stop-WithError 'docker run failed (see the output above).' }

# --- 4. Wait for the API to answer -------------------------------------------
$healthUrl = "http://localhost:$Port/api/health"
$health = $null
for ($i = 0; $i -lt 30 -and -not $health; $i++) {
    try {
        $r = Invoke-RestMethod -Uri $healthUrl -TimeoutSec 2 -UseBasicParsing -ErrorAction Stop
        if ($r.status -eq 'ok') { $health = $r }
    } catch { }
    if (-not $health) { Start-Sleep -Seconds 1 }
}

if (-not $health) {
    Write-Host 'The container started but /api/health did not answer. Last log lines:' -ForegroundColor Yellow
    docker logs --tail 30 $Container
    exit 1
}

Write-Host ''
Write-Host "Ready. Model version $($health.version)." -ForegroundColor Green
Write-Host "  Dashboard : http://localhost:$Port"
Write-Host "  API health: $healthUrl"
Write-Host ''
Write-Host "Logs : docker logs -f $Container"
Write-Host "Stop : .\docker-run.ps1 -Stop"
