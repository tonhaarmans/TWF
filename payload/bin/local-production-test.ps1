param(
    [Parameter(Mandatory=$true)][string]$ProjectId,
    [Parameter(Mandatory=$true)][int]$Port,
    [Parameter(Mandatory=$true)][string]$EngineRoot,
    [Parameter(Mandatory=$true)][string]$BuildToken
)
$ErrorActionPreference='Stop'
$Host.UI.RawUI.WindowTitle="TransLucid Web Factory - Local Production Test - $ProjectId"

$projectRoot = Join-Path $EngineRoot ("projects\\{0}" -f $ProjectId)
$php = Join-Path $EngineRoot 'runtime\php\php.exe'
$stageScript = Join-Path $EngineRoot 'bin\stage-deployment.php'
$opener = Join-Path $EngineRoot 'bin\open-local-production-test.ps1'
$publicRoot = Join-Path $projectRoot 'storage\deployment\staging\current\public'

try {
    foreach($required in @($php,$stageScript,$opener)) {
        if(-not(Test-Path -LiteralPath $required -PathType Leaf)){ throw "Required helper is missing: $required" }
    }
    if([string]::IsNullOrWhiteSpace($BuildToken)){ throw 'No successful current build is available for local production testing.' }

    $listener = Get-NetTCPConnection -LocalAddress '127.0.0.1' -LocalPort $Port -State Listen -ErrorAction SilentlyContinue | Select-Object -First 1
    if($listener){ throw "Local production test port $Port is already in use (PID $($listener.OwningProcess)). Close the older test/server window and try again." }

    Write-Host 'TransLucid Web Factory - Local Production Test'
    Write-Host '========================================='
    Write-Host ''
    Write-Host "Project: $ProjectId"
    Write-Host 'Step 1 : Create and verify an isolated staging release.'
    Write-Host ''

    & $php $stageScript $ProjectId
    $stageCode = $LASTEXITCODE
    if($stageCode -ne 0){ throw "Safe staging failed with exit code $stageCode." }
    if(-not(Test-Path -LiteralPath $publicRoot -PathType Container)){ throw "Verified staging public root is missing: $publicRoot" }

    Write-Host ''
    Write-Host 'Step 2 : Serve EXACTLY the verified staging/public files.'
    Write-Host "URL    : http://127.0.0.1:$Port/"
    Write-Host ''
    Write-Host 'This is the deployment candidate that Publish will package.'
    Write-Host 'Keep this window open while checking the local production site.'
    Write-Host 'Close this window or press Ctrl+C to stop the local test server.'
    Write-Host ''

    Start-Process -FilePath 'powershell.exe' -WindowStyle Hidden -ArgumentList @(
        '-NoProfile','-ExecutionPolicy','Bypass','-File',"`"$opener`"",
        '-ProjectId',"`"$ProjectId`"",'-Port',"$Port",'-EngineRoot',"`"$EngineRoot`"",'-BuildToken',"`"$BuildToken`""
    ) | Out-Null

    & $php -S "127.0.0.1:$Port" -t $publicRoot
    $serverCode = $LASTEXITCODE
    if($serverCode -ne 0){ throw "Local production server exited with code $serverCode." }
}
catch {
    Write-Host ''
    Write-Host 'Local Production Test stopped because of an error:' -ForegroundColor Red
    Write-Host $_.Exception.Message -ForegroundColor Red
    Write-Host ''
    Read-Host 'Press Enter to close'
    exit 1
}
