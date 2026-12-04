param(
    [Parameter(Mandatory=$true)][string]$ProjectId,
    [Parameter(Mandatory=$true)][int]$Port,
    [Parameter(Mandatory=$true)][string]$EngineRoot
)
$ErrorActionPreference='Stop'
$Host.UI.RawUI.WindowTitle="BWP Preview - $ProjectId"

$projectRoot=Join-Path $EngineRoot ("projects\\{0}" -f $ProjectId)
$configFile=Join-Path $projectRoot 'project.json'
$php=Join-Path $EngineRoot 'runtime\\php\\php.exe'
$router=Join-Path $EngineRoot 'bin\\project-router.php'
$opener=Join-Path $EngineRoot 'bin\\open-project-preview.ps1'

try {
    if(-not(Test-Path $configFile)){throw "Project configuration not found: $configFile"}
    if(-not(Test-Path $php)){throw "Bundled PHP runtime not found: $php"}
    if(-not(Test-Path $router)){throw "Project router not found: $router"}
    if(-not(Test-Path $opener)){throw "Preview opener not found: $opener"}

    $listener=Get-NetTCPConnection -LocalAddress '127.0.0.1' -LocalPort $Port -State Listen -ErrorAction SilentlyContinue | Select-Object -First 1
    if($listener){
        Write-Host "Port $Port is already in use (PID $($listener.OwningProcess))." -ForegroundColor Yellow
        Write-Host 'Close the older Preview/server window and try again.'
        Read-Host 'Press Enter to close'
        exit 10
    }

    $prepare=Join-Path $EngineRoot 'bin\prepare-project-source.php'
    if(-not(Test-Path $prepare)){throw "Source preparation helper not found: $prepare"}

    Write-Host 'Preparing project source...'
    & $php $prepare $ProjectId
    $prepareCode=$LASTEXITCODE
    if($prepareCode -ne 0){throw "Source preparation failed with exit code $prepareCode. Preview was not started."}
    Write-Host ''

    $env:BWP_PROJECT_ID=$ProjectId
    $env:BWP_PREVIEW_PORT="$Port"
    $env:WOW_PUBLISHER_PREVIEW='1'

    Write-Host 'BWP Generic Preview'
    Write-Host '==================='
    Write-Host ''
    Write-Host "Project: $ProjectId"
    Write-Host "URL:     http://127.0.0.1:$Port/"
    Write-Host ''
    Write-Host 'Keep this window open while previewing the site.'
    Write-Host 'Close this window or press Ctrl+C to stop Preview.'
    Write-Host ''

    # Browser opener runs separately and waits until an actual HTTP response is available.
    Start-Process -FilePath 'powershell.exe' -WindowStyle Hidden -ArgumentList @(
        '-NoProfile','-ExecutionPolicy','Bypass','-File',"`"$opener`"",
        '-ProjectId',"`"$ProjectId`"",'-Port',"$Port",'-EngineRoot',"`"$EngineRoot`""
    ) | Out-Null

    # IMPORTANT: run PHP in the foreground. Do not pipe its stderr/stdout through
    # PowerShell: PHP writes its normal startup message to stderr, which 9.1.2c
    # incorrectly interpreted as a terminating PowerShell error.
    & $php -S "127.0.0.1:$Port" $router
    $code=$LASTEXITCODE
    if($code -ne 0){throw "PHP preview server exited with code $code."}
}
catch {
    Write-Host ''
    Write-Host 'Preview stopped because of an error:' -ForegroundColor Red
    Write-Host $_.Exception.Message -ForegroundColor Red
    Write-Host ''
    Read-Host 'Press Enter to close'
    exit 1
}
