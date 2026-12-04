param(
    [Parameter(Mandatory=$true)][string]$EngineRoot,
    [Parameter(Mandatory=$true)][string]$ProjectId
)

$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Windows.Forms
Add-Type -AssemblyName System.Drawing

function Add-Issue {
    param([System.Collections.ArrayList]$List,[string]$Severity,[string]$Message)
    [void]$List.Add([pscustomobject]@{ Severity=$Severity; Message=$Message })
}

function Read-Ndjson {
    param([string]$Path)
    $items = New-Object System.Collections.ArrayList
    foreach ($line in Get-Content -LiteralPath $Path -ErrorAction Stop) {
        $t = $line.Trim()
        if ($t.Length -eq 0) { continue }
        try { [void]$items.Add(($t | ConvertFrom-Json)) }
        catch { throw "Invalid JSON line in $Path`n$($_.Exception.Message)" }
    }
    return @($items)
}

function Get-PropText {
    param($Object,[string]$Name)
    if ($null -eq $Object) { return '' }
    $p = $Object.PSObject.Properties[$Name]
    if ($null -eq $p -or $null -eq $p.Value) { return '' }
    return [string]$p.Value
}

function Get-MetaText {
    param($Node)
    $parts = New-Object System.Collections.ArrayList
    $metaProp = $Node.PSObject.Properties['meta']
    if ($null -ne $metaProp -and $null -ne $metaProp.Value) {
        foreach ($p in $metaProp.Value.PSObject.Properties) {
            if ($null -ne $p.Value -and ([string]$p.Value).Length -gt 0) {
                [void]$parts.Add("$($p.Name)=$($p.Value)")
            }
        }
    }
    return ($parts -join '; ')
}

function Get-PublishedText {
    param($Node)
    $direct = Get-PropText $Node 'published'
    if ($direct) { return $direct }
    $metaProp = $Node.PSObject.Properties['meta']
    if ($null -ne $metaProp -and $null -ne $metaProp.Value) {
        $p = $metaProp.Value.PSObject.Properties['published']
        if ($null -ne $p -and $null -ne $p.Value) { return [string]$p.Value }
    }
    return ''
}

function New-Grid {
    $g = New-Object System.Windows.Forms.DataGridView
    $g.Dock = 'Fill'
    $g.ReadOnly = $true
    $g.AllowUserToAddRows = $false
    $g.AllowUserToDeleteRows = $false
    $g.AllowUserToResizeRows = $false
    $g.RowHeadersVisible = $false
    $g.SelectionMode = 'FullRowSelect'
    $g.MultiSelect = $false
    $g.AutoSizeColumnsMode = 'Fill'
    $g.BackgroundColor = [System.Drawing.Color]::FromArgb(250,247,240)
    $g.BorderStyle = 'None'
    $g.GridColor = [System.Drawing.Color]::FromArgb(222,215,204)
    $g.DefaultCellStyle.Font = New-Object System.Drawing.Font('Segoe UI',9)
    $g.DefaultCellStyle.BackColor = [System.Drawing.Color]::FromArgb(250,247,240)
    $g.DefaultCellStyle.ForeColor = [System.Drawing.Color]::FromArgb(32,35,45)
    $g.DefaultCellStyle.SelectionBackColor = [System.Drawing.Color]::FromArgb(232,232,247)
    $g.DefaultCellStyle.SelectionForeColor = [System.Drawing.Color]::FromArgb(16,16,154)
    $g.ColumnHeadersDefaultCellStyle.Font = New-Object System.Drawing.Font('Segoe UI Semibold',9)
    $g.ColumnHeadersDefaultCellStyle.BackColor = [System.Drawing.Color]::FromArgb(241,236,226)
    $g.EnableHeadersVisualStyles = $false
    return $g
}

