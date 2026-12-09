param([switch]$Quiet)

$ErrorActionPreference = 'Stop'
function Hash([string]$Path) {
 $sha=[System.Security.Cryptography.SHA256]::Create()
 try {
  $stream=[IO.File]::OpenRead($Path)
  try { return [BitConverter]::ToString($sha.ComputeHash($stream)).Replace('-','').ToLowerInvariant() }
  finally { $stream.Dispose() }
 } finally { $sha.Dispose() }
}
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
$stamp = [guid]::NewGuid().ToString('N')
$tempZip = Join-Path $env:TEMP "wow-publisher-php-$version-$stamp.zip"
$tempDir = Join-Path $env:TEMP "wow-publisher-php-$version-$stamp"

Write-Host 'WOW Publisher needs its private PHP runtime.'
Write-Host "Downloading PHP $version from php.net..."

try {
    Invoke-WebRequest -Uri $url -OutFile $tempZip -UseBasicParsing
    $actualSha256 = (Hash $tempZip)
    if ($actualSha256 -ne $expectedSha256) {
        throw "Runtime checksum did not match the official PHP release. Download aborted."
    }

    Add-Type -AssemblyName System.IO.Compression.FileSystem
    # The exact archive SHA-256 has already been verified. Extract to a new unique directory.
    [IO.Compression.ZipFile]::ExtractToDirectory($tempZip,$tempDir)
    if (-not (Test-Path -LiteralPath (Join-Path $tempDir 'php.exe') -PathType Leaf)) { throw 'Verified archive lacks php.exe.' }

    $runtimeParent = Split-Path -Parent $runtimeDir
    if (-not (Test-Path $runtimeParent)) { New-Item -ItemType Directory -Path $runtimeParent -Force | Out-Null }
    if (Test-Path -LiteralPath $runtimeDir) { throw "Existing runtime directory preserved: $runtimeDir. Repair it manually before retrying." }
    [IO.Directory]::Move($tempDir,$runtimeDir)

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
