<#
.SYNOPSIS
  Check a running deployment from the outside, through the web app's address only.
.EXAMPLE
  .\scripts\smoke.ps1
  .\scripts\smoke.ps1 http://ec2-1-2-3-4.compute.amazonaws.com
#>
param([string]$BaseUrl = 'http://localhost:8080')
$ErrorActionPreference = 'Stop'
$BaseUrl = $BaseUrl.TrimEnd('/')

function Assert-That([bool]$Condition, [string]$Pass, [string]$Fail) {
    if (-not $Condition) { Write-Output "FAIL  $Fail"; exit 1 }
    Write-Output "PASS  $Pass"
}

Write-Output "Smoke test of $BaseUrl"
try {
    $page = Invoke-WebRequest "$BaseUrl/" -UseBasicParsing -TimeoutSec 20
    Assert-That ($page.Content -match '<app-root') '/ returns the app' '/ does not return the app'

    $health = Invoke-RestMethod "$BaseUrl/api/health" -TimeoutSec 20
    Assert-That ($health.status -eq 'ok' -and $health.model_loaded -and $health.db -eq 'ok') `
        'health ok, model loaded, database ok' "health: $($health | ConvertTo-Json -Compress)"

    $schema = Invoke-RestMethod "$BaseUrl/api/schema" -TimeoutSec 20
    Assert-That ($schema.features.Count -gt 0) "schema has $($schema.features.Count) features" 'the schema is empty'

    $metrics = @{}
    foreach ($feature in $schema.features) { $metrics[$feature.name] = $feature.median }
    $body = @{ metrics = $metrics } | ConvertTo-Json -Compress
    $result = Invoke-RestMethod "$BaseUrl/api/predict" -Method Post -ContentType 'application/json' -Body $body -TimeoutSec 20
    Assert-That ($result.risk_tier -in 'low', 'elevated', 'critical') `
        "predict with the schema medians: $($result.risk_tier), probability $($result.probability)" 'predict has no risk tier'

    $history = Invoke-RestMethod "$BaseUrl/api/history" -TimeoutSec 20
    Assert-That ($history.items.request_id -contains $result.request_id) `
        "history has $($history.count) row(s), including this prediction" 'the prediction is not in the history'
} catch {
    Write-Output "FAIL  $($_.Exception.Message)"
    exit 1
}
Write-Output 'Smoke test passed'
