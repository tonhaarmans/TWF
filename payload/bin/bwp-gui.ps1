param([string]$EngineRoot)

$ErrorActionPreference = 'Stop'

if ([string]::IsNullOrWhiteSpace($EngineRoot)) {
    $EngineRoot = Split-Path -Parent $PSScriptRoot
}
$EngineRoot = (Resolve-Path $EngineRoot).Path

Add-Type -AssemblyName System.Windows.Forms
Add-Type -AssemblyName System.Drawing
function Load-RpImage([string]$path) {
    if (-not (Test-Path $path)) { return $null }
    try {
        $bytes = [System.IO.File]::ReadAllBytes($path)
        $ms = New-Object System.IO.MemoryStream(,$bytes)
        $img = [System.Drawing.Image]::FromStream($ms)
        return New-Object System.Drawing.Bitmap($img)
    } catch { return $null }
}

[System.Windows.Forms.Application]::EnableVisualStyles()

$projectsRoot = Join-Path $EngineRoot 'projects'
$currentFile = Join-Path $EngineRoot '.bwp-current-project'
$php = Join-Path $EngineRoot 'runtime\php\php.exe'

function Read-JsonFile([string]$file) {
    if (-not (Test-Path -LiteralPath $file)) { return $null }
    try {
        return Get-Content -LiteralPath $file -Raw | ConvertFrom-Json
    } catch {
        return $null
    }
}

function Get-Projects {
    $items = @()
    if (-not (Test-Path $projectsRoot)) { return $items }

    foreach ($dir in Get-ChildItem -LiteralPath $projectsRoot -Directory | Sort-Object Name) {
        $cfgFile = Join-Path $dir.FullName 'project.json'
        $cfg = Read-JsonFile $cfgFile
        if (-not $cfg) { continue }
        if ([string]$cfg.project_id -ne $dir.Name) { continue }

        $source = 'BWP graph'
        if ($cfg.content_source) {
            $rawSource = ([string]$cfg.content_source).ToLowerInvariant()
            if ($rawSource -eq 'thebrain') { $source = 'TheBrain' }
            elseif ($rawSource -in @('native','graph','json')) { $source = 'BWP graph' }
            else { $source = [string]$cfg.content_source }
        } elseif (Test-Path (Join-Path $dir.FullName 'brain\raw\thoughts.json')) {
            $source = 'TheBrain'
        } elseif (Test-Path (Join-Path $dir.FullName 'graph.json')) {
            $source = 'BWP graph'
        }

        $items += [pscustomobject]@{
            Id = $dir.Name
            Name = if ($cfg.name) { [string]$cfg.name } else { $dir.Name }
            Theme = if ($cfg.theme) { [string]$cfg.theme } else { 'default' }
            Type = if ($cfg.project_type) { [string]$cfg.project_type } else { 'legacy' }
            Source = $source
            Port = if ($cfg.preview -and $cfg.preview.port) { [int]$cfg.preview.port } else { 8787 }
            Root = $dir.FullName
            Config = $cfg
        }
    }
    # Keep disposable development fixtures on disk, but out of the normal
    # user-facing project list.
    $hiddenDevIds = @('NativeGraphPOC','TheBrainGraphPOC','SpreadsheetPOC','test')
    $items = @($items | Where-Object {
        $id = [string]$_.Id
        $type = [string]$_.Type
        $isKnownDev = $hiddenDevIds -contains $id
        $isDevType = ($type -match '(?i)(^|[-_\s])(poc|test|internal|development)([-_\s]|$)')
        -not ($isKnownDev -or $isDevType)
    })
    return @($items)
}

function Get-CurrentId {
    if (Test-Path $currentFile) {
        return (Get-Content -LiteralPath $currentFile -Raw).Trim()
    }
    return ''
}

function Set-CurrentId([string]$id) {
    $id | Set-Content -LiteralPath $currentFile -Encoding ascii
}

function Start-ConsoleAction([string]$title, [string]$commandLine, [string]$resultPath = '') {
    $actionsDir = Join-Path $EngineRoot 'storage\gui-actions'
    if (-not (Test-Path $actionsDir)) {
        New-Item -ItemType Directory -Force -Path $actionsDir | Out-Null
    }

    $stamp = Get-Date -Format 'yyyyMMdd-HHmmss-fff'
    $wrapper = Join-Path $actionsDir ("action-" + $stamp + ".cmd")
    $safeTitle = $title.Replace('"','')
    $resultLines = ''
    if (-not [string]::IsNullOrWhiteSpace($resultPath)) {
        $safeResult = $resultPath.Replace('"','')
        $resultLines = @"
if "%RC%"=="0" (
  >"$safeResult" echo success
) else (
  >"$safeResult" echo failed
)
"@
    }

    $body = @"
@echo off
title $safeTitle
$commandLine
set "RC=%ERRORLEVEL%"
$resultLines
echo.
if "%RC%"=="0" (
  echo Completed successfully.
) else (
  echo FAILED with exit code %RC%.
)
echo.
echo Press any key to close this window...
pause >nul
exit /b %RC%
"@

    Set-Content -LiteralPath $wrapper -Value $body -Encoding ascii
    Start-Process -FilePath 'cmd.exe' -ArgumentList @('/c', "`"$wrapper`"") | Out-Null
}

function Start-Preview($project) {
    $buildState = Get-BuildState $project
    if ($buildState.Status -eq 'building') {
        [System.Windows.Forms.MessageBox]::Show('A build is still running. Wait until it completes before starting Preview.','TransLucid Web Factory','OK','Information') | Out-Null
        return
    }
    if ($buildState.Status -eq 'failed' -or $buildState.Status -eq 'none') {
        [System.Windows.Forms.MessageBox]::Show('There is no confirmed successful build to preview. Run Build Now first. The last working site, if any, has not been replaced.','TransLucid Web Factory','OK','Warning') | Out-Null
        return
    }
    $script = Join-Path $EngineRoot 'bin\preview-project.ps1'
    if (-not (Test-Path $script)) {
        [System.Windows.Forms.MessageBox]::Show(
            "Generic Preview helper is missing:`n$script",
            'BWP Preview',
            'OK',
            'Error'
        ) | Out-Null
        return
    }

    # RP 10.4a: do not claim a preview if the requested port is already occupied.
    # This also avoids mistaking an older orphan preview server for the new preview.
    $listener = Get-NetTCPConnection -LocalAddress '127.0.0.1' -LocalPort $project.Port -State Listen -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($listener) {
        [System.Windows.Forms.MessageBox]::Show(
            "Preview port $($project.Port) is already in use (PID $($listener.OwningProcess)). Close the older Preview/server window and try again.",
            'TransLucid Web Factory - Preview',
            'OK',
            'Warning'
        ) | Out-Null
        return
    }

    $args = @(
        '-NoProfile',
        '-ExecutionPolicy','Bypass',
        '-File',"`"$script`"",
        '-ProjectId',"`"$($project.Id)`"",
        '-Port',"$($project.Port)",
        '-EngineRoot',"`"$EngineRoot`""
    )
    $script:previewPending = [pscustomobject]@{
        ProjectId = $project.Id
        BuildToken = (Get-BuildToken $project)
        Started = Get-Date
    }
    Start-Process -FilePath 'powershell.exe' -ArgumentList $args | Out-Null
}

function Start-Update($project) {
    if ($project.Source -ne 'TheBrain') {
        [System.Windows.Forms.MessageBox]::Show(
            "This project uses graph.json directly.`nThere is no TheBrain source configured.",
            'TransLucid Web Factory - Update from source',
            'OK',
            'Information'
        ) | Out-Null
        return
    }

    $syncMode = ''
    if ($project.Config.source_sync -and $project.Config.source_sync.mode) {
        $syncMode = ([string]$project.Config.source_sync.mode).ToLowerInvariant()
    }

    if ($syncMode -eq 'canonical-graph') {
        $syncScript = Join-Path $EngineRoot 'bin\sync-canonical-brain.php'
        if (-not (Test-Path $php) -or -not (Test-Path $syncScript)) {
            [System.Windows.Forms.MessageBox]::Show(
                "Canonical TheBrain sync helper is missing:`n$syncScript",
                'TransLucid Web Factory',
                'OK',
                'Error'
            ) | Out-Null
            return
        }

        $dlg = New-Object System.Windows.Forms.FolderBrowserDialog
        $dlg.Description = 'Choose the new TheBrain export folder (the folder containing thoughts.json and links.json, or its parent export folder).'
        $dlg.ShowNewFolderButton = $false
        if ($dlg.ShowDialog() -ne [System.Windows.Forms.DialogResult]::OK) { return }

        $chosen = $dlg.SelectedPath
        $thoughts = Join-Path $chosen 'thoughts.json'
        $links = Join-Path $chosen 'links.json'
        $nested = Join-Path $chosen 'export'
        if ((-not (Test-Path $thoughts)) -or (-not (Test-Path $links))) {
            if ((Test-Path (Join-Path $nested 'thoughts.json')) -and (Test-Path (Join-Path $nested 'links.json'))) {
                $chosen = $nested
            } else {
                [System.Windows.Forms.MessageBox]::Show(
                    "This folder is not a valid TheBrain export.`n`nExpected thoughts.json and links.json.",
                    'TransLucid Web Factory',
                    'OK',
                    'Warning'
                ) | Out-Null
                return
            }
        }

        $line = "`"$php`" `"$syncScript`" `"$($project.Id)`" `"$chosen`""
        Start-ConsoleAction "TransLucid Web Factory - Update from TheBrain - $($project.Id)" $line
        return
    }

    $script = Join-Path $EngineRoot 'bin\update-one-project.php'
    if (-not (Test-Path $php) -or -not (Test-Path $script)) {
        [System.Windows.Forms.MessageBox]::Show('BWP update helper is missing.','TransLucid Web Factory','OK','Error') | Out-Null
        return
    }
    $line = "`"$php`" `"$script`" `"$($project.Id)`""
    Start-ConsoleAction "TransLucid Web Factory - Update $($project.Id)" $line
}

function Get-BuildStatePath($project) {
    $dir = Join-Path $project.Root 'storage\rp'
    if (-not (Test-Path $dir)) { New-Item -ItemType Directory -Force -Path $dir | Out-Null }
    return (Join-Path $dir 'build-state.txt')
}

function Get-BuildState($project) {
    $statePath = Get-BuildStatePath $project
    if (Test-Path $statePath) {
        $value = (Get-Content -LiteralPath $statePath -Raw -ErrorAction SilentlyContinue).Trim().ToLowerInvariant()
        $stamp = (Get-Item -LiteralPath $statePath).LastWriteTime
        return [pscustomobject]@{ Status=$value; Stamp=$stamp; Tracked=$true }
    }
    $dist = Join-Path $project.Root 'dist'
    if (Test-Path $dist) {
        $stamp = (Get-Item -LiteralPath $dist).LastWriteTime
        return [pscustomobject]@{ Status='existing'; Stamp=$stamp; Tracked=$false }
    }
    return [pscustomobject]@{ Status='none'; Stamp=$null; Tracked=$false }
}


function Get-PreviewStatePath($project) {
    $dir = Join-Path $project.Root 'storage\rp'
    if (-not (Test-Path $dir)) { New-Item -ItemType Directory -Force -Path $dir | Out-Null }
    return (Join-Path $dir 'preview-state.txt')
}

function Get-BuildToken($project) {
    $bs = Get-BuildState $project
    if ($bs.Status -ne 'success' -or $null -eq $bs.Stamp) { return '' }
    return $bs.Stamp.ToUniversalTime().Ticks.ToString()
}

function Get-PreviewState($project) {
    $path = Get-PreviewStatePath $project
    if (-not (Test-Path $path)) {
        return [pscustomobject]@{ Current=$false; PreviewedAt=$null; BuildToken='' }
    }
    try {
        $lines = @(Get-Content -LiteralPath $path -ErrorAction Stop)
        $token = ''
        $when = $null
        foreach ($line in $lines) {
            if ($line -like 'buildToken=*') { $token = $line.Substring('buildToken='.Length).Trim() }
            elseif ($line -like 'previewedAt=*') {
                $raw = $line.Substring('previewedAt='.Length).Trim()
                $parsed = [datetime]::MinValue
                if ([datetime]::TryParse($raw,[ref]$parsed)) { $when = $parsed }
            }
        }
        $currentToken = Get-BuildToken $project
        return [pscustomobject]@{
            Current = (-not [string]::IsNullOrWhiteSpace($currentToken) -and $token -eq $currentToken)
            PreviewedAt = $when
            BuildToken = $token
        }
    } catch {
        return [pscustomobject]@{ Current=$false; PreviewedAt=$null; BuildToken='' }
    }
}

function Set-PreviewState($project,[string]$buildToken) {
    if ([string]::IsNullOrWhiteSpace($buildToken)) { return }
    $path = Get-PreviewStatePath $project
    @(
        ('buildToken=' + $buildToken),
        ('previewedAt=' + (Get-Date).ToString('o'))
    ) | Set-Content -LiteralPath $path -Encoding ascii
}


function Get-LocalProductionStatePath($project) {
    $dir = Join-Path $project.Root 'storage\rp'
    if (-not (Test-Path $dir)) { New-Item -ItemType Directory -Force -Path $dir | Out-Null }
    return (Join-Path $dir 'local-production-state.txt')
}

function Get-LocalProductionState($project) {
    $path = Get-LocalProductionStatePath $project
    if (-not (Test-Path $path)) {
        return [pscustomobject]@{ Current=$false; ValidatedAt=$null; BuildToken=''; ReleaseId=''; InventorySha256='' }
    }
    try {
        $lines = @(Get-Content -LiteralPath $path -ErrorAction Stop)
        $token = ''
        $when = $null
        $releaseId = ''
        $inventory = ''
        foreach ($line in $lines) {
            if ($line -like 'buildToken=*') { $token = $line.Substring('buildToken='.Length).Trim() }
            elseif ($line -like 'validatedAt=*') {
                $raw = $line.Substring('validatedAt='.Length).Trim()
                $parsed = [datetime]::MinValue
                if ([datetime]::TryParse($raw,[ref]$parsed)) { $when = $parsed }
            }
            elseif ($line -like 'releaseId=*') { $releaseId = $line.Substring('releaseId='.Length).Trim() }
            elseif ($line -like 'inventorySha256=*') { $inventory = $line.Substring('inventorySha256='.Length).Trim() }
        }
        $currentToken = Get-BuildToken $project
        return [pscustomobject]@{
            Current = (-not [string]::IsNullOrWhiteSpace($currentToken) -and $token -eq $currentToken)
            ValidatedAt = $when
            BuildToken = $token
            ReleaseId = $releaseId
            InventorySha256 = $inventory
        }
    } catch {
        return [pscustomobject]@{ Current=$false; ValidatedAt=$null; BuildToken=''; ReleaseId=''; InventorySha256='' }
    }
}

function Start-LocalProductionTest($project) {
    $buildState = Get-BuildState $project
    $previewState = Get-PreviewState $project
    if ($buildState.Status -ne 'success' -or -not $previewState.Current) {
        [System.Windows.Forms.MessageBox]::Show(
            'The current successful build must be previewed before Local Production Test can start.',
            'TransLucid Web Factory - Local Production Test',
            'OK',
            'Warning'
        ) | Out-Null
        return
    }

    $script = Join-Path $EngineRoot 'bin\local-production-test.ps1'
    if (-not (Test-Path -LiteralPath $script -PathType Leaf)) {
        [System.Windows.Forms.MessageBox]::Show(
            "Local Production Test helper is missing:`n$script",
            'TransLucid Web Factory - Local Production Test',
            'OK',
            'Error'
        ) | Out-Null
        return
    }

    $port = [int]$project.Port + 1
    $listener = Get-NetTCPConnection -LocalAddress '127.0.0.1' -LocalPort $port -State Listen -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($listener) {
        [System.Windows.Forms.MessageBox]::Show(
            "Local production test port $port is already in use (PID $($listener.OwningProcess)). Close the older Local Production Test window and try again.",
            'TransLucid Web Factory - Local Production Test',
            'OK',
            'Warning'
        ) | Out-Null
        return
    }

    $args = @(
        '-NoProfile',
        '-ExecutionPolicy','Bypass',
        '-File',"`"$script`"",
        '-ProjectId',"`"$($project.Id)`"",
        '-Port',"$port",
        '-EngineRoot',"`"$EngineRoot`"",
        '-BuildToken',"`"$(Get-BuildToken $project)`""
    )
    if ($null -ne $rpStatusText) { $rpStatusText.Text = "Preparing local production test for $($project.Id)..." }
    if ($null -ne $rpDot) { $rpDot.ForeColor = $uiOrange }
    Start-Process -FilePath 'powershell.exe' -ArgumentList $args | Out-Null
}

