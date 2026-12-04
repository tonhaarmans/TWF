param([string]$EngineRoot)

$ErrorActionPreference = 'Stop'
if ([string]::IsNullOrWhiteSpace($EngineRoot)) {
    $EngineRoot = Split-Path -Parent $PSScriptRoot
}
$EngineRoot = (Resolve-Path $EngineRoot).Path
$projectsRoot = Join-Path $EngineRoot 'projects'
$currentFile = Join-Path $EngineRoot '.bwp-current-project'
$Host.UI.RawUI.WindowTitle = 'BWP - Command Center'

function Get-Projects {
    $items = @()
    if (-not (Test-Path $projectsRoot)) { return $items }
    foreach ($dir in Get-ChildItem -LiteralPath $projectsRoot -Directory | Sort-Object Name) {
        $configFile = Join-Path $dir.FullName 'project.json'
        if (-not (Test-Path $configFile)) { continue }
        try {
            $cfg = Get-Content -LiteralPath $configFile -Raw | ConvertFrom-Json
            if ($cfg.project_id -ne $dir.Name) { continue }
            $items += [pscustomobject]@{
                Id = $dir.Name
                Name = [string]$cfg.name
                Theme = if ($cfg.theme) { [string]$cfg.theme } else { 'default' }
                Port = if ($cfg.preview.port) { [int]$cfg.preview.port } else { 8787 }
                Root = $dir.FullName
                Workflow = if ($cfg.workflow) { [string]$cfg.workflow } elseif ($dir.Name -eq 'WOW') { 'editable-site' } else { 'brain-driven' }
                ProjectType = if ($cfg.project_type) { [string]$cfg.project_type } else { 'legacy' }
            }
        } catch {}
    }
    return @($items)
}

function Get-CurrentProject($projects) {
    if (Test-Path $currentFile) {
        $saved = (Get-Content -LiteralPath $currentFile -Raw).Trim()
        $match = $projects | Where-Object Id -eq $saved | Select-Object -First 1
        if ($match) { return $match }
    }
    if ($projects.Count -gt 0) {
        $projects[0].Id | Set-Content -LiteralPath $currentFile -Encoding ascii
        return $projects[0]
    }
    return $null
}

function Get-Status($project) {
    $statusFile = Join-Path $project.Root 'storage\data\publisher-status.json'
    if (-not (Test-Path $statusFile)) {
        return [pscustomobject]@{ Label='Not updated yet'; Last='-'; Brain='unknown' }
    }
    try {
        $s = Get-Content -LiteralPath $statusFile -Raw | ConvertFrom-Json
        $last = if ($s.updated_at) {
            try { ([datetimeoffset]::Parse([string]$s.updated_at)).ToLocalTime().ToString('yyyy-MM-dd HH:mm') }
            catch { [string]$s.updated_at }
        } else { '-' }
        $brain = if ($s.brain.name) { [string]$s.brain.name } else { 'linked' }
        return [pscustomobject]@{ Label='OK'; Last=$last; Brain=$brain }
    } catch {
        return [pscustomobject]@{ Label='Status unreadable'; Last='-'; Brain='unknown' }
    }
}

