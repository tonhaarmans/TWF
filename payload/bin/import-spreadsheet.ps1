param(
    [Parameter(Mandatory=$true)][string]$ProjectId,
    [string]$SourceFile = ''
)

$ErrorActionPreference = 'Stop'
$root = 'C:\RP'
$project = Join-Path $root ('projects\' + $ProjectId)
$sourceDir = Join-Path $project 'source'
$graphFile = Join-Path $project 'graph.json'

if(-not(Test-Path $project)){ throw "Project not found: $ProjectId" }
if(-not(Test-Path $sourceDir)){ throw "Source folder not found: $sourceDir" }

$supportedExtensions = @('.xlsx','.csv','.ods')
if(-not [string]::IsNullOrWhiteSpace($SourceFile)){
    $candidate = Get-Item -LiteralPath $SourceFile -ErrorAction Stop
    $sourceRoot = [System.IO.Path]::GetFullPath($sourceDir).TrimEnd('\') + '\'
    $candidateFull = [System.IO.Path]::GetFullPath($candidate.FullName)
    if(-not $candidateFull.StartsWith($sourceRoot,[System.StringComparison]::OrdinalIgnoreCase)){
        throw 'Selected spreadsheet must be inside the project source folder.'
    }
    if($candidate.Extension.ToLowerInvariant() -notin $supportedExtensions){
        throw "Unsupported spreadsheet source: $($candidate.Extension)"
    }
    $file = $candidate
} else {
    $candidates = @(Get-ChildItem $sourceDir -File |
        Where-Object { $_.Extension.ToLowerInvariant() -in $supportedExtensions } |
        Sort-Object Name)
    if($candidates.Count -eq 0){ throw 'No .xlsx, .csv or .ods source file found.' }
    if($candidates.Count -gt 1){ throw 'Multiple spreadsheet sources found. Choose one in TransLucid Web Factory.' }
    $file = $candidates[0]
}

function Normalize-Id([string]$s) {
    if ($null -eq $s) { $s = '' }
    $v = $s.Trim().ToLowerInvariant()
    $v = $v -replace '[^a-z0-9]+','-'
    return $v.Trim('-')
}
function To-Bool($v) {
    if($null -eq $v){ return $false }
    return @('1','true','yes','y','ja','published') -contains $v.ToString().Trim().ToLowerInvariant()
}

function Decode-SourceText([string]$s) {
    if ($null -eq $s) { return '' }
    # Spreadsheet cells often contain literal \n sequences because CSV has no
    # native multi-line editing convention. Convert the common escaped forms
    # into real text before graph.json is written.
    $s = $s.Replace('\r\n', "`r`n")
    $s = $s.Replace('\n', "`n")
    $s = $s.Replace('\t', "`t")
    return $s
}

function Get-CellValue($row, [string]$name) {
    if ($null -eq $row) { return '' }
    $p = $row.PSObject.Properties[$name]
    if ($null -eq $p) { return '' }
    return [string]$p.Value
}

function Column-IndexFromRef([string]$cellRef) {
    $letters = ([regex]::Match($cellRef, '^[A-Za-z]+')).Value.ToUpperInvariant()
    $n = 0
    foreach($ch in $letters.ToCharArray()) {
        $n = ($n * 26) + ([int][char]$ch - [int][char]'A' + 1)
    }
    return $n
}

function Read-ZipEntryText($zip, [string]$name) {
    $entry = $zip.GetEntry($name)
    if ($null -eq $entry) { return $null }
    $stream = $entry.Open()
    try {
        $reader = New-Object System.IO.StreamReader($stream, [System.Text.Encoding]::UTF8, $true)
        try { return $reader.ReadToEnd() } finally { $reader.Dispose() }
    } finally {
        $stream.Dispose()
    }
}

function Read-XlsxPortable([string]$path) {
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    $zip = [System.IO.Compression.ZipFile]::OpenRead($path)
    try {
        $shared = @()
        $sharedXmlText = Read-ZipEntryText $zip 'xl/sharedStrings.xml'
        if ($sharedXmlText) {
            [xml]$sharedXml = $sharedXmlText
            $ns = New-Object System.Xml.XmlNamespaceManager($sharedXml.NameTable)
            $ns.AddNamespace('x','http://schemas.openxmlformats.org/spreadsheetml/2006/main')
            foreach($si in $sharedXml.SelectNodes('//x:si',$ns)) {
                $parts = @()
                foreach($t in $si.SelectNodes('.//x:t',$ns)) { $parts += $t.InnerText }
                $shared += ($parts -join '')
            }
        }

        [xml]$wb = Read-ZipEntryText $zip 'xl/workbook.xml'
        [xml]$rels = Read-ZipEntryText $zip 'xl/_rels/workbook.xml.rels'
        $wbNs = New-Object System.Xml.XmlNamespaceManager($wb.NameTable)
        $wbNs.AddNamespace('x','http://schemas.openxmlformats.org/spreadsheetml/2006/main')
        $wbNs.AddNamespace('r','http://schemas.openxmlformats.org/officeDocument/2006/relationships')
        $sheet = $wb.SelectSingleNode('//x:sheets/x:sheet[1]',$wbNs)
        if ($null -eq $sheet) { throw 'XLSX contains no worksheet.' }
        $rid = $sheet.GetAttribute('id','http://schemas.openxmlformats.org/officeDocument/2006/relationships')

        $relNs = New-Object System.Xml.XmlNamespaceManager($rels.NameTable)
        $relNs.AddNamespace('r','http://schemas.openxmlformats.org/package/2006/relationships')
        $rel = $rels.SelectSingleNode("//r:Relationship[@Id='$rid']",$relNs)
        if ($null -eq $rel) { throw 'Could not resolve first XLSX worksheet.' }
        $target = [string]$rel.Target
        if ($target.StartsWith('/')) { $sheetPath = $target.TrimStart('/') }
        elseif ($target.StartsWith('xl/')) { $sheetPath = $target }
        else { $sheetPath = 'xl/' + $target.TrimStart('./') }

        [xml]$sx = Read-ZipEntryText $zip $sheetPath
        $sxNs = New-Object System.Xml.XmlNamespaceManager($sx.NameTable)
        $sxNs.AddNamespace('x','http://schemas.openxmlformats.org/spreadsheetml/2006/main')

        $matrix = @()
        foreach($r in $sx.SelectNodes('//x:sheetData/x:row',$sxNs)) {
            $cells = @{}
            $maxCol = 0
            foreach($c in $r.SelectNodes('./x:c',$sxNs)) {
                $idx = Column-IndexFromRef([string]$c.r)
                if ($idx -gt $maxCol) { $maxCol = $idx }
                $type = [string]$c.t
                $value = ''
                if ($type -eq 'inlineStr') {
                    $parts = @()
                    foreach($t in $c.SelectNodes('.//x:is/x:t',$sxNs)) { $parts += $t.InnerText }
                    $value = $parts -join ''
                } else {
                    $v = $c.SelectSingleNode('./x:v',$sxNs)
                    if ($null -ne $v) { $value = [string]$v.InnerText }
                    if ($type -eq 's' -and $value -match '^\d+$') {
                        $si = [int]$value
                        if ($si -ge 0 -and $si -lt $shared.Count) { $value = [string]$shared[$si] }
                    }
                }
                $cells[$idx] = $value
            }
            $matrix += ,@($cells,$maxCol)
        }
        if ($matrix.Count -lt 2) { return @() }

        $headers = @()
        $headerCells = $matrix[0][0]
        $headerMax = [int]$matrix[0][1]
        for($c=1;$c -le $headerMax;$c++) { $headers += [string]$headerCells[$c] }

        $rows = @()
        for($ri=1;$ri -lt $matrix.Count;$ri++) {
            $cells = $matrix[$ri][0]
            $o = [ordered]@{}
            for($c=1;$c -le $headers.Count;$c++) {
                $h = [string]$headers[$c-1]
                if (-not [string]::IsNullOrWhiteSpace($h)) {
                    $o[$h] = if ($cells.ContainsKey($c)) { [string]$cells[$c] } else { '' }
                }
            }
            $rows += [pscustomobject]$o
        }
        return $rows
    } finally {
        $zip.Dispose()
    }
}

function Read-OdsPortable([string]$path) {
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    $zip = [System.IO.Compression.ZipFile]::OpenRead($path)
    try {
        $content = Read-ZipEntryText $zip 'content.xml'
        if (-not $content) { throw 'ODS content.xml is missing.' }
        [xml]$xml = $content

        $ns = New-Object System.Xml.XmlNamespaceManager($xml.NameTable)
        $ns.AddNamespace('table','urn:oasis:names:tc:opendocument:xmlns:table:1.0')
        $ns.AddNamespace('text','urn:oasis:names:tc:opendocument:xmlns:text:1.0')
        $ns.AddNamespace('office','urn:oasis:names:tc:opendocument:xmlns:office:1.0')

        $table = $xml.SelectSingleNode('//table:table[1]',$ns)
        if ($null -eq $table) { throw 'ODS contains no table.' }

        $matrix = @()
        foreach($row in $table.SelectNodes('./table:table-row',$ns)) {
            $values = @()
            foreach($cell in $row.SelectNodes('./table:table-cell|./table:covered-table-cell',$ns)) {
                $repeatText = $cell.GetAttribute('number-columns-repeated','urn:oasis:names:tc:opendocument:xmlns:table:1.0')
                $repeat = 1
                if ($repeatText -match '^\d+$') { $repeat = [int]$repeatText }

                $parts = @()
                foreach($p in $cell.SelectNodes('.//text:p',$ns)) { $parts += $p.InnerText }
                $value = $parts -join "`n"
                if ([string]::IsNullOrEmpty($value)) {
                    $value = $cell.GetAttribute('string-value','urn:oasis:names:tc:opendocument:xmlns:office:1.0')
                }
                for($i=0;$i -lt $repeat;$i++) { $values += $value }
            }
            $matrix += ,$values
        }
        if ($matrix.Count -lt 2) { return @() }

        $headers = @($matrix[0] | ForEach-Object { [string]$_ })
        $rows = @()
        for($ri=1;$ri -lt $matrix.Count;$ri++) {
            $vals = @($matrix[$ri])
            $o = [ordered]@{}
            for($c=0;$c -lt $headers.Count;$c++) {
                $h = [string]$headers[$c]
                if (-not [string]::IsNullOrWhiteSpace($h)) {
                    $o[$h] = if ($c -lt $vals.Count) { [string]$vals[$c] } else { '' }
                }
            }
            $rows += [pscustomobject]$o
        }
        return $rows
    } finally {
        $zip.Dispose()
    }
}

switch($file.Extension.ToLowerInvariant()){
    '.csv'  { $rows = Import-Csv -Path $file.FullName }
    '.xlsx' { $rows = Read-XlsxPortable $file.FullName }
    '.ods'  { $rows = Read-OdsPortable $file.FullName }
}

$nodes = @()
$relations = @()
foreach($row in $rows){
    $title = Get-CellValue $row 'title'
    if([string]::IsNullOrWhiteSpace($title)){ continue }
    $id = Get-CellValue $row 'id'
    if([string]::IsNullOrWhiteSpace($id)){ $id = Normalize-Id $title }
    $url = Get-CellValue $row 'url'
    if([string]::IsNullOrWhiteSpace($url)){ $url = '/' + $id + '/' }

    $node = [ordered]@{
        id = $id
        title = $title
        url = $url
        content = Decode-SourceText (Get-CellValue $row 'content')
        published = if(-not [string]::IsNullOrWhiteSpace((Get-CellValue $row 'published'))){ To-Bool (Get-CellValue $row 'published') } else { $true }
    }
    if(To-Bool (Get-CellValue $row 'home')){ $node.home = $true }
    $summaryText = Decode-SourceText (Get-CellValue $row 'summary')
    if(-not [string]::IsNullOrWhiteSpace($summaryText)){ $node.summary = $summaryText }
    $nodes += $node

    # Spreadsheet parent -> canonical child relation, direction parent -> current node.
    $parentValue = Get-CellValue $row 'parent'
    if(-not [string]::IsNullOrWhiteSpace($parentValue)){
        foreach($p in ($parentValue -split '[;,]' | ForEach-Object {$_.Trim()} | Where-Object {$_})){
            $parentId = Normalize-Id $p
            if($parentId){
                $relations += [ordered]@{ from=$parentId; to=$id; type='child' }
            }
        }
    }

    # Spreadsheet related -> canonical jump relation.
    $relatedValue = Get-CellValue $row 'related'
    if(-not [string]::IsNullOrWhiteSpace($relatedValue)){
        foreach($r in ($relatedValue -split '[;,]' | ForEach-Object {$_.Trim()} | Where-Object {$_})){
            $relatedId = Normalize-Id $r
            if($relatedId){
                $relations += [ordered]@{ from=$id; to=$relatedId; type='jump' }
            }
        }
    }

    # category remains descriptive spreadsheet metadata; no graph relation is emitted.
}

if($nodes.Count -eq 0){ throw 'Spreadsheet contains no rows with a title.' }
if(-not ($nodes | Where-Object {$_.home})){ $nodes[0].home = $true }

$graph = [ordered]@{
    schemaVersion = '0.1.0-poc'
    site = [ordered]@{ name = $ProjectId }
    nodes = $nodes
    relations = $relations
}

$tmp = $graphFile + '.new'
$json = $graph | ConvertTo-Json -Depth 12
# Write canonical JSON as UTF-8 WITHOUT BOM on Windows PowerShell 5.1 and newer.
$utf8NoBom = New-Object System.Text.UTF8Encoding($false)
[System.IO.File]::WriteAllText($tmp, $json, $utf8NoBom)
$null = Get-Content $tmp -Raw | ConvertFrom-Json

$backupDir = Join-Path $project 'storage\spreadsheet-backups'
New-Item -ItemType Directory -Force -Path $backupDir | Out-Null
if(Test-Path $graphFile){
    $stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
    Copy-Item $graphFile (Join-Path $backupDir ("graph-$stamp.json")) -Force
}
Move-Item $tmp $graphFile -Force

Write-Host ''
Write-Host 'SPREADSHEET IMPORT COMPLETED' -ForegroundColor Green
Write-Host "Project: $ProjectId"
Write-Host "Source:  $($file.Name)"
Write-Host "Nodes:   $($nodes.Count)"
Write-Host "Links:   $($relations.Count)"
Write-Host "Graph:   $graphFile"

