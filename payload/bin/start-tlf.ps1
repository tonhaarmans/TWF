param([int]$Port = 8890)
$ErrorActionPreference = 'Stop'
$engine = Split-Path -Parent $PSScriptRoot
$phpDir = Join-Path $engine 'runtime\php'
$php = Join-Path $phpDir 'php.exe'
$web = Join-Path $engine 'gui-web'
try {
    if (!(Test-Path -LiteralPath $php)) { throw 'The bundled PHP runtime is missing. Restore runtime/php before starting TLF.' }
    if (!(Test-Path -LiteralPath (Join-Path $web 'index.html'))) { throw 'The TLF interface is missing.' }
    $env:PHPRC = $phpDir
    $env:PHP_INI_SCAN_DIR = ''
    $env:PATH = "$phpDir;$env:SystemRoot\System32;$env:SystemRoot"
    # Refresh the extension path for this installation before PHP or any worker starts.
    $template = Join-Path $phpDir 'tlf-php.ini-template'
    $ini = [IO.File]::ReadAllText($template).Replace('__TLF_EXTENSION_DIR__', (Join-Path $phpDir 'ext').Replace('\','/'))
    [IO.File]::WriteAllText((Join-Path $phpDir 'php.ini'), $ini, [Text.UTF8Encoding]::new($false))
    $check = & $php (Join-Path $PSScriptRoot 'check-tlf-runtime.php') 2>&1
    if ($LASTEXITCODE -ne 0) { throw "The bundled runtime could not start with the required extensions. $check" }
    $firstPort = $Port
    $found = $false
    $lastPortError = ''
    for ($candidate = $firstPort; $candidate -le [Math]::Min(65535, $firstPort + 20); $candidate++) {
        $listener = [Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback, $candidate)
        try {
            $listener.Start()
            $Port = $candidate
            $found = $true
            break
        } catch { $lastPortError = $_.Exception.Message }
        finally { $listener.Stop() }
    }
    if (!$found) { throw "Could not reserve a local port ($firstPort and the next 20 ports). $lastPortError" }
    $url = "http://127.0.0.1:$Port/"
    $Host.UI.RawUI.WindowTitle = 'TransLucid Web Factory'
    Write-Host "TransLucid Web Factory - $url"
    Write-Host 'Keep this window open. Close it or press Ctrl+C to stop TLF.'
    $opener = Join-Path $PSScriptRoot 'open-tlf.ps1'
    Start-Process powershell.exe -WindowStyle Hidden -ArgumentList @('-NoProfile','-ExecutionPolicy','Bypass','-File', ('"'+$opener+'"'), '-Port', $Port) | Out-Null
    Set-Location -LiteralPath $engine
    $sessionKey = New-Object byte[] 32
    $rng = [Security.Cryptography.RandomNumberGenerator]::Create()
    try { $rng.GetBytes($sessionKey) } finally { $rng.Dispose() }
    $env:TWF_QA_SESSION_KEY = [BitConverter]::ToString($sessionKey).Replace('-','').ToLowerInvariant()
    [Array]::Clear($sessionKey,0,$sessionKey.Length)
    & $php -S "127.0.0.1:$Port" -t $web (Join-Path $PSScriptRoot 'tlf-gui-router.php')
    if ($LASTEXITCODE -ne 0) { throw "TLF server stopped with code $LASTEXITCODE." }
} catch { Write-Host $_.Exception.Message -ForegroundColor Red; exit 1 }