function Refresh-EditableSiteForPreview($project) {
    $php=Join-Path $EngineRoot 'runtime\php\php.exe'
    $publisher=Join-Path $EngineRoot 'bin\publish-editable-site.php'

    if(-not(Test-Path $php) -or -not(Test-Path $publisher)) {
        Write-Host ''
        Write-Host 'Editable Site publisher is missing. Preview was not started.' -ForegroundColor Red
        return $false
    }

    Clear-Host
    $Host.UI.RawUI.WindowTitle='BWP - Command Center'
    Write-Host 'WOW BrainWebPublisher - Preparing Preview'
    Write-Host '========================================'
    Write-Host ''
    Write-Host ("Project: {0}" -f $project.Name)
    Write-Host ''
    Write-Host 'Refreshing generated base...' -ForegroundColor Cyan

    $output = & $php $publisher $project.Id 2>&1
    $result=$LASTEXITCODE

    if($result -ne 0) {
        Write-Host ''
        Write-Host 'Preview refresh failed. Preview was not started.' -ForegroundColor Red
        Write-Host ''
        $output | ForEach-Object { Write-Host $_ }
        return $false
    }

    $generatedLine = $output | Where-Object { "$_" -match '^Generated base pages:' } | Select-Object -First 1
    Write-Host ''
    if($generatedLine) {
        Write-Host ("OK - {0}" -f $generatedLine) -ForegroundColor Green
    } else {
        Write-Host 'OK - Generated base refreshed.' -ForegroundColor Green
    }
    Write-Host 'User-owned editable files preserved.' -ForegroundColor Green
    Write-Host ''
    return $true
}

function Start-EditablePreview($project) {
    $script=Join-Path $EngineRoot 'bin\preview-editable-site.ps1'
    $site=Join-Path $project.Root 'site'
    $pidFile=Join-Path $project.Root 'storage\preview\editable-preview.pid'
    $url=("http://127.0.0.1:{0}/" -f $project.Port)

    if(-not(Test-Path $script)) {
        Write-Host ''
        Write-Host 'Editable Site preview helper is missing.' -ForegroundColor Red
        Read-Host 'Press Enter'
        return
    }

    # Preview is self-sufficient: always refresh BWP-owned generated files
    # first. User-owned editable-site files remain protected by the manifest.
    if(-not (Refresh-EditableSiteForPreview $project)) {
        Write-Host ''
        Read-Host 'Press Enter to return to BWP'
        return
    }

    if(-not(Test-Path (Join-Path $site 'index.php'))) {
        Write-Host ''
        Write-Host 'Editable site could not be prepared for Preview.' -ForegroundColor Red
        Read-Host 'Press Enter'
        return
    }

    # Never create a second Preview console for the same project.
    if(Test-Path $pidFile) {
        $savedPid=(Get-Content -LiteralPath $pidFile -Raw -ErrorAction SilentlyContinue).Trim()
        $pidNumber=0
        if([int]::TryParse($savedPid,[ref]$pidNumber)) {
            $proc=Get-Process -Id $pidNumber -ErrorAction SilentlyContinue
            if($proc) {
                Start-Process $url
                Write-Host ''
                Write-Host 'Editable Preview is already running; homepage opened.' -ForegroundColor Cyan
                Write-Host ''
                Read-Host 'Press Enter to return to BWP'
                return
            }
        }
        Remove-Item -LiteralPath $pidFile -Force -ErrorAction SilentlyContinue
    }

    $listener=Get-NetTCPConnection -LocalAddress '127.0.0.1' -LocalPort $project.Port -State Listen -ErrorAction SilentlyContinue | Select-Object -First 1
    if($listener) {
        Write-Host ''
        Write-Host ("Port {0} is already in use by another process." -f $project.Port) -ForegroundColor Yellow
        Write-Host 'Close the older Preview/server window first.'
        Write-Host ''
        Read-Host 'Press Enter'
        return
    }

    $args=@(
        '-NoProfile',
        '-ExecutionPolicy','Bypass',
        '-File',"`"$script`"",
        '-ProjectId',"`"$($project.Id)`"",
        '-Port',"$($project.Port)",
        '-EngineRoot',"`"$EngineRoot`""
    )
    Start-Process -FilePath 'powershell.exe' -ArgumentList $args | Out-Null

    # Confirm the server is really reachable before reporting success.
    $ready=$false
    for($i=0;$i -lt 50;$i++){
        $client=$null
        try{
            $client=New-Object System.Net.Sockets.TcpClient
            $async=$client.BeginConnect('127.0.0.1',$project.Port,$null,$null)
            if($async.AsyncWaitHandle.WaitOne(200)-and $client.Connected){
                $client.EndConnect($async)
                $ready=$true
                break
            }
        }catch{}finally{if($client){$client.Close()}}
        Start-Sleep -Milliseconds 150
    }

    Write-Host ''
    if($ready) {
        Write-Host ("Editable Preview started: http://127.0.0.1:{0}/" -f $project.Port) -ForegroundColor Cyan
        Write-Host 'One Preview server window remains open while you browse the site.'
    } else {
        Write-Host 'Editable Preview did not become reachable.' -ForegroundColor Red
        Write-Host ("See: {0}" -f (Join-Path $project.Root 'storage\preview\editable-preview.log'))
    }
    Write-Host ''
    Read-Host 'Press Enter to return to BWP'
}

function Start-GenericPreview($project) {
    $script = Join-Path $EngineRoot 'bin\preview-project.ps1'
    if (-not (Test-Path $script)) {
        Write-Host ''
        Write-Host 'Generic Preview helper is missing.' -ForegroundColor Red
        Read-Host 'Press Enter'
        return
    }

    $args=@(
        '-NoProfile',
        '-ExecutionPolicy','Bypass',
        '-File',"`"$script`"",
        '-ProjectId',"`"$($project.Id)`"",
        '-Port',"$($project.Port)",
        '-EngineRoot',"`"$EngineRoot`""
    )
    Start-Process -FilePath 'powershell.exe' -ArgumentList $args | Out-Null

    # Do not claim success until the project answers an actual HTTP request.
    $ready=$false
    $url=("http://127.0.0.1:{0}/" -f $project.Port)
    for($i=0;$i -lt 50;$i++){
        try {
            $request=[System.Net.HttpWebRequest]::Create($url)
            $request.Method='GET'
            $request.Timeout=500
            $request.AllowAutoRedirect=$false
            try {
                $response=$request.GetResponse()
                if($response){$response.Close();$ready=$true;break}
            } catch [System.Net.WebException] {
                if($_.Exception.Response){$_.Exception.Response.Close();$ready=$true;break}
            }
        } catch {}
        Start-Sleep -Milliseconds 150
    }

    Write-Host ''
    if($ready) {
        Write-Host ("Preview started for {0}: http://127.0.0.1:{1}/" -f $project.Name,$project.Port) -ForegroundColor Cyan
        Write-Host 'The Preview window remains open while you browse the site.'
    } else {
        Write-Host 'Preview did not become reachable.' -ForegroundColor Red
        Write-Host ("See: {0}" -f (Join-Path $project.Root 'storage\preview\preview-server.log'))
    }
    Write-Host ''
    Read-Host 'Press Enter to return to BWP'
}

