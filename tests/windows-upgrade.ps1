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
 & powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "$repo/installer-source/Setup-Bridge.ps1" -InstallRoot $dest -PackageZip $zip
 if($LASTEXITCODE -ne $expected){throw "Unexpected installer exit: $LASTEXITCODE (expected $expected)"}
}
if($env:TWF_BASELINE_ZIP){
 $original=(Resolve-Path $env:TWF_BASELINE_ZIP).Path
 Check ((Hash $original) -eq '761c6b85d95c750a39dd302404717b3e5cfd3e9104171996370a8e613d45fc3e') 'Embedded package SHA-256 mismatch'
 Bridge $target $original
}else{
$setup=Join-Path $work 'TWF1.0.2-Setup.exe'
& gh release download v1.0.2 --repo tonhaarmans/TWF --pattern TWF1.0.2-Setup.exe --dir $work
Check ($LASTEXITCODE -eq 0) 'Could not download the public installer'
Check ((Hash $setup) -eq '6496466f946ccb210d429517e99e818fa440726668fdd8c862944c56e06bbd7e') 'Baseline installer SHA-256 mismatch'
$p=Start-Process -FilePath $setup -ArgumentList @('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-',('/DIR="'+$target+'"'),('/LOG="'+$work+'/baseline.log"')) -PassThru -Wait
if($p.ExitCode -ne 0){Get-Content -LiteralPath "$work/baseline.log" -Tail 100 -ErrorAction SilentlyContinue; Get-ChildItem $env:TEMP -Filter "TWF-Setup-Bridge-*.log" | Sort-Object LastWriteTime -Descending | Select-Object -First 1 | ForEach-Object {Get-Content -LiteralPath $_.FullName -Tail 60}}
Check ($p.ExitCode -eq 0) "Baseline setup failed: $($p.ExitCode)"
}
$manifest=Get-Content -Raw "$target/release-manifest.json"|ConvertFrom-Json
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
# Retain the 1.0.2 version marker for this QA-only package; no release is produced.
[IO.File]::WriteAllText("$package/release-manifest.json",($manifest|ConvertTo-Json -Depth 20),[Text.UTF8Encoding]::new($false))
Add-Type -AssemblyName System.IO.Compression.FileSystem
$zip=Join-Path $work 'candidate-qa.zip'
[IO.Compression.ZipFile]::CreateFromDirectory($package,$zip)
$sentinels=@('projects/qa-personal/content.txt','themes/qa-custom/test.txt','storage/qa-settings.txt','storage/transfer/qa-history.txt')
foreach($rel in $sentinels){$p=Join-Path $target $rel;New-Item -ItemType Directory -Path (Split-Path -Parent $p) -Force|Out-Null;[IO.File]::WriteAllText($p,"QA preserve $rel")}
$preserve=@{}
foreach($rel in $sentinels){$preserve[$rel]=Hash (Join-Path $target $rel)}
Bridge $target $zip
foreach($rel in $sentinels){Check ((Hash (Join-Path $target $rel)) -eq $preserve[$rel]) "Personal data changed: $rel"}
foreach($rel in $changed){Check ((Hash (Join-Path $target $rel)) -eq (Hash (Join-Path $payload $rel))) "Patch not installed: $rel"}
Write-Host 'PASS: public baseline upgraded and personal fixture bytes preserved'
Bridge $clean $zip
foreach($rel in $changed){Check ((Hash (Join-Path $clean $rel)) -eq (Hash (Join-Path $payload $rel))) "Clean install mismatch: $rel"}
Write-Host 'PASS: clean candidate installation'
$edited=Join-Path $target 'gui-web/transfer.js'
[IO.File]::AppendAllText($edited,"// locally modified fixture")
$editedHash=Hash $edited;$manifestHash=Hash "$target/release-manifest.json"
Bridge $target $zip 1
Check ((Hash $edited) -eq $editedHash) 'Local program edit was overwritten'
Check ((Hash "$target/release-manifest.json") -eq $manifestHash) 'Manifest changed after refusal'
foreach($rel in $sentinels){Check ((Hash (Join-Path $target $rel)) -eq $preserve[$rel]) "Personal data changed after refusal: $rel"}
Write-Host 'PASS: modified file protected; existing installation unchanged'
