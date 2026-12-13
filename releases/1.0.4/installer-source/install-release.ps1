param(
 [Parameter(Mandatory=$true)][string]$InstallRoot,
 [Parameter(Mandatory=$true)][string]$PackageRoot,
 [switch]$Uninstall
)
$ErrorActionPreference = 'Stop'
$root = $null; $backup = $null; $lock = $null; $mutex = $null; $hasMutex = $false
$written = New-Object 'System.Collections.Generic.List[object]'
$planned = @()
$markerCreated = $false
$activePath = ''
$setupLog = Join-Path ([IO.Path]::GetTempPath()) ('TWF-RC1-setup-' + [Guid]::NewGuid().ToString('N') + '.log')
function LogSetup([string]$Message) {
 try { Add-Content -LiteralPath $setupLog -Value (([DateTime]::UtcNow.ToString('o')) + ' ' + $Message) -Encoding UTF8 } catch { }
}
LogSetup 'Starting TWF 1.0.4 Windows setup.'
function Hash([string]$Path) {
 # Streaming SHA-256 via .NET; no PowerShell hashing cmdlet required.
 $sha=[System.Security.Cryptography.SHA256]::Create()
 try {
  $stream=[IO.File]::OpenRead($Path)
  try { return [BitConverter]::ToString($sha.ComputeHash($stream)).Replace('-','').ToLowerInvariant() }
  finally { $stream.Dispose() }
 } finally { $sha.Dispose() }
}
function SafePath([string]$Relative) {
 if ($Relative -notmatch '^[A-Za-z0-9_. -]+(?:/[A-Za-z0-9_. -]+)*$' -or
     @($Relative.Split('/') | Where-Object { $_ -eq '.' -or $_ -eq '..' -or $_.EndsWith('.') -or $_.EndsWith(' ') }).Count) { throw "Unsafe package path: $Relative" }
 $path = [IO.Path]::GetFullPath((Join-Path $root ($Relative.Replace('/', '\'))))
 if (-not $path.StartsWith($root + '\', [StringComparison]::OrdinalIgnoreCase)) { throw 'Package path escapes installation.' }
 $cursor = $path
 while ($cursor -and $cursor.StartsWith($root, [StringComparison]::OrdinalIgnoreCase)) {
  if (Test-Path -LiteralPath $cursor) {
   if ((Get-Item -Force -LiteralPath $cursor).Attributes -band [IO.FileAttributes]::ReparsePoint) { throw "Linked path is not allowed: $Relative" }
  }
  $cursor = Split-Path -Parent $cursor
 }
 return $path
}
function AssertClosed {
 foreach ($p in @(Get-Process -Name TLF,TWF,php,php-cgi -ErrorAction SilentlyContinue)) {
  if ($p.ProcessName -in @('TLF','TWF') -or ($p.Path -and $p.Path.StartsWith($root + '\', [StringComparison]::OrdinalIgnoreCase))) {
   throw 'Close TWF and its preview/build/publish processes before installing or uninstalling. No process will be stopped automatically.'
  }
 }
}
function WriteUtf8([string]$Path, [string]$Text) { [IO.File]::WriteAllText($Path, $Text, (New-Object Text.UTF8Encoding($false))) }
function Journal([string]$State) {
 # On 'applying' persist the COMPLETE write-ahead recovery plan once.
 # Each operation is already preflight-checked and its original bytes backed up.
 # A sudden process termination can be recovered without depending on a
 # repeatedly rewritten, ever-growing transaction.json file.
 $journalFiles = if ($State -eq 'applying') { @($planned) } else { @($written.ToArray()) }
 WriteUtf8 (Join-Path $backup 'transaction.json') (([ordered]@{version='1.0.4';installRoot=$root;state=$State;files=$journalFiles}) | ConvertTo-Json -Depth 10)
}
try {
 if (-not [IO.Path]::IsPathRooted($InstallRoot)) { throw 'An absolute installation folder is required.' }
 $root = [IO.Path]::GetFullPath($InstallRoot).TrimEnd('\')
 if ($root -eq [IO.Path]::GetPathRoot($root).TrimEnd('\') -or $root.Length -lt 5 -or $root.StartsWith('\\')) { throw 'Use a local application folder, not a drive root or network share.' }
 $cursor = $root
 while ($cursor) {
  if ((Test-Path -LiteralPath $cursor) -and ((Get-Item -Force -LiteralPath $cursor).Attributes -band [IO.FileAttributes]::ReparsePoint)) { throw 'Installation folder or parent is a linked directory.' }
  $cursor = Split-Path -Parent $cursor
 }
 $publicRoot = [IO.Path]::GetFullPath((Join-Path $env:LOCALAPPDATA 'TransLucid Web Factory')).TrimEnd('\')
 $isQA = (Split-Path -Parent $root) -ieq ([IO.Path]::GetFullPath($env:TEMP).TrimEnd('\')) -and (Split-Path -Leaf $root) -match '^TWF-RC1-QA-Run-[0-9a-f]{32}$'
 if ($root -ine $publicRoot -and -not $isQA) { throw 'Use the standard per-user TWF folder or an isolated QA folder.' }
 $packageFull = [IO.Path]::GetFullPath($PackageRoot).TrimEnd('\')
 if ($packageFull -ieq $root -or $packageFull.StartsWith($root + '\',[StringComparison]::OrdinalIgnoreCase) -or $root.StartsWith($packageFull + '\',[StringComparison]::OrdinalIgnoreCase)) { throw 'Keep the extracted installer separate from the installation.' }
 # A failed preflight can leave only the install lock in a new application folder.
 # Allow that precise retry case, but never ignore unknown files or recovery data.
 if ((Test-Path -LiteralPath $root) -and -not (Test-Path -LiteralPath (Join-Path $root 'release-manifest.json') -PathType Leaf)) {
  $unexpected=@(Get-ChildItem -LiteralPath $root -Force | Where-Object {
   $_.Name -ine '.twf-install.lock' -or $_.PSIsContainer -or ($_.Attributes -band [IO.FileAttributes]::ReparsePoint)
  })
  if($unexpected.Count){throw 'Existing nonempty folder has no release manifest. It was not changed.'}
 }
 if ($Uninstall -and -not (Test-Path -LiteralPath (Join-Path $root 'release-manifest.json') -PathType Leaf)) { throw 'No installed release manifest found.' }
 AssertClosed
 $manifest = Get-Content -Raw -LiteralPath (Join-Path $PackageRoot 'release-manifest.json') | ConvertFrom-Json
 if ($manifest.version -ne '1.0.4' -or $manifest.schema_version -ne 1 -or -not $manifest.files.Count) { throw 'Invalid release manifest.' }
 $allowedDirs = @('app','assets','bin','desktop-source','docs','forms','gui-web','project-templates','runtime','templates','themes','tools')
 $allowedFiles = @('ACKNOWLEDGEMENTS.txt','Microsoft.Web.WebView2.Core.dll','Microsoft.Web.WebView2.WinForms.dll','WebView2Loader.dll','Start-TLF.cmd','TWF.exe','TWF.exe.config','release-manifest.json','RELEASE-NOTES-0.5.29.txt','UPDATE-INSTRUCTIONS-0.5.29.txt','START-HIER.txt','BEKENDE-BEPERKINGEN.txt','READ-ME-FIRST.html','VERSION.txt')
 $seen = @{}
 foreach ($entry in $manifest.files) {
  $relative = [string]$entry.path; $target = SafePath $relative
  if ($relative -eq 'START-HIER.txt' -and $entry.policy -ne 'preserve') { throw 'Existing start instructions must be preserved.' }
  if ($seen.ContainsKey($relative.ToLowerInvariant())) { throw 'Duplicate package path.' }; $seen[$relative.ToLowerInvariant()] = $true
  $first = $relative.Split('/')[0]
  if (($relative.Contains('/') -and $first -notin $allowedDirs) -or (-not $relative.Contains('/') -and $relative -notin $allowedFiles)) { throw "Protected or unknown package path: $relative" }
  if ($entry.sha256 -notmatch '^[a-f0-9]{64}$' -or $entry.policy -notin @('managed','preserve')) { throw 'Invalid file policy or checksum.' }
  if (($relative.StartsWith('app/config/') -or $relative -eq 'runtime/php/php.ini' -or $relative -in @('TLF.exe.config','TWF.exe.config') -or $relative.StartsWith('project-templates/')) -and $entry.policy -ne 'preserve') { throw "Configuration must be preserved: $relative" }
 }
 if (-not $seen.ContainsKey('twf.exe') -or -not $seen.ContainsKey('gui-web/version.json')) { throw 'Incomplete application package.' }
 if (-not (Test-Path -LiteralPath $root)) { New-Item -ItemType Directory -Path $root | Out-Null }
 $digest = [BitConverter]::ToString([Security.Cryptography.SHA256]::Create().ComputeHash([Text.Encoding]::UTF8.GetBytes($root.ToLowerInvariant()))).Replace('-','')
 $mutex = New-Object Threading.Mutex($false, ('Local\TWF-Install-' + $digest))
 try { $hasMutex = $mutex.WaitOne(0) } catch [Threading.AbandonedMutexException] { $hasMutex = $true }
 if (-not $hasMutex) { throw 'Another TWF installer is using this folder.' }
 $lockPath = Join-Path $root '.twf-install.lock'; SafePath '.twf-install.lock' | Out-Null
 $lock = [IO.File]::Open($lockPath, [IO.FileMode]::OpenOrCreate, [IO.FileAccess]::ReadWrite, [IO.FileShare]::None)
 $marker = Join-Path $root '.twf-maintenance'
 if (Test-Path -LiteralPath $marker) { throw 'An interrupted installation needs recovery. See storage/update-backups; do not remove the maintenance marker until recovery is complete.' }
 # Stop on any previous incomplete transaction, including one interrupted before its marker was written.
 $backups = SafePath 'storage/update-backups'
 foreach ($journalPath in @(Get-ChildItem -LiteralPath $backups -Filter transaction.json -Recurse -ErrorAction SilentlyContinue)) {
  $previous = Get-Content -Raw -LiteralPath $journalPath.FullName | ConvertFrom-Json
  if ($previous.state -in @('applying','recovery-required')) { throw ('Incomplete upgrade found. Restore the program files using ' + $journalPath.FullName) }
 }
 if ($Uninstall) {
  if ((Hash (SafePath 'release-manifest.json')) -ne (Hash (Join-Path $PackageRoot 'release-manifest.json'))) { throw 'Use the installer package matching the installed release for uninstall.' }
  # Preflight every target before deleting any file.
  foreach ($entry in $manifest.files) { $null = SafePath $entry.path }
  # Never recurse-delete application directories: they can contain user additions.
  foreach ($entry in $manifest.files) {
   if ($entry.policy -ne 'managed') { continue }
   $target = SafePath $entry.path
   if ((Test-Path -LiteralPath $target -PathType Leaf) -and (Hash $target) -eq $entry.sha256) { Remove-Item -LiteralPath $target -Force }
  }
  Write-Output 'Application files removed. Projects, settings, credentials, sources, backups, custom files, and the WebView2 profile were kept.'
  exit 0
 }
 $isUpgrade = (Test-Path -LiteralPath (Join-Path $root 'TWF.exe')) -or (Test-Path -LiteralPath (Join-Path $root 'TLF.exe'))
 if ($isUpgrade) {
  $oldManifestPath = Join-Path $root 'release-manifest.json'
  if (-not (Test-Path -LiteralPath $oldManifestPath)) { throw 'Existing installation has no release manifest. It was not changed.' }
  $oldManifest = Get-Content -Raw -LiteralPath $oldManifestPath | ConvertFrom-Json
  if ($oldManifest.version -notin @('1.0.0','1.0.1','1.0.2','1.0.3','1.0.4')) { throw ('Expected validated 1.0.0, 1.0.1, 1.0.2, 1.0.3 or 1.0.4 baseline; found ' + $oldManifest.version + '. Installation not changed.') }
 }
 # Full preflight before any program file is written. Refuse unknown edited program files.
 $operations = @()
 foreach ($entry in $manifest.files) {
  $relative = [string]$entry.path; $target = SafePath $relative
  $source = Join-Path (Join-Path $PackageRoot 'payload') ($relative.Replace('/', '\'))
  if (-not (Test-Path -LiteralPath $source -PathType Leaf) -or (Hash $source) -ne $entry.sha256) { throw "Package integrity failed: $relative" }
  if (Test-Path -LiteralPath $target -PathType Container) { throw "Expected a file: $relative" }
  $exists = Test-Path -LiteralPath $target -PathType Leaf
  if ($exists -and $entry.policy -eq 'preserve') { continue }
  if ($exists) {
   $actual = Hash $target
   if ($actual -eq $entry.sha256) { continue }
   $accepted = @($entry.baseline_sha256)
   if ($relative -eq 'release-manifest.json') {
    if (-not $isUpgrade) { throw 'Unexpected manifest in new installation.' }
   } elseif ($actual -notin $accepted) { throw "Locally modified program file preserved: $relative. Resolve this custom file before upgrading." }
  }
  $operations += [pscustomobject]@{path=$relative;existed=$exists;sha256=$entry.sha256;source=$source}
 }
  # Install manifest as a separate, journalled final operation: a manifest cannot hash itself.
  # If upgrading, the previous manifest is backed up and can be restored by rollback.
  $manifestTarget = SafePath 'release-manifest.json'
  $manifestSource = Join-Path $PackageRoot 'release-manifest.json'
  $manifestExists = Test-Path -LiteralPath $manifestTarget -PathType Leaf
  $manifestHash = Hash $manifestSource
  if (-not $manifestExists -or (Hash $manifestTarget) -ne $manifestHash) {
   $operations += [pscustomobject]@{path='release-manifest.json';existed=$manifestExists;sha256=$manifestHash;source=$manifestSource}
  }
 # When upgrading an Inno-installed copy through the ZIP, keep its uninstall support in sync.
 # The two support files are journalled with the program, not added to the manifest itself.
 $support=SafePath 'installer-support'
 if ($isUpgrade -and (Test-Path -LiteralPath $support -PathType Container)) {
  $supportScript=SafePath 'installer-support/install-release.ps1'
  $supportManifest=SafePath 'installer-support/release-manifest.json'
  $oldScript=@($oldManifest.files | Where-Object {$_.path -eq 'bin/install-release.ps1'})
  if($oldScript.Count -ne 1){throw 'Installed manifest has no unique installer script.'}
  $oldSupportHash=Hash $oldManifestPath
  foreach($item in @(
   @{path='installer-support/install-release.ps1';source=(Join-Path $PackageRoot 'payload/bin/install-release.ps1');old=$oldScript[0].sha256},
   @{path='installer-support/release-manifest.json';source=$manifestSource;old=$oldSupportHash}
  )){
   $target=SafePath $item.path
   if(!(Test-Path -LiteralPath $target -PathType Leaf)){throw ('Incomplete installer support: '+$item.path)}
   $newHash=Hash $item.source
   $actual=Hash $target
   if($actual -eq $newHash){continue}
   if($actual -ne $item.old){throw ('Modified installer support preserved: '+$item.path)}
   $operations += [pscustomobject]@{path=$item.path;existed=$true;sha256=$newHash;source=$item.source}
  }
 }
 # Exercise the shipped runtime and isolated functional tests before modifying the installation.
 $phpRuntime=Join-Path (Join-Path $PackageRoot 'payload') 'runtime/php/php.exe'
 # Probe PHP once, after manifest verification, before the PHP lint loop.
 # A fresh Windows PC may lack the VC++ x64 runtime even when the ZIP is valid.
 LogSetup 'Checking PHP process startup (php -n -v).'
 # Keep the original .NET Process object and its handle alive until ExitCode
 # is read. Start-Process -PassThru may return an object with a null ExitCode.
 $probeInfo=[Diagnostics.ProcessStartInfo]::new()
 $probeInfo.FileName=$phpRuntime
 $probeInfo.Arguments='-n -v'
 $probeInfo.UseShellExecute=$false
 $probeInfo.CreateNoWindow=$true
 $probeInfo.RedirectStandardOutput=$true
 $probeInfo.RedirectStandardError=$true
 $probe=[Diagnostics.Process]::new()
 $probe.StartInfo=$probeInfo
 try {
  if(-not $probe.Start()){throw 'PHP process could not be started.'}
  # Drain both streams concurrently so neither can block the child process.
  $stdoutTask=$probe.StandardOutput.ReadToEndAsync()
  $stderrTask=$probe.StandardError.ReadToEndAsync()
  if(-not $probe.WaitForExit(30000)){
   # Stop only the process started by this probe.
   try { if(-not $probe.HasExited){$probe.Kill();[void]$probe.WaitForExit(5000)} } catch { }
   throw 'PHP startup timed out. Check Windows runtime prerequisites and security software.'
  }
  $rawCode=$probe.ExitCode
  if($null -eq $rawCode){throw 'PHP startup check could not retrieve the exit code. No installation changes made.'}
  $probeCode=[int]$rawCode
  $probeHex=[BitConverter]::ToUInt32([BitConverter]::GetBytes($probeCode),0).ToString('X8')
  if(-not $stdoutTask.Wait(5000) -or -not $stderrTask.Wait(5000)){throw 'PHP startup output could not be collected.'}
  $probeText=$stdoutTask.Result+[Environment]::NewLine+$stderrTask.Result
  LogSetup ('PHP startup exit '+$probeCode+' (0x'+$probeHex+')'+[Environment]::NewLine+$probeText)
  if($probeCode -ne 0 -or $probeText -notmatch '(?m)^PHP [0-9]+[.]'){
   if($probeHex -in @('C0000135','C000007B','C0000142')){
    throw ('PHP cannot start (0x'+$probeHex+'). Install or repair Microsoft Visual C++ Redistributable x64: https://aka.ms/vc14/vc_redist.x64.exe. If it still fails, send the setup log.')
   }
   throw ('PHP startup failed (0x'+$probeHex+'). See the setup log for diagnostics.')
  }
 } finally {
  $probe.Dispose()
 }
 Write-Output 'PASS: PHP process startup'
 foreach($entry in $manifest.files){
  if([IO.Path]::GetExtension([string]$entry.path) -eq '.php'){
   & $phpRuntime -n -l (Join-Path (Join-Path $PackageRoot 'payload') ([string]$entry.path))
   if($LASTEXITCODE -ne 0){throw ('PHP syntax check failed: '+$entry.path)}
  }
 }
 LogSetup 'Functional tests starting.'
  foreach($testName in @('test-multilingual.php','test-website-content.php','test-website-package-refresh.php','test-staging-cleanup.php','test-website-retired-pages.php','test-brain-note-recovery.php','test-source-languages.php','test-page-content-protection.php')){
  $testScript=Join-Path (Join-Path $PackageRoot 'payload/bin') $testName
  $testPrefix=Join-Path ([IO.Path]::GetTempPath()) ('TWF-test-'+[Guid]::NewGuid().ToString('N'))
  $stdoutFile=$testPrefix+'.out';$stderrFile=$testPrefix+'.err';$testIni=$testPrefix+'.ini'
  try {
   $testArgs=@('-n',('"'+$testScript+'"'))
   if($testName -eq 'test-source-languages.php'){
    $runtimeDir=Split-Path -Parent $phpRuntime
    $ini=[IO.File]::ReadAllText((Join-Path $runtimeDir 'tlf-php.ini-template')).Replace('__TLF_EXTENSION_DIR__',(Join-Path $runtimeDir 'ext').Replace('\','/'))
    WriteUtf8 $testIni $ini
    $testArgs=@('-c',('"'+$testIni+'"'),('"'+$testScript+'"'))
   }
   $testProcess=Start-Process -FilePath $phpRuntime -ArgumentList $testArgs -WindowStyle Hidden -Wait -PassThru -RedirectStandardOutput $stdoutFile -RedirectStandardError $stderrFile
   $testOutput=(Get-Content -LiteralPath $stdoutFile -Raw -ErrorAction SilentlyContinue)+(Get-Content -LiteralPath $stderrFile -Raw -ErrorAction SilentlyContinue)
   Write-Output $testOutput
   LogSetup ('Test '+$testName+' exit '+$testProcess.ExitCode+[Environment]::NewLine+$testOutput)
   if($testProcess.ExitCode -ne 0){throw ('Functional test failed: '+$testName+'. Full test output is in '+$setupLog)}
  } finally {
   Remove-Item -LiteralPath $stdoutFile,$stderrFile,$testIni -Force -ErrorAction SilentlyContinue
  }
 }
 LogSetup 'ALL FUNCTIONAL TESTS COMPLETED SUCCESSFULLY.'
 $backup = Join-Path $backups ('RC1-' + [DateTime]::UtcNow.ToString('yyyyMMdd-HHmmss') + '-' + [Guid]::NewGuid().ToString('N'))
 New-Item -ItemType Directory -Path $backup | Out-Null
 # Save all previous program bytes before starting the transaction. No project or secret is copied.
 foreach ($op in $operations) {
  if ($op.existed) {
   $copy = Join-Path (Join-Path $backup 'files') $op.path.Replace('/', '\')
   New-Item -ItemType Directory -Force -Path (Split-Path $copy) | Out-Null
   Copy-Item -LiteralPath (SafePath $op.path) -Destination $copy
   if ((Hash $copy) -ne (Hash (SafePath $op.path))) { throw 'Program backup verification failed.' }
  }
 }
 Journal 'prepared'
 WriteUtf8 $marker ('TWF installation in progress. Recovery: ' + $backup); $markerCreated = $true
 AssertClosed
 # Precompute a complete and immutable recovery plan BEFORE the first file write.
 # The original state of every existing target is backed up above.
 $planned = @($operations | ForEach-Object {
  $original = if ($_.existed) { Hash (Join-Path (Join-Path $backup 'files') $_.path.Replace('/', '\')) } else { $null }
  [pscustomobject]@{path=$_.path;existed=$_.existed;sha256=$_.sha256;previous_sha256=$original}
 })
 Journal 'applying'
 LogSetup ('Beginning file application. Planned operations: ' + $operations.Count)
 $operationIndex = 0
 foreach ($op in $operations) {
  $activePath = $op.path
  $target = SafePath $op.path
  New-Item -ItemType Directory -Force -Path (Split-Path $target) | Out-Null
  # The complete plan is already durable, so DON'T serialize it for every file.
  $written.Add($planned[$operationIndex])
  $previousHash = $planned[$operationIndex].previous_sha256
  $temporary = $target + '.twf-new-' + [Guid]::NewGuid().ToString('N')
  try {
   Copy-Item -LiteralPath $op.source -Destination $temporary
   if ((Hash $temporary) -ne $op.sha256) { throw "Staged file verification failed: $($op.path)" }
   if ($op.existed) {
    # Windows PowerShell 5.1 can bind $null to an empty string for the backup
    # argument. Use an explicit path; keep the original preflight backup intact.
    $replacementBackup = Join-Path (Join-Path $backup 'replace-originals') $op.path.Replace('/', '\')
    New-Item -ItemType Directory -Force -Path (Split-Path $replacementBackup) | Out-Null
    [IO.File]::Replace($temporary, $target, $replacementBackup)
    if ((Hash $replacementBackup) -ne $previousHash) { throw "Program changed during replacement: $($op.path)" }
   } else { [IO.File]::Move($temporary, $target) }
  } finally { if (Test-Path -LiteralPath $temporary) { Remove-Item -LiteralPath $temporary -Force } }
  $operationIndex++
  if (($operationIndex % 25) -eq 0 -or $operationIndex -eq $operations.Count) {
   LogSetup ('Installed ' + $operationIndex + '/' + $operations.Count + ' files. Last: ' + $op.path)
  }
 }
 foreach ($entry in $manifest.files) {
  if ($entry.policy -eq 'managed' -and (Hash (SafePath $entry.path)) -ne $entry.sha256) { throw "Installed integrity failed: $($entry.path)" }
 }
 # A fresh installation receives a demo only when there is no existing projects folder or workspace choice.
 # Upgrades never add, replace, rename or delete a project.
 if (-not $isUpgrade -and -not (Test-Path -LiteralPath (Join-Path $root 'projects')) -and
     -not (Test-Path -LiteralPath (Join-Path $root 'tlf-workspace.json')) -and $true) {
  $seed = Join-Path $root ('demo-seed-' + [Guid]::NewGuid().ToString('N'))
  try {
   New-Item -ItemType Directory -Path $seed | Out-Null
   Copy-Item -LiteralPath (Join-Path $PackageRoot 'payload/project-templates/rc1-demo-seeds/arqvista'),(Join-Path $PackageRoot 'payload/project-templates/rc1-demo-seeds/field-guide'),(Join-Path $PackageRoot 'payload/project-templates/rc1-demo-seeds/field-notes-magazine'),(Join-Path $PackageRoot 'payload/project-templates/rc1-demo-seeds/forma-and-field'),(Join-Path $PackageRoot 'payload/project-templates/rc1-demo-seeds/open-space'),(Join-Path $PackageRoot 'payload/project-templates/rc1-demo-seeds/studio-forma'),(Join-Path $PackageRoot 'payload/project-templates/rc1-demo-seeds/the-quiet-observer'),(Join-Path $PackageRoot 'payload/project-templates/rc1-demo-seeds/wanderlust') -Destination $seed -Recurse
   [IO.Directory]::Move($seed, (Join-Path $root 'projects'))
  } finally { if (Test-Path -LiteralPath $seed) { Remove-Item -LiteralPath $seed -Recurse -Force } }
 }
 Journal 'complete'
 Remove-Item -LiteralPath $marker -Force; $markerCreated = $false
 Write-Output ('TWF 1.0.4 installed and verified. Program recovery backup: ' + $backup)
  LogSetup ('Installation complete. Recovery backup: ' + $backup)
  # Move our install log into the recovery folder, then clear the temporary copy.
  try {
   Copy-Item -LiteralPath $setupLog -Destination (Join-Path $backup 'setup.log') -Force
   Remove-Item -LiteralPath $setupLog -Force -ErrorAction SilentlyContinue
  } catch { }
  exit 0
} catch {
 $failure = $_.Exception.Message
 LogSetup ('Installation failed. File: ' + $activePath + '. ' + $_.Exception.ToString() + [Environment]::NewLine + $_.ScriptStackTrace)
 $recoveryErrors = @()
 if ($backup -and $written.Count) {
  for ($i = $written.Count - 1; $i -ge 0; $i--) {
   $op = $written[$i]
   try {
    $target = SafePath $op.path
    if ($op.existed) {
     $copy = Join-Path (Join-Path $backup 'files') $op.path.Replace('/', '\')
     Copy-Item -LiteralPath $copy -Destination $target -Force
     if ((Hash $target) -ne (Hash $copy)) { throw 'Restored program checksum failed.' }
    }
    elseif (Test-Path -LiteralPath $target) { Remove-Item -LiteralPath $target -Force }
   } catch { $recoveryErrors += $op.path }
  }
  if ($recoveryErrors.Count) { Journal 'recovery-required' } else { Journal 'rolled-back' }
 }
 if ($markerCreated -and -not $recoveryErrors.Count) { Remove-Item -LiteralPath $marker -Force -ErrorAction SilentlyContinue }
 Write-Output ('TWF_ERROR: ' + ($failure -replace '[\r\n]+',' '))
 Write-Output ('Installation stopped: ' + $failure)
 Write-Output ('Full error log: ' + $setupLog)
 if ($recoveryErrors.Count) { Write-Output ('Manual program recovery required: ' + ($recoveryErrors -join ', ') + '. Backup: ' + $backup) }
 elseif ($written.Count) { Write-Output 'Previous program files restored. User data was not modified.' }
 exit 1
} finally {
 if ($lock) { $lock.Dispose() }
 if ($hasMutex -and $mutex) { $mutex.ReleaseMutex() }
 if ($mutex) { $mutex.Dispose() }
}