function Start-Build($project) {
    $script = Join-Path $EngineRoot 'bin\publish-project.php'
    if (-not (Test-Path $php) -or -not (Test-Path $script)) {
        [System.Windows.Forms.MessageBox]::Show('RP build helper is missing.','TransLucid Web Factory','OK','Error') | Out-Null
        return
    }
    $statePath = Get-BuildStatePath $project
    'building' | Set-Content -LiteralPath $statePath -Encoding ascii
    if ($null -ne $rpStatusText) { $rpStatusText.Text = "Building $($project.Id)..." }
    if ($null -ne $rpDot) { $rpDot.ForeColor = $uiOrange }
    if ($null -ne $buildBtn) { $buildBtn.Enabled = $false; $buildBtn.Text = 'Building...' }
    $line = "`"$php`" `"$script`" `"$($project.Id)`""
    Start-ConsoleAction "TransLucid Web Factory - Build $($project.Id)" $line $statePath
}

function Start-Publish($project) {
    $buildState = Get-BuildState $project
    $previewState = Get-PreviewState $project
    $localProductionState = Get-LocalProductionState $project
    if ($buildState.Status -ne 'success' -or -not $previewState.Current -or -not $localProductionState.Current) {
        [System.Windows.Forms.MessageBox]::Show(
            'The current successful build must pass Preview and Local Production Test before a deployment package can be created.',
            'TransLucid Web Factory - Publish',
            'OK',
            'Warning'
        ) | Out-Null
        return
    }

    $packageScript = Join-Path $EngineRoot 'bin\build-deployment-package.php'
    $zipScript = Join-Path $EngineRoot 'bin\create-deployment-package-zip.ps1'
    foreach ($required in @($php,$packageScript,$zipScript)) {
        if (-not (Test-Path -LiteralPath $required -PathType Leaf)) {
            [System.Windows.Forms.MessageBox]::Show(
                "Deployment helper is missing:`n$required",
                'TransLucid Web Factory - Publish',
                'OK',
                'Error'
            ) | Out-Null
            return
        }
    }

    $packagesDir = Join-Path $project.Root 'storage\deployment\packages'
    $line = "`"$php`" `"$packageScript`" `"$($project.Id)`" && powershell.exe -NoProfile -ExecutionPolicy Bypass -File `"$zipScript`" -EngineRoot `"$EngineRoot`" -ProjectId `"$($project.Id)`" && start `"`" explorer.exe `"$packagesDir`""
    if ($null -ne $rpStatusText) { $rpStatusText.Text = "Creating deployment package for $($project.Id)..." }
    if ($null -ne $rpDot) { $rpDot.ForeColor = $uiOrange }
    Start-ConsoleAction "TransLucid Web Factory - Publish $($project.Id)" $line
}

function Start-ProjectPreflight($project) {
    $script = Join-Path $EngineRoot 'bin\project-preflight.php'
    if (-not (Test-Path -LiteralPath $php -PathType Leaf) -or -not (Test-Path -LiteralPath $script -PathType Leaf)) {
        [System.Windows.Forms.MessageBox]::Show(
            "Project Preflight helper is missing:`n$script",
            'TransLucid Web Factory - Project Preflight',
            'OK',
            'Error'
        ) | Out-Null
        return
    }
    $line = "`"$php`" `"$script`" `"$($project.Id)`""
    Start-ConsoleAction "TransLucid Web Factory - Project Preflight - $($project.Id)" $line
}

function Open-ProjectFolder($project) {
    if ($state.Kind -eq 'spreadsheet') {
        $folder = Join-Path $project.Root 'source'
        if (-not (Test-Path $folder)) {
            New-Item -ItemType Directory -Force -Path $folder | Out-Null
        }
        Start-Process explorer.exe -ArgumentList @($folder) | Out-Null
        return
    }
    Start-Process explorer.exe -ArgumentList @($project.Root) | Out-Null
}