$projectRoot = Join-Path $EngineRoot ("projects\" + $ProjectId)
if (-not (Test-Path -LiteralPath $projectRoot -PathType Container)) {
    throw "Project not found: $ProjectId"
}

$projectConfig = $null
$configPath = Join-Path $projectRoot 'project.json'
if (Test-Path -LiteralPath $configPath -PathType Leaf) {
    try { $projectConfig = Get-Content -Raw -LiteralPath $configPath | ConvertFrom-Json } catch {}
}
$contentSource = if ($null -ne $projectConfig) { Get-PropText $projectConfig 'content_source' } else { '' }

$issues = New-Object System.Collections.ArrayList
$nodes = New-Object System.Collections.ArrayList
$relations = New-Object System.Collections.ArrayList
$sourceLabel = ''
$schemaVersion = ''
$graphPath = Join-Path $projectRoot 'graph.json'
$rootThoughtId = ''

if (Test-Path -LiteralPath $graphPath -PathType Leaf) {
    # Canonical native/spreadsheet graph.
    try {
        $graph = Get-Content -Raw -LiteralPath $graphPath | ConvertFrom-Json
    } catch {
        throw "graph.json is not valid JSON.`n$($_.Exception.Message)"
    }
    $sourceLabel = 'Canonical graph.json'
    $schemaVersion = Get-PropText $graph 'schemaVersion'

    $np = $graph.PSObject.Properties['nodes']
    if ($null -ne $np -and $null -ne $np.Value) {
        foreach ($n in @($np.Value)) { if ($null -ne $n) { [void]$nodes.Add($n) } }
    }
    $rp = $graph.PSObject.Properties['relations']
    if ($null -ne $rp -and $null -ne $rp.Value) {
        foreach ($r in @($rp.Value)) { if ($null -ne $r) { [void]$relations.Add($r) } }
    }
} else {
    # TheBrain projects currently keep the approved node snapshot and graph cache
    # separately. Combine those read-only for inspection without materializing or
    # changing the project.
    $thoughtsPath = Join-Path $projectRoot 'brain\raw\thoughts.json'
    $cachePath = Join-Path $projectRoot 'brain\graph\graph.json'
    if ((Test-Path -LiteralPath $thoughtsPath -PathType Leaf) -and
        (Test-Path -LiteralPath $cachePath -PathType Leaf)) {

        $sourceLabel = 'TheBrain approved graph snapshot'
        foreach ($n in @(Read-Ndjson $thoughtsPath)) { [void]$nodes.Add($n) }

        try { $cache = Get-Content -Raw -LiteralPath $cachePath | ConvertFrom-Json }
        catch { throw "TheBrain graph cache is not valid JSON.`n$($_.Exception.Message)" }

        $schemaVersion = Get-PropText $cache 'schemaVersion'
        $rootThoughtId = Get-PropText $cache 'rootThoughtId'

        $relsProp = $cache.PSObject.Properties['relations']
        if ($null -ne $relsProp -and $null -ne $relsProp.Value) {
            $relObj = $relsProp.Value

            $childrenProp = $relObj.PSObject.Properties['children']
            if ($null -ne $childrenProp -and $null -ne $childrenProp.Value) {
                foreach ($parentProp in $childrenProp.Value.PSObject.Properties) {
                    foreach ($child in @($parentProp.Value)) {
                        [void]$relations.Add([pscustomobject]@{
                            from = [string]$parentProp.Name
                            to   = [string]$child
                            type = 'child'
                        })
                    }
                }
            }

            $seenJumps = @{}
            $jumpsProp = $relObj.PSObject.Properties['jumps']
            if ($null -ne $jumpsProp -and $null -ne $jumpsProp.Value) {
                foreach ($fromProp in $jumpsProp.Value.PSObject.Properties) {
                    foreach ($to in @($fromProp.Value)) {
                        $a = [string]$fromProp.Name
                        $b = [string]$to
                        $pair = @($a,$b) | Sort-Object
                        $key = $pair -join '|'
                        if (-not $seenJumps.ContainsKey($key)) {
                            $seenJumps[$key] = $true
                            [void]$relations.Add([pscustomobject]@{
                                from = $a
                                to   = $b
                                type = 'jump'
                            })
                        }
                    }
                }
            }
        }
    } else {
        throw "No inspectable graph is available for project '$ProjectId'.`n`nExpected either:`n- projects\$ProjectId\graph.json`n- or an approved TheBrain snapshot under brain\raw and brain\graph."
    }
}

# Normalize node rows and build title lookup.
$titleById = @{}
$nodeRows = New-Object System.Collections.ArrayList
foreach ($n in @($nodes)) {
    $id = Get-PropText $n 'id'
    if (-not $id) { $id = Get-PropText $n 'Id' }
    $title = Get-PropText $n 'title'
    if (-not $title) { $title = Get-PropText $n 'Name' }
    $url = Get-PropText $n 'url'
    $homeValue = Get-PropText $n 'home'
    if (-not $homeValue -and $rootThoughtId -and $id -eq $rootThoughtId) { $homeValue = 'True' }
    $pageDefined = Get-PropText $n 'pageDefined'
    $published = Get-PublishedText $n
    $meta = Get-MetaText $n

    if ($id) {
        if ($titleById.ContainsKey($id)) {
            Add-Issue $issues 'ERROR' "Duplicate node id: $id"
        } else {
            $titleById[$id] = if ($title) { $title } else { $id }
        }
    } else {
        Add-Issue $issues 'ERROR' 'A node has no id.'
    }
    if (-not $title) {
        Add-Issue $issues 'WARNING' "Node '$id' has no title."
    }

    [void]$nodeRows.Add([pscustomobject]@{
        Title=$title; Id=$id; Url=$url; Home=$homeValue; Page=$pageDefined
        Published=$published; Meta=$meta; Raw=$n
    })
}

if ($nodeRows.Count -eq 0) { Add-Issue $issues 'ERROR' 'Graph contains no nodes.' }

# Schema is intentionally tolerant of the two 1.0 spellings already used in RP.
if (-not $schemaVersion) {
    Add-Issue $issues 'WARNING' 'schemaVersion is missing.'
} elseif ($schemaVersion -notin @('1.0','1.0.0')) {
    Add-Issue $issues 'WARNING' "Unexpected schemaVersion: $schemaVersion"
}

# Canonical home validation.
$homeCount = 0
foreach ($n in @($nodeRows)) {
    if ([string]$n.Home -match '^(?i:true|yes|1)$') { $homeCount++ }
}
if ($homeCount -eq 0) { Add-Issue $issues 'WARNING' 'No home/root node is identified.' }
elseif ($homeCount -gt 1) { Add-Issue $issues 'WARNING' "Multiple home nodes are identified ($homeCount)." }

$relationRows = New-Object System.Collections.ArrayList
$allowedTypes = @('child','jump')
foreach ($r in @($relations)) {
    $from = Get-PropText $r 'from'
    $to = Get-PropText $r 'to'
    $type = (Get-PropText $r 'type').ToLowerInvariant()

    if (-not $from -or -not $to -or -not $type) {
        Add-Issue $issues 'ERROR' 'A relation is missing from, to or type.'
    }
    if ($from -and -not $titleById.ContainsKey($from)) {
        Add-Issue $issues 'ERROR' "Relation endpoint does not exist: $from"
    }
    if ($to -and -not $titleById.ContainsKey($to)) {
        Add-Issue $issues 'ERROR' "Relation endpoint does not exist: $to"
    }
    if ($type -and $type -notin $allowedTypes) {
        Add-Issue $issues 'WARNING' "Unknown relation type '$type'."
    }

    [void]$relationRows.Add([pscustomobject]@{
        Type=$type
        FromTitle=if ($titleById.ContainsKey($from)) { $titleById[$from] } else { '' }
        ToTitle=if ($titleById.ContainsKey($to)) { $titleById[$to] } else { '' }
        From=$from; To=$to; Raw=$r
    })
}

# Duplicate URL warning for canonical page graphs.
$urlSeen = @{}
foreach ($n in @($nodeRows)) {
    if ($n.Url) {
        if ($urlSeen.ContainsKey($n.Url)) {
            Add-Issue $issues 'WARNING' "Duplicate URL: $($n.Url)"
        } else { $urlSeen[$n.Url] = $true }
    }
}

# Read-only graph overview metrics.
$childRelationCount = @($relationRows | Where-Object { $_.Type -eq 'child' }).Count
$jumpRelationCount = @($relationRows | Where-Object { $_.Type -eq 'jump' }).Count
$incomingChild = @{}
$connectedIds = @{}
foreach ($r in @($relationRows)) {
    if ($r.From) { $connectedIds[[string]$r.From] = $true }
    if ($r.To) { $connectedIds[[string]$r.To] = $true }
    if ($r.Type -eq 'child' -and $r.To) { $incomingChild[[string]$r.To] = $true }
}
$rootRows = New-Object System.Collections.ArrayList
$isolatedRows = New-Object System.Collections.ArrayList
$pageDefinedCount = 0
$publishedCount = 0
foreach ($n in @($nodeRows)) {
    if ($n.Id -and -not $incomingChild.ContainsKey([string]$n.Id)) { [void]$rootRows.Add($n) }
    if ($n.Id -and -not $connectedIds.ContainsKey([string]$n.Id)) { [void]$isolatedRows.Add($n) }
    if ([string]$n.Page -match '^(?i:true|yes|1)$') { $pageDefinedCount++ }
    if ([string]$n.Published -match '^(?i:true|yes|1)$') { $publishedCount++ }
}

# ---------------- UI ----------------
$uiInk = [System.Drawing.Color]::FromArgb(18,20,27)
$uiPaper = [System.Drawing.Color]::FromArgb(247,243,234)
$uiPaper2 = [System.Drawing.Color]::FromArgb(241,236,226)
$uiPurple = [System.Drawing.Color]::FromArgb(16,16,154)
$uiOrange = [System.Drawing.Color]::FromArgb(233,120,36)
$uiMuted = [System.Drawing.Color]::FromArgb(98,96,101)
$uiLine = [System.Drawing.Color]::FromArgb(211,204,193)
$uiGreen = [System.Drawing.Color]::FromArgb(66,171,89)

$form = New-Object System.Windows.Forms.Form
$form.Text = "TransLucid Web Factory - Graph Inspector - $ProjectId"
$form.StartPosition = 'CenterParent'
$form.Size = New-Object System.Drawing.Size(1180,760)
$form.MinimumSize = New-Object System.Drawing.Size(900,620)
$form.BackColor = $uiPaper
$form.Font = New-Object System.Drawing.Font('Segoe UI',9)
$form.KeyPreview = $true
$form.Add_KeyDown({ if ($_.KeyCode -eq 'Escape') { $form.Close() } })

$header = New-Object System.Windows.Forms.Panel
$header.Dock = 'Top'
$header.Height = 104
$header.BackColor = $uiInk
$form.Controls.Add($header)

$title = New-Object System.Windows.Forms.Label
$title.Text = 'Graph Inspector'
$title.Font = New-Object System.Drawing.Font('Georgia',22,[System.Drawing.FontStyle]::Bold)
$title.ForeColor = [System.Drawing.Color]::White
$title.Location = New-Object System.Drawing.Point(22,16)
$title.Size = New-Object System.Drawing.Size(330,38)
$header.Controls.Add($title)

$sub = New-Object System.Windows.Forms.Label
$sub.Text = "Read-only  •  Project $ProjectId  •  $sourceLabel"
$sub.Font = New-Object System.Drawing.Font('Segoe UI',9.5)
$sub.ForeColor = [System.Drawing.Color]::Gainsboro
$sub.Location = New-Object System.Drawing.Point(24,57)
$sub.Size = New-Object System.Drawing.Size(700,24)
$header.Controls.Add($sub)

$stats = New-Object System.Windows.Forms.Label
$stats.TextAlign = 'MiddleRight'
$stats.Font = New-Object System.Drawing.Font('Segoe UI Semibold',9.5)
$stats.ForeColor = [System.Drawing.Color]::White
$stats.Location = New-Object System.Drawing.Point(715,23)
$stats.Size = New-Object System.Drawing.Size(420,54)
$stats.Anchor = 'Top,Right'
$issueCount = $issues.Count
$stats.Text = "Schema $schemaVersion     Nodes $($nodeRows.Count)     Relations $($relationRows.Count)`r`nIssues $issueCount"
$header.Controls.Add($stats)

$toolbar = New-Object System.Windows.Forms.Panel
$toolbar.Dock = 'Top'
$toolbar.Height = 52
$toolbar.BackColor = $uiPaper2
$form.Controls.Add($toolbar)
$toolbar.BringToFront()

$searchLabel = New-Object System.Windows.Forms.Label
$searchLabel.Text = 'Search'
$searchLabel.Location = New-Object System.Drawing.Point(22,16)
$searchLabel.Size = New-Object System.Drawing.Size(52,22)
$toolbar.Controls.Add($searchLabel)

$search = New-Object System.Windows.Forms.TextBox
$search.Location = New-Object System.Drawing.Point(78,12)
$search.Size = New-Object System.Drawing.Size(300,26)
$search.Anchor = 'Top,Left'
$toolbar.Controls.Add($search)

$clearSearchBtn = New-Object System.Windows.Forms.Button
$clearSearchBtn.Text = 'Clear'
$clearSearchBtn.Location = New-Object System.Drawing.Point(386,10)
$clearSearchBtn.Size = New-Object System.Drawing.Size(62,28)
$clearSearchBtn.FlatStyle = 'Flat'
$clearSearchBtn.FlatAppearance.BorderSize = 1
$clearSearchBtn.FlatAppearance.BorderColor = $uiLine
$clearSearchBtn.BackColor = $uiPaper
$clearSearchBtn.ForeColor = $uiInk
$clearSearchBtn.Cursor = [System.Windows.Forms.Cursors]::Hand
$toolbar.Controls.Add($clearSearchBtn)

$backBtn = New-Object System.Windows.Forms.Button
$backBtn.Text = 'Back'
$backBtn.Location = New-Object System.Drawing.Point(456,10)
$backBtn.Size = New-Object System.Drawing.Size(70,28)
$backBtn.FlatStyle = 'Flat'
$backBtn.FlatAppearance.BorderSize = 1
$backBtn.FlatAppearance.BorderColor = $uiPurple
$backBtn.BackColor = $uiPaper
$backBtn.ForeColor = $uiPurple
$backBtn.Enabled = $false
$backBtn.Cursor = [System.Windows.Forms.Cursors]::Hand
$toolbar.Controls.Add($backBtn)

$pathLabel = New-Object System.Windows.Forms.Label
$pathLabel.TextAlign = 'MiddleRight'
$pathLabel.ForeColor = $uiMuted
$pathLabel.Location = New-Object System.Drawing.Point(540,10)
$pathLabel.Size = New-Object System.Drawing.Size(595,30)
$pathLabel.Anchor = 'Top,Left,Right'
$pathLabel.Text = if (Test-Path -LiteralPath $graphPath) { $graphPath } else { 'TheBrain graph snapshot (read-only composite view)' }
$toolbar.Controls.Add($pathLabel)

$tabs = New-Object System.Windows.Forms.TabControl
$tabs.Dock = 'Fill'
$tabs.Padding = New-Object System.Drawing.Point(18,6)
$form.Controls.Add($tabs)
$tabs.BringToFront()

$overviewTab = New-Object System.Windows.Forms.TabPage
$overviewTab.Text = 'Overview'
$overviewTab.BackColor = $uiPaper
$tabs.TabPages.Add($overviewTab)

$nodesTab = New-Object System.Windows.Forms.TabPage
$nodesTab.Text = "Nodes ($($nodeRows.Count))"
$nodesTab.BackColor = $uiPaper
$tabs.TabPages.Add($nodesTab)

$relationsTab = New-Object System.Windows.Forms.TabPage
$relationsTab.Text = "Relations ($($relationRows.Count))"
$relationsTab.BackColor = $uiPaper
$tabs.TabPages.Add($relationsTab)

$validationTab = New-Object System.Windows.Forms.TabPage
$validationTab.Text = "Validation ($issueCount)"
$validationTab.BackColor = $uiPaper
$tabs.TabPages.Add($validationTab)

$overviewSplit = New-Object System.Windows.Forms.SplitContainer
$overviewSplit.Dock = 'Fill'
$overviewSplit.Orientation = 'Horizontal'
$overviewSplit.SplitterDistance = 190
$overviewSplit.Panel1MinSize = 120
$overviewSplit.Panel2MinSize = 100
$overviewTab.Controls.Add($overviewSplit)

$summaryGrid = New-Grid
[void]$summaryGrid.Columns.Add('Metric','Metric')
[void]$summaryGrid.Columns.Add('Value','Value')
$summaryGrid.Columns['Metric'].FillWeight = 180
$summaryGrid.Columns['Value'].FillWeight = 80
$overviewSplit.Panel1.Controls.Add($summaryGrid)

$overviewDetailTabs = New-Object System.Windows.Forms.TabControl
$overviewDetailTabs.Dock = 'Fill'
$overviewSplit.Panel2.Controls.Add($overviewDetailTabs)

$rootsTab = New-Object System.Windows.Forms.TabPage
$rootsTab.Text = "Roots ($($rootRows.Count))"
$rootsTab.BackColor = $uiPaper
$overviewDetailTabs.TabPages.Add($rootsTab)

$isolatedTab = New-Object System.Windows.Forms.TabPage
$isolatedTab.Text = "Isolated ($($isolatedRows.Count))"
$isolatedTab.BackColor = $uiPaper
$overviewDetailTabs.TabPages.Add($isolatedTab)

$rootsGrid = New-Grid
[void]$rootsGrid.Columns.Add('Title','Title')
[void]$rootsGrid.Columns.Add('Id','ID')
$rootsGrid.Columns['Title'].FillWeight = 190
$rootsGrid.Columns['Id'].FillWeight = 150
$rootsTab.Controls.Add($rootsGrid)

$isolatedGrid = New-Grid
[void]$isolatedGrid.Columns.Add('Title','Title')
[void]$isolatedGrid.Columns.Add('Id','ID')
$isolatedGrid.Columns['Title'].FillWeight = 190
$isolatedGrid.Columns['Id'].FillWeight = 150
$isolatedTab.Controls.Add($isolatedGrid)

foreach ($pair in @(
    @('Nodes', $nodeRows.Count),
    @('Relations', $relationRows.Count),
    @('Child relations', $childRelationCount),
    @('Jump relations', $jumpRelationCount),
    @('Roots (no parent)', $rootRows.Count),
    @('Isolated nodes (no relations)', $isolatedRows.Count),
    @('Explicit pages', $pageDefinedCount),
    @('Published', $publishedCount),
    @('Validation issues', $issues.Count)
)) { [void]$summaryGrid.Rows.Add([string]$pair[0],[string]$pair[1]) }

foreach ($n in @($rootRows | Sort-Object Title)) {
    $idx = $rootsGrid.Rows.Add($n.Title,$n.Id)
    $rootsGrid.Rows[$idx].Tag = [string]$n.Id
}
foreach ($n in @($isolatedRows | Sort-Object Title)) {
    $idx = $isolatedGrid.Rows.Add($n.Title,$n.Id)
    $isolatedGrid.Rows[$idx].Tag = [string]$n.Id
}

$nodeSplit = New-Object System.Windows.Forms.SplitContainer
$nodeSplit.Dock = 'Fill'
$nodeSplit.Orientation = 'Horizontal'
$nodeSplit.SplitterDistance = 365
$nodeSplit.Panel1MinSize = 220
$nodeSplit.Panel2MinSize = 110
$nodesTab.Controls.Add($nodeSplit)

$nodeGrid = New-Grid
[void]$nodeGrid.Columns.Add('Title','Title')
[void]$nodeGrid.Columns.Add('Id','ID')
[void]$nodeGrid.Columns.Add('Url','URL')
[void]$nodeGrid.Columns.Add('Home','Home')
[void]$nodeGrid.Columns.Add('Page','Page')
[void]$nodeGrid.Columns.Add('Published','Published')
[void]$nodeGrid.Columns.Add('Meta','Metadata')
$nodeGrid.Columns['Title'].FillWeight = 150
$nodeGrid.Columns['Id'].FillWeight = 165
$nodeGrid.Columns['Url'].FillWeight = 95
$nodeGrid.Columns['Home'].FillWeight = 45
$nodeGrid.Columns['Page'].FillWeight = 45
$nodeGrid.Columns['Published'].FillWeight = 60
$nodeGrid.Columns['Meta'].FillWeight = 170
$nodeSplit.Panel1.Controls.Add($nodeGrid)

$detailTabs = New-Object System.Windows.Forms.TabControl
$detailTabs.Dock = 'Fill'
$nodeSplit.Panel2.Controls.Add($detailTabs)

$linksTab = New-Object System.Windows.Forms.TabPage
$linksTab.Text = 'Connections'
$linksTab.BackColor = $uiPaper
$detailTabs.TabPages.Add($linksTab)

$rawTab = New-Object System.Windows.Forms.TabPage
$rawTab.Text = 'Raw metadata'
$rawTab.BackColor = $uiPaper
$detailTabs.TabPages.Add($rawTab)

$connections = New-Object System.Windows.Forms.ListView
$connections.Dock = 'Fill'
$connections.View = 'Details'
$connections.FullRowSelect = $true
$connections.GridLines = $false
$connections.HideSelection = $false
$connections.MultiSelect = $false
$connections.Font = New-Object System.Drawing.Font('Segoe UI',9.5)
$connections.BackColor = [System.Drawing.Color]::FromArgb(250,247,240)
$connections.BorderStyle = 'None'
[void]$connections.Columns.Add('Relation',110)
[void]$connections.Columns.Add('Thought',520)
$linksTab.Controls.Add($connections)

$connectionHint = New-Object System.Windows.Forms.Label
$connectionHint.Text = 'Double-click a connection to jump to that Thought.'
$connectionHint.Dock = 'Bottom'
$connectionHint.Height = 24
$connectionHint.Padding = New-Object System.Windows.Forms.Padding(8,3,0,0)
$connectionHint.ForeColor = $uiMuted
$connectionHint.BackColor = $uiPaper
$linksTab.Controls.Add($connectionHint)
$connectionHint.BringToFront()

$details = New-Object System.Windows.Forms.TextBox
$details.Dock = 'Fill'
$details.Multiline = $true
$details.ReadOnly = $true
$details.ScrollBars = 'Both'
$details.WordWrap = $false
$details.Font = New-Object System.Drawing.Font('Consolas',9)
$details.BackColor = [System.Drawing.Color]::FromArgb(250,247,240)
$details.BorderStyle = 'None'
$rawTab.Controls.Add($details)

function Set-NodeConnections {
    param([string]$NodeId)

    $connections.BeginUpdate()
    try {
        $connections.Items.Clear()
        if (-not $NodeId) { return }

        foreach ($r in @($relationRows)) {
            $relation = $null
            $otherId = $null
            $otherTitle = $null

            if ($r.Type -eq 'child') {
                if ($r.To -eq $NodeId) {
                    $relation = 'Parent'
                    $otherId = $r.From
                    $otherTitle = $(if ($r.FromTitle) { $r.FromTitle } else { $r.From })
                } elseif ($r.From -eq $NodeId) {
                    $relation = 'Child'
                    $otherId = $r.To
                    $otherTitle = $(if ($r.ToTitle) { $r.ToTitle } else { $r.To })
                }
            } elseif ($r.Type -eq 'jump') {
                if ($r.From -eq $NodeId) {
                    $relation = 'Jump'
                    $otherId = $r.To
                    $otherTitle = $(if ($r.ToTitle) { $r.ToTitle } else { $r.To })
                } elseif ($r.To -eq $NodeId) {
                    $relation = 'Jump'
                    $otherId = $r.From
                    $otherTitle = $(if ($r.FromTitle) { $r.FromTitle } else { $r.From })
                }
            }

            if ($relation -and $otherId) {
                $item = New-Object System.Windows.Forms.ListViewItem($relation)
                [void]$item.SubItems.Add([string]$otherTitle)
                $item.Tag = [string]$otherId
                [void]$connections.Items.Add($item)
            }
        }

        $sorted = @($connections.Items | Sort-Object @{Expression={
            switch ($_.Text) { 'Parent' {0}; 'Child' {1}; default {2} }
        }}, @{Expression={$_.SubItems[1].Text}})
        if ($sorted.Count -gt 0) {
            $connections.Items.Clear()
            foreach ($item in $sorted) { [void]$connections.Items.Add($item) }
        }
    }
    finally {
        $connections.EndUpdate()
    }
}

$script:nodeHistory = New-Object System.Collections.Generic.Stack[string]
$script:currentNodeId = $null
$script:suppressHistory = $false
$script:suppressSearchHistoryReset = $false

function Update-BackButton {
    if ($null -ne $backBtn) {
        $backBtn.Enabled = ($script:nodeHistory.Count -gt 0)
    }
}

function Select-NodeById {
    param(
        [string]$NodeId,
        [switch]$NoHistory
    )
    if (-not $NodeId) { return }

    $previousId = [string]$script:currentNodeId

    # A connection can point to a Thought hidden by the active Search filter.
    # Clear the filter programmatically, but do not clear graph navigation history.
    $targetVisible = $false
    foreach ($row in $nodeGrid.Rows) {
        if ($null -ne $row.Tag -and [string]$row.Tag.Id -eq $NodeId) {
            $targetVisible = $true
            break
        }
    }

    if (-not $targetVisible -and $search.Text.Length -gt 0) {
        $script:suppressSearchHistoryReset = $true
        try {
            $search.Clear()
        }
        finally {
            $script:suppressSearchHistoryReset = $false
        }
    }

    foreach ($row in $nodeGrid.Rows) {
        if ($null -eq $row.Tag) { continue }
        if ([string]$row.Tag.Id -eq $NodeId) {
            if (-not $NoHistory -and $previousId -and $previousId -ne $NodeId) {
                $script:nodeHistory.Push($previousId)
            }

            $script:suppressHistory = $true
            try {
                $nodeGrid.ClearSelection()
                $row.Selected = $true
                $nodeGrid.CurrentCell = $row.Cells[0]
                try { $nodeGrid.FirstDisplayedScrollingRowIndex = [Math]::Max(0,$row.Index-2) } catch {}
                $script:currentNodeId = [string]$NodeId
                $nodeGrid.Focus()
            }
            finally {
                $script:suppressHistory = $false
            }

            Update-BackButton
            return
        }
    }
}

$rootsGrid.Add_DoubleClick({
    if ($rootsGrid.SelectedRows.Count -gt 0 -and $rootsGrid.SelectedRows[0].Tag) {
        $tabs.SelectedTab = $nodesTab
        Select-NodeById ([string]$rootsGrid.SelectedRows[0].Tag)
    }
})
$isolatedGrid.Add_DoubleClick({
    if ($isolatedGrid.SelectedRows.Count -gt 0 -and $isolatedGrid.SelectedRows[0].Tag) {
        $tabs.SelectedTab = $nodesTab
        Select-NodeById ([string]$isolatedGrid.SelectedRows[0].Tag)
    }
})

$connections.Add_DoubleClick({
    if ($connections.SelectedItems.Count -gt 0) {
        Select-NodeById ([string]$connections.SelectedItems[0].Tag)
    }
})

$clearSearchBtn.Add_Click({
    if ($search.Text.Length -gt 0) {
        $search.Clear()
        $search.Focus()
    }
})

$backBtn.Add_Click({
    if ($script:nodeHistory.Count -gt 0) {
        $previous = $script:nodeHistory.Pop()
        Select-NodeById -NodeId $previous -NoHistory
        Update-BackButton
    }
})


$relGrid = New-Grid
[void]$relGrid.Columns.Add('Type','Type')
[void]$relGrid.Columns.Add('FromTitle','From')
[void]$relGrid.Columns.Add('ToTitle','To')
[void]$relGrid.Columns.Add('From','From ID')
[void]$relGrid.Columns.Add('To','To ID')
$relGrid.Columns['Type'].FillWeight = 50
$relGrid.Columns['FromTitle'].FillWeight = 130
$relGrid.Columns['ToTitle'].FillWeight = 130
$relGrid.Columns['From'].FillWeight = 150
$relGrid.Columns['To'].FillWeight = 150
$relationsTab.Controls.Add($relGrid)

$issueGrid = New-Grid
[void]$issueGrid.Columns.Add('Severity','Severity')
[void]$issueGrid.Columns.Add('Message','Message')
$issueGrid.Columns['Severity'].FillWeight = 45
$issueGrid.Columns['Message'].FillWeight = 355
$validationTab.Controls.Add($issueGrid)

function Refresh-InspectorGrids {
    $q = $search.Text.Trim().ToLowerInvariant()

    $nodeGrid.Rows.Clear()
    foreach ($n in @($nodeRows)) {
        $hay = "$($n.Title) $($n.Id) $($n.Url) $($n.Meta) $($n.Published)".ToLowerInvariant()
        if ($q -and -not $hay.Contains($q)) { continue }
        $idx = $nodeGrid.Rows.Add($n.Title,$n.Id,$n.Url,$n.Home,$n.Page,$n.Published,$n.Meta)
        $nodeGrid.Rows[$idx].Tag = [pscustomobject]@{ Raw=$n.Raw; Id=$n.Id }
    }

    $relGrid.Rows.Clear()
    foreach ($r in @($relationRows)) {
        $hay = "$($r.Type) $($r.FromTitle) $($r.ToTitle) $($r.From) $($r.To)".ToLowerInvariant()
        if ($q -and -not $hay.Contains($q)) { continue }
        [void]$relGrid.Rows.Add($r.Type,$r.FromTitle,$r.ToTitle,$r.From,$r.To)
    }

    $issueGrid.Rows.Clear()
    foreach ($i in @($issues)) {
        $hay = "$($i.Severity) $($i.Message)".ToLowerInvariant()
        if ($q -and -not $hay.Contains($q)) { continue }
        $idx = $issueGrid.Rows.Add($i.Severity,$i.Message)
        if ($i.Severity -eq 'ERROR') {
            $issueGrid.Rows[$idx].DefaultCellStyle.ForeColor = [System.Drawing.Color]::FromArgb(190,55,45)
        } elseif ($i.Severity -eq 'WARNING') {
            $issueGrid.Rows[$idx].DefaultCellStyle.ForeColor = $uiOrange
        }
    }

    if ($nodeGrid.Rows.Count -gt 0) {
        $nodeGrid.Rows[0].Selected = $true
        $tag = $nodeGrid.Rows[0].Tag
        if ($null -ne $tag) {
            $details.Text = ($tag.Raw | ConvertTo-Json -Depth 10)
            Set-NodeConnections $tag.Id
        }
    } else {
        $details.Text = ''
        $connections.Items.Clear()
    }
}

$nodeGrid.Add_SelectionChanged({
    if ($nodeGrid.SelectedRows.Count -gt 0) {
        $tag = $nodeGrid.SelectedRows[0].Tag
        if ($null -ne $tag) {
            $script:currentNodeId = [string]$tag.Id
            $details.Text = ($tag.Raw | ConvertTo-Json -Depth 10)
            Set-NodeConnections $tag.Id
        }
    }
})
$search.Add_TextChanged({
    Refresh-InspectorGrids
    if (-not $script:suppressSearchHistoryReset) {
        $script:nodeHistory.Clear()
    }
    Update-BackButton
})

Refresh-InspectorGrids
if ($nodeGrid.SelectedRows.Count -gt 0 -and $null -ne $nodeGrid.SelectedRows[0].Tag) {
    $script:currentNodeId = [string]$nodeGrid.SelectedRows[0].Tag.Id
}
Update-BackButton
[void]$form.ShowDialog()
