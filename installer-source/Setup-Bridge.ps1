param([Parameter(Mandatory=$true)][string]$InstallRoot,[Parameter(Mandatory=$true)][string]$PackageZip)
$ErrorActionPreference='Stop'
$ownsWork=$false
$work=Join-Path ([IO.Path]::GetTempPath()) ('TWF-Setup-'+[guid]::NewGuid().ToString('N'))
$bridgeLog=Join-Path ([IO.Path]::GetTempPath()) ('TWF-Setup-Bridge-'+[guid]::NewGuid().ToString('N')+'.log')
function BridgeLog([string]$Text) {
 try { Add-Content -LiteralPath $bridgeLog -Value (([DateTime]::UtcNow.ToString('o'))+' '+$Text) -Encoding UTF8 } catch { }
}
# Use the .NET Framework ZIP reader directly; do not depend on the
# Microsoft.PowerShell.Archive module or any ExtractToDirectory overload.
function Expand-TwfPackage([string]$Zip, [string]$Destination) {
  Add-Type -AssemblyName System.IO.Compression
  Add-Type -AssemblyName System.IO.Compression.FileSystem
  $base=[IO.Path]::GetFullPath($Destination).TrimEnd('\')+'\'
  $archive=[IO.Compression.ZipFile]::OpenRead([IO.Path]::GetFullPath($Zip))
  try {
    $seen=[System.Collections.Generic.HashSet[string]]::new([StringComparer]::OrdinalIgnoreCase)
    $entries=[System.Collections.Generic.List[object]]::new()
    # Validate the complete entry list before writing an extracted file.
    foreach($entry in $archive.Entries) {
      $raw=$entry.FullName.Replace('\','/')
      $isDir=$raw.EndsWith('/')
      $relative=if($isDir){$raw.Substring(0,$raw.Length-1)}else{$raw}
      if([string]::IsNullOrEmpty($relative) -or $relative.StartsWith('/')){throw 'Unsafe ZIP entry path.'}
      foreach($part in $relative.Split('/')){
        if([string]::IsNullOrEmpty($part) -or $part -eq '.' -or $part -eq '..' -or
           $part.EndsWith('.') -or $part.EndsWith(' ') -or
           $part.IndexOfAny([IO.Path]::GetInvalidFileNameChars()) -ge 0 -or
           $part -match '^(?i:CON|PRN|AUX|NUL|COM[1-9¹²³]|LPT[1-9¹²³])(?:\.|$)'){
          throw ('Unsafe ZIP entry: '+$raw)
        }
      }
      $target=[IO.Path]::GetFullPath([IO.Path]::Combine($base,$relative.Replace('/','\')))
      if(-not $target.StartsWith($base,[StringComparison]::OrdinalIgnoreCase) -or -not $seen.Add($target)){
        throw ('Duplicate or escaping ZIP entry: '+$raw)
      }
      if($isDir -and $entry.Length -ne 0){throw ('Invalid ZIP directory: '+$raw)}
      $entries.Add([pscustomobject]@{Entry=$entry;Target=$target;IsDirectory=$isDir})
    }
    foreach($item in $entries){
      if($item.IsDirectory){[IO.Directory]::CreateDirectory($item.Target)|Out-Null;continue}
      [IO.Directory]::CreateDirectory([IO.Path]::GetDirectoryName($item.Target))|Out-Null
      # Two arguments; refuses to overwrite. ZIP links are not restored.
      [IO.Compression.ZipFileExtensions]::ExtractToFile($item.Entry,$item.Target)
    }
    BridgeLog ('ZIP extraction complete; entries: '+$entries.Count)
  } finally { $archive.Dispose() }
}
BridgeLog 'Starting TWF Setup bridge.'
Write-Output ('TWF_BRIDGE_LOG: '+$bridgeLog)
try {
  $support=Join-Path $InstallRoot 'installer-support'
  if (Test-Path -LiteralPath $support) {
    if ((Get-Item -LiteralPath $support -Force).Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Linked installer support folder is not allowed.' }
    foreach($name in @('install-release.ps1','release-manifest.json')) {
      $f=Join-Path $support $name
      if ((Test-Path -LiteralPath $f) -and ((Get-Item -LiteralPath $f -Force).Attributes -band [IO.FileAttributes]::ReparsePoint)) { throw 'Linked installer support file is not allowed.' }
    }
  }
  BridgeLog 'Expanding the embedded installer package.'
  Write-Output 'TWF_PROGRESS:EXPAND'
  New-Item -ItemType Directory -Path $work -ErrorAction Stop | Out-Null
  $ownsWork=$true
  BridgeLog ('Windows PowerShell '+$PSVersionTable.PSVersion+'; CLR '+[Environment]::Version)
  Expand-TwfPackage -Zip $PackageZip -Destination $work
  foreach($required in @('release-manifest.json','payload\bin\install-release.ps1')) {
    if(-not (Test-Path -LiteralPath (Join-Path $work $required) -PathType Leaf)){throw ('Missing required package file: '+$required)}
  }
  BridgeLog 'Starting package and runtime checks.'
  Write-Output 'TWF_PROGRESS:CHECK'
  & (Join-Path $work 'payload\bin\install-release.ps1') -InstallRoot $InstallRoot -PackageRoot $work 2>&1 | ForEach-Object {
    BridgeLog ([string]$_)
    Write-Output ([string]$_)
  }
  $code=$LASTEXITCODE
  BridgeLog ('Installer exit code: '+$code)
  exit $code
} catch {
  BridgeLog ($_.Exception.ToString()+[Environment]::NewLine+$_.ScriptStackTrace)
  Write-Output ('TWF_ERROR: '+($_.Exception.Message -replace '[\r\n]+',' '))
  exit 1
}
finally { if($ownsWork -and (Test-Path -LiteralPath $work)){Remove-Item -LiteralPath $work -Recurse -Force -ErrorAction SilentlyContinue} }