function Open-Graph($project) {
    $file = Join-Path $project.Root 'graph.json'
    if (-not (Test-Path $file)) {
        [System.Windows.Forms.MessageBox]::Show(
            "This project does not currently have a root-level graph.json.",
            'TransLucid Web Factory - graph.json',
            'OK',
            'Information'
        ) | Out-Null
        return
    }
    Start-Process -FilePath $file | Out-Null
}


function Open-RpMigrator {
    $migrator = Join-Path $EngineRoot 'bin\rp-migrator.ps1'
    if (-not (Test-Path -LiteralPath $migrator -PathType Leaf)) {
        [System.Windows.Forms.MessageBox]::Show(
            "RP Migrator is missing:`n$migrator",
            'TransLucid Web Factory - Migrator',
            'OK',
            'Error'
        ) | Out-Null
        return
    }
    try {
        # Launch the Migrator without creating a console window.  Do not use
        # Start-Process -WindowStyle Hidden here: that leaves a hidden PowerShell
        # top-level window grouped under RP in the taskbar on Windows 11.
        $psi = New-Object System.Diagnostics.ProcessStartInfo
        $psi.FileName = 'powershell.exe'
        $ownerHandle = [int64]$form.Handle
        $psi.Arguments = "-NoProfile -ExecutionPolicy Bypass -STA -File `"$migrator`" -EngineRoot `"$EngineRoot`" -OwnerHandle $ownerHandle"
        $psi.UseShellExecute = $false
        $psi.CreateNoWindow = $true
        $psi.WindowStyle = [System.Diagnostics.ProcessWindowStyle]::Hidden
        [System.Diagnostics.Process]::Start($psi) | Out-Null
    } catch {
        [System.Windows.Forms.MessageBox]::Show(
            "RP Migrator could not be opened:`n`n$($_.Exception.Message)",
            'TransLucid Web Factory - Migrator',
            'OK',
            'Error'
        ) | Out-Null
    }
}


function Open-GraphInspector($project) {
    $inspector = Join-Path $EngineRoot 'bin\graph-inspector.ps1'
    if (-not (Test-Path -LiteralPath $inspector -PathType Leaf)) {
        [System.Windows.Forms.MessageBox]::Show(
            "Graph Inspector is missing:`n$inspector",
            'TransLucid Web Factory - Graph Inspector',
            'OK',
            'Error'
        ) | Out-Null
        return
    }
    try {
        & $inspector -EngineRoot $EngineRoot -ProjectId $project.Id
    } catch {
        [System.Windows.Forms.MessageBox]::Show(
            "Graph Inspector could not be opened:`n`n$($_.Exception.Message)",
            'TransLucid Web Factory - Graph Inspector',
            'OK',
            'Error'
        ) | Out-Null
    }
}


function Get-SourceState($project) {
    if ($project.Source -eq 'TheBrain') {
        $syncMode = ''
        if ($project.Config.source_sync -and $project.Config.source_sync.mode) {
            $syncMode = ([string]$project.Config.source_sync.mode).ToLowerInvariant()
        }

        if ($syncMode -eq 'canonical-graph') {
            $graphFile = Join-Path $project.Root 'graph.json'
            $graphReady = Test-Path $graphFile
            return [pscustomobject]@{
                Kind = 'thebrain'
                Name = 'TheBrain -> Rhizome Graph'
                Status = if ($graphReady) { 'Canonical graph.json is ready. Choose a new TheBrain export to update it safely.' } else { 'Canonical graph.json is missing; update is blocked.' }
                Ready = $graphReady
                PrimaryText = 'Update from TheBrain'
                SecondaryText = 'Open graph.json'
                CanAct = $graphReady
                SourcePath = $project.Root
            }
        }

        $exportRoot = Join-Path $project.Root 'brain\export'
        $rawRoot = Join-Path $project.Root 'brain\raw'
        $exportReady = (Test-Path (Join-Path $exportRoot 'thoughts.json')) -and (Test-Path (Join-Path $exportRoot 'links.json'))
        $approvedReady = (Test-Path (Join-Path $rawRoot 'thoughts.json')) -and (Test-Path (Join-Path $rawRoot 'links.json'))

        if ($exportReady) {
            $status = 'New TheBrain export is ready to import.'
        } elseif ($approvedReady) {
            $status = 'No new export ready. The approved snapshot remains available.'
        } else {
            $status = 'No source data yet. Export TheBrain data to this project, then RP will normalize it to graph.json.'
        }

        return [pscustomobject]@{
            Kind = 'thebrain'
            Name = 'TheBrain export'
            Status = $status
            Ready = $exportReady
            PrimaryText = 'Import TheBrain'
            SecondaryText = 'Open export folder'
            CanAct = $exportReady
            SourcePath = $exportRoot
        }
    }

    if ($project.Source -match 'spreadsheet|xlsx|csv|ods') {
        $sourceDir = Join-Path $project.Root 'source'
        $sheets = @()
        if (Test-Path $sourceDir) {
            $sheets = @(Get-ChildItem -Path $sourceDir -File -ErrorAction SilentlyContinue |
                Where-Object { $_.Extension.ToLowerInvariant() -in @('.xlsx','.csv','.ods') } |
                Sort-Object Name)
        }
        $ready = ($sheets.Count -eq 1)
        $multiple = ($sheets.Count -gt 1)
        $sheet = if ($ready) { $sheets[0] } else { $null }
        return [pscustomobject]@{
            Kind = 'spreadsheet'
            Name = 'Spreadsheet'
            Status = if ($ready) {
                "Managed source: $($sheet.Name). Choose another file at any time to replace it."
            } elseif ($multiple) {
                "Multiple managed spreadsheet sources found ($($sheets.Count)). Choose the file RP should use."
            } else {
                'Choose an Excel, LibreOffice Calc or CSV file from anywhere on this computer.'
            }
            Ready = ($sheets.Count -gt 0)
            Multiple = $multiple
            Candidates = $sheets
            PrimaryText = if ($ready) { 'Replace spreadsheet' } else { 'Choose spreadsheet' }
            SecondaryText = 'Open source folder'
            CanAct = $true
            SourcePath = if ($ready) { $sheet.FullName } else { $sourceDir }
        }
    }

    $graphFile = Join-Path $project.Root 'graph.json'
    $graphReady = Test-Path $graphFile
    return [pscustomobject]@{
        Kind = 'graph'
        Name = 'Rhizome Graph'
        Status = if ($graphReady) { 'Canonical graph.json is ready. No import step is needed.' } else { 'Canonical graph.json is missing.' }
        Ready = $graphReady
        PrimaryText = 'Open graph.json'
        SecondaryText = 'Open source folder'
        CanAct = $graphReady
        SourcePath = $graphFile
    }
}

function Open-SourceFolder($project, $state) {
    if ($state.Kind -eq 'thebrain') {
        $syncMode = ''
        if ($project.Config.source_sync -and $project.Config.source_sync.mode) {
            $syncMode = ([string]$project.Config.source_sync.mode).ToLowerInvariant()
        }
        if ($syncMode -eq 'canonical-graph') {
            Open-Graph $project
            return
        }
        $folder = Join-Path $project.Root 'brain\export'
        if (-not (Test-Path $folder)) {
            New-Item -ItemType Directory -Force -Path $folder | Out-Null
        }
        Start-Process explorer.exe -ArgumentList @($folder) | Out-Null
        return
    }
    if ($state.Kind -eq 'spreadsheet') {
        $folder = Join-Path $project.Root 'source'
        if (-not (Test-Path $folder)) {
            New-Item -ItemType Directory -Force -Path $folder | Out-Null
        }
        Start-Process explorer.exe -ArgumentList @($folder) | Out-Null
        return
    }
    Start-Process explorer.exe -ArgumentList @($project.Root) | Out-Null
}

$form = New-Object System.Windows.Forms.Form
$form.Text = 'TransLucid Web Factory - Command Center'
$form.StartPosition = 'CenterScreen'
$form.Size = New-Object System.Drawing.Size(1100, 700)
$form.MinimumSize = New-Object System.Drawing.Size(920, 600)
$form.Font = New-Object System.Drawing.Font('Segoe UI', 10)
$form.BackColor = [System.Drawing.Color]::FromArgb(245,242,235)

$rpInk = [System.Drawing.Color]::FromArgb(31,30,34)
$rpMuted = [System.Drawing.Color]::FromArgb(105,101,110)
$rpPaper = [System.Drawing.Color]::FromArgb(250,247,239)
$rpPanel = [System.Drawing.Color]::FromArgb(236,231,220)
$rpAccent = [System.Drawing.Color]::FromArgb(102,67,157)
$rpAccentSoft = [System.Drawing.Color]::FromArgb(235,225,247)
$rpBorder = [System.Drawing.Color]::FromArgb(208,200,188)

$rootLayout = New-Object System.Windows.Forms.TableLayoutPanel
$rootLayout.Dock = 'Fill'
$rootLayout.ColumnCount = 1
$rootLayout.RowCount = 3
[void]$rootLayout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Absolute',88)))
[void]$rootLayout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Percent',100)))
[void]$rootLayout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Absolute',28)))
$form.Controls.Add($rootLayout)

$header = New-Object System.Windows.Forms.Panel
$header.Dock = 'Fill'
$header.BackColor = [System.Drawing.Color]::FromArgb(250,247,239)
$rootLayout.Controls.Add($header,0,0)

$title = New-Object System.Windows.Forms.Label
$title.Text = 'TransLucid Web Factory'
$title.Font = New-Object System.Drawing.Font('Georgia', 27, [System.Drawing.FontStyle]::Bold)
$title.ForeColor = $rpInk
$title.AutoSize = $true
$title.Location = New-Object System.Drawing.Point(24, 10)
$header.Controls.Add($title)

$subtitle = New-Object System.Windows.Forms.Label
$subtitle.Text = 'Non-hierarchical website publishing'
$subtitle.Font = New-Object System.Drawing.Font('Segoe UI', 10)
$subtitle.ForeColor = $rpMuted
$subtitle.AutoSize = $true
$subtitle.Location = New-Object System.Drawing.Point(27, 49)
$header.Controls.Add($subtitle)

$brandMark = New-Object System.Windows.Forms.PictureBox
$brandMark.Size = New-Object System.Drawing.Size(260,108)
$brandMark.Location = New-Object System.Drawing.Point(820,0)
$brandMark.Anchor = 'Top,Right'
$brandMark.SizeMode = 'Zoom'
$brandMark.BackColor = [System.Drawing.Color]::Transparent
$brandImage = Load-RpImage (Join-Path $EngineRoot 'assets\rp\rhizome-tiger.png')
if ($brandImage) { $brandMark.Image = $brandImage }
$header.Controls.Add($brandMark)