function Invoke-ProjectCommand([string]$verb, $project) {
    if($verb -eq 'Preview') {
        if($project.Workflow -eq 'editable-site') {
            Start-EditablePreview $project
        } else {
            Start-GenericPreview $project
        }
        return
    }

    $file = Join-Path $EngineRoot ("commands\{0} {1}.cmd" -f $verb, $project.Id)
    if (-not (Test-Path $file)) {
        Write-Host ""
        Write-Host "Command missing: $file" -ForegroundColor Red
        Read-Host 'Press Enter'
        return
    }
    Start-Process -FilePath $file
}

function Update-ProjectInline($project) {
    $php=Join-Path $EngineRoot 'runtime\php\php.exe'
    $script=Join-Path $EngineRoot 'bin\update-one-project.php'
    if(-not(Test-Path $php) -or -not(Test-Path $script)) {
        Write-Host ''
        Write-Host 'Update helper is missing.' -ForegroundColor Red
        Read-Host 'Press Enter'
        return
    }

    Clear-Host
    $Host.UI.RawUI.WindowTitle = 'BWP - Command Center'
    & $php $script $project.Id
    $result=$LASTEXITCODE

    Write-Host ''
    if($result -eq 0) {
        if($project.Workflow -eq 'editable-site') {
            Write-Host 'Update complete.' -ForegroundColor Green
            Write-Host 'Next: Publish editable site to refresh its generated base.'
        } else {
            Write-Host 'Update complete.' -ForegroundColor Green
        }
    } else {
        Write-Host 'Update failed. Nothing else was started.' -ForegroundColor Red
    }
    Write-Host ''
    Read-Host 'Press Enter to return to BWP'
}

