# CI-only: use the exact public installer as the baseline, never a personal installation.
$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -ne 'true'){throw 'This test may only run on a disposable GitHub runner.'}
$repo=(Resolve-Path "$PSScriptRoot/..").Path
$work=Join-Path $env:RUNNER_TEMP ('twf-qa-'+[guid]::NewGuid().ToString('N'))
$target=Join-Path $env:LOCALAPPDATA 'TransLucid Web Factory'
if(Test-Path -LiteralPath $target){throw 'Unexpected existing installation on CI runner'}
$clean=Join-Path $env:TEMP ('TWF-RC1-QA-Run-'+[guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $work|Out-Null
function Hash($p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash.ToLowerInvariant()}
function Check($ok,$msg){if(!$ok){throw $msg}}
function Bridge($dest,$zip,$expected=0){
 & powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "$installer/Setup-Bridge.ps1" -InstallRoot $dest -PackageZip $zip
 if($LASTEXITCODE -ne $expected){throw "Unexpected installer exit: $LASTEXITCODE (expected $expected)"}
}
$setup=Join-Path $work 'TWF1.0.2-Setup.exe'
& gh release download v1.0.2 --repo tonhaarmans/TWF --pattern TWF1.0.2-Setup.exe --dir $work
Check ($LASTEXITCODE -eq 0) 'Could not download the public installer'
Check ((Hash $setup) -eq '6496466f946ccb210d429517e99e818fa440726668fdd8c862944c56e06bbd7e') 'Baseline installer SHA-256 mismatch'
$p=Start-Process -FilePath $setup -ArgumentList @('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-',('/DIR="'+$target+'"'),('/LOG="'+$work+'/baseline.log"')) -PassThru -Wait
if($p.ExitCode -ne 0){Get-Content -LiteralPath "$work/baseline.log" -Tail 100 -ErrorAction SilentlyContinue; Get-ChildItem $env:TEMP -Filter "TWF-Setup-Bridge-*.log" | Sort-Object LastWriteTime -Descending | Select-Object -First 1 | ForEach-Object {Get-Content -LiteralPath $_.FullName -Tail 60}}
Check ($p.ExitCode -eq 0) "Baseline setup failed: $($p.ExitCode)"
# Also accept and test the previously distributed 1.0.3 candidate, not arbitrary local edits.
$priorZip=Join-Path $work 'previous-candidate.zip'
$priorDir=Join-Path $work 'previous-candidate'
& curl.exe -fsSL -H "Authorization: Bearer $env:GH_TOKEN" -H "Accept: application/vnd.github+json" -o $priorZip https://api.github.com/repos/tonhaarmans/TWF/actions/artifacts/16401418313/zip
Check ($LASTEXITCODE -eq 0) 'Could not download previous verified candidate artifact'
Check ((Hash $priorZip) -eq '496cf6be490bf07ba8a37e905a7be4cb4b32e19b94858ab0288cdedf57d9fcc9') 'Previous candidate artifact SHA-256 mismatch'
Expand-Archive -LiteralPath $priorZip -DestinationPath $priorDir
$priorSetup=Join-Path $priorDir 'TWF1.0.3-Setup.exe'
$priorRoot=Join-Path $env:TEMP ('TWF-RC1-QA-Run-'+[guid]::NewGuid().ToString('N'))
# The public Inno setup accepts only its standard directory. On this disposable
# runner, park the already verified baseline, install the old candidate there,
# then move that fixture into the approved QA directory for the bridge test.
$holding=Join-Path $env:LOCALAPPDATA ('twf-baseline-'+[guid]::NewGuid().ToString('N'))
Move-Item -LiteralPath $target -Destination $holding
$p=Start-Process -FilePath $priorSetup -ArgumentList @('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-',('/LOG="'+$work+'/previous.log"')) -PassThru -Wait
if($p.ExitCode -ne 0){Get-Content -LiteralPath "$work/previous.log" -Tail 100 -ErrorAction SilentlyContinue; Get-ChildItem $env:TEMP -Filter "TWF-Setup-Bridge-*.log" | Sort-Object LastWriteTime -Descending | Select-Object -First 1 | ForEach-Object {Get-Content -LiteralPath $_.FullName -Tail 60}}
Check ($p.ExitCode -eq 0) "Previous candidate setup failed: $($p.ExitCode)"
Move-Item -LiteralPath $target -Destination $priorRoot
Move-Item -LiteralPath $holding -Destination $target
$priorManifest=Get-Content -Raw -Encoding UTF8 "$priorRoot/release-manifest.json"|ConvertFrom-Json
Check ($priorManifest.version -eq '1.0.3') 'Unexpected previous candidate version'
$priorHashes=@{}
foreach($entry in $priorManifest.files){
 Check ((Hash (Join-Path $priorRoot $entry.path)) -eq $entry.sha256) "Previous candidate payload differs: $($entry.path)"
 $priorHashes[$entry.path]=@(@($entry.baseline_sha256)+@($entry.sha256)|Where-Object {$_}|Select-Object -Unique)
}
$manifest=Get-Content -Raw -Encoding UTF8 "$target/release-manifest.json"|ConvertFrom-Json
Check ($manifest.version -eq '1.0.2') 'Unexpected baseline version'
$package=Join-Path $work 'candidate'
$payload=Join-Path $package 'payload'
New-Item -ItemType Directory -Path $payload -Force|Out-Null
$changed=@('gui-web/transfer-api.php','gui-web/transfer-worker.php','gui-web/recovery-lib.php','gui-web/step-workflow.js','gui-web/transfer.js')
foreach($entry in $manifest.files){
 $rel=$entry.path;$src=Join-Path $target $rel;$dst=Join-Path $payload $rel
 Check ((Hash $src) -eq $entry.sha256) "Baseline payload differs: $rel"
 New-Item -ItemType Directory -Path (Split-Path -Parent $dst) -Force|Out-Null
 if($rel -in $changed){
  $entry.baseline_sha256=@(@($entry.baseline_sha256)+@($entry.sha256)|Select-Object -Unique)
  Copy-Item -LiteralPath (Join-Path "$repo/payload" $rel) -Destination $dst
  $entry.sha256=Hash $dst
 }else{Copy-Item -LiteralPath $src -Destination $dst}
}

# Build a release candidate from the verified installed baseline.
$installer=Join-Path $work 'installer-source'
Copy-Item "$repo/installer-source" $installer -Recurse
function WriteText($path,$value){[IO.File]::WriteAllText($path,$value,[Text.UTF8Encoding]::new($false))}
# Preserve non-ASCII symbols and any existing BOM when changing ASCII version text.
$strictUtf8=[Text.UTF8Encoding]::new($false,$true)
function ReplaceVersion($path){
 $original=[IO.File]::ReadAllBytes($path)
 $decoded=$strictUtf8.GetString($original)
 $updated=$decoded.Replace('1.0.2','1.0.3')
 [IO.File]::WriteAllBytes($path,$strictUtf8.GetBytes($updated))
}
# The original GUI HTML must be preserved byte-for-byte except the version token.
# Check the actual installed bytes as well, not just repository source.
function CheckGuiEncoding($path){
 $actual=$strictUtf8.GetString([IO.File]::ReadAllBytes($path))
 Check ($actual -ceq $expectedGui) 'GUI HTML changed beyond version substitution (possible encoding regression)'
 Check ($actual.Contains([string][char]0x25D0)) 'Appearance icon missing or corrupted'
}
$expectedGui=$strictUtf8.GetString([IO.File]::ReadAllBytes((Join-Path $target 'gui-web/index.html'))).Replace('1.0.2','1.0.3')
$versioned=@('VERSION.txt','gui-web/index.html','gui-web/version.json','gui-web/release-notes.html','desktop-source/TWF-AssemblyInfo.cs','bin/install-release.ps1','bin/recover-upgrade.ps1')
foreach($rel in $versioned){ReplaceVersion (Join-Path $payload $rel)}
CheckGuiEncoding (Join-Path $payload "gui-web/index.html")
$p=Join-Path $payload 'bin/install-release.ps1'
WriteText $p ((Get-Content -Raw -Encoding UTF8 $p).Replace("'1.0.0','1.0.1','1.0.3'","'1.0.0','1.0.1','1.0.2','1.0.3'").Replace('1.0.1 or 1.0.3','1.0.1, 1.0.2 or 1.0.3'))
$p=Join-Path $payload 'bin/recover-upgrade.ps1'
WriteText $p ((Get-Content -Raw -Encoding UTF8 $p).Replace("'1.0.1','1.0.3'","'1.0.1','1.0.2','1.0.3'"))
$p=Join-Path $payload 'gui-web/version.json'
$v=Get-Content -Raw -Encoding UTF8 $p|ConvertFrom-Json
$v.release_revision=35;$v.feature_update='1.0.3-publish-reliability'
WriteText $p ($v|ConvertTo-Json -Depth 10)
WriteText "$payload/VERSION.txt" "TransLucid Web Factory 1.0.3
Windows build 1.0.3
Final release
Revision 35
"
WriteText "$payload/gui-web/release-notes.html" '<!doctype html><html lang="en"><meta charset="utf-8"><title>TWF 1.0.3</title><h1>TransLucid Web Factory 1.0.3</h1><h2>Changes</h2><ul><li>Publication status and review belong to the current package.</li><li>Reliable hosting connection status and upload availability.</li><li>Actual byte progress during file transfers.</li><li>Faster publish: unchanged files with matching size and modification time are not downloaded again; changed targets still receive full content checks.</li></ul><h2>Wijzigingen</h2><ul><li>Publicatiestatus en vergelijking horen bij het actuele pakket.</li><li>Betrouwbare hostingstatus en uploadknop.</li><li>Werkelijke bytevoortgang bij overdrachten.</li><li>Snellere publicatie: ongewijzigde bestanden met dezelfde grootte en wijzigingstijd worden niet opnieuw gedownload; te wijzigen bestanden worden volledig gecontroleerd.</li></ul></html>'
$desktop=Join-Path $payload 'desktop-source'
$framework=Join-Path $env:WINDIR 'Microsoft.NET\Framework64\v4.0.30319'
$csc=Join-Path $framework 'csc.exe'
$extraRefs=@()
$windowsBase=@("$framework/WPF/WindowsBase.dll","$framework/WindowsBase.dll","$env:WINDIR/Microsoft.NET/assembly/GAC_MSIL/WindowsBase/v4.0_4.0.0.0__31bf3856ad364e35/WindowsBase.dll")|Where-Object {Test-Path -LiteralPath $_}|Select-Object -First 1
if($windowsBase){$extraRefs+=('/reference:'+$windowsBase)}
$exe=Join-Path $payload 'TWF.exe'
& $csc /nologo /target:winexe /platform:x64 /optimize+ "/out:$exe" "/win32icon:$desktop\TLF.ico" "/win32manifest:$desktop\TLF.manifest" /reference:System.dll /reference:System.Core.dll /reference:System.Windows.Forms.dll /reference:System.Drawing.dll @extraRefs "/reference:$payload\Microsoft.Web.WebView2.Core.dll" "/reference:$payload\Microsoft.Web.WebView2.WinForms.dll" "$desktop\TLF.cs" "$desktop\TWF-AssemblyInfo.cs"
Check ($LASTEXITCODE -eq 0) 'Desktop compilation failed'
Check ([Reflection.AssemblyName]::GetAssemblyName($exe).Version.ToString() -eq '1.0.3.0') 'Desktop version mismatch'
$manifest.version='1.0.3'
foreach($entry in $manifest.files){
 if($priorHashes.ContainsKey($entry.path)){
  $entry.baseline_sha256=@(@($entry.baseline_sha256)+@($priorHashes[$entry.path])|Select-Object -Unique)
 }
 $hash=Hash (Join-Path $payload $entry.path)
 if($hash -ne $entry.sha256){$entry.baseline_sha256=@(@($entry.baseline_sha256)+@($entry.sha256)|Select-Object -Unique);$entry.sha256=$hash}
}
WriteText "$package/release-manifest.json" ($manifest|ConvertTo-Json -Depth 20)
Copy-Item "$package/release-manifest.json" "$installer/release-manifest.json" -Force
Copy-Item "$payload/bin/install-release.ps1" "$installer/install-release.ps1" -Force
ReplaceVersion "$installer/TWF1.0.iss"
Add-Type -AssemblyName System.IO.Compression.FileSystem
$zip=Join-Path $work 'TWF1.0.3.zip'
[IO.Compression.ZipFile]::CreateFromDirectory($package,$zip,[IO.Compression.CompressionLevel]::Optimal,$false)
$iscc=@("$env:ProgramFiles/Inno Setup 6/ISCC.exe",("${env:ProgramFiles(x86)}/Inno Setup 6/ISCC.exe"))|Where-Object {Test-Path -LiteralPath $_}|Select-Object -First 1
if(!$iscc){throw 'Inno Setup compiler not found'}
& $iscc "$installer/TWF1.0.iss"
Check ($LASTEXITCODE -eq 0) 'Installer compilation failed'
$candidateExe=Join-Path $installer 'Output/TWF1.0.3-Setup.exe'
Check (Test-Path -LiteralPath $candidateExe) 'Installer missing'
$sentinels=@('projects/qa-personal/content.txt','themes/qa-custom/test.txt','storage/qa-settings.txt','storage/transfer/qa-history.txt')
foreach($rel in $sentinels){$p=Join-Path $target $rel;New-Item -ItemType Directory -Path (Split-Path -Parent $p) -Force|Out-Null;[IO.File]::WriteAllText($p,"QA preserve $rel")}
$preserve=@{}
foreach($rel in $sentinels){$preserve[$rel]=Hash (Join-Path $target $rel)}
$p=Start-Process -FilePath $candidateExe -ArgumentList @('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-',('/LOG="'+$work+'/candidate.log"')) -PassThru -Wait
if($p.ExitCode -ne 0){Get-Content "$work/candidate.log" -Tail 100;throw "Candidate setup failed: $($p.ExitCode)"}
Check ((Get-Content -Raw -Encoding UTF8 "$target/release-manifest.json"|ConvertFrom-Json).version -eq '1.0.3') 'Installed version mismatch'
foreach($rel in $sentinels){Check ((Hash (Join-Path $target $rel)) -eq $preserve[$rel]) "Personal data changed: $rel"}
foreach($rel in $changed){Check ((Hash (Join-Path $target $rel)) -eq (Hash (Join-Path $payload $rel))) "Patch not installed: $rel"}
CheckGuiEncoding (Join-Path $target 'gui-web/index.html')
Write-Host 'PASS: public baseline upgraded and personal fixture bytes preserved; GUI UTF-8 intact'
Bridge $clean $zip
foreach($rel in $changed){Check ((Hash (Join-Path $clean $rel)) -eq (Hash (Join-Path $payload $rel))) "Clean install mismatch: $rel"}
CheckGuiEncoding (Join-Path $clean 'gui-web/index.html')
Write-Host 'PASS: clean candidate installation, GUI UTF-8 intact'
foreach($rel in $sentinels){$p=Join-Path $priorRoot $rel;New-Item -ItemType Directory -Path (Split-Path -Parent $p) -Force|Out-Null;[IO.File]::WriteAllText($p,"QA preserve $rel")}
Bridge $priorRoot $zip
foreach($rel in $changed){Check ((Hash (Join-Path $priorRoot $rel)) -eq (Hash (Join-Path $payload $rel))) "Prior candidate upgrade mismatch: $rel"}
foreach($rel in $sentinels){Check ((Hash (Join-Path $priorRoot $rel)) -eq $preserve[$rel]) "Prior candidate personal data changed: $rel"}
CheckGuiEncoding (Join-Path $priorRoot 'gui-web/index.html')
Write-Host 'PASS: previous 1.0.3 candidate upgraded with personal fixture bytes preserved; GUI UTF-8 intact'

$edited=Join-Path $target 'gui-web/transfer.js'
[IO.File]::AppendAllText($edited,"// locally modified fixture")
$editedHash=Hash $edited;$manifestHash=Hash "$target/release-manifest.json"
Bridge $target $zip 1
Check ((Hash $edited) -eq $editedHash) 'Local program edit was overwritten'
Check ((Hash "$target/release-manifest.json") -eq $manifestHash) 'Manifest changed after refusal'
foreach($rel in $sentinels){Check ((Hash (Join-Path $target $rel)) -eq $preserve[$rel]) "Personal data changed after refusal: $rel"}
Write-Host 'PASS: modified file protected; existing installation unchanged'

Copy-Item $candidateExe "$repo/TWF1.0.3-Setup.exe"
"$((Hash $candidateExe))  TWF1.0.3-Setup.exe" | Set-Content "$repo/TWF1.0.3-Setup.sha256" -Encoding ASCII
exit 0
