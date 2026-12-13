param([Parameter(Mandatory=$true)][string]$InstallRoot,[Parameter(Mandatory=$true)][string]$TransactionFile)
$ErrorActionPreference='Stop'
function Hash([string]$Path) {
 # Streaming SHA-256 via .NET; no PowerShell hashing cmdlet required.
 $sha=[System.Security.Cryptography.SHA256]::Create()
 try {
  $stream=[IO.File]::OpenRead($Path)
  try { return [BitConverter]::ToString($sha.ComputeHash($stream)).Replace('-','').ToLowerInvariant() }
  finally { $stream.Dispose() }
 } finally { $sha.Dispose() }
}
$lock=$null
try {
 $root=[IO.Path]::GetFullPath($InstallRoot).TrimEnd('\')
 $transaction=[IO.Path]::GetFullPath($TransactionFile)
 $backup=Split-Path -Parent $transaction
 if (-not $transaction.StartsWith($root+'\storage\update-backups\',[StringComparison]::OrdinalIgnoreCase) -or (Split-Path -Leaf $transaction) -ne 'transaction.json') { throw 'Select a TLF transaction journal in this installation.' }
 $lock=[IO.File]::Open((Join-Path $root '.twf-install.lock'),[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None)
 foreach($process in @(Get-Process TLF,TWF,php,php-cgi -ErrorAction SilentlyContinue)) {
  if($process.ProcessName -in @('TLF','TWF') -or ($process.Path -and $process.Path.StartsWith($root+'\',[StringComparison]::OrdinalIgnoreCase))) {throw 'Close TLF and its background processes before recovery.'}
 }
 $journal=Get-Content -Raw -LiteralPath $transaction | ConvertFrom-Json
 if($journal.version -notin @('0.5.29','1.0.0','1.0.1','1.0.2','1.0.3','1.0.4') -or $journal.installRoot -ne $root -or $journal.state -notin @('applying','recovery-required')) {throw 'Journal is not an interrupted upgrade for this installation.'}
 $operations=@()
 foreach($entry in $journal.files) {
  $relative=[string]$entry.path
  if($relative -notmatch '^(?:(?:app|assets|bin|desktop-source|docs|forms|gui-web|project-templates|runtime|templates|themes|tools)/|installer-support/(?:install-release\.ps1|release-manifest\.json)$|(?:ACKNOWLEDGEMENTS\.txt|Microsoft\.Web\.WebView2\.(?:Core|WinForms)\.dll|WebView2Loader\.dll|Start-TLF\.cmd|(?:TLF|TWF)\.exe(?:\.config)?|release-manifest\.json|RELEASE-NOTES-0\.5\.(?:26|27|28|29)\.txt|UPDATE-INSTRUCTIONS-0\.5\.(?:26|27|28|29)\.txt|START-HIER\.txt|BEKENDE-BEPERKINGEN\.txt|READ-ME-FIRST\.html|VERSION\.txt)$)' -or $relative -notmatch '^[A-Za-z0-9_. -]+(?:/[A-Za-z0-9_. -]+)*$' -or @($relative.Split('/') | Where-Object {$_ -eq '.' -or $_ -eq '..' -or $_.EndsWith('.') -or $_.EndsWith(' ')}).Count) {throw 'Invalid recovery program path.'}
  $target=[IO.Path]::GetFullPath((Join-Path $root $relative.Replace('/','\')))
  $copy=[IO.Path]::GetFullPath((Join-Path (Join-Path $backup 'files') $relative.Replace('/','\')))
  foreach($path in @($target,$copy,$transaction)) {
   $cursor=$path
   while($cursor) {
    if((Test-Path -LiteralPath $cursor) -and ((Get-Item -Force -LiteralPath $cursor).Attributes -band [IO.FileAttributes]::ReparsePoint)) {throw 'Linked recovery paths are not allowed.'}
    $cursor=Split-Path -Parent $cursor
   }
  }
  if($entry.existed -and ((Hash $copy) -ne $entry.previous_sha256)) {throw 'Recovery backup checksum failed.'}
  if(Test-Path -LiteralPath $target) {
   $actual=(Hash $target)
   if($actual -notin @($entry.sha256,$entry.previous_sha256)) {throw ('Program file changed since the interrupted upgrade; preserved: '+$relative)}
  }
  $operations += [pscustomobject]@{entry=$entry;target=$target;copy=$copy}
 }
 for($i=$operations.Count-1;$i -ge 0;$i--) {
  $op=$operations[$i]
  if($op.entry.existed) {
   Copy-Item -LiteralPath $op.copy -Destination $op.target -Force
   if((Hash $op.target) -ne $op.entry.previous_sha256) {throw 'Restored program checksum failed.'}
  } elseif(Test-Path -LiteralPath $op.target) {Remove-Item -LiteralPath $op.target -Force}
 }
 $journal.state='rolled-back'
 [IO.File]::WriteAllText($transaction,($journal | ConvertTo-Json -Depth 10),(New-Object Text.UTF8Encoding($false)))
 foreach ($markerName in @('.twf-maintenance','.tlf-maintenance')) { $marker=Join-Path $root $markerName; if(Test-Path -LiteralPath $marker) {Remove-Item -LiteralPath $marker -Force} }
 Write-Output 'Previous program files restored. Projects, settings and credentials were not changed.'
 exit 0
} catch {Write-Output ('Recovery stopped: '+$_.Exception.Message);exit 1}
finally {if($lock){$lock.Dispose()}}