function Build-EditableProduction($project) {
    $php=Join-Path $EngineRoot 'runtime\php\php.exe'
    $script=Join-Path $EngineRoot 'bin\build-editable-production.php'

    if(-not(Test-Path $php) -or -not(Test-Path $script)) {
        Write-Host ''
        Write-Host 'Safe Local Publish helper is missing.' -ForegroundColor Red
        Read-Host 'Press Enter'
        return
    }

    Clear-Host
    $Host.UI.RawUI.WindowTitle='BWP - Command Center'
    & $php $script $project.Id
    Write-Host ''
    Read-Host 'Press Enter to return to BWP'
}

function Publish-EditableSite($project) {
    $php=Join-Path $EngineRoot 'runtime\php\php.exe'
    $script=Join-Path $EngineRoot 'bin\publish-editable-site.php'
    Clear-Host
    & $php $script $project.Id
    Write-Host ''
    Read-Host 'Press Enter to return to BWP'
}

function Open-EditableSite($project) {
    $site=Join-Path $project.Root 'site'
    if(-not(Test-Path $site)) {
        Write-Host ''
        Write-Host 'Editable site has not been published yet.' -ForegroundColor Yellow
        Read-Host 'Press Enter'
        return
    }
    Start-Process explorer.exe -ArgumentList @($site)
}

function Create-NewProject {
    $file = Join-Path $EngineRoot 'commands\Create Project.cmd'
    if (-not (Test-Path $file)) {
        Write-Host ""
        Write-Host "Create Project command is missing." -ForegroundColor Red
        Read-Host 'Press Enter'
        return
    }

    # Keep creation in the proven existing BWP workflow. Wait for it to finish
    # so the Command Center can immediately rediscover the new project.
    Start-Process -FilePath $file -Wait
}


function Project-Manager {
    while ($true) {
        $projects=@(Get-Projects)
        Clear-Host
        Write-Host 'BWP Project Manager'
        Write-Host '=================='
        Write-Host ''
        $current=Get-CurrentProject $projects
        for($i=0;$i -lt $projects.Count;$i++){
            $p=$projects[$i]
            $mark=if($current -and $p.Id -eq $current.Id){'*'}else{' '}
            Write-Host ("{0} [{1}] {2} ({3})  type: {4}  theme: {5}" -f $mark,($i+1),$p.Name,$p.Id,$p.ProjectType,$p.Theme)
        }
        Write-Host ''
        Write-Host '* = current project'
        Write-Host ''
        Write-Host '[N] New project'
        Write-Host '[0] Back'
        Write-Host ''
        $choice=Read-Host 'Select project, N or 0'
        if($choice -eq '0'){return}
        if($choice -match '^[nN]$'){Create-NewProject;continue}
        $n=0
        if([int]::TryParse($choice,[ref]$n)-and $n -ge 1 -and $n -le $projects.Count){
            $selected=$projects[$n-1]
            $selected.Id | Set-Content -LiteralPath $currentFile -Encoding ascii
            Write-Host ''
            Write-Host ("Current project is now: {0}" -f $selected.Name) -ForegroundColor Green
            Start-Sleep -Milliseconds 700
            return
        }
    }
}

