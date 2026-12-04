$ErrorActionPreference = 'SilentlyContinue'
$previewPath = '/'
$statusFile = Join-Path $projectRoot 'data\publisher-status.json'
if (Test-Path $statusFile) {
    try {
        $status = Get-Content $statusFile -Raw | ConvertFrom-Json
        if ($status.preview_path) { $previewPath = [string]$status.preview_path }
    } catch { }
}
if (-not $previewPath.StartsWith('/')) { $previewPath = '/' + $previewPath }
$url = 'http://127.0.0.1:8787' + $previewPath

for ($i = 0; $i -lt 80; $i++) {
    $client = $null
    try {
        $client = New-Object System.Net.Sockets.TcpClient
        $async = $client.BeginConnect('127.0.0.1', 8787, $null, $null)
        if ($async.AsyncWaitHandle.WaitOne(250) -and $client.Connected) {
            $client.EndConnect($async)
            $client.Close()
            Start-Sleep -Milliseconds 200
            Start-Process $url
            exit 0
        }
    } catch {
    } finally {
        if ($client) { $client.Close() }
    }
    Start-Sleep -Milliseconds 250
}

Write-Host 'Preview server did not become reachable within 20 seconds.'
exit 3