$contentSplit = New-Object System.Windows.Forms.SplitContainer
$contentSplit.Dock = 'Fill'
$contentSplit.FixedPanel = 'Panel1'
$contentSplit.IsSplitterFixed = $false
$contentSplit.SplitterDistance = 330
$contentSplit.SplitterWidth = 6
$contentSplit.BackColor = $rpBorder
$rootLayout.Controls.Add($contentSplit,0,1)

$left = New-Object System.Windows.Forms.Panel
$left.Dock = 'Fill'
$left.Padding = New-Object System.Windows.Forms.Padding(18,18,14,14)
$left.BackColor = $rpPanel
$contentSplit.Panel1.Controls.Add($left)

$leftLayout = New-Object System.Windows.Forms.TableLayoutPanel
$leftLayout.Dock = 'Fill'
$leftLayout.ColumnCount = 1
$leftLayout.RowCount = 3
[void]$leftLayout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Absolute',48)))
[void]$leftLayout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Percent',100)))
[void]$leftLayout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Absolute',48)))
$left.Controls.Add($leftLayout)

$projectLabel = New-Object System.Windows.Forms.Label
$projectLabel.Text = 'Projects'
$projectLabel.Font = New-Object System.Drawing.Font('Segoe UI Semibold', 12)
$projectLabel.Dock = 'Top'
$projectLabel.Height = 25
$projectLabel.TextAlign = 'MiddleLeft'

$currentProjectLabel = New-Object System.Windows.Forms.Label
$currentProjectLabel.Text = 'Current project: -'
$currentProjectLabel.Font = New-Object System.Drawing.Font('Segoe UI', 8.5)
$currentProjectLabel.ForeColor = [System.Drawing.Color]::DimGray
$currentProjectLabel.Dock = 'Bottom'
$currentProjectLabel.Height = 20
$currentProjectLabel.TextAlign = 'MiddleLeft'

$projectHeader = New-Object System.Windows.Forms.Panel
$projectHeader.Dock = 'Fill'
$projectHeader.Controls.Add($currentProjectLabel)
$projectHeader.Controls.Add($projectLabel)
$leftLayout.Controls.Add($projectHeader,0,0)

$list = New-Object System.Windows.Forms.ListBox
$list.Dock = 'Fill'
$list.BorderStyle = 'FixedSingle'
$list.IntegralHeight = $false
$list.HorizontalScrollbar = $false
$list.Font = New-Object System.Drawing.Font('Segoe UI',8.8)
$list.DrawMode = [System.Windows.Forms.DrawMode]::OwnerDrawFixed
$list.ItemHeight = 25
$leftLayout.Controls.Add($list,0,1)

$leftButtons = New-Object System.Windows.Forms.TableLayoutPanel
$leftButtons.Dock = 'Fill'
$leftButtons.ColumnCount = 3
$leftButtons.RowCount = 1
[void]$leftButtons.ColumnStyles.Add((New-Object System.Windows.Forms.ColumnStyle('Percent',34)))
[void]$leftButtons.ColumnStyles.Add((New-Object System.Windows.Forms.ColumnStyle('Percent',38)))
[void]$leftButtons.ColumnStyles.Add((New-Object System.Windows.Forms.ColumnStyle('Percent',28)))
$leftLayout.Controls.Add($leftButtons,0,2)

$newBtn = New-Object System.Windows.Forms.Button
$newBtn.Text = 'New project'
$newBtn.Dock = 'Fill'
$newBtn.Margin = New-Object System.Windows.Forms.Padding(0,7,4,0)
$leftButtons.Controls.Add($newBtn,0,0)

$setCurrentBtn = New-Object System.Windows.Forms.Button
$setCurrentBtn.Text = 'Set current'
$setCurrentBtn.Dock = 'Fill'
$setCurrentBtn.Margin = New-Object System.Windows.Forms.Padding(4,7,4,0)
$leftButtons.Controls.Add($setCurrentBtn,1,0)

$refreshBtn = New-Object System.Windows.Forms.Button
$refreshBtn.Text = 'Refresh'
$refreshBtn.Dock = 'Fill'
$refreshBtn.Margin = New-Object System.Windows.Forms.Padding(4,7,0,0)
$leftButtons.Controls.Add($refreshBtn,2,0)

$main = New-Object System.Windows.Forms.Panel
$main.Dock = 'Fill'
$main.AutoScroll = $false
$main.Padding = New-Object System.Windows.Forms.Padding(32,28,32,24)
$main.BackColor = $rpPaper
$contentSplit.Panel2.Controls.Add($main)

$mainLayout = New-Object System.Windows.Forms.TableLayoutPanel
$mainLayout.Dock = 'Top'
$mainLayout.AutoSize = $true
$mainLayout.AutoSizeMode = 'GrowAndShrink'
$mainLayout.MinimumSize = New-Object System.Drawing.Size(640,500)
$mainLayout.ColumnCount = 1
$mainLayout.RowCount = 7
[void]$mainLayout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Absolute',50)))
[void]$mainLayout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Absolute',32)))
[void]$mainLayout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Absolute',122)))
[void]$mainLayout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Absolute',36)))
[void]$mainLayout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Absolute',92)))
[void]$mainLayout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Absolute',34)))
[void]$mainLayout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Absolute',82)))
$main.Controls.Add($mainLayout)

$nameLabel = New-Object System.Windows.Forms.Label
$nameLabel.Text = 'Select a project'
$nameLabel.Font = New-Object System.Drawing.Font('Georgia', 23, [System.Drawing.FontStyle]::Bold)
$nameLabel.Dock = 'Fill'
$nameLabel.TextAlign = 'MiddleLeft'
$mainLayout.Controls.Add($nameLabel,0,0)

$currentBadge = New-Object System.Windows.Forms.Label
$currentBadge.Text = 'CURRENT'
$currentBadge.Font = New-Object System.Drawing.Font('Segoe UI Semibold', 8)
$currentBadge.AutoSize = $true
$currentBadge.Padding = New-Object System.Windows.Forms.Padding(8,4,8,4)
$currentBadge.BackColor = $rpAccentSoft
$currentBadge.ForeColor = $rpAccent
$currentBadge.Visible = $false
$currentBadge.Anchor = 'Left'
$currentBadge.Margin = New-Object System.Windows.Forms.Padding(0,0,0,6)
$mainLayout.Controls.Add($currentBadge,0,1)

