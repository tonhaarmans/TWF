param(
    [Parameter(Mandatory=$true)][string]$EngineRoot,
    [Parameter(Mandatory=$true)][string]$ProjectId
)
$ErrorActionPreference = 'Stop'
function Hash([string]$Path) {
 $sha=[System.Security.Cryptography.SHA256]::Create()
 try {
  $stream=[IO.File]::OpenRead($Path)
  try { return [BitConverter]::ToString($sha.ComputeHash($stream)).Replace('-','').ToLowerInvariant() }
  finally { $stream.Dispose() }
 } finally { $sha.Dispose() }
}

$projectsRoot = Join-Path $EngineRoot 'projects'
$matches = @(Get-ChildItem -LiteralPath $projectsRoot -Directory | Where-Object { $_.Name -ieq $ProjectId })
if ($matches.Count -eq 0) { throw "Unknown project '$ProjectId'." }
if ($matches.Count -gt 1) { throw "Ambiguous project id '$ProjectId'. Project directory names must be unique ignoring case." }
$canonicalId = $matches[0].Name

$packagesRoot = Join-Path $matches[0].FullName 'storage\deployment\packages'
if (-not (Test-Path -LiteralPath $packagesRoot -PathType Container)) { throw "Package directory not found: $packagesRoot" }
$packageDir = Get-ChildItem -LiteralPath $packagesRoot -Directory | Sort-Object LastWriteTimeUtc -Descending | Select-Object -First 1
if ($null -eq $packageDir) { throw 'Could not locate completed package folder.' }
$releaseId = $packageDir.Name
$zipName = "BWP-Deployment-$canonicalId-$releaseId.zip"
$zipPath = Join-Path $packagesRoot $zipName
if (Test-Path -LiteralPath $zipPath) { throw "ZIP already exists: $zipPath" }

Add-Type -AssemblyName System.IO.Compression.FileSystem
[System.IO.Compression.ZipFile]::CreateFromDirectory($packageDir.FullName,$zipPath,[System.IO.Compression.CompressionLevel]::Optimal,$false)
if (-not (Test-Path -LiteralPath $zipPath -PathType Leaf)) { throw 'ZIP creation returned without creating a ZIP file.' }

# Verify file-for-file. ZIP directory entries are deliberately ignored.
$sourceFiles = @(Get-ChildItem -LiteralPath $packageDir.FullName -File -Recurse)
$sourceMap = @{}
foreach ($file in $sourceFiles) {
    $rel = $file.FullName.Substring($packageDir.FullName.Length).TrimStart('\','/').Replace('\','/')
    $sourceMap[$rel] = (Hash $file.FullName)
}

$archive = [System.IO.Compression.ZipFile]::OpenRead($zipPath)
try {
    $archiveFiles = @($archive.Entries | Where-Object { -not [string]::IsNullOrEmpty($_.Name) })
    if ($archiveFiles.Count -ne $sourceFiles.Count) { throw "ZIP file count mismatch: source has $($sourceFiles.Count) files, archive has $($archiveFiles.Count) files." }
    foreach ($entry in $archiveFiles) {
        $rel = $entry.FullName.Replace('\','/')
        if (-not $sourceMap.ContainsKey($rel)) { throw "Unexpected ZIP file: $rel" }
        $sha = [System.Security.Cryptography.SHA256]::Create()
        $stream = $entry.Open()
        try { $hash = ([BitConverter]::ToString($sha.ComputeHash($stream))).Replace('-','').ToLowerInvariant() }
        finally { $stream.Dispose(); $sha.Dispose() }
        if ($hash -ne $sourceMap[$rel]) { throw "ZIP checksum mismatch: $rel" }
    }
} catch {
    $archive.Dispose()
    Remove-Item -LiteralPath $zipPath -Force -ErrorAction SilentlyContinue
    throw "ZIP verification failed: $($_.Exception.Message) ZIP removed."
} finally {
    if ($null -ne $archive) { $archive.Dispose() }
}

Write-Output "[OK] ZIP created and verified file-for-file:"
Write-Output $zipPath
Write-Output "ZIP files: $($sourceFiles.Count)"
