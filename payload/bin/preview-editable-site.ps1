param(
    [Parameter(Mandatory=$true)][string]$ProjectId,
    [Parameter(Mandatory=$true)][int]$Port,
    [Parameter(Mandatory=$true)][string]$EngineRoot
)

$ErrorActionPreference='Stop'
$Host.UI.RawUI.WindowTitle="WOW BrainWebPublisher - Editable Preview $ProjectId"

$EngineRoot=(Resolve-Path $EngineRoot).Path
$projectRoot=Join-Path $EngineRoot ("projects\"+$ProjectId)
$site=Join-Path $projectRoot 'site'
$index=Join-Path $site 'index.php'
$php=Join-Path $EngineRoot 'runtime\php\php.exe'
$router=Join-Path $EngineRoot 'bin\editable-site-router.php'
$opener=Join-Path $EngineRoot 'bin\open-project-preview.ps1'
$previewState=Join-Path $projectRoot 'storage\preview'
$pidFile=Join-Path $previewState 'editable-preview.pid'
$logFile=Join-Path $previewState 'editable-preview.log'
$stdoutLog=Join-Path $previewState 'editable-preview.stdout.log'

Write-Host ''
Write-Host 'WOW BrainWebPublisher - Editable Site Preview'
Write-Host '============================================='
Write-Host ''
Write-Host ("Project:     {0}" -f $ProjectId)
Write-Host ("Site source: {0}" -f $site)
Write-Host ("URL:         http://127.0.0.1:{0}/" -f $Port)
Write-Host ''

if(-not(Test-Path $php)){Write-Host 'Bundled PHP runtime is missing.' -ForegroundColor Red;Read-Host 'Press Enter';exit 2}
if(-not(Test-Path $router)){Write-Host 'Editable preview router is missing.' -ForegroundColor Red;Read-Host 'Press Enter';exit 2}
if(-not(Test-Path $index)){
    Write-Host 'Editable site has not been published yet.' -ForegroundColor Yellow
    Write-Host 'Return to BWP and choose Publish editable site first.'
    Read-Host 'Press Enter'
    exit 3
}

$listener=Get-NetTCPConnection -LocalAddress '127.0.0.1' -LocalPort $Port -State Listen -ErrorAction SilentlyContinue | Select-Object -First 1
if($listener){
    Write-Host ("Port {0} is already in use." -f $Port) -ForegroundColor Red
    Write-Host 'Close the other Preview window and try again.'
    Read-Host 'Press Enter'
    exit 10
}

$env:BWP_PROJECT_ID=$ProjectId
$env:BWP_EDITABLE_SITE_ROOT=$site
$env:BWP_PREVIEW_PORT="$Port"

if(-not(Test-Path $previewState)){New-Item -ItemType Directory -Force -Path $previewState|Out-Null}
$PID | Set-Content -LiteralPath $pidFile -Encoding ascii

# Run PHP quietly. PHP's development server writes routine request logging to
# STDERR, so stdout and stderr MUST use different files. Using the same file for
# both makes Start-Process fail before the server can start.
$serverArgs=@('-S',("127.0.0.1:"+$Port),'-t',$site,$router)

try {
    Remove-Item -LiteralPath $logFile -Force -ErrorAction SilentlyContinue
    Remove-Item -LiteralPath $stdoutLog -Force -ErrorAction SilentlyContinue

    $proc=Start-Process -FilePath $php -ArgumentList $serverArgs -NoNewWindow -PassThru `
        -RedirectStandardOutput $stdoutLog -RedirectStandardError $logFile

    # Do not claim success until the PHP server is actually listening.
    $ready=$false
    for($i=0;$i -lt 40;$i++){
        if($proc.HasExited){break}
        $client=$null
        try{
            $client=New-Object System.Net.Sockets.TcpClient
            $async=$client.BeginConnect('127.0.0.1',$Port,$null,$null)
            if($async.AsyncWaitHandle.WaitOne(200)-and $client.Connected){
                $client.EndConnect($async)
                $ready=$true
                break
            }
        }catch{}finally{if($client){$client.Close()}}
        Start-Sleep -Milliseconds 150
    }

    if(-not $ready){
        Write-Host 'Preview server could not be started.' -ForegroundColor Red
        Write-Host ("Technical log: {0}" -f $logFile)
        if(-not $proc.HasExited){Stop-Process -Id $proc.Id -Force -ErrorAction SilentlyContinue}
        Start-Sleep -Seconds 3
        exit 11
    }

    Clear-Host
    Write-Host 'WOW BrainWebPublisher - Editable Site Preview'
    Write-Host '============================================='
    Write-Host ''
    Write-Host ("Project:     {0}" -f $ProjectId)
    Write-Host ("Site source: {0}" -f $site)
    Write-Host ("URL:         http://127.0.0.1:{0}/" -f $Port)
    Write-Host ''
    Write-Host 'Preview is running.' -ForegroundColor Green
    Write-Host ''
    Write-Host 'Keep this window open while using Preview.'
    Write-Host 'Close this window to stop Preview.'
    Write-Host ''
    Write-Host ("Technical log: {0}" -f $logFile)

    # Open only after the server has passed the readiness check.
    if(Test-Path $opener){
        $openArgs=@(
            '-NoProfile','-ExecutionPolicy','Bypass',
            '-File',"`"$opener`"",
            '-ProjectId',"`"$ProjectId`"",
            '-Port',"$Port",
            '-EngineRoot',"`"$EngineRoot`""
        )
        Start-Process -FilePath 'powershell.exe' -WindowStyle Hidden -ArgumentList $openArgs | Out-Null
    }

    $proc.WaitForExit()
    if($proc.ExitCode -ne 0) {
        Write-Host ''
        Write-Host ("Preview server stopped with exit code {0}." -f $proc.ExitCode) -ForegroundColor Red
        Write-Host ("See technical log: {0}" -f $logFile)
        Start-Sleep -Seconds 3
    }
} finally {
    Remove-Item -LiteralPath $pidFile -Force -ErrorAction SilentlyContinue
}

Write-Host ''
Write-Host 'Editable Site preview stopped.'
Start-Sleep -Milliseconds 700