function Project-Settings($project) {
    while ($true) {
        Clear-Host
        Write-Host ("Project settings - {0}" -f $project.Name)
        Write-Host ('=' * (19 + $project.Name.Length))
        Write-Host ''
        $cfgFile=Join-Path $project.Root 'project.json'
        $settingsCfg=$null
        try { $settingsCfg=Get-Content -LiteralPath $cfgFile -Raw | ConvertFrom-Json } catch {}
        $baseUrl=if($settingsCfg -and $settingsCfg.base_url){[string]$settingsCfg.base_url}else{'(not set)'}
        $deployLabel='(not configured)'
        if($settingsCfg -and $settingsCfg.deployment -and $settingsCfg.deployment.host){
            $deployLabel=("{0}://{1}" -f ([string]$settingsCfg.deployment.protocol).ToUpper(),[string]$settingsCfg.deployment.host)
        }

        Write-Host ("Current theme:    {0}" -f $project.Theme)
        Write-Host ("Current workflow: {0}" -f $project.Workflow)
        Write-Host ("Production URL:   {0}" -f $baseUrl)
        Write-Host ("Deployment:       {0}" -f $deployLabel)
        Write-Host ''
        Write-Host '[1] Change theme'
        Write-Host '[2] Change workflow'
        Write-Host '[3] Production / FTP settings'
        Write-Host ''
        Write-Host '[0] Back'
        Write-Host ''

        switch (Read-Host 'Choose') {
            '1' {
                $php = Join-Path $EngineRoot 'runtime\php\php.exe'
                $script = Join-Path $EngineRoot 'bin\command-center-theme.php'

                if (-not (Test-Path $php)) {
                    Write-Host ''
                    Write-Host 'Bundled PHP runtime is missing.' -ForegroundColor Red
                    Read-Host 'Press Enter'
                    continue
                }
                if (-not (Test-Path $script)) {
                    Write-Host ''
                    Write-Host 'Theme settings helper is missing.' -ForegroundColor Red
                    Read-Host 'Press Enter'
                    continue
                }

                Clear-Host
                & $php $script $project.Id
                $themeResult = $LASTEXITCODE

                # Reload project data so the new theme is visible immediately.
                $fresh = @(Get-Projects) | Where-Object Id -eq $project.Id | Select-Object -First 1
                if ($fresh) { $project = $fresh }

                if ($themeResult -eq 10) {
                    Write-Host ''
                    Write-Host '[1] Preview website'
                    Write-Host '[2] Back to Project settings'
                    Write-Host '[0] Back to Command Center'
                    Write-Host ''

                    switch (Read-Host 'Choose') {
                        '1' {
                            Invoke-ProjectCommand 'Preview' $project
                            return
                        }
                        '0' { return }
                        default { continue }
                    }
                }

                Write-Host ''
                Read-Host 'Press Enter to return to Project settings' 
            }
            '2' {
                Write-Host ''
                Write-Host '[1] Brain-driven'
                Write-Host '[2] Editable Site'
                $w=Read-Host 'Choose workflow'
                if($w -notin @('1','2')) { continue }
                $cfgFile=Join-Path $project.Root 'project.json'
                $cfg=Get-Content -LiteralPath $cfgFile -Raw | ConvertFrom-Json
                $newWorkflow=if($w -eq '2'){'editable-site'}else{'brain-driven'}
                $cfg | Add-Member -NotePropertyName workflow -NotePropertyValue $newWorkflow -Force
                $tmp=$cfgFile+'.tmp'; $bak=$cfgFile+'.bak'
                $cfg | ConvertTo-Json -Depth 20 | Set-Content -LiteralPath $tmp -Encoding utf8
                if(Test-Path $cfgFile){Copy-Item $cfgFile $bak -Force}
                Move-Item $tmp $cfgFile -Force
                $fresh=@(Get-Projects)|Where-Object Id -eq $project.Id|Select-Object -First 1
                if($fresh){$project=$fresh}
            }
            '3' {
                $php=Join-Path $EngineRoot 'runtime\php\php.exe'
                $script=Join-Path $EngineRoot 'bin\production-settings.php'
                if(-not(Test-Path $php) -or -not(Test-Path $script)){
                    Write-Host ''
                    Write-Host 'Production settings helper is missing.' -ForegroundColor Red
                    Read-Host 'Press Enter'
                    continue
                }
                Clear-Host
                & $php $script $project.Id
                Write-Host ''
                Read-Host 'Press Enter to return to Project settings'
            }
            '0' { return }
            default { Start-Sleep -Milliseconds 400 }
        }
    }
}

