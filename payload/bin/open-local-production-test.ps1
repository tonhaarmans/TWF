param(
    [Parameter(Mandatory=$true)][string]$ProjectId,
    [Parameter(Mandatory=$true)][int]$Port,
    [Parameter(Mandatory=$true)][string]$EngineRoot,
    [Parameter(Mandatory=$true)][string]$BuildToken
)
$ErrorActionPreference='Stop'
$projectRoot = Join-Path $EngineRoot ("projects\\{0}" -f $ProjectId)
$stateDir = Join-Path $projectRoot 'storage\rp'
$statePath = Join-Path $stateDir 'local-production-state.txt'
$metaPath = Join-Path $projectRoot 'storage\deployment\staging\current.json'
$url = "http://127.0.0.1:$Port/"

for($i=0; $i -lt 30; $i++) {
    Start-Sleep -Milliseconds 500
    try {
        $response = Invoke-WebRequest -Uri $url -UseBasicParsing -TimeoutSec 2
        if($response.StatusCode -ge 200 -and $response.StatusCode -lt 500) {
            if(-not(Test-Path $metaPath)){ throw "Staging metadata missing: $metaPath" }
            $meta = Get-Content -LiteralPath $metaPath -Raw | ConvertFrom-Json
            if(-not $meta.verified){ throw 'Current staging release is not verified.' }
            if(-not(Test-Path $stateDir)){ New-Item -ItemType Directory -Force -Path $stateDir | Out-Null }
            @(
                ('buildToken=' + $BuildToken),
                ('validatedAt=' + (Get-Date).ToString('o')),
                ('releaseId=' + [string]$meta.release_id),
                ('inventorySha256=' + [string]$meta.inventory_sha256),
                ('url=' + $url)
            ) | Set-Content -LiteralPath $statePath -Encoding ascii
            Start-Process $url | Out-Null
            exit 0
        }
    } catch {
        # Keep polling until the local server is actually ready.
    }
}
exit 1