$info = New-Object System.Windows.Forms.TableLayoutPanel
$info.ColumnCount = 2
$info.RowCount = 4
$info.Dock = 'Fill'
[void]$info.ColumnStyles.Add((New-Object System.Windows.Forms.ColumnStyle('Absolute',150)))
[void]$info.ColumnStyles.Add((New-Object System.Windows.Forms.ColumnStyle('Percent',100)))
for($r=0;$r -lt 4;$r++){ [void]$info.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Percent',25))) }
$mainLayout.Controls.Add($info,0,2)

function Add-InfoRow([int]$row,[string]$label) {
    $l = New-Object System.Windows.Forms.Label
    $l.Text = $label
    $l.ForeColor = [System.Drawing.Color]::DimGray
    $l.Dock = 'Fill'
    $l.TextAlign = 'MiddleLeft'
    $info.Controls.Add($l,0,$row)
    $v = New-Object System.Windows.Forms.Label
    $v.Text = '-'
    $v.Dock = 'Fill'
    $v.TextAlign = 'MiddleLeft'
    $v.Font = New-Object System.Drawing.Font('Segoe UI Semibold',10)
    $v.AutoEllipsis = $true
    $info.Controls.Add($v,1,$row)
    return $v
}
$idValue = Add-InfoRow 0 'Project ID'
$sourceValue = Add-InfoRow 1 'Primary source'
$themeValue = Add-InfoRow 2 'Theme'
$typeValue = Add-InfoRow 3 'Starter / type'

$sourcesTitle = New-Object System.Windows.Forms.Label
$sourcesTitle.Text = 'SOURCE'
$sourcesTitle.Font = New-Object System.Drawing.Font('Segoe UI Semibold', 12)
$sourcesTitle.Dock = 'Fill'
$sourcesTitle.TextAlign = 'BottomLeft'
$mainLayout.Controls.Add($sourcesTitle,0,3)

$sourcePanel = New-Object System.Windows.Forms.Panel
$sourcePanel.Dock = 'Fill'
$sourcePanel.Padding = New-Object System.Windows.Forms.Padding(0,6,0,0)
$mainLayout.Controls.Add($sourcePanel,0,4)

$sourceNameLabel = New-Object System.Windows.Forms.Label
$sourceNameLabel.Text = '-'
$sourceNameLabel.Font = New-Object System.Drawing.Font('Segoe UI Semibold', 11)
$sourceNameLabel.AutoSize = $true
$sourceNameLabel.Location = New-Object System.Drawing.Point(0,8)
$sourcePanel.Controls.Add($sourceNameLabel)

$sourceStatusLabel = New-Object System.Windows.Forms.Label
$sourceStatusLabel.Text = 'Every site needs source data.'
$sourceStatusLabel.ForeColor = [System.Drawing.Color]::DimGray
$sourceStatusLabel.AutoSize = $true
$sourceStatusLabel.MaximumSize = New-Object System.Drawing.Size(620,0)
$sourceStatusLabel.Location = New-Object System.Drawing.Point(0,34)
$sourcePanel.Controls.Add($sourceStatusLabel)

$sourceButtons = New-Object System.Windows.Forms.FlowLayoutPanel
$sourceButtons.FlowDirection = 'LeftToRight'
$sourceButtons.WrapContents = $false
$sourceButtons.Location = New-Object System.Drawing.Point(0,56)
$sourceButtons.Size = New-Object System.Drawing.Size(620,36)
$sourcePanel.Controls.Add($sourceButtons)

$sourcePrimaryBtn = New-Object System.Windows.Forms.Button
$sourcePrimaryBtn.Text = 'Source action'
$sourcePrimaryBtn.Size = New-Object System.Drawing.Size(170,32)
$sourcePrimaryBtn.Margin = New-Object System.Windows.Forms.Padding(0,0,10,0)
$sourceButtons.Controls.Add($sourcePrimaryBtn)

$sourceFolderBtn = New-Object System.Windows.Forms.Button
$sourceFolderBtn.Text = 'Open source folder'
$sourceFolderBtn.Size = New-Object System.Drawing.Size(165,32)
$sourceFolderBtn.Margin = New-Object System.Windows.Forms.Padding(0,0,0,0)
$sourceButtons.Controls.Add($sourceFolderBtn)

$lowerTitle = New-Object System.Windows.Forms.Label
$lowerTitle.Text = 'PUBLISH'
$lowerTitle.Font = New-Object System.Drawing.Font('Segoe UI Semibold', 12)
$lowerTitle.Dock = 'Fill'
$lowerTitle.TextAlign = 'BottomLeft'
$mainLayout.Controls.Add($lowerTitle,0,5)

$lowerActions = New-Object System.Windows.Forms.TableLayoutPanel
$lowerActions.Dock = 'Fill'
$lowerActions.ColumnCount = 2
$lowerActions.RowCount = 1
[void]$lowerActions.ColumnStyles.Add((New-Object System.Windows.Forms.ColumnStyle('Percent',58)))
[void]$lowerActions.ColumnStyles.Add((New-Object System.Windows.Forms.ColumnStyle('Percent',42)))
$mainLayout.Controls.Add($lowerActions,0,6)

$websiteGroup = New-Object System.Windows.Forms.GroupBox
$websiteGroup.Text = 'Website'
$websiteGroup.Dock = 'Fill'
$websiteGroup.Margin = New-Object System.Windows.Forms.Padding(0,4,8,0)
$lowerActions.Controls.Add($websiteGroup,0,0)

$websiteButtons = New-Object System.Windows.Forms.FlowLayoutPanel
$websiteButtons.Dock = 'Fill'
$websiteButtons.FlowDirection = 'LeftToRight'
$websiteButtons.WrapContents = $false
$websiteButtons.Padding = New-Object System.Windows.Forms.Padding(8,8,0,0)
$websiteGroup.Controls.Add($websiteButtons)

$buildBtn = New-Object System.Windows.Forms.Button
$buildBtn.Text = 'Build website'
$buildBtn.Size = New-Object System.Drawing.Size(145,38)
$buildBtn.Margin = New-Object System.Windows.Forms.Padding(0,0,10,0)
$websiteButtons.Controls.Add($buildBtn)

$previewBtn = New-Object System.Windows.Forms.Button
$previewBtn.Text = 'Preview'
$previewBtn.Size = New-Object System.Drawing.Size(125,38)
$previewBtn.Margin = New-Object System.Windows.Forms.Padding(0,0,0,0)
$websiteButtons.Controls.Add($previewBtn)

$projectGroup = New-Object System.Windows.Forms.GroupBox
$projectGroup.Text = 'Project'
$projectGroup.Dock = 'Fill'
$projectGroup.Margin = New-Object System.Windows.Forms.Padding(8,4,0,0)
$lowerActions.Controls.Add($projectGroup,1,0)

$projectButtons = New-Object System.Windows.Forms.FlowLayoutPanel
$projectButtons.Dock = 'Fill'
$projectButtons.FlowDirection = 'LeftToRight'
$projectButtons.WrapContents = $false
$projectButtons.Padding = New-Object System.Windows.Forms.Padding(8,8,0,0)
$projectGroup.Controls.Add($projectButtons)

$folderBtn = New-Object System.Windows.Forms.Button
$folderBtn.Text = 'Open project folder'
$folderBtn.Size = New-Object System.Drawing.Size(175,38)
$folderBtn.Margin = New-Object System.Windows.Forms.Padding(0,0,0,0)
$projectButtons.Controls.Add($folderBtn)

# RP visual language: restrained, warm, and clearly action-oriented.
foreach($btn in @($newBtn,$setCurrentBtn,$refreshBtn,$sourcePrimaryBtn,$sourceFolderBtn,$buildBtn,$previewBtn,$folderBtn)) {
    $btn.FlatStyle = 'Flat'
    $btn.FlatAppearance.BorderColor = $rpBorder
    $btn.FlatAppearance.BorderSize = 1
    $btn.BackColor = $rpPaper
    $btn.ForeColor = $rpInk
    $btn.Cursor = [System.Windows.Forms.Cursors]::Hand
}
$sourcePrimaryBtn.BackColor = $rpAccent
$sourcePrimaryBtn.ForeColor = [System.Drawing.Color]::White
$sourcePrimaryBtn.FlatAppearance.BorderColor = $rpAccent
$buildBtn.BackColor = $rpAccent
$buildBtn.ForeColor = [System.Drawing.Color]::White
$buildBtn.FlatAppearance.BorderColor = $rpAccent

$list.BackColor = [System.Drawing.Color]::FromArgb(248,246,240)
$list.ForeColor = $rpInk
$nameLabel.ForeColor = $rpInk
$projectLabel.ForeColor = $rpInk
$sourcesTitle.ForeColor = $rpInk
$lowerTitle.ForeColor = $rpInk

$status = New-Object System.Windows.Forms.StatusStrip
$status.Dock = 'Fill'
$status.SizingGrip = $false
$statusLabel = New-Object System.Windows.Forms.ToolStripStatusLabel
$statusLabel.Text = 'Ready'
$status.Items.Add($statusLabel) | Out-Null
$statusSpacer = New-Object System.Windows.Forms.ToolStripStatusLabel
$statusSpacer.Spring = $true
$status.Items.Add($statusSpacer) | Out-Null

$statusCredit = New-Object System.Windows.Forms.ToolStripStatusLabel
$statusCredit.Text = 'A Wide Open Windows project'
$statusCredit.ForeColor = $rpMuted
$statusCredit.Margin = New-Object System.Windows.Forms.Padding(0,3,10,2)
$status.Items.Add($statusCredit) | Out-Null
$rootLayout.Controls.Add($status,0,2)

$script:projects = @()
$script:selected = $null

function Refresh-ProjectList([string]$preferId = '') {
    $script:projects = @(Get-Projects)
    $currentId = Get-CurrentId

    $visibleIds = @($script:projects | ForEach-Object { [string]$_.Id })
    if ($script:projects.Count -gt 0 -and ($visibleIds -notcontains $currentId)) {
        $currentId = [string]$script:projects[0].Id
        Set-CurrentId $currentId
    }

    $currentProjectLabel.Text = if ([string]::IsNullOrWhiteSpace($currentId)) { 'Current project: -' } else { "Current project: $currentId" }
    if ([string]::IsNullOrWhiteSpace($preferId) -or ($visibleIds -notcontains $preferId)) { $preferId = $currentId }

    $list.BeginUpdate()
    $list.Items.Clear()
    $selectedIndex = -1
    for ($i=0; $i -lt $script:projects.Count; $i++) {
        $p = $script:projects[$i]
        [void]$list.Items.Add("$($p.Name)  [$($p.Id)]")
        if ($p.Id -eq $preferId) { $selectedIndex = $i }
    }
    $list.EndUpdate()

    if ($selectedIndex -lt 0 -and $script:projects.Count -gt 0) { $selectedIndex = 0 }
    if ($selectedIndex -ge 0) { $list.SelectedIndex = $selectedIndex }
    elseif ($script:projects.Count -eq 0) {
        $script:selected = $null
        $nameLabel.Text = 'No projects found'
    }
    $statusLabel.Text = "Ready - $($script:projects.Count) project(s)"
}

function Update-Details {
    if ($list.SelectedIndex -lt 0 -or $list.SelectedIndex -ge $script:projects.Count) { return }
    $script:selected = $script:projects[$list.SelectedIndex]
    $p = $script:selected
    $main.AutoScrollPosition = New-Object System.Drawing.Point(0,0)
    $currentId = Get-CurrentId
    $state = Get-SourceState $p

    $nameLabel.Text = $p.Name
    $currentBadge.Visible = ($p.Id -eq $currentId)
    $idValue.Text = $p.Id
    $sourceValue.Text = $p.Source
    $themeValue.Text = $p.Theme
    $typeValue.Text = $p.Type

    if($null -ne $rpOvId){$rpOvId.Text=$p.Id}
    if($null -ne $rpOvSource){$rpOvSource.Text=$p.Source}
    if($null -ne $rpOvTheme){$rpOvTheme.Text=$p.Theme}
    if($null -ne $rpOvType){$rpOvType.Text=$p.Type}
    if($null -ne $rpOvBuild){
        $bs = Get-BuildState $p
        if ($bs.Status -eq 'success') { $rpOvBuild.Text = $bs.Stamp.ToString('dd MMM yyyy  HH:mm') + '  - successful' }
        elseif ($bs.Status -eq 'building') { $rpOvBuild.Text = 'Build in progress...' }
        elseif ($bs.Status -eq 'failed') { $rpOvBuild.Text = $bs.Stamp.ToString('dd MMM yyyy  HH:mm') + '  - failed' }
        elseif ($bs.Status -eq 'existing') { $rpOvBuild.Text = $bs.Stamp.ToString('dd MMM yyyy  HH:mm') + '  - existing build' }
        else { $rpOvBuild.Text = 'No build yet' }
    }

    $sourceNameLabel.Text = $state.Name
    $graphPath = Join-Path $p.Root 'graph.json'
    $graphSuffix = if (Test-Path $graphPath) { '  •  graph.json ready' } else { '' }
    $sourceStatusLabel.Text = $state.Status + $graphSuffix
    $sourcePrimaryBtn.Text = $state.PrimaryText
    $sourceFolderBtn.Text = $state.SecondaryText
    $sourcePrimaryBtn.Visible = if ($state.Kind -eq 'spreadsheet') { $true } else { $state.CanAct }
    $sourcePrimaryBtn.Enabled = if ($state.Kind -eq 'spreadsheet') { $true } else { $state.CanAct }

    $statusLabel.Text = "Selected: $($p.Name)"
}

$list.Add_DrawItem({
    param($sender,$e)
    if ($e.Index -lt 0) { return }
    $selected = (($e.State -band [System.Windows.Forms.DrawItemState]::Selected) -ne 0)
    $bg = if ($selected) { $uiPurple } else { $uiInk2 }
    $fg = [System.Drawing.Color]::White
    $brush = New-Object System.Drawing.SolidBrush($bg)
    $e.Graphics.FillRectangle($brush,$e.Bounds)
    $brush.Dispose()
    $text = [string]$sender.Items[$e.Index]
    $font = if ($selected) { New-Object System.Drawing.Font($sender.Font,[System.Drawing.FontStyle]::Bold) } else { $sender.Font }
    # RP project folder icon
    $folderPenColor = if ($selected) { [System.Drawing.Color]::White } else { [System.Drawing.Color]::FromArgb(204,198,187) }
    $folderFillColor = if ($selected) { [System.Drawing.Color]::FromArgb(255,255,255) } else { [System.Drawing.Color]::FromArgb(55,58,69) }
    $folderPen = New-Object System.Drawing.Pen($folderPenColor,1.35)
    $folderBrush = New-Object System.Drawing.SolidBrush($folderFillColor)
    $fx=$e.Bounds.X+10; $fy=$e.Bounds.Y+[Math]::Max(5,[int](($e.Bounds.Height-14)/2))
    $folderPath=New-Object System.Drawing.Drawing2D.GraphicsPath
    $folderPath.AddPolygon(@(
      ([System.Drawing.Point]::new($fx,($fy+3))),([System.Drawing.Point]::new(($fx+6),($fy+3))),
      ([System.Drawing.Point]::new(($fx+9),$fy)),([System.Drawing.Point]::new(($fx+17),$fy)),
      ([System.Drawing.Point]::new(($fx+19),($fy+3))),([System.Drawing.Point]::new(($fx+22),($fy+3))),
      ([System.Drawing.Point]::new(($fx+22),($fy+14))),([System.Drawing.Point]::new($fx,($fy+14)))
    ))
    $e.Graphics.SmoothingMode=[System.Drawing.Drawing2D.SmoothingMode]::AntiAlias
    $e.Graphics.FillPath($folderBrush,$folderPath); $e.Graphics.DrawPath($folderPen,$folderPath)
    $folderPath.Dispose();$folderBrush.Dispose();$folderPen.Dispose()
    $textBounds = New-Object System.Drawing.Rectangle(($e.Bounds.X + 40),$e.Bounds.Y,[Math]::Max(0,$e.Bounds.Width - 50),$e.Bounds.Height)
    [System.Windows.Forms.TextRenderer]::DrawText($e.Graphics,$text,$font,$textBounds,$fg,([System.Windows.Forms.TextFormatFlags]::VerticalCenter -bor [System.Windows.Forms.TextFormatFlags]::EndEllipsis))
    if ($selected) { $font.Dispose() }
})
$list.Add_SelectedIndexChanged({ Update-Details })

$refreshBtn.Add_Click({ Refresh-ProjectList $(if($script:selected){$script:selected.Id}else{''}) })

$setCurrentBtn.Add_Click({
    if ($script:selected) {
        Set-CurrentId $script:selected.Id
        Refresh-ProjectList $script:selected.Id
        $statusLabel.Text = "Ready - current project changed to $($script:selected.Name)"
    }
})

$newBtn.Add_Click({
    $create = Join-Path $EngineRoot 'commands\Create Project.cmd'
    if (Test-Path $create) {
        Start-Process -FilePath $create -Wait
        Refresh-ProjectList
    }
})

$sourcePrimaryBtn.Add_Click({
    if (-not $script:selected) { return }
    $state = Get-SourceState $script:selected
    if ($state.Kind -eq 'thebrain') {
        if ($state.Ready) {
            Start-Update $script:selected
        }
        return
    }
    if ($state.Kind -eq 'spreadsheet') {
        $runner = Join-Path $EngineRoot 'bin\import-spreadsheet.cmd'
        if (-not (Test-Path $runner)) {
            [System.Windows.Forms.MessageBox]::Show('Spreadsheet importer is not installed.','TransLucid Web Factory','OK','Error') | Out-Null
            return
        }

        # The editor does not need to know RP's internal source folder.
        # Choose a spreadsheet anywhere; RP copies it into the project first.
        $dlg = New-Object System.Windows.Forms.OpenFileDialog
        $dlg.Title = 'Choose spreadsheet source'
        $dlg.Filter = 'Spreadsheet files (*.xlsx;*.ods;*.csv)|*.xlsx;*.ods;*.csv|Excel workbook (*.xlsx)|*.xlsx|OpenDocument spreadsheet (*.ods)|*.ods|CSV file (*.csv)|*.csv'
        $dlg.Multiselect = $false
        $dlg.CheckFileExists = $true
        if ($dlg.ShowDialog() -ne [System.Windows.Forms.DialogResult]::OK) { return }

        $sourceDir = Join-Path $script:selected.Root 'source'
        if (-not (Test-Path $sourceDir)) { New-Item -ItemType Directory -Force -Path $sourceDir | Out-Null }

        $chosen = Get-Item -LiteralPath $dlg.FileName -ErrorAction Stop
        $managed = Join-Path $sourceDir $chosen.Name
        $chosenFull = [System.IO.Path]::GetFullPath($chosen.FullName)
        $managedFull = [System.IO.Path]::GetFullPath($managed)

        # Copy via a temporary file, then atomically move into place.
        if (-not $chosenFull.Equals($managedFull,[System.StringComparison]::OrdinalIgnoreCase)) {
            $tempManaged = $managed + '.importing'
            Copy-Item -LiteralPath $chosen.FullName -Destination $tempManaged -Force
            if ((Get-Item -LiteralPath $tempManaged).Length -ne $chosen.Length) {
                Remove-Item -LiteralPath $tempManaged -Force -ErrorAction SilentlyContinue
                throw 'Spreadsheet copy validation failed; existing project source was not changed.'
            }
            Move-Item -LiteralPath $tempManaged -Destination $managed -Force
        }

        # Keep one managed spreadsheet source to avoid ambiguous future builds.
        Get-ChildItem -Path $sourceDir -File -ErrorAction SilentlyContinue |
            Where-Object {
                $_.Extension.ToLowerInvariant() -in @('.xlsx','.csv','.ods') -and
                -not $_.FullName.Equals($managedFull,[System.StringComparison]::OrdinalIgnoreCase)
            } |
            ForEach-Object {
                $archiveDir = Join-Path $sourceDir '_previous'
                if (-not (Test-Path $archiveDir)) { New-Item -ItemType Directory -Force -Path $archiveDir | Out-Null }
                $stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
                $archiveName = $stamp + '-' + $_.Name
                Move-Item -LiteralPath $_.FullName -Destination (Join-Path $archiveDir $archiveName) -Force
            }

        Start-Process -FilePath $runner -ArgumentList @($script:selected.Id, $managed) -Wait
        Refresh-ProjectList $script:selected.Id
        return
    }
    if ($state.Kind -eq 'graph' -and $state.Ready) {
        Open-Graph $script:selected
    }
})

$sourceFolderBtn.Add_Click({
    if ($script:selected) {
        $state = Get-SourceState $script:selected
        Open-SourceFolder $script:selected $state
    }
})

$previewBtn.Add_Click({ if($script:selected){ Start-Preview $script:selected; Refresh-ProjectList $script:selected.Id } })
$buildBtn.Add_Click({ if($script:selected){ Start-Build $script:selected; Refresh-ProjectList $script:selected.Id } })
$folderBtn.Add_Click({ if($script:selected){ Open-ProjectFolder $script:selected } })

# ============================================================================
# RP 1.0 — SIMPLE CONTROL PANEL SHELL
# Reliability-first WinForms layout using standard controls only.
# Existing project/source/build/preview handlers above are preserved.
# ============================================================================

$form.Text = 'TransLucid Web Factory'
$form.Size = New-Object System.Drawing.Size(1180, 760)
$form.MinimumSize = New-Object System.Drawing.Size(1020, 680)
$form.BackColor = [System.Drawing.Color]::FromArgb(242,245,249)

# Detach the earlier visual tree; its controls remain alive and keep handlers.
$form.Controls.Remove($rootLayout)

# Conservative UI palette.
$uiNavy   = [System.Drawing.Color]::FromArgb(19,45,78)
$uiNavy2  = [System.Drawing.Color]::FromArgb(27,60,101)
$uiBlue   = [System.Drawing.Color]::FromArgb(31,93,174)
$uiGreen  = [System.Drawing.Color]::FromArgb(39,128,75)
$uiOrange = [System.Drawing.Color]::FromArgb(193,93,24)
$uiRed    = [System.Drawing.Color]::FromArgb(176,55,48)
$uiPaper  = [System.Drawing.Color]::White
$uiBg     = [System.Drawing.Color]::FromArgb(242,245,249)
$uiLine   = [System.Drawing.Color]::FromArgb(209,216,226)
$uiMuted  = [System.Drawing.Color]::FromArgb(92,104,120)
$uiInk    = [System.Drawing.Color]::FromArgb(30,38,49)

# Compatibility names referenced by the existing project-list draw handler.
$uiPurple = $uiBlue
$uiInk2 = $uiNavy2

$rpShell = New-Object System.Windows.Forms.TableLayoutPanel
$rpShell.Dock = 'Fill'
$rpShell.ColumnCount = 2
$rpShell.RowCount = 2
[void]$rpShell.ColumnStyles.Add((New-Object System.Windows.Forms.ColumnStyle('Absolute',280)))
[void]$rpShell.ColumnStyles.Add((New-Object System.Windows.Forms.ColumnStyle('Percent',100)))
[void]$rpShell.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Percent',100)))
[void]$rpShell.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Absolute',34)))
$form.Controls.Add($rpShell)

# ---------------- LEFT: projects and tools ----------------
$rpLeft = New-Object System.Windows.Forms.Panel
$rpLeft.Dock = 'Fill'
$rpLeft.BackColor = $uiNavy
$rpShell.Controls.Add($rpLeft,0,0)

$rpProjectsCap = New-Object System.Windows.Forms.Label
$rpProjectsCap.Text = 'PROJECTS'
$rpProjectsCap.Font = New-Object System.Drawing.Font('Segoe UI Semibold',9)
$rpProjectsCap.ForeColor = [System.Drawing.Color]::White
$rpProjectsCap.Location = New-Object System.Drawing.Point(20,20)
$rpProjectsCap.Size = New-Object System.Drawing.Size(220,24)
$rpLeft.Controls.Add($rpProjectsCap)

$list.Parent = $rpLeft
$list.Location = New-Object System.Drawing.Point(18,50)
$list.Size = New-Object System.Drawing.Size(244,330)
$list.Anchor = 'Top,Left,Right'
$list.DrawMode = [System.Windows.Forms.DrawMode]::Normal
$list.BorderStyle = 'FixedSingle'
$list.BackColor = [System.Drawing.Color]::FromArgb(247,249,252)
$list.ForeColor = $uiInk
$list.Font = New-Object System.Drawing.Font('Segoe UI',9.3)
$list.ItemHeight = 26
$list.HorizontalScrollbar = $true

function New-RpNavButton([string]$text,[int]$y) {
    $b = New-Object System.Windows.Forms.Button
    $b.Text = $text
    $b.Location = New-Object System.Drawing.Point(18,$y)
    $b.Size = New-Object System.Drawing.Size(244,36)
    $b.FlatStyle = 'Flat'
    $b.FlatAppearance.BorderSize = 0
    $b.BackColor = $uiNavy
    $b.ForeColor = [System.Drawing.Color]::White
    $b.TextAlign = 'MiddleLeft'
    $b.Font = New-Object System.Drawing.Font('Segoe UI',9.5)
    $b.Cursor = [System.Windows.Forms.Cursors]::Hand
    $rpLeft.Controls.Add($b)
    return $b
}

$rpNewProjectBtn = New-RpNavButton '+   New project' 400
$rpGraphBtn = New-RpNavButton 'Graph Inspector' 442
$rpMigratorBtn = New-RpNavButton 'Migrator' 484
$rpOpenFolderBtn = New-RpNavButton 'Open project folder' 526

$rpLeftLine = New-Object System.Windows.Forms.Panel
$rpLeftLine.Location = New-Object System.Drawing.Point(18,578)
$rpLeftLine.Size = New-Object System.Drawing.Size(244,1)
$rpLeftLine.BackColor = [System.Drawing.Color]::FromArgb(84,109,139)
$rpLeft.Controls.Add($rpLeftLine)

$rpAboutBtn = New-RpNavButton 'About TransLucid Web Factory' 594

$rpNewProjectBtn.Add_Click({
    $create = Join-Path $EngineRoot 'commands\Create Project.cmd'
    if (Test-Path $create) {
        Start-Process -FilePath $create -Wait
        Refresh-ProjectList
    }
})
$rpGraphBtn.Add_Click({ if($script:selected){ Open-GraphInspector $script:selected } })
$rpMigratorBtn.Add_Click({ Open-RpMigrator })
$rpOpenFolderBtn.Add_Click({ if($script:selected){ Open-ProjectFolder $script:selected } })
$rpAboutBtn.Add_Click({
    [System.Windows.Forms.MessageBox]::Show(
        "TransLucid Web Factory`r`nNon-hierarchical website publishing`r`n`r`nA Wide Open Windows project",
        'About TransLucid Web Factory','OK','Information'
    ) | Out-Null
})

# ---------------- RIGHT: project and workflow ----------------
$rpMain = New-Object System.Windows.Forms.Panel
$rpMain.Dock = 'Fill'
$rpMain.BackColor = $uiBg
$rpMain.Padding = New-Object System.Windows.Forms.Padding(24,20,24,18)
$rpMain.AutoScroll = $true
$rpShell.Controls.Add($rpMain,1,0)

$rpMainLayout = New-Object System.Windows.Forms.TableLayoutPanel
$rpMainLayout.Dock = 'Top'
$rpMainLayout.AutoSize = $true
$rpMainLayout.AutoSizeMode = 'GrowAndShrink'
$rpMainLayout.ColumnCount = 1
$rpMainLayout.RowCount = 6
[void]$rpMainLayout.ColumnStyles.Add((New-Object System.Windows.Forms.ColumnStyle('Percent',100)))
[void]$rpMainLayout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Absolute',95)))
for($i=1;$i -le 3;$i++){ [void]$rpMainLayout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Absolute',118))) }
[void]$rpMainLayout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Absolute',132)))
[void]$rpMainLayout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Absolute',10)))
$rpMain.Controls.Add($rpMainLayout)

# Header
$rpHeader = New-Object System.Windows.Forms.Panel
$rpHeader.Dock = 'Fill'
$rpHeader.BackColor = $uiBg
$rpMainLayout.Controls.Add($rpHeader,0,0)

$rpProjectTitle = New-Object System.Windows.Forms.Label
$rpProjectTitle.Text = 'Select a project'
$rpProjectTitle.Font = New-Object System.Drawing.Font('Segoe UI Semibold',19)
$rpProjectTitle.ForeColor = $uiInk
$rpProjectTitle.Location = New-Object System.Drawing.Point(4,2)
$rpProjectTitle.Size = New-Object System.Drawing.Size(610,36)
$rpProjectTitle.AutoEllipsis = $true
$rpHeader.Controls.Add($rpProjectTitle)

$rpMeta = New-Object System.Windows.Forms.Label
$rpMeta.Text = 'Source: -    Theme: -    Type: -'
$rpMeta.Font = New-Object System.Drawing.Font('Segoe UI',9.5)
$rpMeta.ForeColor = $uiMuted
$rpMeta.Location = New-Object System.Drawing.Point(6,40)
$rpMeta.Size = New-Object System.Drawing.Size(720,24)
$rpMeta.AutoEllipsis = $true
$rpHeader.Controls.Add($rpMeta)

$rpHeaderBuild = New-Object System.Windows.Forms.Label
$rpHeaderBuild.Text = 'Last build: -'
$rpHeaderBuild.Font = New-Object System.Drawing.Font('Segoe UI',9.2)
$rpHeaderBuild.ForeColor = $uiMuted
$rpHeaderBuild.Location = New-Object System.Drawing.Point(6,66)
$rpHeaderBuild.Size = New-Object System.Drawing.Size(720,22)
$rpHeader.Controls.Add($rpHeaderBuild)

function New-RpSection([string]$number,[string]$title,[string]$description) {
    $box = New-Object System.Windows.Forms.GroupBox
    $box.Dock = 'Fill'
    $box.Margin = New-Object System.Windows.Forms.Padding(0,0,0,10)
    $box.Padding = New-Object System.Windows.Forms.Padding(14)
    $box.BackColor = $uiPaper
    $box.ForeColor = $uiInk
    $box.Font = New-Object System.Drawing.Font('Segoe UI Semibold',10.5)
    $box.Text = "$number  $title"

    $desc = New-Object System.Windows.Forms.Label
    $desc.Text = $description
    $desc.Font = New-Object System.Drawing.Font('Segoe UI',9.2)
    $desc.ForeColor = $uiMuted
    $desc.Location = New-Object System.Drawing.Point(18,30)
    $desc.Size = New-Object System.Drawing.Size(470,42)
    $desc.AutoEllipsis = $true
    $box.Controls.Add($desc)

    $stateCap = New-Object System.Windows.Forms.Label
    $stateCap.Text = 'Status'
    $stateCap.Font = New-Object System.Drawing.Font('Segoe UI Semibold',8.5)
    $stateCap.ForeColor = $uiMuted
    $stateCap.Location = New-Object System.Drawing.Point(18,76)
    $stateCap.Size = New-Object System.Drawing.Size(60,18)
    $box.Controls.Add($stateCap)

    $state = New-Object System.Windows.Forms.Label
    $state.Text = '-'
    $state.Font = New-Object System.Drawing.Font('Segoe UI',9.2)
    $state.ForeColor = $uiInk
    $state.Location = New-Object System.Drawing.Point(82,75)
    $state.Size = New-Object System.Drawing.Size(440,22)
    $state.AutoEllipsis = $true
    $box.Controls.Add($state)

    return [pscustomobject]@{ Box=$box; State=$state }
}

$secSource = New-RpSection '1' 'Source / Export' 'Prepare or import the source content for the current project.'
$secBuild = New-RpSection '2' 'Build Site' 'Generate and validate the static website.'
$secPreview = New-RpSection '3' 'Preview Site' 'Open the current successful build locally.'
$secPublish = New-RpSection '4' 'Publish' 'Test the deployment candidate locally, then create the upload package.'

$rpMainLayout.Controls.Add($secSource.Box,0,1)
$rpMainLayout.Controls.Add($secBuild.Box,0,2)
$rpMainLayout.Controls.Add($secPreview.Box,0,3)
$rpMainLayout.Controls.Add($secPublish.Box,0,4)

function Set-RpActionButton($button,[int]$width=150) {
    $button.Size = New-Object System.Drawing.Size($width,38)
    $button.FlatStyle = 'Flat'
    $button.FlatAppearance.BorderColor = $uiBlue
    $button.FlatAppearance.BorderSize = 1
    $button.BackColor = $uiPaper
    $button.ForeColor = $uiBlue
    $button.Font = New-Object System.Drawing.Font('Segoe UI Semibold',9.2)
    $button.Cursor = [System.Windows.Forms.Cursors]::Hand
    $button.Anchor = 'Top,Right'
}

# Reuse source button + handlers.
$sourcePrimaryBtn.Parent = $secSource.Box
Set-RpActionButton $sourcePrimaryBtn 190

$sourceFolderBtn.Parent = $secSource.Box
Set-RpActionButton $sourceFolderBtn 150
$sourceFolderBtn.Text = 'Open source'

$buildBtn.Parent = $secBuild.Box
Set-RpActionButton $buildBtn 150
$buildBtn.Text = 'Build Now'
$buildBtn.BackColor = $uiBlue
$buildBtn.ForeColor = [System.Drawing.Color]::White

$rpPreflightBtn = New-Object System.Windows.Forms.Button
$rpPreflightBtn.Text = 'Run Preflight'
Set-RpActionButton $rpPreflightBtn 150
$secBuild.Box.Controls.Add($rpPreflightBtn)
$rpPreflightBtn.Add_Click({ if($script:selected){ Start-ProjectPreflight $script:selected } })

$previewBtn.Parent = $secPreview.Box
Set-RpActionButton $previewBtn 150
$previewBtn.Text = 'Preview Now'

$rpLocalProductionBtn = New-Object System.Windows.Forms.Button
$rpLocalProductionBtn.Text = 'Local Production Test'
Set-RpActionButton $rpLocalProductionBtn 190
$secPublish.Box.Controls.Add($rpLocalProductionBtn)
$rpLocalProductionBtn.Add_Click({ if($script:selected){ Start-LocalProductionTest $script:selected } })

$rpPublishBtn = New-Object System.Windows.Forms.Button
$rpPublishBtn.Text = 'Create Publish Package'
Set-RpActionButton $rpPublishBtn 170
$rpPublishBtn.FlatAppearance.BorderColor = $uiOrange
$rpPublishBtn.ForeColor = $uiOrange
$secPublish.Box.Controls.Add($rpPublishBtn)
$rpPublishBtn.Add_Click({ if($script:selected){ Start-Publish $script:selected } })

# Publish actions live in their own right-docked panel so no label can cover them.
$rpPublishActions = New-Object System.Windows.Forms.FlowLayoutPanel
$rpPublishActions.Dock = 'Right'
$rpPublishActions.Width = 385
$rpPublishActions.FlowDirection = 'LeftToRight'
$rpPublishActions.WrapContents = $false
$rpPublishActions.Padding = New-Object System.Windows.Forms.Padding(0,42,18,0)
$rpPublishActions.BackColor = $uiPaper
$secPublish.Box.Controls.Add($rpPublishActions)

$rpLocalProductionBtn.Parent = $rpPublishActions
$rpPublishBtn.Parent = $rpPublishActions
$rpLocalProductionBtn.Margin = New-Object System.Windows.Forms.Padding(0,0,10,0)
$rpPublishBtn.Margin = New-Object System.Windows.Forms.Padding(0,0,0,0)
$rpPublishActions.BringToFront()

function Resize-RpSimpleLayout {
    if ($null -eq $rpMain -or $rpMain.ClientSize.Width -le 0) { return }

    $gap = 10
    $rightPad = 18

    $sourceFolderBtn.Left = [Math]::Max(420, $secSource.Box.ClientSize.Width - $rightPad - $sourceFolderBtn.Width)
    $sourcePrimaryBtn.Left = [Math]::Max(220, $sourceFolderBtn.Left - $gap - $sourcePrimaryBtn.Width)
    $sourcePrimaryBtn.Top = 48
    $sourceFolderBtn.Top = 48

    $buildBtn.Left = [Math]::Max(420, $secBuild.Box.ClientSize.Width - $rightPad - $buildBtn.Width)
    $rpPreflightBtn.Left = [Math]::Max(250, $buildBtn.Left - $gap - $rpPreflightBtn.Width)
    $buildBtn.Top = 48
    $rpPreflightBtn.Top = 48

    $previewBtn.Left = [Math]::Max(420, $secPreview.Box.ClientSize.Width - $rightPad - $previewBtn.Width)
    $previewBtn.Top = 48

    # Publish buttons are hosted in a dedicated right-docked panel.
    $rpPublishActions.Width = 403

    # Keep status text out of the action-button area.
    $secSource.State.Width  = [Math]::Max(220, $sourcePrimaryBtn.Left - $secSource.State.Left - 20)
    $secBuild.State.Width   = [Math]::Max(220, $rpPreflightBtn.Left - $secBuild.State.Left - 20)
    $secPreview.State.Width = [Math]::Max(220, $previewBtn.Left - $secPreview.State.Left - 20)
    $secPublish.State.Width = [Math]::Max(220, $secPublish.Box.ClientSize.Width - $rpPublishActions.Width - $secPublish.State.Left - 24)

    # Explicit Z-order for ordinary action buttons and the dedicated Publish panel.
    foreach($b in @($sourcePrimaryBtn,$sourceFolderBtn,$rpPreflightBtn,$buildBtn,$previewBtn)) {
        $b.BringToFront()
    }
    $rpPublishActions.BringToFront()
}
$rpMain.Add_Resize({ Resize-RpSimpleLayout })

# Existing controls that are no longer part of the simple shell.
foreach($c in @($newBtn,$setCurrentBtn,$refreshBtn,$folderBtn,$sourceNameLabel,$sourceStatusLabel,
                $nameLabel,$currentBadge,$idValue,$sourceValue,$themeValue,$typeValue,
                $sourcesTitle,$lowerTitle,$projectLabel,$currentProjectLabel,$info)) {
    if ($null -ne $c) { $c.Visible = $false }
}

# ---------------- Bottom status ----------------
$rpBottom = New-Object System.Windows.Forms.Panel
$rpBottom.Dock = 'Fill'
$rpBottom.BackColor = $uiNavy
$rpShell.Controls.Add($rpBottom,0,1)
$rpShell.SetColumnSpan($rpBottom,2)

$rpDot = New-Object System.Windows.Forms.Label
$rpDot.Text = '●'
$rpDot.ForeColor = $uiGreen
$rpDot.Location = New-Object System.Drawing.Point(16,7)
$rpDot.Size = New-Object System.Drawing.Size(18,18)
$rpBottom.Controls.Add($rpDot)

$rpStatusText = New-Object System.Windows.Forms.Label
$rpStatusText.Text = 'Ready'
$rpStatusText.ForeColor = [System.Drawing.Color]::White
$rpStatusText.Font = New-Object System.Drawing.Font('Segoe UI',8.8)
$rpStatusText.Location = New-Object System.Drawing.Point(38,7)
$rpStatusText.Size = New-Object System.Drawing.Size(650,18)
$rpBottom.Controls.Add($rpStatusText)

$rpCredit = New-Object System.Windows.Forms.Label
$rpCredit.Text = 'A Wide Open Windows project'
$rpCredit.ForeColor = [System.Drawing.Color]::FromArgb(205,215,226)
$rpCredit.TextAlign = 'MiddleRight'
$rpCredit.Dock = 'Right'
$rpCredit.Width = 235
$rpCredit.Padding = New-Object System.Windows.Forms.Padding(0,0,12,0)
$rpBottom.Controls.Add($rpCredit)

function Update-RpSimpleDetails {
    if (-not $script:selected) { return }
    $p = $script:selected
    $state = Get-SourceState $p
    $bs = Get-BuildState $p
    $ps = Get-PreviewState $p
    $lps = Get-LocalProductionState $p

    $rpProjectTitle.Text = "$($p.Name)  [$($p.Id)]"
    $rpMeta.Text = "Source: $($p.Source)    Theme: $($p.Theme)    Type: $($p.Type)"

    if ($bs.Status -eq 'success') {
        $rpHeaderBuild.Text = 'Last build: ' + $bs.Stamp.ToString('dd MMM yyyy HH:mm') + ' - successful'
    } elseif ($bs.Status -eq 'building') {
        $rpHeaderBuild.Text = 'Last build: build in progress...'
    } elseif ($bs.Status -eq 'failed') {
        $rpHeaderBuild.Text = 'Last build: ' + $bs.Stamp.ToString('dd MMM yyyy HH:mm') + ' - failed'
    } elseif ($bs.Status -eq 'existing') {
        $rpHeaderBuild.Text = 'Last build: existing untracked build'
    } else {
        $rpHeaderBuild.Text = 'Last build: none'
    }

    $secSource.State.Text = $state.Status
    $sourcePrimaryBtn.Text = $state.PrimaryText
    $sourcePrimaryBtn.Visible = if ($state.Kind -eq 'spreadsheet') { $true } else { $state.CanAct }
    $sourcePrimaryBtn.Enabled = if ($state.Kind -eq 'spreadsheet') { $true } else { $state.CanAct }

    if ($bs.Status -eq 'building') {
        $secBuild.State.Text = 'Build in progress'
        $buildBtn.Enabled = $false
        $buildBtn.Text = 'Building...'
    } elseif ($bs.Status -eq 'success') {
        $secBuild.State.Text = 'Successful - ' + $bs.Stamp.ToString('dd MMM HH:mm')
        $buildBtn.Enabled = $true
        $buildBtn.Text = 'Build Again'
    } elseif ($bs.Status -eq 'failed') {
        $secBuild.State.Text = 'Failed - previous working site preserved'
        $buildBtn.Enabled = $true
        $buildBtn.Text = 'Build Again'
    } else {
        $secBuild.State.Text = 'Not built yet'
        $buildBtn.Enabled = $true
        $buildBtn.Text = 'Build Now'
    }

    if ($ps.Current) {
        $secPreview.State.Text = 'Current build has been previewed'
    } else {
        $secPreview.State.Text = if ($bs.Status -eq 'success') { 'Ready to preview' } else { 'Build successfully first' }
    }
    $previewBtn.Enabled = ($bs.Status -eq 'success')

    if ($lps.Current) {
        $secPublish.State.Text = 'Local production test passed - ready to package'
    } elseif ($ps.Current) {
        $secPublish.State.Text = 'Preview confirmed - run Local Production Test'
    } else {
        $secPublish.State.Text = 'Build and preview first'
    }
    $rpLocalProductionBtn.Enabled = ($bs.Status -eq 'success' -and $ps.Current)
    $rpPublishBtn.Enabled = ($bs.Status -eq 'success' -and $ps.Current -and $lps.Current)

    if ($bs.Status -eq 'failed') {
        $rpStatusText.Text = 'Build failed - previous working site preserved'
        $rpDot.ForeColor = $uiRed
    } elseif ($bs.Status -eq 'building') {
        $rpStatusText.Text = "Building $($p.Id)..."
        $rpDot.ForeColor = $uiOrange
    } elseif ($lps.Current) {
        $rpStatusText.Text = 'Local production confirmed - publish package is ready'
        $rpDot.ForeColor = $uiGreen
    } elseif ($ps.Current) {
        $rpStatusText.Text = 'Preview confirmed - Local Production Test is next'
        $rpDot.ForeColor = $uiGreen
    } elseif ($bs.Status -eq 'success') {
        $rpStatusText.Text = 'Build successful - Preview is next'
        $rpDot.ForeColor = $uiGreen
    } else {
        $rpStatusText.Text = 'Ready'
        $rpDot.ForeColor = $uiGreen
    }
}

# Wrap the existing details handler: it maintains source controls; this adds the simple header/status.
$list.Add_SelectedIndexChanged({
    if ($list.SelectedIndex -ge 0 -and $list.SelectedIndex -lt $script:projects.Count) {
        $script:selected = $script:projects[$list.SelectedIndex]
        Update-Details
        Update-RpSimpleDetails
    }
})

$rpTimer = New-Object System.Windows.Forms.Timer
$rpTimer.Interval = 1200
$rpTimer.Add_Tick({
    if ($script:selected) { Update-RpSimpleDetails }
})
$rpTimer.Start()

$form.Add_Shown({
    Refresh-ProjectList
    Resize-RpSimpleLayout
    if ($script:selected) { Update-RpSimpleDetails }
})

# Installer/runtime smoke test: construct the full UI but do not display it.
if ($env:RP_GUI_SMOKE_TEST -eq '1') {
    $rpTimer.Stop()
    Write-Output 'RP_GUI_SMOKE_OK'
    return
}

[void]$form.ShowDialog()
