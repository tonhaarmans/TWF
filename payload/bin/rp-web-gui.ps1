param(
    [string]$EngineRoot,
    [int]$Port = 8890
)

$ErrorActionPreference = 'Stop'

if ([string]::IsNullOrWhiteSpace($EngineRoot)) {
    $EngineRoot = Split-Path -Parent $PSScriptRoot
}
$EngineRoot = (Resolve-Path $EngineRoot).Path

$projectsRoot = Join-Path $EngineRoot 'projects'
$currentFile  = Join-Path $EngineRoot '.bwp-current-project'
$webRoot      = Join-Path $EngineRoot 'gui-web'
$php          = Join-Path $EngineRoot 'runtime\php\php.exe'

function Read-JsonFile([string]$File) {
    if (-not (Test-Path -LiteralPath $File)) { return $null }
    try { return Get-Content -LiteralPath $File -Raw | ConvertFrom-Json }
    catch { return $null }
}

function Get-Projects {
    $items = @()
    if (-not (Test-Path $projectsRoot)) { return @() }

    foreach ($dir in Get-ChildItem -LiteralPath $projectsRoot -Directory | Sort-Object Name) {
        $cfgFile = Join-Path $dir.FullName 'project.json'
        $cfg = Read-JsonFile $cfgFile
        if (-not $cfg) { continue }
        if ([string]$cfg.project_id -ne $dir.Name) { continue }

        $source = 'RP graph'
        if ($cfg.content_source) {
            $rawSource = ([string]$cfg.content_source).ToLowerInvariant()
            if ($rawSource -eq 'thebrain') { $source = 'TheBrain' }
            elseif ($rawSource -in @('native','graph','json')) { $source = 'RP graph' }
            else { $source = [string]$cfg.content_source }
        } elseif (Test-Path (Join-Path $dir.FullName 'brain\raw\thoughts.json')) {
            $source = 'TheBrain'
        } elseif (Test-Path (Join-Path $dir.FullName 'graph.json')) {
            $source = 'RP graph'
        }

        $type = if ($cfg.project_type) { [string]$cfg.project_type } else { 'legacy' }
        $hiddenDevIds = @('NativeGraphPOC','TheBrainGraphPOC','SpreadsheetPOC','test')
        $isKnownDev = $hiddenDevIds -contains $dir.Name
        $isDevType = ($type -match '(?i)(^|[-_\s])(poc|test|internal|development)([-_\s]|$)')
        if ($isKnownDev -or $isDevType) { continue }

        $items += [pscustomobject]@{
            id     = $dir.Name
            name   = if ($cfg.name) { [string]$cfg.name } else { $dir.Name }
            theme  = if ($cfg.theme) { [string]$cfg.theme } else { 'default' }
            type   = $type
            source = $source
            port   = if ($cfg.preview -and $cfg.preview.port) { [int]$cfg.preview.port } else { 8787 }
            root   = $dir.FullName
        }
    }
    return @($items)
}

function Get-CurrentId {
    if (Test-Path $currentFile) {
        return (Get-Content -LiteralPath $currentFile -Raw).Trim()
    }
    return ''
}

function Set-CurrentId([string]$Id) {
    $Id | Set-Content -LiteralPath $currentFile -Encoding ascii
}

function Get-Project([string]$Id) {
    return @(Get-Projects | Where-Object { $_.id -eq $Id } | Select-Object -First 1)[0]
}

function Get-BuildState($Project) {
    $statePath = Join-Path $Project.root 'storage\rp\build-state.txt'
    if (Test-Path $statePath) {
        $value = (Get-Content -LiteralPath $statePath -Raw -ErrorAction SilentlyContinue).Trim().ToLowerInvariant()
        $stamp = (Get-Item -LiteralPath $statePath).LastWriteTime
        return [pscustomobject]@{ status=$value; stamp=$stamp }
    }
    $dist = Join-Path $Project.root 'dist'
    if (Test-Path $dist) {
        return [pscustomobject]@{ status='existing'; stamp=(Get-Item -LiteralPath $dist).LastWriteTime }
    }
    return [pscustomobject]@{ status='none'; stamp=$null }
}

function Get-BuildToken($Project) {
    $bs = Get-BuildState $Project
    if ($bs.status -ne 'success' -or $null -eq $bs.stamp) { return '' }
    return $bs.stamp.ToUniversalTime().Ticks.ToString()
}

function Get-PreviewState($Project) {
    $path = Join-Path $Project.root 'storage\rp\preview-state.txt'
    if (-not (Test-Path $path)) { return [pscustomobject]@{ current=$false; previewedAt=$null } }

    $token = ''
    $when = $null
    try {
        foreach ($line in @(Get-Content -LiteralPath $path)) {
            if ($line -like 'buildToken=*') { $token = $line.Substring(11).Trim() }
            elseif ($line -like 'previewedAt=*') {
                $raw = $line.Substring(12).Trim()
                $parsed = [datetime]::MinValue
                if ([datetime]::TryParse($raw,[ref]$parsed)) { $when = $parsed }
            }
        }
    } catch {}

    $currentToken = Get-BuildToken $Project
    return [pscustomobject]@{
        current = (-not [string]::IsNullOrWhiteSpace($currentToken) -and $token -eq $currentToken)
        previewedAt = $when
    }
}

