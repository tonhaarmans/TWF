$ErrorActionPreference = 'Stop'

$projectRoot = Split-Path -Parent $PSScriptRoot
$phpExe = Join-Path $projectRoot 'runtime\php\php.exe'
$router = Join-Path $projectRoot 'bin\router.php'
$logDir = Join-Path $projectRoot 'storage\preview'
$stdoutLog = Join-Path $logDir 'preview-out.log'
$stderrLog = Join-Path $logDir 'preview-error.log'
$previewPath = '/'
$statusFile = Join-Path $projectRoot 'data\publisher-status.json'
if (Test-Path $statusFile) {
    try {
        $status = Get-Content $statusFile -Raw | ConvertFrom-Json
        if ($status.preview_path) { $previewPath = [string]$status.preview_path }
    } catch { }
}
if (-not $previewPath.StartsWith('/')) { $previewPath = '/' + $previewPath }
$previewUrl = 'http://127.0.0.1:8787' + $previewPath

if (-not (Test-Path $phpExe)) {
    throw "Private PHP runtime not found: $phpExe"
}

New-Item -ItemType Directory -Path $logDir -Force | Out-Null
Remove-Item $stdoutLog, $stderrLog -Force -ErrorAction SilentlyContinue

# Prevent a stale Publisher preview from making this launch look successful.
$existing = Get-NetTCPConnection -LocalAddress '127.0.0.1' -LocalPort 8787 -State Listen -ErrorAction SilentlyContinue
if ($existing) {
    throw 'Port 8787 is already in use. Close the existing preview/server and try again.'
}

$env:WOW_PUBLISHER_PREVIEW = '1'
$args = @('-S', '127.0.0.1:8787', '-t', $projectRoot, $router)

Write-Host 'Starting Publisher preview server...'
$process = Start-Process -FilePath $phpExe -ArgumentList $args -WorkingDirectory $projectRoot -PassThru -NoNewWindow -RedirectStandardOutput $stdoutLog -RedirectStandardError $stderrLog

$ready = $false
for ($i = 0; $i -lt 40; $i++) {
    if ($process.HasExited) { break }
    try {
        $client = New-Object System.Net.Sockets.TcpClient
        $async = $client.BeginConnect('127.0.0.1', 8787, $null, $null)
        if ($async.AsyncWaitHandle.WaitOne(250) -and $client.Connected) {
            $client.EndConnect($async)
            $client.Close()
            $ready = $true
            break
        }
        $client.Close()
    } catch { }
    Start-Sleep -Milliseconds 250
}

if (-not $ready) {
    if (-not $process.HasExited) {
        Stop-Process -Id $process.Id -Force -ErrorAction SilentlyContinue
    }
    Write-Host ''
    Write-Host 'Publisher preview could not start.' -ForegroundColor Red
    if (Test-Path $stderrLog) {
        $errorText = Get-Content $stderrLog -Raw -ErrorAction SilentlyContinue
        if ($errorText) {
            Write-Host ''
            Write-Host $errorText.Trim()
        }
    }
    Write-Host ''
    Write-Host "Log: $stderrLog"
    exit 3
}

Write-Host "Preview is ready: $previewUrl"
Write-Host 'Keep this window open while previewing the site.'
Write-Host 'Close this window or press Ctrl+C to stop Preview.'
Write-Host ''
Start-Process $previewUrl

try {
    Wait-Process -Id $process.Id
}
finally {
    if (Get-Process -Id $process.Id -ErrorAction SilentlyContinue) {
        Stop-Process -Id $process.Id -Force -ErrorAction SilentlyContinue
    }
}