function Switch-Project($projects) {
    Clear-Host
    Write-Host 'Switch project'
    Write-Host '=============='
    Write-Host ''
    for ($i=0; $i -lt $projects.Count; $i++) {
        $p=$projects[$i]
        Write-Host ("[{0}] {1}    {2}" -f ($i+1), $p.Name, $p.Theme)
    }
    Write-Host ''
    $choice = Read-Host 'Choose project'
    $n=0
    if ([int]::TryParse($choice,[ref]$n) -and $n -ge 1 -and $n -le $projects.Count) {
        $selected=$projects[$n-1]
        $selected.Id | Set-Content -LiteralPath $currentFile -Encoding ascii
        return $selected
    }
    return $null
}

while ($true) {
    $projects = @(Get-Projects)
    if ($projects.Count -eq 0) {
        Clear-Host
        Write-Host 'WOW BrainWebPublisher'
        Write-Host '====================='
        Write-Host ''
        Write-Host 'No BWP projects found.' -ForegroundColor Yellow
        Write-Host 'Use commands\Create Project.cmd to create the first project.'
        Write-Host ''
        Read-Host 'Press Enter to exit'
        exit 0
    }

    $current = Get-CurrentProject $projects
    $status = Get-Status $current

    Clear-Host
    Write-Host 'WOW BrainWebPublisher'
    Write-Host '====================='
    Write-Host ''
    Write-Host ("Current project: {0}" -f $current.Name)
    Write-Host ("Theme:           {0}" -f $current.Theme)
    Write-Host ("Workflow:        {0}" -f $current.Workflow)
    Write-Host ("Brain:           {0}" -f $status.Brain)
    Write-Host ("Last update:     {0}" -f $status.Last)
    Write-Host ("Status:          {0}" -f $status.Label)
    Write-Host ''
    Write-Host '[1] Update from TheBrain'
    if ($current.Workflow -eq 'editable-site') {
        Write-Host '[2] Preview editable site'
    } else {
        Write-Host '[2] Preview website'
    }
    if ($current.Workflow -eq 'editable-site') {
        Write-Host '[3] Publish/update editable site'
        Write-Host '[7] Open editable site folder'
        Write-Host '[8] Build local deployment'
    } else {
        Write-Host '[3] Build for deployment'
    }
    Write-Host ''
    Write-Host '[4] Project Manager'
    Write-Host '[5] Create new project'
    Write-Host '[6] Project settings'
    Write-Host ''
    Write-Host '[0] Exit'
    Write-Host ''

    switch (Read-Host 'Choose') {
        '1' { Update-ProjectInline $current }
        '2' { Invoke-ProjectCommand 'Preview' $current }
        '3' {
            if ($current.Workflow -eq 'editable-site') {
                $answer=Read-Host ("Publish/update editable site for {0}? (y/n)" -f $current.Name)
                if($answer -match '^[yY]$'){Publish-EditableSite $current}
            } else {
                $answer=Read-Host ("Build {0} for deployment? (y/n)" -f $current.Name)
                if($answer -match '^[yY]$'){Invoke-ProjectCommand 'Publish' $current}
            }
        }
        '4' { Project-Manager }
        '5' { Create-NewProject }
        '6' { Project-Settings $current }
        '7' { if($current.Workflow -eq 'editable-site'){Open-EditableSite $current} }
        '8' {
            if($current.Workflow -eq 'editable-site') {
                $answer=Read-Host ("Build a local deployment for {0}? Nothing will be uploaded. (y/n)" -f $current.Name)
                if($answer -match '^[yY]$'){Build-EditableProduction $current}
            }
        }
        '0' { exit 0 }
        default { Start-Sleep -Milliseconds 500 }
    }
}
