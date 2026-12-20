<#
.SYNOPSIS
  Check the CORS rules of the PHP API and send one prediction through it.
.EXAMPLE
  .\scripts\cors-check.ps1
  .\scripts\cors-check.ps1 -Api http://localhost:8000 -Allowed http://localhost:4200
#>
param(
    [string]$Api = 'http://localhost:8000',
    [string]$Allowed = 'http://localhost:4200'
)
$ErrorActionPreference = 'Stop'
$Disallowed = 'http://evil.example'
$script:Failures = 0

function Test-Cors([string]$Name, [string]$Method, [string]$Path, [string]$Origin, [string]$Expected, [int]$Status, [string]$Body) {
    $request = [System.Net.WebRequest]::CreateHttp("$Api$Path")
    $request.Method = $Method
    $request.Headers.Add('Origin', $Origin)
    if ($Method -eq 'OPTIONS') {
        $request.Headers.Add('Access-Control-Request-Method', 'POST')
        $request.Headers.Add('Access-Control-Request-Headers', 'content-type')
    }
    if ($Body) {
        $request.ContentType = 'application/json'
        $bytes = [System.Text.Encoding]::UTF8.GetBytes($Body)
        $stream = $request.GetRequestStream()
        $stream.Write($bytes, 0, $bytes.Length)
        $stream.Close()
    }
    $response = $request.GetResponse()
    $code = [int]$response.StatusCode
    $origin = [string]$response.Headers['Access-Control-Allow-Origin']
    $response.Close()

    $shown = if ($origin) { $origin } else { 'none' }
    if ($code -eq $Status -and $origin -eq $Expected) {
        Write-Output "PASS  ${Name}: status $code, allow-origin '$shown'"
    } else {
        Write-Output "FAIL  ${Name}: status $code (expected $Status), allow-origin '$shown' (expected '$Expected')"
        $script:Failures++
    }
}

$metrics = [ordered]@{}
foreach ($feature in (Invoke-RestMethod "$Api/api/schema").features) { $metrics[$feature.name] = $feature.median }
$body = @{ metrics = $metrics } | ConvertTo-Json -Compress

Write-Output "API $Api"
Test-Cors 'preflight, allowed origin'    OPTIONS '/api/predict' $Allowed    $Allowed 204
Test-Cors 'preflight, disallowed origin' OPTIONS '/api/predict' $Disallowed ''       204
Test-Cors 'GET, allowed origin'          GET     '/api/health'  $Allowed    $Allowed 200
Test-Cors 'GET, disallowed origin'       GET     '/api/health'  $Disallowed ''       200
Test-Cors 'POST predict, allowed origin' POST    '/api/predict' $Allowed    $Allowed 200 $body

if ($script:Failures -gt 0) { Write-Output "$($script:Failures) check(s) failed"; exit 1 }
Write-Output 'All CORS checks passed'