function Set-PreviewState($Project,[string]$BuildToken) {
    if ([string]::IsNullOrWhiteSpace($BuildToken)) { return }
    $dir = Join-Path $Project.root 'storage\rp'
    if (-not (Test-Path $dir)) { New-Item -ItemType Directory -Force -Path $dir | Out-Null }
    @(
        ('buildToken=' + $BuildToken),
        ('previewedAt=' + (Get-Date).ToString('o'))
    ) | Set-Content -LiteralPath (Join-Path $dir 'preview-state.txt') -Encoding ascii
}

function Test-TcpPort([int]$PortNumber) {
    $client = New-Object System.Net.Sockets.TcpClient
    try {
        $iar = $client.BeginConnect('127.0.0.1',$PortNumber,$null,$null)
        if (-not $iar.AsyncWaitHandle.WaitOne(150)) { return $false }
        $client.EndConnect($iar)
        return $true
    } catch { return $false }
    finally { $client.Close() }
}

$script:pendingPreview = $null

function Update-PendingPreview {
    if ($null -eq $script:pendingPreview) { return }
    $age = ((Get-Date) - $script:pendingPreview.started).TotalSeconds
    $p = Get-Project $script:pendingPreview.projectId
    if ($null -eq $p) { $script:pendingPreview = $null; return }

    $sameBuild = ((Get-BuildToken $p) -eq $script:pendingPreview.buildToken)
    if ($sameBuild -and $age -le 15 -and (Test-TcpPort $p.port)) {
        Set-PreviewState $p $script:pendingPreview.buildToken
        $script:pendingPreview = $null
    } elseif ($age -gt 15 -or -not $sameBuild) {
        $script:pendingPreview = $null
    }
}

function Get-UiState {
    Update-PendingPreview
    $projects = @(Get-Projects)
    $current = Get-CurrentId
    if (($projects | ForEach-Object {$_.id}) -notcontains $current) {
        if ($projects.Count -gt 0) {
            $current = $projects[0].id
            Set-CurrentId $current
        } else {
            $current = ''
        }
    }

    $selected = $null
    if ($current) { $selected = Get-Project $current }

    $detail = $null
    if ($null -ne $selected) {
        $bs = Get-BuildState $selected
        $ps = Get-PreviewState $selected

        $buildText = switch ($bs.status) {
            'success'  { 'Successful - ' + $bs.stamp.ToString('dd MMM HH:mm') }
            'building' { 'Build in progress...' }
            'failed'   { 'Failed - ' + $bs.stamp.ToString('dd MMM HH:mm') }
            'existing' { 'Existing build - ' + $bs.stamp.ToString('dd MMM HH:mm') }
            default    { 'No build yet' }
        }

        $detail = [pscustomobject]@{
            id = $selected.id
            name = $selected.name
            source = $selected.source
            theme = $selected.theme
            type = $selected.type
            port = $selected.port
            buildStatus = $bs.status
            buildText = $buildText
            previewCurrent = $ps.current
            previewText = if ($ps.current) { 'Current build has been previewed' } else { 'Current build has not been previewed yet' }
        }
    }

    return [pscustomobject]@{
        projects = $projects
        currentProjectId = $current
        selected = $detail
        pendingPreview = ($null -ne $script:pendingPreview)
    }
}

