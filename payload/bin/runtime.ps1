param([switch]$Quiet)

$ErrorActionPreference = 'Stop'
$projectRoot = Split-Path -Parent $PSScriptRoot
$runtimeDir = Join-Path $projectRoot 'runtime\php'
$phpExe = Join-Path $runtimeDir 'php.exe'

if (Test-Path $phpExe) {
    if (-not $Quiet) { Write-Host 'Publisher private PHP runtime is ready.' }
    exit 0
}

$version = '8.5.9'
$url = "https://downloads.php.net/~windows/releases/php-$version-nts-Win32-vs17-x64.zip"
$expectedSha256 = '516c2d72231bd035c8a910120834add0ad208098b790b4909b2cbeb93ce135fc'
$tempZip = Join-Path $env:TEMP "wow-publisher-php-$version.zip"
$tempDir = Join-Path $env:TEMP "wow-publisher-php-$version"

Write-Host 'WOW Publisher needs its private PHP runtime.'
Write-Host "Downloading PHP $version from php.net..."

try {
    Invoke-WebRequest -Uri $url -OutFile $tempZip -UseBasicParsing
    $actualSha256 = (Get-FileHash -Path $tempZip -Algorithm SHA256).Hash.ToLowerInvariant()
    if ($actualSha256 -ne $expectedSha256) {
        throw "Runtime checksum did not match the official PHP release. Download aborted."
    }

    if (Test-Path $tempDir) { Remove-Item $tempDir -Recurse -Force }
    New-Item -ItemType Directory -Path $tempDir | Out-Null
    Expand-Archive -Path $tempZip -DestinationPath $tempDir -Force

    $runtimeParent = Split-Path -Parent $runtimeDir
    if (-not (Test-Path $runtimeParent)) { New-Item -ItemType Directory -Path $runtimeParent -Force | Out-Null }
    if (Test-Path $runtimeDir) { Remove-Item $runtimeDir -Recurse -Force }
    Move-Item -Path $tempDir -Destination $runtimeDir

    if (-not (Test-Path $phpExe)) { throw 'php.exe was not found after extracting the runtime.' }

    @"
WOW Publisher private runtime
PHP $version x64 Non Thread Safe
Source: php.net official Windows build
SHA-256: $expectedSha256
Downloaded: $(Get-Date -Format 'yyyy-MM-dd HH:mm:ss K')
"@ | Set-Content -Path (Join-Path $runtimeDir 'WOW-PUBLISHER-RUNTIME.txt') -Encoding UTF8

    Write-Host 'Private runtime installed successfully.'
    exit 0
}
catch {
    Write-Host ''
    Write-Host 'Publisher could not prepare its private runtime.' -ForegroundColor Red
    Write-Host $_.Exception.Message -ForegroundColor Red
    Write-Host ''
    Write-Host 'An internet connection is required the first time Publisher prepares its runtime.'
    exit 2
}
finally {
    if (Test-Path $tempZip) { Remove-Item $tempZip -Force -ErrorAction SilentlyContinue }
    if (Test-Path $tempDir) { Remove-Item $tempDir -Recurse -Force -ErrorAction SilentlyContinue }
}
