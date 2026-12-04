param([Parameter(Mandatory=$true)][string]$InstallRoot,[Parameter(Mandatory=$true)][string]$PackageZip)
$ErrorActionPreference='Stop'
$work=Join-Path ([IO.Path]::GetTempPath()) ('TWF-Setup-'+[guid]::NewGuid().ToString('N'))
try {
  $support=Join-Path $InstallRoot 'installer-support'
  if (Test-Path -LiteralPath $support) {
    if ((Get-Item -LiteralPath $support -Force).Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Linked installer support folder is not allowed.' }
    foreach($name in @('install-release.ps1','release-manifest.json')) {
      $f=Join-Path $support $name
      if ((Test-Path -LiteralPath $f) -and ((Get-Item -LiteralPath $f -Force).Attributes -band [IO.FileAttributes]::ReparsePoint)) { throw 'Linked installer support file is not allowed.' }
    }
  }
  Write-Output 'TWF_PROGRESS:EXPAND'
  Expand-Archive -LiteralPath $PackageZip -DestinationPath $work
  Write-Output 'TWF_PROGRESS:CHECK'
  & (Join-Path $work 'payload\bin\install-release.ps1') -InstallRoot $InstallRoot -PackageRoot $work
  exit $LASTEXITCODE
} catch { Write-Output $_.Exception.Message; exit 1 }
finally { if(Test-Path -LiteralPath $work){Remove-Item -LiteralPath $work -Recurse -Force -ErrorAction SilentlyContinue} }