function Start-PreviewAction([string]$ProjectId) {
    $project = Get-Project $ProjectId
    if ($null -eq $project) { throw "Project not found: $ProjectId" }

    $bs = Get-BuildState $project
    if ($bs.status -eq 'building') { throw 'A build is still running.' }
    if ($bs.status -in @('failed','none')) { throw 'There is no confirmed successful build to preview. Run Build first.' }

    $scriptPath = Join-Path $EngineRoot 'bin\preview-project.ps1'
    if (-not (Test-Path -LiteralPath $scriptPath -PathType Leaf)) {
        throw "Preview helper is missing: $scriptPath"
    }
    if (Test-TcpPort $project.port) {
        throw "Preview port $($project.port) is already in use. Close the older preview window first."
    }

    $args = @(
        '-NoProfile','-ExecutionPolicy','Bypass',
        '-File',"`"$scriptPath`"",
        '-ProjectId',"`"$($project.id)`"",
        '-Port',"$($project.port)",
        '-EngineRoot',"`"$EngineRoot`""
    )
    Start-Process -FilePath 'powershell.exe' -ArgumentList $args | Out-Null
    $script:pendingPreview = [pscustomobject]@{
        projectId = $project.id
        buildToken = (Get-BuildToken $project)
        started = Get-Date
    }
}

function Send-Response($Stream,[int]$Status,[string]$ContentType,[byte[]]$Body) {
    $statusText = if ($Status -eq 200) { 'OK' } elseif ($Status -eq 404) { 'Not Found' } elseif ($Status -eq 400) { 'Bad Request' } else { 'Error' }
    $header = "HTTP/1.1 $Status $statusText`r`nContent-Type: $ContentType`r`nContent-Length: $($Body.Length)`r`nCache-Control: no-store`r`nConnection: close`r`n`r`n"
    $headerBytes = [Text.Encoding]::UTF8.GetBytes($header)
    $Stream.Write($headerBytes,0,$headerBytes.Length)
    if ($Body.Length -gt 0) { $Stream.Write($Body,0,$Body.Length) }
}

function Send-Json($Stream,$Object,[int]$Status=200) {
    $json = $Object | ConvertTo-Json -Depth 8 -Compress
    Send-Response $Stream $Status 'application/json; charset=utf-8' ([Text.Encoding]::UTF8.GetBytes($json))
}

function Get-StaticFile([string]$Path) {
    if ($Path -eq '/' -or [string]::IsNullOrWhiteSpace($Path)) { $Path = '/index.html' }
    $relative = $Path.TrimStart('/').Replace('/','\')
    if ($relative.Contains('..')) { return $null }
    $file = Join-Path $webRoot $relative
    if (-not (Test-Path -LiteralPath $file -PathType Leaf)) { return $null }
    return $file
}

function Get-ContentType([string]$File) {
    switch ([IO.Path]::GetExtension($File).ToLowerInvariant()) {
        '.html' { 'text/html; charset=utf-8' }
        '.css'  { 'text/css; charset=utf-8' }
        '.js'   { 'application/javascript; charset=utf-8' }
        '.svg'  { 'image/svg+xml' }
        default { 'application/octet-stream' }
    }
}

$listener = [System.Net.Sockets.TcpListener]::new([System.Net.IPAddress]::Loopback,$Port)
$listener.Start()

try {
    while ($true) {
        $client = $listener.AcceptTcpClient()
        try {
            $stream = $client.GetStream()
            $reader = New-Object System.IO.StreamReader($stream,[Text.Encoding]::UTF8,$false,4096,$true)
            $requestLine = $reader.ReadLine()
            if ([string]::IsNullOrWhiteSpace($requestLine)) { continue }

            $parts = $requestLine.Split(' ')
            $method = $parts[0].ToUpperInvariant()
            $path = $parts[1]
            $headers = @{}
            while ($true) {
                $line = $reader.ReadLine()
                if ([string]::IsNullOrEmpty($line)) { break }
                $idx = $line.IndexOf(':')
                if ($idx -gt 0) { $headers[$line.Substring(0,$idx).Trim().ToLowerInvariant()] = $line.Substring($idx+1).Trim() }
            }

            $bodyText = ''
            if ($headers.ContainsKey('content-length')) {
                $len = [int]$headers['content-length']
                if ($len -gt 0) {
                    $buf = New-Object char[] $len
                    [void]$reader.ReadBlock($buf,0,$len)
                    $bodyText = -join $buf
                }
            }

            if ($method -eq 'GET' -and $path -eq '/api/state') {
                Send-Json $stream (Get-UiState)
                continue
            }

            if ($method -eq 'POST' -and $path -eq '/api/select') {
                try {
                    $data = $bodyText | ConvertFrom-Json
                    $p = Get-Project ([string]$data.projectId)
                    if ($null -eq $p) { throw 'Unknown project.' }
                    Set-CurrentId $p.id
                    Send-Json $stream ([pscustomobject]@{ok=$true})
                } catch {
                    Send-Json $stream ([pscustomobject]@{ok=$false;error=$_.Exception.Message}) 400
                }
                continue
            }

            if ($method -eq 'POST' -and $path -eq '/api/preview') {
                try {
                    $data = $bodyText | ConvertFrom-Json
                    Start-PreviewAction ([string]$data.projectId)
                    Send-Json $stream ([pscustomobject]@{ok=$true;message='Preview is starting...'})
                } catch {
                    Send-Json $stream ([pscustomobject]@{ok=$false;error=$_.Exception.Message}) 400
                }
                continue
            }

            if ($method -eq 'POST' -and $path -eq '/api/open-project-folder') {
                try {
                    $data = $bodyText | ConvertFrom-Json
                    $p = Get-Project ([string]$data.projectId)
                    if ($null -eq $p) { throw 'Unknown project.' }
                    Start-Process explorer.exe -ArgumentList @($p.root) | Out-Null
                    Send-Json $stream ([pscustomobject]@{ok=$true})
                } catch {
                    Send-Json $stream ([pscustomobject]@{ok=$false;error=$_.Exception.Message}) 400
                }
                continue
            }

            $file = Get-StaticFile $path
            if ($null -eq $file) {
                Send-Response $stream 404 'text/plain; charset=utf-8' ([Text.Encoding]::UTF8.GetBytes('Not found'))
                continue
            }
            $bytes = [IO.File]::ReadAllBytes($file)
            Send-Response $stream 200 (Get-ContentType $file) $bytes
        } catch {
            try {
                Send-Json $stream ([pscustomobject]@{ok=$false;error=$_.Exception.Message}) 500
            } catch {}
        } finally {
            $client.Close()
        }
    }
}
finally {
    $listener.Stop()
}
