param(
  [Parameter(Mandatory=$true)][string]$Source,
  [Parameter(Mandatory=$true)][string]$Target
)
$ErrorActionPreference = 'Stop'

$Source = [System.IO.Path]::GetFullPath($Source).TrimEnd('\')
$Target = [System.IO.Path]::GetFullPath($Target).TrimEnd('\')

$requiredSource = @(
  'app',
  'bin',
  'commands',
  'projects\Extra',
  'themes',
  'runtime',
  'project-templates'
)
foreach ($rel in $requiredSource) {
  if (-not (Test-Path (Join-Path $Source $rel))) {
    throw "Source verification failed. Missing: $rel"
  }
}

if (Test-Path $Target) {
  throw "Target already exists. Refusing to merge: $Target"
}

Write-Host ''
Write-Host 'Copying BWP...' -ForegroundColor Cyan
New-Item -ItemType Directory -Path $Target | Out-Null

try {
  # Robocopy is robust for a local Windows directory tree.
  & robocopy $Source $Target /E /COPY:DAT /DCOPY:DAT /R:2 /W:1 /XJ /NFL /NDL /NP
  $rc = $LASTEXITCODE
  if ($rc -ge 8) {
    throw "Robocopy failed with exit code $rc"
  }

  $requiredTarget = @(
    'app\core\ProjectConfig.php',
    'bin\project-router.php',
    'commands\Create Project.cmd',
    'commands\List Projects.cmd',
    'commands\Update Project.cmd',
    'commands\Preview Project.cmd',
    'commands\Switch Project Theme.cmd',
    'commands\Move BWP.cmd',
    'projects\Extra\project.json',
    'themes',
    'runtime',
    'project-templates'
  )

  $missing = @()
  foreach ($rel in $requiredTarget) {
    if (-not (Test-Path (Join-Path $Target $rel))) {
      $missing += $rel
    }
  }
  if ($missing.Count -gt 0) {
    throw ('Target verification failed. Missing: ' + ($missing -join ', '))
  }

  # Verify that project.json is readable JSON.
  $projectJson = Join-Path $Target 'projects\Extra\project.json'
  try {
    $null = Get-Content $projectJson -Raw | ConvertFrom-Json
  } catch {
    throw "Target Extra project.json is not valid JSON."
  }

  # Search text configuration/code for hard-coded old installation path.
  # Report it, but don't silently rewrite user/project content.
  $escapedSource = [Regex]::Escape($Source)
  $hits = @()
  $extensions = @('*.php','*.cmd','*.ps1','*.json','*.md','*.txt')
  foreach ($pattern in $extensions) {
    Get-ChildItem $Target -Recurse -File -Filter $pattern -ErrorAction SilentlyContinue |
      Where-Object { $_.FullName -notmatch '\\storage\\' -and $_.FullName -notmatch '\\brain\\raw\\' } |
      ForEach-Object {
        try {
          if (Select-String -Path $_.FullName -Pattern $escapedSource -Quiet -ErrorAction Stop) {
            $hits += $_.FullName.Substring($Target.Length + 1)
          }
        } catch {}
      }
  }

  Write-Host ''
  Write-Host 'Target verification passed.' -ForegroundColor Green
  Write-Host ('New BWP root: ' + $Target)
  Write-Host ('Extra project: ' + (Join-Path $Target 'projects\Extra'))

  if ($hits.Count -gt 0) {
    Write-Host ''
    Write-Host 'WARNING: references to the old installation path were found:' -ForegroundColor Yellow
    $hits | Sort-Object -Unique | ForEach-Object { Write-Host ('  ' + $_) }
    Write-Host 'Do not delete the old folder until these are reviewed.'
  } else {
    Write-Host ''
    Write-Host 'No hard-coded references to the old BWP root were found in program/config text.' -ForegroundColor Green
  }

  Write-Host ''
  Write-Host 'The old BWP folder has been left untouched as rollback.'
  exit 0
}
catch {
  Write-Host ''
  Write-Host 'COPY/VERIFICATION FAILED.' -ForegroundColor Red
  Write-Host $_.Exception.Message -ForegroundColor Red
  Write-Host ''
  Write-Host 'The source was not deleted. The incomplete target may be removed manually.'
  exit 1
}
