param(
    [Parameter(Mandatory=$true)][string]$EngineRoot,
    [string]$SourceRoot,
    [long]$OwnerHandle = 0
)

$ErrorActionPreference = 'Stop'
function Hash([string]$Path) {
 $sha=[System.Security.Cryptography.SHA256]::Create()
 try {
  $stream=[IO.File]::OpenRead($Path)
  try { return [BitConverter]::ToString($sha.ComputeHash($stream)).Replace('-','').ToLowerInvariant() }
  finally { $stream.Dispose() }
 } finally { $sha.Dispose() }
}
Add-Type -AssemblyName System.Windows.Forms
Add-Type -AssemblyName System.Drawing

$script:RpOwnerWindow = $null
if ($OwnerHandle -ne 0) {
    try {
        $script:RpOwnerWindow = New-Object System.Windows.Forms.NativeWindow
        $script:RpOwnerWindow.AssignHandle([IntPtr]$OwnerHandle)
    } catch {
        $script:RpOwnerWindow = $null
    }
}

function Show-RpMessage([string]$Text,[string]$Caption,[System.Windows.Forms.MessageBoxButtons]$Buttons,[System.Windows.Forms.MessageBoxIcon]$Icon) {
    if ($script:RpOwnerWindow) {
        return [System.Windows.Forms.MessageBox]::Show($script:RpOwnerWindow,$Text,$Caption,$Buttons,$Icon)
    }
    return [System.Windows.Forms.MessageBox]::Show($Text,$Caption,$Buttons,$Icon)
}

function Get-RelativePath([string]$Base,[string]$Full) {
    $b = (Resolve-Path -LiteralPath $Base).Path.TrimEnd('\') + '\'
    $f = (Resolve-Path -LiteralPath $Full).Path
    if ($f.StartsWith($b,[System.StringComparison]::OrdinalIgnoreCase)) { return $f.Substring($b.Length).Replace('\','/') }
    return $f
}
function Get-TextSafe([string]$Path) { try { return [System.IO.File]::ReadAllText($Path) } catch { return '' } }
function Add-Unique([System.Collections.ArrayList]$List,[hashtable]$Seen,$Value,[string]$Key) {
    if (-not $Seen.ContainsKey($Key)) { $Seen[$Key]=$true; [void]$List.Add($Value) }
}


function Get-MigrationPreparationInventory([string]$Source) {
    $items = New-Object System.Collections.ArrayList
    $rootItems = @(Get-ChildItem -LiteralPath $Source -Force -ErrorAction SilentlyContinue)

    foreach($item in $rootItems) {
        $name = [string]$item.Name
        $nameLower = $name.ToLowerInvariant()
        $kind = if($item.PSIsContainer){'directory'}else{'file'}
        $classification = 'review-required'
        $recommendedAction = 'preserve'
        $decisionLevel = 'decision-needed'
        $plainExplanation = 'RP does not recognize this item well enough to decide safely what should happen to it.'
        $reason = 'Unknown root item.'
        $confidence = 'manual-review'
        $potentialReplacement = $false
        $rpReplacementRequired = $false
        $rpReplacementVerified = $false

        if($item.PSIsContainer) {
            if($nameLower -in @('.git','node_modules','.safe-update-backups')) {
                $classification='ignore-legacy'; $recommendedAction='do-not-migrate'; $decisionLevel='safe-automatic'
                $plainExplanation='This is normally development or version-control information, not part of the public website.'
                $reason='Development/source-control directory.'
                $confidence='probable'
            }
            elseif($nameLower -eq 'brain') {
                $hasBrainEvidence = (Test-Path -LiteralPath (Join-Path $item.FullName 'graph\graph.json')) -or
                                    (Test-Path -LiteralPath (Join-Path $item.FullName 'raw\thoughts.json')) -or
                                    (Test-Path -LiteralPath (Join-Path $item.FullName 'raw\links.json'))
                if($hasBrainEvidence) {
                    $classification='migrate-source'; $recommendedAction='use-as-source'; $decisionLevel='recommended'
                    $plainExplanation='RP recognizes this as authoring/source data. It can be used during migration, but should not automatically become public website output.'
                    $reason='Recognized TheBrain/WOW source structure.'
                    $confidence='certain'
                } else {
                    $plainExplanation='The folder is named brain, but RP did not find enough evidence that it is a supported authoring source.'
                    $reason='Name alone is not sufficient to classify this folder.'
                }
            }
            elseif($nameLower -in @('content','images','media','documents','docs','css','js','fonts','site-assets','themes')) {
                $classification='migrate-candidate'; $recommendedAction='migrate'; $decisionLevel='recommended'
                $plainExplanation='This looks like public website content or assets. RP recommends migrating it, while still checking references and actual use.'
                $reason='Common public site content/asset directory.'
                $confidence='probable'
            }
            elseif($nameLower -eq 'feed') {
                $classification='replace-by-rp'; $recommendedAction='replace-by-rp'; $decisionLevel='recommended'
                $plainExplanation='This looks like generated feed output. RP should preserve the public feed behaviour and URL, but generate the new feed from canonical content.'
                $reason='Generated publication infrastructure.'
                $confidence='probable'; $rpReplacementRequired=$true
            }
            elseif($nameLower -in @('app','api','includes','templates','storage','var','tools','installer','tests','private','private_data')) {
                $classification='review-runtime'; $recommendedAction='inspect-before-deciding'; $decisionLevel='decision-needed'
                $plainExplanation='This may contain server-side behaviour, configuration, private data, or application code. RP should inspect it before deciding whether anything must be reproduced, preserved, or ignored.'
                $reason='Application/runtime/private directory.'
                $confidence='manual-review'; $potentialReplacement=$true
            }
        } else {
            $ext = [string]$item.Extension
            if($nameLower -eq '.gitignore' -or $nameLower -match '^(readme|changelog)(\..+)?$') {
                $classification='ignore-legacy'; $recommendedAction='do-not-migrate'; $decisionLevel='safe-automatic'
                $plainExplanation='This is normally repository or developer documentation and is not needed on the public website.'
                $reason='Repository/documentation file.'; $confidence='probable'
            }
            elseif($nameLower -eq 'sitemap.xml' -or $nameLower -match '^[a-z0-9._-]+-sitemap\.xml$' -or $nameLower -in @('robots.txt','llms.txt','llms-full.txt','search-index.json')) {
                $classification='replace-by-rp'; $recommendedAction='replace-by-rp'; $decisionLevel='recommended'
                $plainExplanation='This file is normally generated from the website. RP should replace it, but deployment is only safe after RP verifies that the replacement exists and preserves the required coverage.'
                $reason='Machine-readable publication infrastructure.'
                $confidence='certain'; $rpReplacementRequired=$true
            }
            elseif($name -match '^(?i:ahrefs_[a-f0-9]+(?:\.[a-z0-9]+)?)$' -or $name -match '^(?i:google[a-z0-9_-]+\.html)$' -or $name -match '^(?i:BingSiteAuth\.xml)$' -or $name -match '^(?i:yandex_[a-z0-9_-]+\.html)$' -or $name -match '^(?i:pinterest-[a-z0-9_-]+\.html)$') {
                $classification='preserve-unchanged'; $recommendedAction='preserve'; $decisionLevel='safe-automatic'
                $plainExplanation='This appears to verify ownership of the site for an external service. Removing it could break that verification, so RP recommends preserving it unchanged.'
                $reason='Recognized external service/site-verification file.'
                $confidence='probable'
            }
            elseif($nameLower -eq '.htaccess') {
                $classification='review-server-config'; $recommendedAction='inspect-before-deciding'; $decisionLevel='decision-needed'
                $plainExplanation='This server configuration can contain redirects, routing or security rules. RP must inspect it first; only rules that are actually required become migration requirements.'
                $reason='Server configuration with possible behavioural impact.'
                $confidence='manual-review'; $potentialReplacement=$true
            }
            elseif($nameLower -match '^404\.(php|html?|htm)$') {
                $classification='preserve-functionality'; $recommendedAction='replace-by-rp'; $decisionLevel='recommended'
                $plainExplanation='This provides the current not-found (404) behaviour. RP may implement it differently, but equivalent behaviour must be verified first.'
                $reason='Site functionality: 404 handling.'
                $confidence='probable'; $rpReplacementRequired=$true
            }
            elseif($nameLower -match '^feed\.(php|xml|rss|atom)$') {
                $classification='replace-by-rp'; $recommendedAction='replace-by-rp'; $decisionLevel='recommended'
                $plainExplanation='This provides the current feed. RP should preserve compatible feed behaviour/URLs and generate the replacement from canonical content.'
                $reason='Site functionality: feed.'
                $confidence='probable'; $rpReplacementRequired=$true
            }
            elseif($nameLower -match '^index\.(php|html?|htm)$') {
                $classification='preserve-functionality'; $recommendedAction='replace-by-rp'; $decisionLevel='recommended'
                $plainExplanation='This is the current homepage entry point. RP should preserve the homepage content and behaviour, but normally generate its own implementation.'
                $reason='Primary site entry point.'
                $confidence='certain'; $rpReplacementRequired=$true
            }
            elseif($nameLower -match '(submit|contact|form|reflection).*\.(php|cgi|pl)$') {
                $classification='review-functionality'; $recommendedAction='inspect-before-deciding'; $decisionLevel='decision-needed'
                $plainExplanation='This looks like server-side form or submission functionality. RP should first verify whether the live site uses it. If it does, the behaviour becomes a migration requirement.'
                $reason='Possible server-side form/submission functionality.'
                $confidence='probable'; $potentialReplacement=$true
            }
            elseif($ext.ToLowerInvariant() -in @('.pdf','.epub','.doc','.docx','.jpg','.jpeg','.png','.gif','.webp','.svg','.avif','.mp3','.ogg','.wav','.mp4','.webm')) {
                $classification='migrate-candidate'; $recommendedAction='migrate'; $decisionLevel='recommended'
                $plainExplanation='This looks like a public document or media asset. RP recommends preserving the asset and its public URL when it is in use.'
                $reason='Public document/media candidate.'; $confidence='probable'
            }
            elseif($name -match '^[A-Za-z0-9_-]{20,}\.(txt|html|xml)$') {
                $classification='review-required'; $recommendedAction='preserve'; $decisionLevel='decision-needed'
                $plainExplanation='This opaque file may belong to verification or another external integration. RP cannot identify it reliably, so preserving it is safer than deleting it.'
                $reason='Opaque operational/verification candidate.'; $confidence='manual-review'
            }
        }

        $size = if($item.PSIsContainer){$null}else{[long]$item.Length}
        [void]$items.Add([ordered]@{
            path=$name.Replace('\','/')
            kind=$kind
            bytes=$size
            classification=$classification
            recommendedAction=$recommendedAction
            decisionLevel=$decisionLevel
            confidence=$confidence
            plainExplanation=$plainExplanation
            reason=$reason
            potentialReplacement=$potentialReplacement
            rpReplacementRequired=$rpReplacementRequired
            rpReplacementVerified=$rpReplacementVerified
            userDecision='not-set'
        })
    }
    return @($items)
}

function Write-MigrationPreparationReport([string]$Source,[string]$ReportRoot,$Items) {
    $counts = [ordered]@{
        total=@($Items).Count
        safeAutomatic=@($Items | Where-Object {$_.decisionLevel -eq 'safe-automatic'}).Count
        recommended=@($Items | Where-Object {$_.decisionLevel -eq 'recommended'}).Count
        decisionNeeded=@($Items | Where-Object {$_.decisionLevel -eq 'decision-needed'}).Count
        potentialReplacements=@($Items | Where-Object {$_.potentialReplacement}).Count
        replacementsRequired=@($Items | Where-Object {$_.rpReplacementRequired}).Count
        replacementsVerified=@($Items | Where-Object {$_.rpReplacementVerified}).Count
    }
    $blockers = @($Items | Where-Object {$_.rpReplacementRequired -and -not $_.rpReplacementVerified})
    $preparation = [ordered]@{
        schemaVersion='0.8.2'
        stage='migration-preparation'
        sourceRoot=$Source
        sourceModified=$false
        generatedAt=(Get-Date).ToString('o')
        guidance=[ordered]@{
            principle='RP makes a safe recommendation in plain language; the user should only need to decide genuine exceptions or unknowns.'
            defaultWhenUncertain='preserve'
            deploymentRule='Only definite RP replacements are deployment blockers. Potential functionality must first be inspected and promoted to a requirement only when actually needed.'
        }
        counts=$counts
        rootItems=@($Items)
        replacementBlockers=@($blockers | ForEach-Object {[ordered]@{path=$_.path;classification=$_.classification;recommendedAction=$_.recommendedAction}})
        approval=[ordered]@{
            status='not-yet-explicitly-approved'
            unresolvedDecisions=@($Items | Where-Object {$_.decisionLevel -eq 'decision-needed'}).Count
            unverifiedReplacements=$blockers.Count
        }
    }
    $jsonPath=Join-Path $ReportRoot 'MIGRATION-PREPARATION.json'
    $txtPath=Join-Path $ReportRoot 'MIGRATION-PREPARATION.txt'
    $preparation | ConvertTo-Json -Depth 14 | Set-Content -LiteralPath $jsonPath -Encoding UTF8

    $lines=New-Object System.Collections.ArrayList
    foreach($x in @('RHIZOME PUBLISHER - MIGRATION PREPARATION v0.8.2','==================================================','',"Source: $Source",'Source modified: NO','','GUIDED ROOT INVENTORY','---------------------')){[void]$lines.Add($x)}
    foreach($i in @($Items)) {
        $flag = if($i.rpReplacementRequired){' | definite RP replacement'}elseif($i.potentialReplacement){' | inspect for possible replacement'}else{''}
        [void]$lines.Add(("[{0}] {1} | recommended: {2}{3} | {4}" -f $i.decisionLevel,$i.path,$i.recommendedAction,$flag,$i.plainExplanation))
    }
    [void]$lines.Add('');[void]$lines.Add('COUNTS');[void]$lines.Add('------')
    foreach($p in $counts.GetEnumerator()){[void]$lines.Add(("{0}: {1}" -f $p.Key,$p.Value))}
    [void]$lines.Add('');[void]$lines.Add('DEPLOYMENT SAFETY');[void]$lines.Add('-----------------')
    if($blockers.Count) {
        [void]$lines.Add("BLOCKED: $($blockers.Count) legacy item(s) are intended to be replaced by RP but the replacement has not yet been verified.")
        foreach($b in $blockers){[void]$lines.Add("* $($b.path) -> $($b.recommendedAction)")}
    } else {
        [void]$lines.Add('No unverified RP replacements detected in this preparation model.')
    }
    $potential = @($Items | Where-Object {$_.potentialReplacement -and -not $_.rpReplacementRequired})
    if($potential.Count) {
        [void]$lines.Add('')
        [void]$lines.Add('REVIEW BEFORE PROMOTING TO A REQUIREMENT')
        [void]$lines.Add('--------------------------------------')
        [void]$lines.Add("$($potential.Count) item(s) may contain behaviour, but do not block deployment merely because they exist.")
        foreach($p in $potential){[void]$lines.Add("* $($p.path) -> inspect first")}
    }
    [void]$lines.Add('');[void]$lines.Add('IMPORTANT');[void]$lines.Add('---------')
    [void]$lines.Add('Unknown items default to PRESERVE, not delete.')
    [void]$lines.Add('This preparation report never grants permission to delete unrelated server content.')
    $lines | Set-Content -LiteralPath $txtPath -Encoding UTF8
    return [pscustomobject]@{json=$jsonPath;txt=$txtPath;counts=$counts;blockers=$blockers.Count}
}


function Get-DeepInspection([string]$Source,$PreparationItems) {
    $results = New-Object System.Collections.ArrayList
    $textExtensions = @('.html','.htm','.php','.css','.js','.json','.xml','.txt','.md','.yml','.yaml','.ini','.conf','.htaccess','.csv')
    $publicAssetExtensions = @('.html','.htm','.css','.js','.jpg','.jpeg','.png','.gif','.webp','.svg','.avif','.woff','.woff2','.ttf','.otf','.pdf','.epub','.mp3','.ogg','.wav','.mp4','.webm')
    $contentExtensions = @('.md','.html','.htm','.txt','.pdf','.epub','.doc','.docx','.odt')
    $dataExtensions = @('.json','.csv','.xml','.yaml','.yml','.sqlite','.db')
    $devExtensions = @('.ps1','.bat','.cmd','.sh','.py','.rb','.pl','.php','.js','.ts','.json','.xml','.md','.txt')

    # Build a bounded text corpus once, used only to detect references.
    $corpus = New-Object System.Collections.ArrayList
    $candidateTextFiles = @(Get-ChildItem -LiteralPath $Source -Recurse -File -Force -ErrorAction SilentlyContinue |
        Where-Object {
            $_.FullName -notmatch '[\\/]\.git[\\/]' -and
            $_.Length -le 524288 -and
            ($textExtensions -contains $_.Extension.ToLowerInvariant() -or $_.Name -eq '.htaccess')
        } | Select-Object -First 1000)
    foreach($f in $candidateTextFiles) {
        try {
            $body = Get-Content -LiteralPath $f.FullName -Raw -ErrorAction Stop
            [void]$corpus.Add([pscustomobject]@{path=$f.FullName;body=$body})
        } catch {}
    }

    $inspectList = @($PreparationItems | Where-Object {$_.decisionLevel -eq 'decision-needed'})
    $inspectIndex = 0
    foreach($prep in $inspectList) {
        $inspectIndex++
        $rel = [string]$prep.path
        Write-Host ("[{0}/{1}] Inspecting {2}" -f $inspectIndex,$inspectList.Count,$rel)
        $full = Join-Path $Source $rel
        $exists = Test-Path -LiteralPath $full
        $kind = [string]$prep.kind

        $finding = 'RP could not derive a stronger conclusion from content inspection.'
        $category = 'preserve-safe-default'
        $action = 'preserve'
        $confidence = 'manual-review'
        $needsUser = $false
        $needsRpReview = $true
        $promoteToRequirement = $false
        $referenceCount = 0
        $evidence = New-Object System.Collections.ArrayList

        if(-not $exists) {
            $finding='The item disappeared between preparation and deep inspection. No source changes were made by RP.'
            $category='source-changed-externally'
            $action='stop-and-rescan'
            $confidence='certain'
            $needsUser=$true
            $needsRpReview=$false
        }
        elseif($kind -eq 'directory') {
            $files = @(Get-ChildItem -LiteralPath $full -Recurse -File -Force -ErrorAction SilentlyContinue | Select-Object -First 10000)
            $fileCount = $files.Count
            $totalBytes = [long](($files | Measure-Object -Property Length -Sum).Sum)
            $extGroups = @($files | Group-Object { $_.Extension.ToLowerInvariant() } | Sort-Object Count -Descending)
            $topExt = @($extGroups | Select-Object -First 8 | ForEach-Object { if([string]::IsNullOrWhiteSpace($_.Name)){"(no extension):$($_.Count)"}else{"$($_.Name):$($_.Count)"} })
            $sample = @($files | Select-Object -First 8 | ForEach-Object { $_.FullName.Substring($full.Length).TrimStart('\').Replace('\','/') })
            [void]$evidence.Add("Files: $fileCount; bytes: $totalBytes")
            if($topExt.Count){[void]$evidence.Add("Top extensions: " + ($topExt -join ', '))}
            if($sample.Count){[void]$evidence.Add("Samples: " + ($sample -join ', '))}

            $needle1 = [regex]::Escape("/$rel/")
            $needle2 = [regex]::Escape("./$rel/")
            $needle3 = [regex]::Escape("../$rel/")
            $needle4 = [regex]::Escape("\$rel\")
            foreach($c in $corpus) {
                if($c.path -eq $full -or $c.path.StartsWith($full + [IO.Path]::DirectorySeparatorChar)){ continue }
                if($c.body -match $needle1 -or $c.body -match $needle2 -or $c.body -match $needle3 -or $c.body -match $needle4){ $referenceCount++ }
            }
            [void]$evidence.Add("References outside this directory: $referenceCount")

            $exts = @($files | ForEach-Object {$_.Extension.ToLowerInvariant()} | Where-Object {$_} | Select-Object -Unique)
            $nameLower = $rel.ToLowerInvariant()

            if($nameLower -eq 'tests') {
                $finding='This directory looks like development/test material rather than public site output.'
                $category='development-only'; $action='do-not-migrate'; $confidence='probable'
                $needsRpReview=$false
            }
            elseif($nameLower -eq 'installer') {
                $finding='This directory appears to contain installation/setup material. A migrated RP site should not normally publish the legacy installer.'
                $category='legacy-installer'; $action='do-not-publish'; $confidence='probable'
                $needsRpReview=$false
            }
            elseif($nameLower -eq 'tools') {
                $finding='This directory appears to contain maintenance/developer tooling rather than public site content.'
                $category='development-tools'; $action='do-not-publish'; $confidence='probable'
                $needsRpReview=$false
            }
            elseif($nameLower -in @('storage','var')) {
                $meaningfulData = @($files | Where-Object {
                    $_.Length -gt 0 -and
                    $_.Name -ne '.gitkeep' -and $_.Name -ne '.gitignore' -and $_.Name -ne '.htaccess' -and
                    $_.FullName -notmatch '[\/]cache[\/]' -and
                    $_.FullName -notmatch '[\/]logs?[\/]' -and
                    $_.FullName -notmatch '[\/]legacy[\/]'
                })
                $submissionLike = @($meaningfulData | Where-Object {
                    $_.FullName -match '(submission|reflection|response|form|entry|entries|message|contact)' -or
                    $_.Extension.ToLowerInvariant() -in @('.json','.csv','.sqlite','.db')
                })
                if($submissionLike.Count -gt 0) {
                    $finding='This runtime/state directory contains persistent-looking data, such as form submissions or reader responses. RP must preserve this data privately and account for it in the migrated functionality.'
                    $category='persistent-user-data'; $action='preserve-private-and-migrate-data'; $confidence='probable'
                    $needsRpReview=$true; $promoteToRequirement=$true
                    [void]$evidence.Add("Persistent-data candidates: $($submissionLike.Count)")
                } elseif($meaningfulData.Count -eq 0) {
                    $finding='This directory contains only cache/log/scaffold/legacy placeholders. Preserve it in the source backup, but do not publish or migrate it as live site state.'
                    $category='nonessential-runtime-state'; $action='preserve-source-only'; $confidence='probable'
                    $needsRpReview=$false
                } else {
                    $finding='This directory contains runtime/state material that is not clearly public content. Preserve it outside public output while RP determines whether any state is required.'
                    $category='runtime-state'; $action='inspect-and-preserve-required-data-privately'; $confidence='probable'
                    $needsRpReview=$true
                }
            }
            elseif($nameLower -in @('api','app','includes')) {
                $finding='This directory contains application/runtime code. RP should map any behaviour that is actually used, then reproduce only the required functionality.'
                $category='legacy-runtime'; $action='map-used-functionality'; $confidence='probable'
                $needsRpReview=$true
                if($referenceCount -gt 0){ $promoteToRequirement=$true }
            }
            elseif($nameLower -eq 'site-template') {
                $gitkeeps = @($files | Where-Object {$_.Name -eq '.gitkeep'}).Count
                $readmes = @($files | Where-Object {$_.Name -match '^(README|DISCLAIMER)(\..+)?$'}).Count
                if($fileCount -gt 0 -and (($gitkeeps + $readmes) / [double]$fileCount) -ge 0.5) {
                    $finding='This looks like a starter/scaffold template rather than the active website implementation. Preserve it with source material, but do not publish it as migrated site output.'
                    $category='project-scaffold'; $action='preserve-as-source-only'; $confidence='probable'
                    $needsRpReview=$false
                } else {
                    $finding='This may be a reusable site/template scaffold. Preserve it as source evidence; only assets proven to be active in the current site should influence the migrated theme.'
                    $category='template-source'; $action='preserve-as-source-only'; $confidence='probable'
                    $needsRpReview=$false
                }
            }
            elseif($nameLower -eq 'templates') {
                if($referenceCount -gt 0) {
                    $finding='These templates are referenced by the active legacy site and therefore represent current rendering behaviour/design. RP must account for their output when reproducing the site.'
                    $category='active-rendering-templates'; $action='map-rendering-to-rp-theme'; $confidence='probable'
                    $needsRpReview=$true; $promoteToRequirement=$true
                } else {
                    $finding='These are template files but RP found no strong path-like references from outside the directory. Preserve as source evidence pending theme parity review.'
                    $category='template-source'; $action='preserve-as-source-only'; $confidence='probable'
                    $needsRpReview=$true
                }
            }
            elseif($nameLower -eq 'data') {
                $hasData = @($exts | Where-Object {$dataExtensions -contains $_}).Count -gt 0
                if($hasData) {
                    $finding='This directory contains structured data files. RP should preserve them as migration/source evidence and determine which data is represented in canonical graph/project data.'
                    $category='structured-data-source'; $action='migrate-as-source-data'; $confidence='probable'
                    $needsRpReview=$false
                }
            }
            elseif($nameLower -eq 'papers') {
                $hasContent = @($exts | Where-Object {$contentExtensions -contains $_}).Count -gt 0
                if($hasContent) {
                    $finding='This directory contains publication/document-like files. RP recommends preserving them as content/download candidates.'
                    $category='publication-content'; $action='migrate'; $confidence='probable'
                    $needsRpReview=$false
                }
            }
        }
        else {
            $nameLower = $rel.ToLowerInvariant()
            $ext = [IO.Path]::GetExtension($rel).ToLowerInvariant()

            foreach($c in $corpus) {
                if($c.path -eq $full){continue}
                if($c.body -match [regex]::Escape($rel)){ $referenceCount++ }
            }
            [void]$evidence.Add("References elsewhere in source: $referenceCount")

            if($nameLower -eq '.htaccess') {
                $lines = @(Get-Content -LiteralPath $full -ErrorAction SilentlyContinue)
                $redirects = @($lines | Where-Object {$_ -match '^\s*(Redirect|RedirectMatch)\b'}).Count
                $rewrites = @($lines | Where-Object {$_ -match '^\s*RewriteRule\b'}).Count
                $rewriteConds = @($lines | Where-Object {$_ -match '^\s*RewriteCond\b'}).Count
                $auth = @($lines | Where-Object {$_ -match '^\s*(AuthType|AuthName|Require|Deny|Allow)\b'}).Count
                $headers = @($lines | Where-Object {$_ -match '^\s*Header\b'}).Count
                [void]$evidence.Add("Directives: redirects=$redirects, rewriteRules=$rewrites, rewriteConditions=$rewriteConds, auth/access=$auth, headers=$headers")
                $finding='Server rules were parsed into behavioural categories. RP should preserve required redirects/security/access behaviour, while legacy routing may be replaced by RP routing.'
                $category='server-behaviour'; $action='map-rules-to-rp'; $confidence='certain'
                $needsRpReview=$true
                if(($redirects+$rewrites+$auth+$headers) -gt 0){$promoteToRequirement=$true}
            }
            elseif($nameLower -match '(submit|contact|form|reflection).*\.(php|cgi|pl)$') {
                $body = Get-Content -LiteralPath $full -Raw -ErrorAction SilentlyContinue
                $storesDirect = ($body -match '(file_put_contents|fwrite|csv|json_encode|INSERT\s+INTO|sqlite|PDO|mysqli)')
                $delegates = ($body -match '(include|require|save|store|persist|write|submission|reflection|moderation)')
                $mail = ($body -match '(mail\s*\(|PHPMailer|SMTP|sendmail)')
                $input = ($body -match '\$_(POST|GET|FILES)')
                $stores = ($storesDirect -or $delegates)
                [void]$evidence.Add("Signals: requestInput=$input, storesDataOrDelegates=$stores, sendsMail=$mail")
                if($referenceCount -gt 0 -or $input) {
                    $finding='This is active-looking server-side submission functionality. RP should preserve the user-facing form behaviour and any required storage/mail/moderation guarantees, but not blindly copy the legacy implementation.'
                    $category='active-site-functionality'; $action='replace-functionality-by-rp'; $confidence='probable'
                    $promoteToRequirement=$true; $needsRpReview=$true
                }
            }
            elseif($ext -eq '.zip') {
                $finding='This is an archive file. RP should keep it in the migration source/backup context, but not publish it unless the site intentionally links to it as a download.'
                $category='archive-backup-candidate'; $action='preserve-outside-public-output'; $confidence='probable'
                $needsRpReview=$false
                if($referenceCount -gt 0) {
                    $finding='This ZIP archive is referenced elsewhere in the site, so RP should verify whether it is an intentional public download before excluding it.'
                    $category='referenced-archive'; $action='verify-public-download'; $needsRpReview=$true
                }
            }
            elseif($rel -match '^[A-Za-z0-9_-]{20,}\.(txt|html|xml)$') {
                $finding='This opaque token-like file is consistent with a verification/integration file. Because RP cannot identify the provider reliably, the safe action is to preserve it unchanged.'
                $category='unknown-verification-candidate'; $action='preserve-unchanged'; $confidence='probable'
                $needsRpReview=$false
            }
        }

        [void]$results.Add([ordered]@{
            path=$rel
            kind=$kind
            finding=$finding
            inferredCategory=$category
            recommendedAction=$action
            confidence=$confidence
            referenceCount=$referenceCount
            needsRpReview=$needsRpReview
            needsUserDecision=$needsUser
            promoteToMigrationRequirement=$promoteToRequirement
            evidence=@($evidence)
        })
    }

    return @($results)
}

function Write-DeepInspectionReport([string]$Source,[string]$ReportRoot,$Results) {
    $counts=[ordered]@{
        inspected=@($Results).Count
        resolvedWithoutUser=@($Results | Where-Object {-not $_.needsUserDecision}).Count
        rpReviewNeeded=@($Results | Where-Object {$_.needsRpReview}).Count
        userDecisionNeeded=@($Results | Where-Object {$_.needsUserDecision}).Count
        promotedRequirements=@($Results | Where-Object {$_.promoteToMigrationRequirement}).Count
    }
    $obj=[ordered]@{
        schemaVersion='M1.7.1'
        stage='deep-inspection'
        sourceRoot=$Source
        sourceModified=$false
        generatedAt=(Get-Date).ToString('o')
        principle='RP inspects technical uncertainty itself first. Users should only be asked questions that cannot safely be answered from the source.'
        counts=$counts
        items=@($Results)
    }
    $jsonPath=Join-Path $ReportRoot 'DEEP-INSPECTION.json'
    $txtPath=Join-Path $ReportRoot 'DEEP-INSPECTION.txt'
    $obj | ConvertTo-Json -Depth 14 | Set-Content -LiteralPath $jsonPath -Encoding UTF8

    $lines=New-Object System.Collections.ArrayList
    foreach($x in @('RHIZOME PUBLISHER - DEEP INSPECTION M1.7','========================================','',"Source: $Source",'Source modified: NO','','RESULTS','-------')){[void]$lines.Add($x)}
    foreach($r in @($Results)) {
        $status = if($r.needsUserDecision){'USER DECISION'}elseif($r.needsRpReview){'RP REVIEW'}else{'RESOLVED'}
        [void]$lines.Add("[$status] $($r.path)")
        [void]$lines.Add("  Category: $($r.inferredCategory)")
        [void]$lines.Add("  Recommended: $($r.recommendedAction)")
        [void]$lines.Add("  Confidence: $($r.confidence)")
        [void]$lines.Add("  Finding: $($r.finding)")
        foreach($ev in @($r.evidence)){[void]$lines.Add("  Evidence: $ev")}
        if($r.promoteToMigrationRequirement){[void]$lines.Add('  Migration requirement: YES - behaviour/content must be accounted for before deployment.')}
        [void]$lines.Add('')
    }
    [void]$lines.Add('COUNTS');[void]$lines.Add('------')
    foreach($p in $counts.GetEnumerator()){[void]$lines.Add(("{0}: {1}" -f $p.Key,$p.Value))}
    [void]$lines.Add('')
    [void]$lines.Add('IMPORTANT')
    [void]$lines.Add('---------')
    [void]$lines.Add('Deep Inspection is read-only. It reduces technical questions; it does not silently delete or publish anything.')
    [void]$lines.Add('RP review items are engineering tasks for RP, not questions a normal website owner is expected to answer.')
    $lines | Set-Content -LiteralPath $txtPath -Encoding UTF8

    return [pscustomobject]@{json=$jsonPath;txt=$txtPath;counts=$counts}
}


function New-MigrationRequirements([string]$Source,$PreparationItems,$DeepResults) {
    $reqs = New-Object System.Collections.ArrayList
    $id = [ref]0

    function Add-Req([string]$Category,[string]$SourcePath,[string]$Requirement,[string]$Verification,[string]$Origin,[string]$Status='pending') {
        $id.Value++
        [void]$reqs.Add([ordered]@{
            id=("MR-{0:d3}" -f $id.Value)
            category=$Category
            sourcePath=$SourcePath
            requirement=$Requirement
            verification=$Verification
            origin=$Origin
            status=$Status
            evidence=@()
        })
    }

    foreach($p in @($PreparationItems)) {
        switch([string]$p.classification) {
            'preserve-unchanged' {
                Add-Req 'Preservation' $p.path "Preserve '$($p.path)' unchanged in the deployment target." "Compare presence and SHA-256 with the migration source." 'preparation'
            }
            'migrate-candidate' {
                Add-Req 'Content/assets' $p.path "Account for public content/assets from '$($p.path)' in the migrated site." "Verify required files/URLs are present in RP output or intentionally mapped to canonical replacements." 'preparation'
            }
            'migrate-source' {
                Add-Req 'Source data' $p.path "Use recognized source data from '$($p.path)' without publishing the authoring source blindly." "Verify canonical RP project data accounts for the recognized source." 'preparation'
            }
            'replace-by-rp' {
                Add-Req 'RP replacement' $p.path "Replace legacy '$($p.path)' with an RP-generated equivalent." "Verify replacement exists and preserves required URL/coverage/behaviour before deployment." 'preparation'
            }
        }
    }

    foreach($d in @($DeepResults)) {
        if($d.promoteToMigrationRequirement) {
            $cat = switch([string]$d.inferredCategory) {
                'active-rendering-templates' {'Rendering/theme'}
                'persistent-user-data' {'Persistent/private data'}
                'server-behaviour' {'Server behaviour'}
                'active-site-functionality' {'Forms/functionality'}
                'legacy-runtime' {'Legacy functionality'}
                default {'Deep inspection'}
            }
            Add-Req $cat $d.path $d.finding "Resolve the RP engineering review and record concrete parity evidence for '$($d.path)'." 'deep-inspection'
        }
        elseif($d.inferredCategory -eq 'structured-data-source') {
            Add-Req 'Source data' $d.path "Preserve structured source data from '$($d.path)' and account for it in canonical RP project data." "Verify the relevant structured data is represented or deliberately retained as migration evidence." 'deep-inspection'
        }
        elseif($d.inferredCategory -eq 'publication-content') {
            Add-Req 'Content/assets' $d.path "Preserve publication/download content from '$($d.path)'." "Verify intended publications remain available at their required public URLs or mapped replacements." 'deep-inspection'
        }
        elseif($d.inferredCategory -eq 'unknown-verification-candidate') {
            Add-Req 'Preservation' $d.path "Preserve unknown verification/integration candidate '$($d.path)' unchanged unless explicitly identified and excluded." "Compare presence and SHA-256 with the migration source." 'deep-inspection'
        }
    }

    # De-duplicate requirements that point at the same source item and equivalent purpose.
    $seen=@{}
    $unique=New-Object System.Collections.ArrayList
    foreach($r in @($reqs)) {
        $key=("$($r.category)|$($r.sourcePath)|$($r.requirement)").ToLowerInvariant()
        if(-not $seen.ContainsKey($key)) {
            $seen[$key]=$true
            [void]$unique.Add($r)
        }
    }
    return @($unique)
}

function Test-MigrationParity([string]$Source,[string]$EngineRoot,$Requirements) {
    $projectRoot = Join-Path $EngineRoot 'projects\WOW-Migration'
    $deployRoot = Join-Path $projectRoot 'dist\deploy\public'
    $results = New-Object System.Collections.ArrayList

    $allTargetFiles = if(Test-Path -LiteralPath $deployRoot) {
        @(Get-ChildItem -LiteralPath $deployRoot -Recurse -File -ErrorAction SilentlyContinue)
    } else {@()}

    function Get-Relative([string]$Base,[string]$Full) {
        $b = (Resolve-Path -LiteralPath $Base).Path.TrimEnd('\')
        $f = (Resolve-Path -LiteralPath $Full).Path
        if($f.StartsWith($b,[StringComparison]::OrdinalIgnoreCase)){ return $f.Substring($b.Length).TrimStart('\') }
        return [IO.Path]::GetFileName($f)
    }

    function Get-HashMap($Files,[string]$Base) {
        $map=@{}
        foreach($f in @($Files)) {
            try {
                $h=(Hash $f.FullName).ToUpperInvariant()
                if(-not $map.ContainsKey($h)){$map[$h]=New-Object System.Collections.ArrayList}
                [void]$map[$h].Add((Get-Relative $Base $f.FullName))
            } catch {}
        }
        return $map
    }

    $targetHashMap = Get-HashMap $allTargetFiles $deployRoot

    foreach($r in @($Requirements)) {
        $status='pending'
        $detail='No automatic parity test is available yet; RP engineering review is required.'
        $evidence=New-Object System.Collections.ArrayList
        $sourceItem=Join-Path $Source $r.sourcePath
        $targetItem=Join-Path $deployRoot $r.sourcePath

        if($r.status -eq 'not-public') {
            $status='pass'
            $detail='This item is source/development evidence, not a public deployment requirement. The migration source remains read-only.'
            [void]$evidence.Add("Source retained: $sourceItem")
        }
        elseif($r.category -eq 'Preservation' -and (Test-Path -LiteralPath $sourceItem -PathType Leaf)) {
            $srcHash=(Hash $sourceItem).ToUpperInvariant()
            if(Test-Path -LiteralPath $targetItem -PathType Leaf) {
                $dstHash=(Hash $targetItem).ToUpperInvariant()
                [void]$evidence.Add("source SHA256: $srcHash")
                [void]$evidence.Add("target SHA256: $dstHash")
                if($srcHash -eq $dstHash) {$status='pass';$detail='File is present unchanged at the same public path.'}
                else {$status='fail';$detail='File exists at the same path but differs from the source.'}
            } elseif($targetHashMap.ContainsKey($srcHash)) {
                $matches=@($targetHashMap[$srcHash])
                $status='partial'
                $detail='An identical file exists elsewhere in RP output, but preservation at the required public/root path is not proven.'
                [void]$evidence.Add("Identical target file(s): " + ($matches -join ', '))
            } else {
                $status='fail';$detail='Required preserved file is missing from RP deployment output.'
            }
        }
        elseif($r.category -eq 'RP replacement') {
            $name=[IO.Path]::GetFileName($r.sourcePath).ToLowerInvariant()

            if($name -in @('pages-sitemap.xml','documents-sitemap.xml')) {
                $srcMap=Join-Path $Source $r.sourcePath
                $dstMap=Join-Path $deployRoot $r.sourcePath
                if(Test-Path -LiteralPath $dstMap -PathType Leaf) {
                    $cmp=Compare-SitemapParity -SourcePath $srcMap -TargetPath $dstMap
                    $status=$cmp.status
                    $detail=$cmp.detail
                    [void]$evidence.Add("Legacy URL count: $(@(Get-SitemapUrls $srcMap).Count)")
                    [void]$evidence.Add("RP URL count: $(@(Get-SitemapUrls $dstMap).Count)")
                    if($cmp.missing.Count -gt 0) {
                        [void]$evidence.Add("Missing URL sample(s): " + (@($cmp.missing | Select-Object -First 8) -join ', '))
                    }
                } else {
                    $status='fail'
                    $detail='No RP replacement candidate was found in deployment output.'
                }
            }
            else {
                $candidates=@()
                switch($name) {
                    'index.php' {$candidates=@('index.html','index.php')}
                    '404.php' {$candidates=@('404.html','404.php')}
                    'feed.php' {$candidates=@('feed','feed.xml','feed/index.xml','feed.php')}
                    default {$candidates=@($r.sourcePath)}
                }
                $found=@()
                foreach($c in $candidates) {
                    $p=Join-Path $deployRoot $c
                    if(Test-Path -LiteralPath $p){$found += $c}
                }
                if($found.Count -gt 0) {
                    $status='partial'
                    $detail="RP replacement exists ($($found -join ', ')), but semantic/coverage parity still needs verification."
                    [void]$evidence.Add("Found replacement candidate(s): " + ($found -join ', '))
                } else {
                    $status='fail'
                    $detail='No RP replacement candidate was found in deployment output.'
                }
            }
        }
        elseif($r.category -eq 'Content/assets' -and (Test-Path -LiteralPath $sourceItem -PathType Leaf)) {
            $srcHash=(Hash $sourceItem).ToUpperInvariant()
            if(Test-Path -LiteralPath $targetItem -PathType Leaf) {
                $dstHash=(Hash $targetItem).ToUpperInvariant()
                if($srcHash -eq $dstHash){$status='pass';$detail='Asset exists unchanged at the same public path.'}
                else {$status='partial';$detail='Asset exists at the same path but differs; transformed/rebuilt asset parity requires review.'}
            } elseif($targetHashMap.ContainsKey($srcHash)) {
                $matches=@($targetHashMap[$srcHash])
                $status='partial'
                $detail='Identical asset was found elsewhere in RP output; public URL/path parity still needs verification.'
                [void]$evidence.Add("Identical target file(s): " + ($matches -join ', '))
            } else {$status='fail';$detail='No identical asset was found in RP deployment output.'}
        }
        elseif($r.category -eq 'Content/assets' -and (Test-Path -LiteralPath $sourceItem -PathType Container)) {
            $srcFiles=@(Get-ChildItem -LiteralPath $sourceItem -Recurse -File -ErrorAction SilentlyContinue)
            $samePath=0; $relocated=0; $missing=0
            $missingSamples=New-Object System.Collections.ArrayList
            $relocatedSamples=New-Object System.Collections.ArrayList
            foreach($sf in $srcFiles) {
                $rel=Get-Relative $sourceItem $sf.FullName
                $same=Join-Path $targetItem $rel
                $srcHash=(Hash $sf.FullName).ToUpperInvariant()
                if(Test-Path -LiteralPath $same -PathType Leaf) {
                    $dstHash=(Hash $same).ToUpperInvariant()
                    if($srcHash -eq $dstHash){$samePath++}
                    elseif($targetHashMap.ContainsKey($srcHash)){$relocated++}
                    else {$missing++; if($missingSamples.Count -lt 8){[void]$missingSamples.Add($rel)}}
                } elseif($targetHashMap.ContainsKey($srcHash)) {
                    $relocated++
                    if($relocatedSamples.Count -lt 5){[void]$relocatedSamples.Add("$rel -> $(@($targetHashMap[$srcHash])[0])")}
                } else {
                    $missing++
                    if($missingSamples.Count -lt 8){[void]$missingSamples.Add($rel)}
                }
            }
            [void]$evidence.Add("source files: $($srcFiles.Count)")
            [void]$evidence.Add("identical at same relative path: $samePath")
            [void]$evidence.Add("identical but relocated: $relocated")
            [void]$evidence.Add("not found identically: $missing")
            if($relocatedSamples.Count){[void]$evidence.Add("relocated samples: " + ($relocatedSamples -join '; '))}
            if($missingSamples.Count){[void]$evidence.Add("missing samples: " + ($missingSamples -join '; '))}
            if($srcFiles.Count -gt 0 -and $missing -eq 0 -and $relocated -eq 0) {
                $status='pass';$detail='All source files exist unchanged at the same relative paths in RP output.'
            } elseif($srcFiles.Count -gt 0 -and $missing -eq 0) {
                $status='partial';$detail='All source files were found byte-identically, but some moved; public URL/reference parity must still be verified.'
            } elseif(($samePath + $relocated) -gt 0) {
                $status='partial';$detail='RP output contains some source files, including relocated assets, but some source files are not present byte-identically.'
            } else {
                $status='pending';$detail='No byte-identical files were found. These may be rebuilt/canonicalized assets, so mapping or rendered-page reference checks are required before calling this a failure.'
            }
        }
        elseif($r.category -eq 'Source data') {
            $graphCandidates=@(
                (Join-Path $projectRoot 'graph.json'),
                (Join-Path $projectRoot 'data\graph.json'),
                (Join-Path $projectRoot 'dist\deploy\public\data\graph.json')
            )
            $foundGraph=@($graphCandidates | Where-Object {Test-Path -LiteralPath $_ -PathType Leaf})
            if($foundGraph.Count -gt 0) {
                $status='partial'
                $detail='Canonical graph/project data exists, but source-to-canonical coverage has not yet been proven.'
                foreach($g in $foundGraph){[void]$evidence.Add("Canonical data candidate: $g")}
            }
        }
        elseif($r.category -eq 'Persistent/private data') {
            $privateCandidates=@(
                (Join-Path $projectRoot 'dist\deploy\private'),
                (Join-Path $projectRoot 'dist\deploy\UPLOAD-PRIVATE-OUTSIDE-WEBROOT'),
                (Join-Path $projectRoot 'dist\UPLOAD-PRIVATE-OUTSIDE-WEBROOT')
            )
            $foundPrivate=@($privateCandidates | Where-Object {Test-Path -LiteralPath $_ -PathType Container})
            if($foundPrivate.Count -gt 0) {
                $status='partial';$detail='A private deployment area exists, but preservation of the specific persistent source data still needs verification.'
                foreach($p in $foundPrivate){[void]$evidence.Add("Private target candidate: $p")}
            }
        }

        [void]$results.Add([ordered]@{
            id=$r.id
            category=$r.category
            sourcePath=$r.sourcePath
            requirement=$r.requirement
            verification=$r.verification
            status=$status
            detail=$detail
            evidence=@($evidence)
        })
    }
    return @($results)
}


function Invoke-SafeMigrationActions([string]$Source,[string]$EngineRoot,$Requirements,$ParityResults,[string]$ReportRoot) {
    $projectRoot = Join-Path $EngineRoot 'projects\WOW-Migration'
    $deployRoot = Join-Path $projectRoot 'dist\deploy\public'
    $actions = New-Object System.Collections.ArrayList

    if(-not (Test-Path -LiteralPath $deployRoot -PathType Container)) {
        return [pscustomobject]@{ applied=0; skipped=0; actions=@(); backup=$null }
    }

    # M1.3 only performs genuinely safe, additive deployment fixes:
    # 1) exact preservation files that must remain at the same public path;
    # 2) missing single-file public assets from the source root.
    # It deliberately does NOT synthesize sitemaps, rewrite URLs, or copy legacy runtime code.
    foreach($p in @($ParityResults)) {
        $r = @($Requirements | Where-Object {$_.id -eq $p.id}) | Select-Object -First 1
        if(-not $r){ continue }
        $src = Join-Path $Source $r.sourcePath
        $dst = Join-Path $deployRoot $r.sourcePath

        $eligible = $false
        $reason = $null

        if($p.status -eq 'fail' -and $r.category -eq 'Preservation' -and (Test-Path -LiteralPath $src -PathType Leaf)) {
            $eligible = $true
            $reason = 'Required preservation file'
        }
        elseif($p.status -eq 'fail' -and $r.category -eq 'Content/assets' -and (Test-Path -LiteralPath $src -PathType Leaf)) {
            $ext = [IO.Path]::GetExtension($src).ToLowerInvariant()
            if($ext -in @('.png','.jpg','.jpeg','.gif','.webp','.svg','.ico','.avif','.pdf','.epub','.doc','.docx','.txt')) {
                $eligible = $true
                $reason = 'Missing single-file public asset'
            }
        }

        if($eligible) {
            [void]$actions.Add([ordered]@{
                requirementId=$r.id
                sourcePath=$r.sourcePath
                source=$src
                target=$dst
                reason=$reason
                status='planned'
            })
        }
    }

    if($actions.Count -eq 0) {
        return [pscustomobject]@{ applied=0; skipped=0; actions=@(); backup=$null }
    }

    $stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
    $backupRoot = Join-Path $EngineRoot "storage\migration-backups\WOW-Migration\M1.3-safe-actions-$stamp"
    New-Item -ItemType Directory -Force -Path $backupRoot | Out-Null

    $applied = 0
    $skipped = 0

    foreach($a in @($actions)) {
        try {
            $parent = Split-Path -Parent $a.target
            if($parent){ New-Item -ItemType Directory -Force -Path $parent | Out-Null }

            if(Test-Path -LiteralPath $a.target -PathType Leaf) {
                $backupTarget = Join-Path $backupRoot $a.sourcePath
                $backupParent = Split-Path -Parent $backupTarget
                if($backupParent){ New-Item -ItemType Directory -Force -Path $backupParent | Out-Null }
                Copy-Item -LiteralPath $a.target -Destination $backupTarget -Force
            }

            Copy-Item -LiteralPath $a.source -Destination $a.target -Force

            $srcHash=(Hash $a.source).ToUpperInvariant()
            $dstHash=(Hash $a.target).ToUpperInvariant()
            if($srcHash -ne $dstHash){ throw "SHA-256 verification failed after copy." }

            $a.status='applied'
            $a.sha256=$srcHash
            $applied++
        }
        catch {
            $a.status='failed'
            $a.error=$_.Exception.Message
            $skipped++
        }
    }

    $jsonPath = Join-Path $ReportRoot 'SAFE-MIGRATION-ACTIONS.json'
    $txtPath = Join-Path $ReportRoot 'SAFE-MIGRATION-ACTIONS.txt'
    [ordered]@{
        schemaVersion='M1.7.1'
        source=$Source
        sourceModified=$false
        deploymentRoot=$deployRoot
        backup=$backupRoot
        applied=$applied
        failed=$skipped
        actions=@($actions)
    } | ConvertTo-Json -Depth 10 | Set-Content -LiteralPath $jsonPath -Encoding UTF8

    $lines = New-Object System.Collections.ArrayList
    foreach($line in @(
        'RHIZOME PUBLISHER 0.8 - MIGRATOR M1.7.1',
        'SAFE MIGRATION ACTIONS',
        '=====================================',
        '',
        "Source: $Source",
        'Source modified: NO',
        "Deployment root: $deployRoot",
        "Backup: $backupRoot",
        '',
        "Applied: $applied",
        "Failed: $skipped",
        ''
    )){ [void]$lines.Add($line) }

    foreach($a in @($actions)) {
        [void]$lines.Add("[$($a.status.ToUpperInvariant())] $($a.requirementId) | $($a.sourcePath)")
        [void]$lines.Add("  Reason: $($a.reason)")
        [void]$lines.Add("  Target: $($a.target)")
        if($a.sha256){ [void]$lines.Add("  SHA256: $($a.sha256)") }
        if($a.error){ [void]$lines.Add("  Error: $($a.error)") }
        [void]$lines.Add('')
    }
    @($lines) | Set-Content -LiteralPath $txtPath -Encoding UTF8

    return [pscustomobject]@{
        applied=$applied
        skipped=$skipped
        actions=@($actions)
        backup=$backupRoot
        report=$txtPath
    }
}


function Get-SitemapUrls([string]$Path) {
    if(-not (Test-Path -LiteralPath $Path -PathType Leaf)){ return @() }
    try {
        [xml]$xml = Get-Content -LiteralPath $Path -Raw -ErrorAction Stop
        $nodes = @($xml.SelectNodes("//*[local-name()='loc']"))
        return @($nodes | ForEach-Object { ([string]$_.InnerText).Trim() } | Where-Object {$_})
    } catch {
        return @()
    }
}

function Get-UrlPath([string]$Url) {
    try {
        $u=[Uri]$Url
        return [Uri]::UnescapeDataString($u.AbsolutePath)
    } catch {
        if($Url.StartsWith('/')){ return $Url }
        return '/' + $Url.TrimStart('/')
    }
}

function Test-PublicUrlInDeploy([string]$DeployRoot,[string]$Url) {
    $path=(Get-UrlPath $Url)
    $rel=$path.TrimStart('/').Replace('/','\')
    if([string]::IsNullOrWhiteSpace($rel)) {
        return [pscustomobject]@{exists=(Test-Path -LiteralPath (Join-Path $DeployRoot 'index.html') -PathType Leaf); target='index.html'}
    }

    $candidates=New-Object System.Collections.ArrayList
    [void]$candidates.Add($rel)

    $ext=[IO.Path]::GetExtension($rel)
    if([string]::IsNullOrWhiteSpace($ext)) {
        [void]$candidates.Add(($rel.TrimEnd('\') + '\index.html'))
        [void]$candidates.Add(($rel + '.html'))
    } elseif($ext -eq '.php') {
        $stem=[IO.Path]::ChangeExtension($rel,$null).TrimEnd('.')
        [void]$candidates.Add(($stem.TrimEnd('\') + '\index.html'))
        [void]$candidates.Add(($stem + '.html'))
    }

    foreach($c in @($candidates)) {
        $p=Join-Path $DeployRoot $c
        if(Test-Path -LiteralPath $p -PathType Leaf) {
            return [pscustomobject]@{exists=$true; target=$c}
        }
    }
    return [pscustomobject]@{exists=$false; target=$null}
}

function Write-SitemapFile([string]$Path,$Urls) {
    $settings = New-Object System.Xml.XmlWriterSettings
    $settings.Indent = $true
    $settings.Encoding = New-Object System.Text.UTF8Encoding($false)
    $writer = [System.Xml.XmlWriter]::Create($Path,$settings)
    try {
        $writer.WriteStartDocument()
        $writer.WriteStartElement('urlset','http://www.sitemaps.org/schemas/sitemap/0.9')
        foreach($url in @($Urls | Sort-Object -Unique)) {
            $writer.WriteStartElement('url')
            $writer.WriteElementString('loc',[string]$url)
            $writer.WriteEndElement()
        }
        $writer.WriteEndElement()
        $writer.WriteEndDocument()
    } finally {
        $writer.Dispose()
    }
}

function Invoke-UrlAndSitemapParity([string]$Source,[string]$EngineRoot,[string]$ReportRoot) {
    $projectRoot = Join-Path $EngineRoot 'projects\WOW-Migration'
    $deployRoot = Join-Path $projectRoot 'dist\deploy\public'
    $legacyPages = Join-Path $Source 'pages-sitemap.xml'
    $legacyDocs = Join-Path $Source 'documents-sitemap.xml'
    $targetMaster = Join-Path $deployRoot 'sitemap.xml'

    $pageUrls=@(Get-SitemapUrls $legacyPages)
    $docUrls=@(Get-SitemapUrls $legacyDocs)
    $masterUrls=@(Get-SitemapUrls $targetMaster)

    $pageResults=New-Object System.Collections.ArrayList
    $docResults=New-Object System.Collections.ArrayList

    foreach($u in $pageUrls) {
        $t=Test-PublicUrlInDeploy -DeployRoot $deployRoot -Url $u
        [void]$pageResults.Add([ordered]@{url=$u; exists=$t.exists; target=$t.target})
    }

    foreach($u in $docUrls) {
        $t=Test-PublicUrlInDeploy -DeployRoot $deployRoot -Url $u

        # Safe compatibility restore for legacy document/download URLs:
        # if the source URL points to a real file under the migration source,
        # copy that exact file to the same public path when missing.
        if(-not $t.exists) {
            $rel=(Get-UrlPath $u).TrimStart('/').Replace('/','\')
            $srcFile=Join-Path $Source $rel
            $dstFile=Join-Path $deployRoot $rel
            if(Test-Path -LiteralPath $srcFile -PathType Leaf) {
                $parent=Split-Path -Parent $dstFile
                if($parent){New-Item -ItemType Directory -Force -Path $parent | Out-Null}
                Copy-Item -LiteralPath $srcFile -Destination $dstFile -Force
                $srcHash=(Hash $srcFile).ToUpperInvariant()
                $dstHash=(Hash $dstFile).ToUpperInvariant()
                if($srcHash -eq $dstHash) {
                    $t=[pscustomobject]@{exists=$true;target=$rel}
                }
            }
        }

        [void]$docResults.Add([ordered]@{url=$u; exists=$t.exists; target=$t.target})
    }

    $retainedPages=@($pageResults | Where-Object {$_.exists} | ForEach-Object {$_.url})
    $missingPages=@($pageResults | Where-Object {-not $_.exists} | ForEach-Object {$_.url})
    $retainedDocs=@($docResults | Where-Object {$_.exists} | ForEach-Object {$_.url})
    $missingDocs=@($docResults | Where-Object {-not $_.exists} | ForEach-Object {$_.url})

    if($pageUrls.Count -gt 0) {
        Write-SitemapFile -Path (Join-Path $deployRoot 'pages-sitemap.xml') -Urls $retainedPages
    }
    if($docUrls.Count -gt 0) {
        Write-SitemapFile -Path (Join-Path $deployRoot 'documents-sitemap.xml') -Urls $retainedDocs
    }

    $report=[ordered]@{
        schemaVersion='M1.7.1'
        source=$Source
        sourceModified=$false
        pages=[ordered]@{
            sourceCount=$pageUrls.Count
            retainedCount=$retainedPages.Count
            missingCount=$missingPages.Count
            missing=@($missingPages)
        }
        documents=[ordered]@{
            sourceCount=$docUrls.Count
            retainedCount=$retainedDocs.Count
            missingCount=$missingDocs.Count
            missing=@($missingDocs)
        }
        masterSitemapCount=$masterUrls.Count
    }

    $report | ConvertTo-Json -Depth 10 | Set-Content -LiteralPath (Join-Path $ReportRoot 'URL-PARITY.json') -Encoding UTF8

    $lines=New-Object System.Collections.ArrayList
    foreach($l in @(
        'RHIZOME PUBLISHER 0.8 - MIGRATOR M1.7.1',
        'URL & SITEMAP PARITY',
        '=====================================',
        '',
        "Legacy page URLs: $($pageUrls.Count)",
        "Retained page URLs: $($retainedPages.Count)",
        "Missing page URLs: $($missingPages.Count)",
        '',
        "Legacy document URLs: $($docUrls.Count)",
        "Retained document URLs: $($retainedDocs.Count)",
        "Missing document URLs: $($missingDocs.Count)",
        '',
        "RP master sitemap URLs: $($masterUrls.Count)",
        ''
    )){[void]$lines.Add($l)}

    if($missingPages.Count){
        [void]$lines.Add('MISSING PAGE URLS')
        [void]$lines.Add('-----------------')
        foreach($u in $missingPages){[void]$lines.Add($u)}
        [void]$lines.Add('')
    }
    if($missingDocs.Count){
        [void]$lines.Add('MISSING DOCUMENT URLS')
        [void]$lines.Add('---------------------')
        foreach($u in $missingDocs){[void]$lines.Add($u)}
        [void]$lines.Add('')
    }

    @($lines) | Set-Content -LiteralPath (Join-Path $ReportRoot 'URL-PARITY.txt') -Encoding UTF8
    return [pscustomobject]$report
}



function Get-RelativePathSafe([string]$Base,[string]$FullPath) {
    try {
        $basePath = [IO.Path]::GetFullPath($Base)
        $full = [IO.Path]::GetFullPath($FullPath)
        if(-not $basePath.EndsWith([IO.Path]::DirectorySeparatorChar)) {
            $basePath += [IO.Path]::DirectorySeparatorChar
        }
        $baseUri = New-Object System.Uri($basePath)
        $fullUri = New-Object System.Uri($full)
        $rel = $baseUri.MakeRelativeUri($fullUri).ToString()
        return [Uri]::UnescapeDataString($rel).Replace('/','\')
    } catch {
        return [IO.Path]::GetFileName($FullPath)
    }
}

function Find-MissingUrlTrace([string]$Source,[string]$EngineRoot,[string]$Url) {
    $projectRoot=Join-Path $EngineRoot 'projects\WOW-Migration'
    $deployRoot=Join-Path $projectRoot 'dist\deploy\public'
    $urlPath=(Get-UrlPath $Url).TrimEnd('/')
    $slug=($urlPath -split '/')[-1]

    $sourceMatches=New-Object System.Collections.ArrayList
    $graphMatches=New-Object System.Collections.ArrayList
    $outputMatches=New-Object System.Collections.ArrayList

    # Search likely source files by slug/path and by textual URL reference.
    foreach($f in @(Get-ChildItem -LiteralPath $Source -Recurse -File -ErrorAction SilentlyContinue)) {
        $name=[IO.Path]::GetFileNameWithoutExtension($f.Name)
        $rel=Get-RelativePathSafe $Source $f.FullName
        if($name -eq $slug -or $rel.Replace('\','/').ToLowerInvariant().Contains($slug.ToLowerInvariant())) {
            [void]$sourceMatches.Add([ordered]@{path=$rel; reason='filename/path match'})
        }
    }

    # Inspect canonical graph.json without assuming one exact schema.
    $graphPath=Join-Path $projectRoot 'graph.json'
    if(Test-Path -LiteralPath $graphPath -PathType Leaf) {
        try {
            $raw=Get-Content -LiteralPath $graphPath -Raw
            $graph=$raw | ConvertFrom-Json
            $objects=New-Object System.Collections.ArrayList
            function Walk-Graph($x) {
                if($null -eq $x){return}
                if($x -is [System.Collections.IEnumerable] -and -not ($x -is [string]) -and -not ($x -is [pscustomobject])) {
                    foreach($i in $x){Walk-Graph $i}; return
                }
                if($x -is [pscustomobject]) {
                    $blob=($x | ConvertTo-Json -Depth 5 -Compress)
                    if($blob.ToLowerInvariant().Contains($slug.ToLowerInvariant()) -or $blob.ToLowerInvariant().Contains($urlPath.ToLowerInvariant())) {
                        [void]$graphMatches.Add($x)
                    }
                    foreach($p in $x.PSObject.Properties){Walk-Graph $p.Value}
                }
            }
            Walk-Graph $graph
        } catch {}
    }

    # Search output for slug-like alternatives.
    foreach($f in @(Get-ChildItem -LiteralPath $deployRoot -Recurse -File -ErrorAction SilentlyContinue)) {
        $rel=Get-RelativePathSafe $deployRoot $f.FullName
        if($rel.ToLowerInvariant().Contains($slug.ToLowerInvariant())) {
            [void]$outputMatches.Add($rel)
        }
    }

    # Infer a concise graph status/URL/title snapshot.
    $graphSummary=New-Object System.Collections.ArrayList
    foreach($g in @($graphMatches | Select-Object -First 10)) {
        $o=[ordered]@{}
        foreach($key in @('id','title','name','slug','url','path','status','page','publish','published','visibility','navigation')) {
            $p=$g.PSObject.Properties[$key]
            if($p){$o[$key]=$p.Value}
        }
        if($o.Count -eq 0){$o['raw']=($g | ConvertTo-Json -Depth 3 -Compress)}
        [void]$graphSummary.Add($o)
    }

    return [ordered]@{
        url=$Url
        path=$urlPath
        slug=$slug
        sourceMatches=@($sourceMatches | Select-Object -First 20)
        graphMatches=@($graphSummary)
        outputMatches=@($outputMatches | Select-Object -First 20)
    }
}

function Write-MissingUrlTraceReport([string]$Source,[string]$EngineRoot,[string]$ReportRoot,$UrlParity) {
    $missing=@()
    if($UrlParity.pages -and $UrlParity.pages.missing){$missing += @($UrlParity.pages.missing)}
    if($UrlParity.documents -and $UrlParity.documents.missing){$missing += @($UrlParity.documents.missing)}
    $traces=New-Object System.Collections.ArrayList
    foreach($u in @($missing | Sort-Object -Unique)) {
        [void]$traces.Add((Find-MissingUrlTrace -Source $Source -EngineRoot $EngineRoot -Url $u))
    }

    [ordered]@{
        schemaVersion='M1.7.1'
        source=$Source
        sourceModified=$false
        missingUrlCount=$traces.Count
        traces=@($traces)
    } | ConvertTo-Json -Depth 12 | Set-Content -LiteralPath (Join-Path $ReportRoot 'MISSING-URL-TRACE.json') -Encoding UTF8

    $lines=New-Object System.Collections.ArrayList
    foreach($l in @(
        'RHIZOME PUBLISHER 0.8 - MIGRATOR M1.7.1',
        'MISSING URL TRACE',
        '=====================================',
        '',
        "Missing URLs traced: $($traces.Count)",
        ''
    )){[void]$lines.Add($l)}

    foreach($t in @($traces)) {
        [void]$lines.Add("URL: $($t.url)")
        [void]$lines.Add("Slug: $($t.slug)")
        [void]$lines.Add("Source matches: $(@($t.sourceMatches).Count)")
        foreach($m in @($t.sourceMatches)){[void]$lines.Add("  - $($m.path) [$($m.reason)]")}
        [void]$lines.Add("Graph matches: $(@($t.graphMatches).Count)")
        foreach($g in @($t.graphMatches)){[void]$lines.Add("  - " + (($g | ConvertTo-Json -Compress -Depth 4)))}
        [void]$lines.Add("Output matches: $(@($t.outputMatches).Count)")
        foreach($m in @($t.outputMatches)){[void]$lines.Add("  - $m")}
        [void]$lines.Add('')
    }
    @($lines) | Set-Content -LiteralPath (Join-Path $ReportRoot 'MISSING-URL-TRACE.txt') -Encoding UTF8
    return @($traces)
}


function Get-NormalizedUrlPathSafe([string]$Value) {
    if([string]::IsNullOrWhiteSpace($Value)){ return '' }
    $s=$Value.Trim()
    try {
        if($s -match '^[a-zA-Z][a-zA-Z0-9+.-]*://') {
            $u=[Uri]$s
            $p=[Uri]::UnescapeDataString($u.AbsolutePath)
        } else {
            $p=$s
            $q=$p.IndexOf('?'); if($q -ge 0){$p=$p.Substring(0,$q)}
            $h=$p.IndexOf('#'); if($h -ge 0){$p=$p.Substring(0,$h)}
            if(-not $p.StartsWith('/')){$p='/' + $p}
            $p=[Uri]::UnescapeDataString($p)
        }
    } catch {
        $p=$s
        if(-not $p.StartsWith('/')){$p='/' + $p}
    }
    if($p.Length -gt 1){$p=$p.TrimEnd('/')}
    return $p.ToLowerInvariant()
}

function Invoke-PublicationStatusReconciliation([string]$Source,[string]$EngineRoot,[string]$ReportRoot) {
    $projectRoot=Join-Path $EngineRoot 'projects\WOW-Migration'
    $graphPath=Join-Path $projectRoot 'graph.json'
    $legacySitemap=Join-Path $Source 'pages-sitemap.xml'
    $result=[ordered]@{checked=0; conflicts=0; corrected=0; unchanged=0; backup=$null; buildRequired=$false; items=@()}

    if(-not (Test-Path -LiteralPath $graphPath -PathType Leaf) -or -not (Test-Path -LiteralPath $legacySitemap -PathType Leaf)) {
        return [pscustomobject]$result
    }

    $legacyPaths=@(Get-SitemapUrls $legacySitemap | ForEach-Object { Get-NormalizedUrlPathSafe $_ } | Where-Object {$_} | Sort-Object -Unique)
    $legacySet=@{}
    foreach($p in $legacyPaths){ if($p){$legacySet[$p]=$true} }

    try { $graph=Get-Content -LiteralPath $graphPath -Raw -Encoding UTF8 | ConvertFrom-Json }
    catch { return [pscustomobject]$result }

    $changes=New-Object System.Collections.ArrayList
    foreach($n in @($graph.nodes)) {
        if(-not $n.url){continue}
        $path=Get-NormalizedUrlPathSafe ([string]$n.url)
        if(-not $path -or -not $legacySet.ContainsKey($path)){continue}
        $result.checked++

        $pageDefined=$true
        if($n.PSObject.Properties['pageDefined']){$pageDefined=[bool]$n.pageDefined}
        elseif($n.PSObject.Properties['page']){$pageDefined=([string]$n.page).ToLowerInvariant() -ne 'no'}
        if(-not $pageDefined){continue}

        $isPublished=$false
        if($n.PSObject.Properties['published']){$isPublished=[bool]$n.published}
        elseif($n.PSObject.Properties['status']){$isPublished=([string]$n.status).ToLowerInvariant() -eq 'published'}
        if($isPublished){$result.unchanged++; continue}

        $result.conflicts++
        $sourceMatch=$false
        $slug=($path -split '/')[-1]
        $candidate=Join-Path $Source (($path.TrimStart('/').Replace('/','\')) + '.php')
        if(Test-Path -LiteralPath $candidate -PathType Leaf){$sourceMatch=$true}
        if(-not $sourceMatch){
            $sourceMatch=@(Get-ChildItem -LiteralPath $Source -Recurse -File -ErrorAction SilentlyContinue | Where-Object {$_.BaseName -eq $slug}).Count -gt 0
        }

        # A URL in the legacy public sitemap is strong evidence that the page was public.
        # Require a page definition and a matching legacy source artifact before correcting automatically.
        if($sourceMatch) {
            if($n.PSObject.Properties['published']){$n.published=$true}else{$n|Add-Member -NotePropertyName published -NotePropertyValue $true}
            if($n.PSObject.Properties['status']){$n.status='published'}else{$n|Add-Member -NotePropertyName status -NotePropertyValue 'published'}
            [void]$changes.Add([ordered]@{url=$path; title=[string]$n.title; action='published'; evidence='legacy pages-sitemap + pageDefined + matching source artifact'})
            $result.corrected++
        } else {
            [void]$changes.Add([ordered]@{url=$path; title=[string]$n.title; action='review'; evidence='legacy pages-sitemap + pageDefined, but no matching source artifact found'})
        }
    }

    if($result.corrected -gt 0) {
        $backupDir=Join-Path $projectRoot ('storage\rp\migration-status-backups\' + (Get-Date -Format 'yyyyMMdd-HHmmss'))
        New-Item -ItemType Directory -Path $backupDir -Force | Out-Null
        $backupPath=Join-Path $backupDir 'graph.json'
        Copy-Item -LiteralPath $graphPath -Destination $backupPath -Force
        $tmp=Join-Path $projectRoot 'graph.json.m16.tmp'
        try {
            $graph | ConvertTo-Json -Depth 30 | Set-Content -LiteralPath $tmp -Encoding UTF8
            $null=Get-Content -LiteralPath $tmp -Raw -Encoding UTF8 | ConvertFrom-Json
            Move-Item -LiteralPath $tmp -Destination $graphPath -Force
            $result.backup=$backupPath
            $result.buildRequired=$true
        } catch {
            Copy-Item -LiteralPath $backupPath -Destination $graphPath -Force -ErrorAction SilentlyContinue
            Remove-Item -LiteralPath $tmp -Force -ErrorAction SilentlyContinue
            throw "Publication-status reconciliation failed; graph.json was restored. $($_.Exception.Message)"
        }
    }
    $result.items=@($changes)

    [ordered]@{schemaVersion='M1.7.1'; sourceModified=$false; projectGraph=$graphPath; result=$result} |
        ConvertTo-Json -Depth 10 | Set-Content -LiteralPath (Join-Path $ReportRoot 'PUBLICATION-STATUS-RECONCILIATION.json') -Encoding UTF8
    $lines=@(
        'RHIZOME PUBLISHER 0.8 - MIGRATOR M1.7.1',
        'PUBLICATION STATUS RECONCILIATION',
        '=================================',
        '',
        "Legacy public graph nodes checked: $($result.checked)",
        "Publication conflicts found: $($result.conflicts)",
        "Safely corrected: $($result.corrected)",
        "Build required: $($result.buildRequired)",
        "Source modified: NO",
        ''
    )
    foreach($i in @($changes)){$lines += "[$($i.action.ToUpperInvariant())] $($i.url) | $($i.title) | $($i.evidence)"}
    if($result.backup){$lines += ''; $lines += "Backup: $($result.backup)"}
    $lines | Set-Content -LiteralPath (Join-Path $ReportRoot 'PUBLICATION-STATUS-RECONCILIATION.txt') -Encoding UTF8
    return [pscustomobject]$result
}

function Compare-SitemapParity([string]$SourcePath,[string]$TargetPath) {
    $src=@(Get-SitemapUrls $SourcePath | ForEach-Object {Get-UrlPath $_} | Sort-Object -Unique)
    $dst=@(Get-SitemapUrls $TargetPath | ForEach-Object {Get-UrlPath $_} | Sort-Object -Unique)

    if($src.Count -eq 0 -and $dst.Count -eq 0){
        return [pscustomobject]@{status='pending'; detail='No comparable URL set was found.'; missing=@(); extra=@()}
    }
    $missing=@($src | Where-Object {$_ -notin $dst})
    $extra=@($dst | Where-Object {$_ -notin $src})
    if($missing.Count -eq 0){
        return [pscustomobject]@{
            status='pass'
            detail="All $($src.Count) legacy sitemap URLs are present in the RP-generated sitemap."
            missing=@()
            extra=@($extra)
        }
    }
    return [pscustomobject]@{
        status='partial'
        detail="$($src.Count-$missing.Count) of $($src.Count) legacy sitemap URLs are present; $($missing.Count) are missing."
        missing=@($missing)
        extra=@($extra)
    }
}


function Get-M17UrlSetFromText([string]$Path) {
    if(-not (Test-Path -LiteralPath $Path -PathType Leaf)){ return @() }
    $txt=Get-TextSafe $Path
    $urls=New-Object System.Collections.ArrayList
    foreach($m in [regex]::Matches($txt,'(?i)https?://[^\s<>"'']+')) {
        $u=$m.Value.TrimEnd('.',',',';',')',']')
        try {
            $uri=[Uri]$u
            $p=$uri.AbsolutePath
            if([string]::IsNullOrWhiteSpace($p)){$p='/'}
            if($p.Length -gt 1){$p=$p.TrimEnd('/')}
            [void]$urls.Add($p.ToLowerInvariant())
        } catch {}
    }
    return @($urls | Sort-Object -Unique)
}

function Get-M17RobotsRules([string]$Path) {
    if(-not (Test-Path -LiteralPath $Path -PathType Leaf)){ return @() }
    $rules=New-Object System.Collections.ArrayList
    foreach($line in (Get-TextSafe $Path -split "`r?`n")) {
        $x=($line -replace '#.*$','').Trim()
        if($x -match '^(?i)(user-agent|allow|disallow|crawl-delay)\s*:'){
            [void]$rules.Add(($x -replace '\s+',' ').ToLowerInvariant())
        }
    }
    return @($rules | Sort-Object -Unique)
}

function Invoke-M17SemanticParity([string]$Source,[string]$EngineRoot,[string]$ReportRoot,$ParityResults) {
    $projectRoot=Join-Path $EngineRoot 'projects\WOW-Migration'
    $public=Join-Path $projectRoot 'dist\deploy\public'
    $promoted=New-Object System.Collections.ArrayList
    $checked=New-Object System.Collections.ArrayList

    foreach($r in @($ParityResults)) {
        if($r.status -eq 'pass'){ continue }
        $name=[IO.Path]::GetFileName([string]$r.sourcePath).ToLowerInvariant()
        $src=Join-Path $Source ([string]$r.sourcePath)
        $dst=Join-Path $public ([string]$r.sourcePath)

        if($name -eq 'sitemap.xml' -and (Test-Path -LiteralPath $src) -and (Test-Path -LiteralPath $dst)) {
            $cmp=Compare-SitemapParity -SourcePath $src -TargetPath $dst
            [void]$checked.Add("MR-019 sitemap.xml: $($cmp.detail)")
            if($cmp.status -eq 'pass'){
                $r.status='pass'; $r.detail=$cmp.detail
                $r.evidence=@($r.evidence)+@("M1.7.1 semantic URL-set comparison: legacy URLs are covered by RP sitemap.")
                [void]$promoted.Add($r.id)
            }
        }
        elseif($name -eq 'robots.txt' -and (Test-Path -LiteralPath $src) -and (Test-Path -LiteralPath $dst)) {
            $a=@(Get-M17RobotsRules $src); $b=@(Get-M17RobotsRules $dst)
            $missing=@($a | Where-Object {$_ -notin $b})
            [void]$checked.Add("MR-018 robots.txt: legacy rules=$($a.Count); missing in RP=$($missing.Count)")
            if($a.Count -gt 0 -and $missing.Count -eq 0){
                $r.status='pass'; $r.detail='All legacy access/crawl directives are present in the RP-generated robots.txt.'
                $r.evidence=@($r.evidence)+@("M1.7.1 normalized robots directives: $($a.Count)/$($a.Count) retained.")
                [void]$promoted.Add($r.id)
            } elseif($missing.Count -gt 0) {
                $r.evidence=@($r.evidence)+@("M1.7.1 missing robots directive sample(s): "+(@($missing|Select-Object -First 5)-join '; '))
            }
        }
        elseif($name -in @('llms.txt','llms-full.txt') -and (Test-Path -LiteralPath $src) -and (Test-Path -LiteralPath $dst)) {
            $a=@(Get-M17UrlSetFromText $src); $b=@(Get-M17UrlSetFromText $dst)
            $missing=@($a | Where-Object {$_ -notin $b})
            [void]$checked.Add("$($r.id) ${name}: legacy URL paths=$($a.Count); missing in RP=$($missing.Count)")
            if($a.Count -gt 0 -and $missing.Count -eq 0){
                $r.status='pass'; $r.detail="All legacy URL references found in '$name' are represented in the RP-generated replacement."
                $r.evidence=@($r.evidence)+@("M1.7.1 semantic URL-reference coverage: $($a.Count)/$($a.Count).")
                [void]$promoted.Add($r.id)
            } elseif($a.Count -eq 0) {
                $r.evidence=@($r.evidence)+@("M1.7.1 found no legacy absolute URL set to compare safely; status was not promoted.")
            } else {
                $r.evidence=@($r.evidence)+@("M1.7.1 missing URL path sample(s): "+(@($missing|Select-Object -First 8)-join ', '))
            }
        }
    }

    $obj=[ordered]@{
        schemaVersion='M1.7.1'; sourceModified=$false; checked=@($checked);
        promotedToPass=@($promoted); promotedCount=$promoted.Count;
        note='M1.7 promotes only requirements for which semantic evidence is sufficient. Unproven items remain PARTIAL/PENDING.'
    }
    $obj | ConvertTo-Json -Depth 8 | Set-Content -LiteralPath (Join-Path $ReportRoot 'SEMANTIC-PARITY.json') -Encoding UTF8
    @(
        'RHIZOME PUBLISHER 0.8 - MIGRATOR M1.7.1',
        'SEMANTIC PARITY ENGINE',
        '======================',
        '',
        "Promoted to PASS: $($promoted.Count)",
        "Requirements: $(@($promoted) -join ', ')",
        '',
        'Checks:'
    ) + @($checked | ForEach-Object {" - $_"}) |
        Set-Content -LiteralPath (Join-Path $ReportRoot 'SEMANTIC-PARITY.txt') -Encoding UTF8

    return [pscustomobject]@{parity=@($ParityResults);promoted=$promoted.Count;ids=@($promoted)}
}


function Write-MigrationRequirementsReport([string]$Source,[string]$EngineRoot,[string]$ReportRoot,$Requirements,$ParityResults) {
    $counts=[ordered]@{
        requirements=@($ParityResults).Count
        pass=@($ParityResults | Where-Object {$_.status -eq 'pass'}).Count
        partial=@($ParityResults | Where-Object {$_.status -eq 'partial'}).Count
        pending=@($ParityResults | Where-Object {$_.status -eq 'pending'}).Count
        fail=@($ParityResults | Where-Object {$_.status -eq 'fail'}).Count
    }
    $deploymentReady = ($counts.fail -eq 0 -and $counts.partial -eq 0 -and $counts.pending -eq 0)

    $obj=[ordered]@{
        schemaVersion='M1.7.1'
        rpProductVersion='0.8'
        stage='migration-requirements-parity'
        sourceRoot=$Source
        sourceModified=$false
        generatedAt=(Get-Date).ToString('o')
        deploymentReady=$deploymentReady
        counts=$counts
        requirements=@($ParityResults)
    }
    $jsonPath=Join-Path $ReportRoot 'MIGRATION-REQUIREMENTS.json'
    $txtPath=Join-Path $ReportRoot 'MIGRATION-REQUIREMENTS.txt'
    $obj | ConvertTo-Json -Depth 14 | Set-Content -LiteralPath $jsonPath -Encoding UTF8

    $lines=New-Object System.Collections.ArrayList
    foreach($x in @('RHIZOME PUBLISHER 0.8 - MIGRATOR M1.7.1','MIGRATION REQUIREMENTS & PARITY CHECK','=====================================','',"Source: $Source",'Source modified: NO',"Deployment ready: $deploymentReady",'','REQUIREMENTS','------------')){[void]$lines.Add($x)}
    foreach($r in @($ParityResults)) {
        [void]$lines.Add("[$($r.status.ToUpperInvariant())] $($r.id) | $($r.category) | $($r.sourcePath)")
        [void]$lines.Add("  Requirement: $($r.requirement)")
        [void]$lines.Add("  Check: $($r.verification)")
        [void]$lines.Add("  Result: $($r.detail)")
        foreach($e in @($r.evidence)){[void]$lines.Add("  Evidence: $e")}
        [void]$lines.Add('')
    }
    [void]$lines.Add('COUNTS');[void]$lines.Add('------')
    foreach($p in $counts.GetEnumerator()){[void]$lines.Add(("{0}: {1}" -f $p.Key,$p.Value))}
    [void]$lines.Add('')
    [void]$lines.Add('DEPLOYMENT GATE')
    [void]$lines.Add('---------------')
    if($deploymentReady) {
        [void]$lines.Add('PASS: every migration requirement has verified parity evidence.')
    } else {
        [void]$lines.Add('BLOCKED: RP may not declare this migration deployment-ready while FAIL, PARTIAL, or PENDING requirements remain.')
    }
    [void]$lines.Add('A PARTIAL result means RP found a plausible replacement, relocation, or canonical target, not that functional or semantic parity has been proven.","PASS may also mean an item was proven to be source/development evidence that does not belong in public deployment.')
    $lines | Set-Content -LiteralPath $txtPath -Encoding UTF8
    return [pscustomobject]@{json=$jsonPath;txt=$txtPath;counts=$counts;deploymentReady=$deploymentReady}
}

function Get-NoteBody([string]$Path) {
    if (-not (Test-Path -LiteralPath $Path)) { return '' }
    $txt = Get-TextSafe $Path
    # WOW Notes commonly contain URL + META block. Preserve only body after closing META delimiter.
    $parts = [regex]::Split($txt, '(?m)^---\s*$')
    if ($parts.Count -ge 3) { return ($parts[2..($parts.Count-1)] -join "`n---`n").Trim() }
    return ''
}

function Test-TrivialMigratedContent([string]$Value) {
    $v = ([string]$Value).Trim()
    return ([string]::IsNullOrWhiteSpace($v) -or $v -in @('---','<br>','<br/>','<br />'))
}
function Get-WowWrapperPath([string]$Source,[string]$Url) {
    if ([string]::IsNullOrWhiteSpace($Url)) { return $null }
    if ($Url -eq '/') { return Join-Path $Source 'index.php' }
    $p = $Url.Trim('/')
    if ($Url.EndsWith('/')) { $p = $p + '/index.php' } else { $p = $p + '.php' }
    return Join-Path $Source ($p.Replace('/','\'))
}
function Get-WowPageSection([string]$Path) {
    if (-not (Test-Path -LiteralPath $Path -PathType Leaf)) {
        return [pscustomobject]@{ status='missing'; content=''; includesRemoved=0 }
    }
    $txt = Get-TextSafe $Path
    $m = [regex]::Match($txt, '(?is)<section\b[^>]*class=["''][^"'']*\bpage-section\b[^"'']*["''][^>]*>(.*?)</section\s*>')
    if (-not $m.Success) {
        return [pscustomobject]@{ status='no-section'; content=''; includesRemoved=0 }
    }
    $inner = $m.Groups[1].Value.Trim()
    $phpTags = @([regex]::Matches($inner, '(?is)<\?(?:php|=).*?\?>'))
    if ($phpTags.Count -eq 0) {
        return [pscustomobject]@{ status='static'; content=$inner; includesRemoved=0 }
    }
    foreach($tag in $phpTags) {
        if ($tag.Value -notmatch '(?is)^<\?php\s*(?:require|require_once|include|include_once)\b.*;\s*\?>$') {
            return [pscustomobject]@{ status='dynamic'; content=''; includesRemoved=0 }
        }
    }
    $clean = [regex]::Replace($inner, '(?is)<\?php\s*(?:require|require_once|include|include_once)\b.*?;\s*\?>', '').Trim()
    return [pscustomobject]@{ status='includes-only'; content=$clean; includesRemoved=$phpTags.Count }
}
function Invoke-WowContentMigration([string]$Root,[string]$Source,[string]$ProjectId,[string]$ReportRoot) {
    $target = Join-Path (Join-Path $Root 'projects') $ProjectId
    $graphPath = Join-Path $target 'graph.json'
    $projectPath = Join-Path $target 'project.json'
    $manifestPath = Join-Path $target 'MIGRATION-MANIFEST.json'
    foreach($required in @($target,$graphPath,$projectPath,$manifestPath)) {
        if (-not (Test-Path -LiteralPath $required)) { throw "Required migrated project item not found: $required" }
    }

    $manifest = Get-Content -LiteralPath $manifestPath -Raw -Encoding UTF8 | ConvertFrom-Json
    $manifestSource = [string]$manifest.sourceRoot
    if ([string]::IsNullOrWhiteSpace($manifestSource)) { throw 'Migration manifest has no sourceRoot. Nothing changed.' }
    $sourceResolved = (Resolve-Path -LiteralPath $Source).Path.TrimEnd('\')
    $manifestResolved = (Resolve-Path -LiteralPath $manifestSource).Path.TrimEnd('\')
    if (-not $sourceResolved.Equals($manifestResolved,[System.StringComparison]::OrdinalIgnoreCase)) {
        throw "Selected source does not match the source recorded for WOW-Migration.`nRecorded: $manifestResolved`nSelected: $sourceResolved`nNothing changed."
    }

    $graph = Get-Content -LiteralPath $graphPath -Raw -Encoding UTF8 | ConvertFrom-Json
    if ([string]$graph.site.id -ne $ProjectId) { throw "Unexpected graph site id. Expected $ProjectId. Nothing changed." }

    $analysis = New-Object System.Collections.ArrayList
    $counts = [ordered]@{ pages=0; static=0; includesOnly=0; dynamic=0; noSection=0; missing=0; preserveNotes=0; alreadyImported=0; readyToImport=0 }
    foreach($n in @($graph.nodes)) {
        if (-not [bool]$n.pageDefined -or [string]::IsNullOrWhiteSpace([string]$n.url)) { continue }
        $counts.pages++
        $wrapperPath = Get-WowWrapperPath -Source $Source -Url ([string]$n.url)
        $x = Get-WowPageSection -Path $wrapperPath
        switch($x.status) {
            'static' { $counts.static++ }
            'includes-only' { $counts.includesOnly++ }
            'dynamic' { $counts.dynamic++ }
            'no-section' { $counts.noSection++ }
            'missing' { $counts.missing++ }
        }
        $alreadyImported = ([string]$n.contentSource -eq 'wow-page-section')
        if ($alreadyImported) { $counts.alreadyImported++ }
        $preserve = (-not $alreadyImported) -and (-not (Test-TrivialMigratedContent ([string]$n.content)))
        if ($preserve) { $counts.preserveNotes++ }
        $ready = (($x.status -eq 'static' -or $x.status -eq 'includes-only') -and -not $preserve -and -not $alreadyImported)
        if ($ready) { $counts.readyToImport++ }
        $wrapperRel = $wrapperPath
        $sourcePrefix = $Source.TrimEnd('\') + '\'
        if ($wrapperPath.StartsWith($sourcePrefix,[System.StringComparison]::OrdinalIgnoreCase)) { $wrapperRel = $wrapperPath.Substring($sourcePrefix.Length).Replace('\','/') }
        [void]$analysis.Add([ordered]@{
            nodeId=$n.id; title=$n.title; url=$n.url; wrapper=$wrapperRel;
            status=$x.status; preserveExistingContent=$preserve; alreadyImported=$alreadyImported; readyToImport=$ready; includesRemoved=$x.includesRemoved
        })
    }

    $contentAnalysis = [ordered]@{
        schemaVersion='0.4'; projectId=$ProjectId; sourceRoot=$Source; sourceModified=$false; projectModified=$false;
        mode='content-migration-analysis'; counts=$counts; pages=@($analysis);
        policy=@(
            'Import only the inner HTML of <section class="page-section">.',
            'Strip only standalone PHP require/include component calls inside page-section.',
            'Do not evaluate or copy PHP runtime code.',
            'Preserve substantive content already imported from TheBrain Notes.',
            'Skip dynamic page sections and special homepage rendering for manual/theme conversion.'
        )
    }
    $contentAnalysisPath = Join-Path $ReportRoot 'content-migration-analysis.json'
    $contentAnalysis | ConvertTo-Json -Depth 10 | Set-Content -LiteralPath $contentAnalysisPath -Encoding UTF8

    $summary = "Content analysis for WOW-Migration completed.`n`nPages: $($counts.pages)`nReady to import: $($counts.readyToImport)`nExisting Note bodies preserved: $($counts.preserveNotes)`nAlready imported wrappers: $($counts.alreadyImported)`nDynamic pages skipped: $($counts.dynamic)`nSpecial/no page-section: $($counts.noSection)`nMissing wrappers: $($counts.missing)`n`nSource remains READ-ONLY.`n`nApply this content migration to the separate WOW-Migration project now?"
    $answer = Show-RpMessage $summary 'Rhizome Publisher - Migrator v0.4' 'YesNo' 'Question'
    if ($answer -ne [System.Windows.Forms.DialogResult]::Yes) { return [pscustomobject]@{ applied=$false; target=$target; counts=$counts } }

    $stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
    $backupDir = Join-Path $Root "storage\migration-backups\$ProjectId\v0.4-$stamp"
    New-Item -ItemType Directory -Force -Path $backupDir | Out-Null
    Copy-Item -LiteralPath $graphPath -Destination (Join-Path $backupDir 'graph.json') -Force
    Copy-Item -LiteralPath $manifestPath -Destination (Join-Path $backupDir 'MIGRATION-MANIFEST.json') -Force

    $originalNodeCount = @($graph.nodes).Count
    $originalRelationCount = @($graph.relations).Count
    $updated = 0
    try {
        foreach($n in @($graph.nodes)) {
            if (-not [bool]$n.pageDefined -or [string]::IsNullOrWhiteSpace([string]$n.url)) { continue }
            if ([string]$n.contentSource -eq 'wow-page-section') { continue }
            if (-not (Test-TrivialMigratedContent ([string]$n.content))) {
                if ($n.PSObject.Properties['contentFormat']) { $n.contentFormat='markdown' } else { $n | Add-Member -NotePropertyName contentFormat -NotePropertyValue 'markdown' }
                if ($n.PSObject.Properties['contentSource']) { $n.contentSource='brain-note' } else { $n | Add-Member -NotePropertyName contentSource -NotePropertyValue 'brain-note' }
                continue
            }
            $wrapperPath = Get-WowWrapperPath -Source $Source -Url ([string]$n.url)
            $x = Get-WowPageSection -Path $wrapperPath
            if ($x.status -ne 'static' -and $x.status -ne 'includes-only') { continue }
            $n.content = [string]$x.content
            if ($n.PSObject.Properties['contentFormat']) { $n.contentFormat='html' } else { $n | Add-Member -NotePropertyName contentFormat -NotePropertyValue 'html' }
            if ($n.PSObject.Properties['contentSource']) { $n.contentSource='wow-page-section' } else { $n | Add-Member -NotePropertyName contentSource -NotePropertyValue 'wow-page-section' }
            $updated++
        }

        $tmpGraph = Join-Path $target 'graph.json.v04.tmp'
        $graph | ConvertTo-Json -Depth 12 | Set-Content -LiteralPath $tmpGraph -Encoding UTF8
        $verifyGraph = Get-Content -LiteralPath $tmpGraph -Raw -Encoding UTF8 | ConvertFrom-Json
        if (@($verifyGraph.nodes).Count -ne @($graph.nodes).Count -or @($verifyGraph.relations).Count -ne @($graph.relations).Count) {
            throw 'Temporary graph validation failed.'
        }
        Copy-Item -LiteralPath $tmpGraph -Destination $graphPath -Force
        Remove-Item -LiteralPath $tmpGraph -Force -ErrorAction SilentlyContinue

        $manifest.schemaVersion = '0.4'
        $contentMigration = [ordered]@{
            appliedAt=(Get-Date).ToString('o'); sourceReadOnly=$true; wrappersImported=$updated;
            noteBodiesPreserved=$counts.preserveNotes; dynamicPagesSkipped=$counts.dynamic;
            noSectionSkipped=$counts.noSection; missingWrappers=$counts.missing;
            backup=$backupDir; analysis=$contentAnalysisPath
        }
        if ($manifest.PSObject.Properties['contentMigration']) { $manifest.contentMigration = $contentMigration } else { $manifest | Add-Member -NotePropertyName contentMigration -NotePropertyValue $contentMigration }
        $manifest.limitations = @(
            'Dynamic PHP-driven page sections are not executed or imported; they remain for a later RP feature/theme conversion pass.',
            'The special WOW homepage remains theme work rather than migrated page-section content.',
            'Media references are not copied by this pass; /images completeness must be validated separately.',
            'Special WOW presentation/interaction remains to be replaced by RP core or adapted in the private WOW theme.'
        )
        $manifest | ConvertTo-Json -Depth 10 | Set-Content -LiteralPath $manifestPath -Encoding UTF8
        $post = Get-Content -LiteralPath $graphPath -Raw -Encoding UTF8 | ConvertFrom-Json
        if (@($post.nodes).Count -ne $originalNodeCount -or @($post.relations).Count -ne $originalRelationCount) { throw 'Post-migration graph count validation failed.' }

        $contentAnalysis['projectModified'] = $true
        $contentAnalysis['appliedAt'] = (Get-Date).ToString('o')
        $contentAnalysis['wrappersImported'] = $updated
        $contentAnalysis['backup'] = $backupDir
        $contentAnalysis | ConvertTo-Json -Depth 10 | Set-Content -LiteralPath $contentAnalysisPath -Encoding UTF8
        Copy-Item -LiteralPath $contentAnalysisPath -Destination (Join-Path $target 'CONTENT-MIGRATION-REPORT.json') -Force
        @(
            'RHIZOME PUBLISHER - CONTENT MIGRATION v0.4',
            '=========================================',
            '',
            "Project: $ProjectId",
            "Source: $Source",
            'Source modified: NO',
            "Page wrappers imported: $updated",
            "TheBrain Note bodies preserved: $($counts.preserveNotes)",
            "Dynamic pages skipped: $($counts.dynamic)",
            "Special/no-section pages skipped: $($counts.noSection)",
            "Missing wrappers: $($counts.missing)",
            '',
            'The graph structure, relations and URLs were not changed.',
            'Do not deploy over the live WOW site yet; validate content and theme behaviour first.',
            '',
            "Backup: $backupDir"
        ) | Set-Content -LiteralPath (Join-Path $target 'CONTENT-MIGRATION-REPORT.txt') -Encoding UTF8
        return [pscustomobject]@{ applied=$true; target=$target; counts=$counts; updated=$updated; backup=$backupDir }
    } catch {
        Copy-Item -LiteralPath (Join-Path $backupDir 'graph.json') -Destination $graphPath -Force -ErrorAction SilentlyContinue
        Copy-Item -LiteralPath (Join-Path $backupDir 'MIGRATION-MANIFEST.json') -Destination $manifestPath -Force -ErrorAction SilentlyContinue
        Remove-Item -LiteralPath (Join-Path $target 'graph.json.v04.tmp') -Force -ErrorAction SilentlyContinue
        throw "Content migration failed; previous WOW-Migration graph and manifest restored. $($_.Exception.Message)"
    }
}

function Set-NodeProperty($Node,[string]$Name,$Value) {
    if ($Node.PSObject.Properties[$Name]) { $Node.$Name = $Value }
    else { $Node | Add-Member -NotePropertyName $Name -NotePropertyValue $Value }
}
function Get-StaticPrefixFromPageSection([string]$Path) {
    if (-not (Test-Path -LiteralPath $Path -PathType Leaf)) { return '' }
    $txt = Get-TextSafe $Path
    $m = [regex]::Match($txt, '(?is)<section\b[^>]*class=["''][^"'']*\bpage-section\b[^"'']*["''][^>]*>(.*?)</section\s*>')
    if (-not $m.Success) { return '' }
    $inner = $m.Groups[1].Value
    $php = $inner.IndexOf('<?php')
    if ($php -ge 0) { $inner = $inner.Substring(0,$php) }
    return $inner.Trim()
}
function Invoke-WowSpecialPagesMigration([string]$Root,[string]$Source,[string]$ProjectId,[string]$ReportRoot) {
    $target = Join-Path (Join-Path $Root 'projects') $ProjectId
    $graphPath = Join-Path $target 'graph.json'
    $manifestPath = Join-Path $target 'MIGRATION-MANIFEST.json'
    foreach($required in @($target,$graphPath,$manifestPath)) { if (-not (Test-Path -LiteralPath $required)) { throw "Required migrated project item not found: $required" } }
    $manifest = Get-Content -LiteralPath $manifestPath -Raw -Encoding UTF8 | ConvertFrom-Json
    $sourceResolved = (Resolve-Path -LiteralPath $Source).Path.TrimEnd('\')
    $manifestResolved = (Resolve-Path -LiteralPath ([string]$manifest.sourceRoot)).Path.TrimEnd('\')
    if (-not $sourceResolved.Equals($manifestResolved,[System.StringComparison]::OrdinalIgnoreCase)) { throw "Selected source does not match WOW-Migration source. Nothing changed." }
    $graph = Get-Content -LiteralPath $graphPath -Raw -Encoding UTF8 | ConvertFrom-Json
    $beforeNodes=@($graph.nodes).Count; $beforeRelations=@($graph.relations).Count

    $defs = [ordered]@{
      '/' = [ordered]@{ kind='home'; sourceFile='themes/wow/templates/home.php'; migration='theme-feature'; feature='hero-slideshow'; slides=@('/images/slide-01.webp','/images/slide-07.webp','/images/slide-08.webp','/images/slide-05.webp','/images/slide-04.webp','/images/slide-06.webp','/images/slide-09.webp','/images/slide-00.webp'); primaryAction=[ordered]@{label='Another Way of Seeing';url='/content/'} }
      '/content/reflections/what-remains' = [ordered]@{ kind='reflection'; sourceFile='content/reflections/what-remains.php'; migration='content-plus-feature'; feature='reader-reflections'; contentMode='static-prefix-plus-feature' }
      '/content/reflections/' = [ordered]@{ kind='collection'; sourceFile='content/reflections/index.php'; migration='rp-core-collection'; query=[ordered]@{type='reflection';status='published';sort='feedDate-desc,updated-desc,title-asc'} }
      '/content/resources/downloads' = [ordered]@{ kind='downloads'; sourceFile='content/resources/downloads.php'; migration='structured-page'; feature='downloads-library'; sourceDefinition='php-array'; assetRoot='/documents/' }
      '/content/publications/essays/' = [ordered]@{ kind='collection'; sourceFile='content/publications/essays/index.php'; migration='rp-core-collection'; query=[ordered]@{type='essay';status='published';sort='listing-date-desc,title-asc'} }
      '/content/project/recent-updates' = [ordered]@{ kind='collection'; sourceFile='content/project/recent-updates.php'; migration='rp-core-collection'; query=[ordered]@{status='published';requires='updated';sort='updated-desc,title-asc';limit=60;groupBy='month'} }
    }
    $analysis=New-Object System.Collections.ArrayList
    foreach($n in @($graph.nodes)) {
      $u=[string]$n.url
      if (-not $defs.Contains($u)) { continue }
      $d=$defs[$u]
      $srcFile=Join-Path $Source ([string]$d.sourceFile).Replace('/','\')
      $exists=Test-Path -LiteralPath $srcFile -PathType Leaf
      [void]$analysis.Add([ordered]@{title=$n.title;url=$u;kind=$d.kind;sourceFile=$d.sourceFile;sourceExists=$exists;migration=$d.migration;feature=$d.feature})
    }
    if($analysis.Count -ne 6){ throw "Expected 6 WOW special pages, found $($analysis.Count). Nothing changed." }
    $answer=[System.Windows.Forms.MessageBox]::Show("Special-page analysis completed.`n`nPages found: 6`n- Homepage: theme/hero definition`n- What Remains: content + reader-reflections feature`n- Reflections: RP collection`n- Downloads: structured downloads page`n- Essays: RP collection`n- Recent Updates: RP collection`n`nGraph relations and URLs will not change.`nSource remains READ-ONLY.`n`nApply these RP-neutral special-page definitions now?",'Rhizome Publisher - Migrator v0.5','YesNo','Question')
    if($answer -ne [System.Windows.Forms.DialogResult]::Yes){ return [pscustomobject]@{applied=$false;analysis=$analysis} }

    $stamp=Get-Date -Format 'yyyyMMdd-HHmmss'; $backupDir=Join-Path $Root "storage\migration-backups\$ProjectId\v0.5-$stamp"; New-Item -ItemType Directory -Force -Path $backupDir|Out-Null
    Copy-Item -LiteralPath $graphPath -Destination (Join-Path $backupDir 'graph.json') -Force; Copy-Item -LiteralPath $manifestPath -Destination (Join-Path $backupDir 'MIGRATION-MANIFEST.json') -Force
    try {
      foreach($n in @($graph.nodes)) {
        $u=[string]$n.url; if(-not $defs.Contains($u)){continue}; $d=$defs[$u]
        Set-NodeProperty $n 'structuredPage' ([pscustomobject]$d)
        if($u -eq '/content/reflections/what-remains') {
          $p=Join-Path $Source 'content\reflections\what-remains.php'; $prefix=Get-StaticPrefixFromPageSection $p
          if(-not [string]::IsNullOrWhiteSpace($prefix)){ $n.content=$prefix; Set-NodeProperty $n 'contentFormat' 'html'; Set-NodeProperty $n 'contentSource' 'wow-special-static' }
        } elseif($u -eq '/content/reflections/' -or $u -eq '/content/publications/essays/') {
          $p=Join-Path $Source ([string]$d.sourceFile).Replace('/','\'); $prefix=Get-StaticPrefixFromPageSection $p
          if(-not [string]::IsNullOrWhiteSpace($prefix)){ $n.content=$prefix; Set-NodeProperty $n 'contentFormat' 'html'; Set-NodeProperty $n 'contentSource' 'wow-special-intro' }
        } elseif($u -eq '/content/project/recent-updates') {
          $n.content='<p>Recently published and revised pages across Wide Open Windows, ordered by the date recorded in their page metadata.</p>'; Set-NodeProperty $n 'contentFormat' 'html'; Set-NodeProperty $n 'contentSource' 'wow-special-intro'
        }
      }
      $tmp=Join-Path $target 'graph.json.v05.tmp'; $graph|ConvertTo-Json -Depth 16|Set-Content -LiteralPath $tmp -Encoding UTF8; $check=Get-Content -LiteralPath $tmp -Raw -Encoding UTF8|ConvertFrom-Json
      if(@($check.nodes).Count -ne $beforeNodes -or @($check.relations).Count -ne $beforeRelations){throw 'Graph structure validation failed.'}
      Copy-Item -LiteralPath $tmp -Destination $graphPath -Force; Remove-Item -LiteralPath $tmp -Force
      $manifest.schemaVersion='0.5'; $sp=[ordered]@{appliedAt=(Get-Date).ToString('o');sourceReadOnly=$true;pages=6;backup=$backupDir;policy='Model dynamic WOW pages as RP-neutral structured-page definitions; do not copy PHP runtime.'}; if($manifest.PSObject.Properties['specialPagesMigration']){$manifest.specialPagesMigration=$sp}else{$manifest|Add-Member -NotePropertyName specialPagesMigration -NotePropertyValue $sp}
      $manifest.limitations=@('Special-page definitions are migrated, but RP Build must implement the corresponding generic collection/download/home features before faithful Preview.','Reader Reflections remains a feature integration, not copied PHP runtime.','WOW theme and media/assets are still a later migration pass.')
      $manifest|ConvertTo-Json -Depth 12|Set-Content -LiteralPath $manifestPath -Encoding UTF8
      $report=[ordered]@{schemaVersion='0.5';projectId=$ProjectId;sourceRoot=$Source;sourceModified=$false;projectModified=$true;specialPages=6;pages=@($analysis);graphNodes=$beforeNodes;graphRelations=$beforeRelations;urlsChanged=$false;relationsChanged=$false;backup=$backupDir;next=@('Implement RP generic structured-page rendering.','Migrate private WOW theme and assets/media.','Build/Preview only after those passes are validated.')}
      $rp=Join-Path $target 'SPECIAL-PAGES-MIGRATION-REPORT.json'; $report|ConvertTo-Json -Depth 12|Set-Content -LiteralPath $rp -Encoding UTF8
      @('RHIZOME PUBLISHER - SPECIAL PAGES v0.5','======================================','',"Project: $ProjectId",'Source modified: NO','Special pages modeled: 6','URLs changed: NO','Relations changed: NO','', 'Dynamic PHP runtime was NOT copied.','The six pages now carry RP-neutral structuredPage definitions in graph.json.','',"Backup: $backupDir")|Set-Content -LiteralPath (Join-Path $target 'SPECIAL-PAGES-MIGRATION-REPORT.txt') -Encoding UTF8
      return [pscustomobject]@{applied=$true;target=$target;backup=$backupDir}
    } catch { Copy-Item -LiteralPath (Join-Path $backupDir 'graph.json') -Destination $graphPath -Force -ErrorAction SilentlyContinue; Copy-Item -LiteralPath (Join-Path $backupDir 'MIGRATION-MANIFEST.json') -Destination $manifestPath -Force -ErrorAction SilentlyContinue; Remove-Item -LiteralPath (Join-Path $target 'graph.json.v05.tmp') -Force -ErrorAction SilentlyContinue; throw "Special-page migration failed; previous project restored. $($_.Exception.Message)" }
}



function Invoke-WowBuildReadiness([string]$Root,[string]$Source,[string]$ProjectId) {
    $target=Join-Path (Join-Path $Root 'projects') $ProjectId
    $graphPath=Join-Path $target 'graph.json'; $manifestPath=Join-Path $target 'MIGRATION-MANIFEST.json'
    foreach($x in @($graphPath,$manifestPath,(Join-Path $target 'project.json'))){if(-not(Test-Path -LiteralPath $x)){throw "Required item missing: $x"}}
    $manifest=Get-Content -LiteralPath $manifestPath -Raw -Encoding UTF8|ConvertFrom-Json
    $sourceResolved=(Resolve-Path -LiteralPath $Source).Path.TrimEnd('\\'); $manifestResolved=(Resolve-Path -LiteralPath ([string]$manifest.sourceRoot)).Path.TrimEnd('\\')
    if(-not $sourceResolved.Equals($manifestResolved,[System.StringComparison]::OrdinalIgnoreCase)){throw 'Selected source does not match WOW-Migration source. Nothing changed.'}
    $graph=Get-Content -LiteralPath $graphPath -Raw -Encoding UTF8|ConvertFrom-Json
    $beforeNodes=@($graph.nodes).Count; $beforeRelations=@($graph.relations).Count
    $docRewrites=0; $legacyRefs=0
    foreach($n in @($graph.nodes)){
        if($n.PSObject.Properties['content'] -and -not [string]::IsNullOrEmpty([string]$n.content)){
            $old=[string]$n.content; $new=[regex]::Replace($old,'(?i)(["''(=:\s])/documents/','$1/site-assets/documents/')
            if($new -ne $old){$docRewrites += ([regex]::Matches($old,'(?i)/documents/')).Count; $n.content=$new}
            $legacyRefs += ([regex]::Matches($new,'(?i)/(?:css|js|fonts?)/')).Count
        }
        if($n.PSObject.Properties['structuredPage'] -and $n.structuredPage){
            if($n.structuredPage.PSObject.Properties['assetRoot'] -and [string]$n.structuredPage.assetRoot -eq '/documents/'){$n.structuredPage.assetRoot='/site-assets/documents/';$docRewrites++}
        }
    }
    $special=@($graph.nodes|Where-Object{$_.PSObject.Properties['structuredPage'] -and $_.structuredPage}).Count
    $docs=@(Get-ChildItem -LiteralPath (Join-Path $target 'site-assets\\documents') -File -Recurse -ErrorAction SilentlyContinue).Count
    $images=@(Get-ChildItem -LiteralPath (Join-Path $target 'images') -File -Recurse -ErrorAction SilentlyContinue).Count
    $themeOk=Test-Path -LiteralPath (Join-Path $Root 'themes\\wow') -PathType Container
    $renderer=Join-Path $Root 'app\\core\\NativeGraphAdapter.php'; $rendererOk=$false
    if(Test-Path -LiteralPath $renderer){$rendererOk=(Get-Content -LiteralPath $renderer -Raw -Encoding UTF8) -match 'renderStructuredPage'}
    $answer=Show-RpMessage "WOW build-readiness pass is ready.`n`nDocuments staged: $docs`nImages staged: $images`nStructured pages: $special`nDocument references to normalize: $docRewrites`nPrivate WOW theme: $themeOk`nGeneric structured-page renderer installed: $rendererOk`n`nThis pass changes only WOW-Migration graph references/manifest. Source remains READ-ONLY.`n`nApply now?" 'Rhizome Publisher - Migrator v0.7' 'YesNo' 'Question'
    if($answer -ne [System.Windows.Forms.DialogResult]::Yes){return [pscustomobject]@{applied=$false}}
    $stamp=Get-Date -Format 'yyyyMMdd-HHmmss'; $backupDir=Join-Path $Root "storage\\migration-backups\\$ProjectId\\v0.7-$stamp"; New-Item -ItemType Directory -Force -Path $backupDir|Out-Null
    Copy-Item $graphPath (Join-Path $backupDir 'graph.json') -Force; Copy-Item $manifestPath (Join-Path $backupDir 'MIGRATION-MANIFEST.json') -Force
    try{
        $tmp=Join-Path $target 'graph.json.v07.tmp'; $graph|ConvertTo-Json -Depth 20|Set-Content -LiteralPath $tmp -Encoding UTF8; $check=Get-Content $tmp -Raw -Encoding UTF8|ConvertFrom-Json
        if(@($check.nodes).Count -ne $beforeNodes -or @($check.relations).Count -ne $beforeRelations){throw 'Graph structure changed unexpectedly.'}
        Copy-Item $tmp $graphPath -Force; Remove-Item $tmp -Force
        $buildReady=($themeOk -and $rendererOk -and $docs -gt 0 -and $images -gt 0 -and $special -eq 6)
        $manifest.schemaVersion='0.7'; $br=[ordered]@{appliedAt=(Get-Date).ToString('o');sourceReadOnly=$true;documentReferencesNormalized=$docRewrites;documents=$docs;images=$images;structuredPages=$special;themeValidated=$themeOk;structuredRenderer=$rendererOk;buildReady=$buildReady;backup=$backupDir}
        if($manifest.PSObject.Properties['buildReadiness']){$manifest.buildReadiness=$br}else{$manifest|Add-Member -NotePropertyName buildReadiness -NotePropertyValue $br}
        $manifest.limitations=@('Legacy CSS/JS/font references are retained for compatibility review; they are not automatically executed by the migration pass.','Reader Reflections remains an integration feature and is not reproduced as old PHP runtime.','v0.7 buildReady means safe for the first migration Build/Preview, not pixel-perfect parity with the live WOW site.')
        $manifest|ConvertTo-Json -Depth 16|Set-Content $manifestPath -Encoding UTF8
        $report=[ordered]@{schemaVersion='0.7';projectId=$ProjectId;sourceRoot=$Source;sourceModified=$false;projectModified=$true;nodes=$beforeNodes;relations=$beforeRelations;documents=$docs;images=$images;structuredPages=$special;documentReferencesNormalized=$docRewrites;legacyAssetReferencesObserved=$legacyRefs;themeValidated=$themeOk;structuredRenderer=$rendererOk;buildReady=$buildReady;backup=$backupDir;next=if($buildReady){@('Run the first Build for WOW-Migration.','If Build succeeds, open Preview and compare homepage, navigation, essays, downloads and media with live WOW.')}else{@('Do not Build yet; resolve failed readiness checks.')}}
        $report|ConvertTo-Json -Depth 12|Set-Content (Join-Path $target 'BUILD-READINESS-REPORT.json') -Encoding UTF8
        @('RHIZOME PUBLISHER - BUILD READINESS v0.7','========================================','',"Project: $ProjectId",'Source modified: NO',"Documents: $docs","Images: $images","Structured pages: $special","Document references normalized: $docRewrites","Theme validated: $themeOk","Structured renderer: $rendererOk","Build ready: $buildReady",'',"Backup: $backupDir")|Set-Content (Join-Path $target 'BUILD-READINESS-REPORT.txt') -Encoding UTF8
        return [pscustomobject]@{applied=$true;buildReady=$buildReady;target=$target;rewrites=$docRewrites;docs=$docs;images=$images;special=$special}
    }catch{Copy-Item (Join-Path $backupDir 'graph.json') $graphPath -Force -ErrorAction SilentlyContinue;Copy-Item (Join-Path $backupDir 'MIGRATION-MANIFEST.json') $manifestPath -Force -ErrorAction SilentlyContinue;throw "Build-readiness migration failed; previous project restored. $($_.Exception.Message)"}
}

function Invoke-WowThemeAssetsMigration([string]$Root,[string]$Source,[string]$ProjectId) {
    $target=Join-Path (Join-Path $Root 'projects') $ProjectId
    $projectPath=Join-Path $target 'project.json'; $manifestPath=Join-Path $target 'MIGRATION-MANIFEST.json'
    foreach($required in @($target,$projectPath,$manifestPath)){ if(-not(Test-Path -LiteralPath $required)){throw "Required migrated project item not found: $required"} }
    $manifest=Get-Content -LiteralPath $manifestPath -Raw -Encoding UTF8|ConvertFrom-Json
    $sourceResolved=(Resolve-Path -LiteralPath $Source).Path.TrimEnd('\\'); $manifestResolved=(Resolve-Path -LiteralPath ([string]$manifest.sourceRoot)).Path.TrimEnd('\\')
    if(-not $sourceResolved.Equals($manifestResolved,[System.StringComparison]::OrdinalIgnoreCase)){throw 'Selected source does not match WOW-Migration source. Nothing changed.'}
    $themeRoot=Join-Path $Root 'themes\\wow'; $themeManifest=Join-Path $themeRoot 'theme.php'
    if(-not(Test-Path -LiteralPath $themeManifest -PathType Leaf)){throw 'Private RP WOW theme is not installed. Nothing changed.'}
    $answer=Show-RpMessage "WOW theme/assets pass is ready.`n`n- Keep project on the private RP WOW theme`n- Copy legacy documents into project site-assets/documents`n- Preserve source read-only`n- Record CSS/JS/fonts as legacy source assets (not runtime PHP)`n- Images are NOT copied because the selected WOW source has no /images folder`n`nApply now?" 'Rhizome Publisher - Migrator v0.6' 'YesNo' 'Question'
    if($answer -ne [System.Windows.Forms.DialogResult]::Yes){return [pscustomobject]@{applied=$false}}
    $stamp=Get-Date -Format 'yyyyMMdd-HHmmss'; $backupDir=Join-Path $Root "storage\\migration-backups\\$ProjectId\\v0.6-$stamp"; New-Item -ItemType Directory -Force -Path $backupDir|Out-Null
    Copy-Item -LiteralPath $projectPath -Destination (Join-Path $backupDir 'project.json') -Force; Copy-Item -LiteralPath $manifestPath -Destination (Join-Path $backupDir 'MIGRATION-MANIFEST.json') -Force
    $assetRoot=Join-Path $target 'site-assets'; New-Item -ItemType Directory -Force -Path $assetRoot|Out-Null
    $copied=[ordered]@{documents=0;css=0;js=0;fonts=0;images=0}
    try {
      $project=Get-Content -LiteralPath $projectPath -Raw -Encoding UTF8|ConvertFrom-Json
      if($project.PSObject.Properties['theme']){$project.theme='wow'}else{$project|Add-Member -NotePropertyName theme -NotePropertyValue 'wow'}
      $project|ConvertTo-Json -Depth 12|Set-Content -LiteralPath $projectPath -Encoding UTF8
      foreach($pair in @(@('documents','documents'),@('css','legacy/css'),@('js','legacy/js'),@('fonts','legacy/fonts'))){
        $src=Join-Path $Source $pair[0]; if(-not(Test-Path -LiteralPath $src -PathType Container)){continue}
        $dst=Join-Path $assetRoot ($pair[1].Replace('/','\\')); if(Test-Path -LiteralPath $dst){Remove-Item -LiteralPath $dst -Recurse -Force}; New-Item -ItemType Directory -Force -Path $dst|Out-Null
        Get-ChildItem -LiteralPath $src -Force | ForEach-Object { Copy-Item -LiteralPath $_.FullName -Destination $dst -Recurse -Force }
        $copied[$pair[0]]=@(Get-ChildItem -LiteralPath $dst -File -Recurse -Force).Count
      }
      $imagesSrc=Join-Path $Source 'images'; $imagesPresent=Test-Path -LiteralPath $imagesSrc -PathType Container
      if($imagesPresent){ $imagesDst=Join-Path $target 'images'; if(Test-Path -LiteralPath $imagesDst){Remove-Item -LiteralPath $imagesDst -Recurse -Force}; Copy-Item -LiteralPath $imagesSrc -Destination $imagesDst -Recurse -Force; $copied.images=@(Get-ChildItem -LiteralPath $imagesDst -File -Recurse -Force).Count }
      $manifest.schemaVersion='0.6'; $ta=[ordered]@{appliedAt=(Get-Date).ToString('o');sourceReadOnly=$true;theme='wow';themeManifest=$themeManifest;copied=$copied;imagesPresent=$imagesPresent;backup=$backupDir}; if($manifest.PSObject.Properties['themeAssetsMigration']){$manifest.themeAssetsMigration=$ta}else{$manifest|Add-Member -NotePropertyName themeAssetsMigration -NotePropertyValue $ta}
      $manifest.limitations=@('The private RP WOW theme is selected; old WOW PHP runtime is not copied into the project.','Legacy CSS/JS/fonts are retained under site-assets/legacy for reference/compatibility work, not automatically loaded.','Documents are copied to site-assets/documents. Existing /documents/ links still require a later compatibility/rewrite pass.','Images can only be migrated when the selected source contains /images.','Build/Preview should wait until image/media and special-page rendering readiness are validated.')
      $manifest|ConvertTo-Json -Depth 12|Set-Content -LiteralPath $manifestPath -Encoding UTF8
      $report=[ordered]@{schemaVersion='0.6';projectId=$ProjectId;sourceRoot=$Source;sourceModified=$false;projectModified=$true;theme='wow';privateThemeValidated=$true;copied=$copied;imagesPresent=$imagesPresent;backup=$backupDir;buildReady=$false;next=@('Add the omitted WOW /images source for the media pass.','Validate/rewrite legacy /documents/ and asset references.','Implement/validate RP structured-page rendering before first Build/Preview.')}
      $report|ConvertTo-Json -Depth 10|Set-Content -LiteralPath (Join-Path $target 'THEME-ASSETS-MIGRATION-REPORT.json') -Encoding UTF8
      @('RHIZOME PUBLISHER - THEME + ASSETS v0.6','========================================','',"Project: $ProjectId",'Source modified: NO','Private WOW theme: validated',"Documents copied: $($copied.documents)","Legacy CSS files: $($copied.css)","Legacy JS files: $($copied.js)","Legacy font files: $($copied.fonts)","Images copied: $($copied.images)",'','Build ready: NO','Reason: image/media + reference + structured-page validation remains.',"Backup: $backupDir")|Set-Content -LiteralPath (Join-Path $target 'THEME-ASSETS-MIGRATION-REPORT.txt') -Encoding UTF8
      return [pscustomobject]@{applied=$true;target=$target;copied=$copied;imagesPresent=$imagesPresent}
    } catch { Copy-Item -LiteralPath (Join-Path $backupDir 'project.json') -Destination $projectPath -Force -ErrorAction SilentlyContinue; Copy-Item -LiteralPath (Join-Path $backupDir 'MIGRATION-MANIFEST.json') -Destination $manifestPath -Force -ErrorAction SilentlyContinue; throw "Theme/assets migration failed; project metadata restored. $($_.Exception.Message)" }
}

function New-MigratedProject([string]$Root,[string]$ProjectId,$Nodes,$Relations,[string]$Adapter,[string]$Source,[string]$ReportRoot) {
    $projectsRoot = Join-Path $Root 'projects'
    $target = Join-Path $projectsRoot $ProjectId
    if (Test-Path -LiteralPath $target) { throw "Target project already exists: $target`nNothing was overwritten." }
    New-Item -ItemType Directory -Force -Path $target | Out-Null
    try {
        $canonicalNodes = New-Object System.Collections.ArrayList
        foreach($n in @($Nodes)) {
            $notePath = Join-Path $Source ("brain\raw\{0}\Notes.md" -f $n.id)
            $body = Get-NoteBody $notePath
            $isPage = -not [string]::IsNullOrWhiteSpace([string]$n.url)
            $isPublished = ([string]$n.status).ToLowerInvariant() -eq 'published'
            $cn = [ordered]@{ id=$n.id; title=$n.title; pageDefined=$isPage; published=$isPublished; home=([string]$n.url -eq '/'); content=$body }
            if ($isPage) { $cn.url=$n.url }
            if ($n.type) { $cn.type=$n.type }
            if ($n.image) { $cn.image=$n.image }
            [void]$canonicalNodes.Add($cn)
        }
        $canonicalRelations = New-Object System.Collections.ArrayList
        foreach($e in @($Relations)) {
            $type = if([int]$e.relationCode -eq 1){'child'}else{'jump'}
            [void]$canonicalRelations.Add([ordered]@{from=$e.from; to=$e.to; type=$type; sourceRelationCode=$e.relationCode})
        }
        $graph=[ordered]@{
            schemaVersion='1.0'
            site=[ordered]@{id=$ProjectId; title='Wide Open Windows'; migratedFrom=$Adapter; sourceReadOnly=$true}
            nodes=@($canonicalNodes)
            relations=@($canonicalRelations)
        }
        $graph | ConvertTo-Json -Depth 10 | Set-Content -LiteralPath (Join-Path $target 'graph.json') -Encoding UTF8
        $project=[ordered]@{
            schema_version=1; project_id=$ProjectId; name='Wide Open Windows (Migration)'; base_url=''; base_path=''; theme='wow'; content_mode='graph';
            page_defaults=[ordered]@{type='page'}; preview=[ordered]@{port=8787}; build=[ordered]@{directory='build'};
            migration=[ordered]@{adapter=$Adapter; sourceRoot=$Source; sourceReadOnly=$true; createdAt=(Get-Date).ToString('o'); analysisReport=$ReportRoot; status='staged-for-validation'}
        }
        $project | ConvertTo-Json -Depth 8 | Set-Content -LiteralPath (Join-Path $target 'project.json') -Encoding UTF8
        $manifest=[ordered]@{
            schemaVersion='0.3'; projectId=$ProjectId; sourceRoot=$Source; sourceModified=$false; canonicalGraph='graph.json';
            nodes=$canonicalNodes.Count; relations=$canonicalRelations.Count; pages=@($canonicalNodes | Where-Object {$_.pageDefined}).Count;
            noteBodiesImported=@($canonicalNodes | Where-Object {-not [string]::IsNullOrWhiteSpace([string]$_.content)}).Count;
            limitations=@('PHP page bodies are not copied as runtime code. Content wrappers remain source evidence for the next content-conversion pass.','Media references are registered by the analysis but /images completeness must be validated separately.','Special WOW implementation is not copied; it must be replaced by RP core or adapted in the private WOW theme.')
        }
        $manifest | ConvertTo-Json -Depth 8 | Set-Content -LiteralPath (Join-Path $target 'MIGRATION-MANIFEST.json') -Encoding UTF8
        @("RHIZOME PUBLISHER - MIGRATED PROJECT","====================================","","Project: $ProjectId","Source: $Source","Source modified: NO","","Created canonical graph.json with $($canonicalNodes.Count) nodes and $($canonicalRelations.Count) relations.","URLs from the WOW compiled graph were preserved exactly.","","IMPORTANT","---------","This is a staged migration project for Graph Inspector/validation. PHP runtime files were NOT copied.","Do not deploy this project as a replacement for the live WOW site yet.") | Set-Content -LiteralPath (Join-Path $target 'MIGRATION-README.txt') -Encoding UTF8
        return $target
    } catch {
        if(Test-Path -LiteralPath $target){Remove-Item -LiteralPath $target -Recurse -Force -ErrorAction SilentlyContinue}
        throw
    }
}

if (-not $SourceRoot) {
    $dlg = New-Object System.Windows.Forms.FolderBrowserDialog
    $dlg.Description = 'Select an existing website/project to analyse. The source remains read-only.'
    $dlg.ShowNewFolderButton = $false
    $dialogResult = if ($script:RpOwnerWindow) { $dlg.ShowDialog($script:RpOwnerWindow) } else { $dlg.ShowDialog() }
    if ($dialogResult -ne [System.Windows.Forms.DialogResult]::OK) { exit 0 }
    $SourceRoot = $dlg.SelectedPath
}
if (-not (Test-Path -LiteralPath $SourceRoot -PathType Container)) { throw "Source folder not found: $SourceRoot" }
$SourceRoot = (Resolve-Path -LiteralPath $SourceRoot).Path

$stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
$reportRoot = Join-Path $EngineRoot "storage\migration-reports\$stamp"
New-Item -ItemType Directory -Force -Path $reportRoot | Out-Null

$ignoredPrefixes = @('.git/','node_modules/','.safe-update-backups/','storage/legacy/')
$allFiles = @(Get-ChildItem -LiteralPath $SourceRoot -Recurse -Force -File -ErrorAction SilentlyContinue)
$allDirs  = @(Get-ChildItem -LiteralPath $SourceRoot -Recurse -Force -Directory -ErrorAction SilentlyContinue)
$scanFiles = @($allFiles | Where-Object {
    $rel = Get-RelativePath $SourceRoot $_.FullName
    -not ($ignoredPrefixes | Where-Object { $rel.StartsWith($_,[System.StringComparison]::OrdinalIgnoreCase) })
})


# v0.9 Migration Preparation + Deep Inspection.
$preparationItems = Get-MigrationPreparationInventory -Source $SourceRoot
$preparationReport = Write-MigrationPreparationReport -Source $SourceRoot -ReportRoot $reportRoot -Items $preparationItems

Show-RpMessage "Deep Inspection is about to analyse $($preparationReport.counts.decisionNeeded) uncertain root item(s).`n`nThe source remains READ-ONLY.`nThis test may take a little while, but it should no longer appear to do nothing." 'Rhizome Publisher - Deep Inspection M1.7' 'OK' 'Information' | Out-Null
Write-Host "RP Deep Inspection M1.7 started..." -ForegroundColor Cyan

$deepResults = Get-DeepInspection -Source $SourceRoot -PreparationItems $preparationItems
$deepReport = Write-DeepInspectionReport -Source $SourceRoot -ReportRoot $reportRoot -Results $deepResults

$requirements = New-MigrationRequirements -Source $SourceRoot -PreparationItems $preparationItems -DeepResults $deepResults

# M1.2: refine requirements using evidence learned by Deep Inspection.
# Developer documentation is migration evidence, not public-site content.
foreach($r in @($requirements)) {
    if($r.sourcePath -eq 'docs') {
        $r.category='Source/development evidence'
        $r.requirement="Preserve legacy developer documentation from 'docs' with the migration source; do not require it in public deployment output."
        $r.verification="Verify the source remains intact/read-only. Public deployment parity is not required."
        $r.status='not-public'
    }
    elseif($r.sourcePath -eq 'site-template') {
        $r.category='Source/development evidence'
        $r.requirement="Preserve the starter/scaffold template as source evidence only; do not publish it as active site output."
        $r.verification="Verify the source remains intact/read-only. Public deployment parity is not required."
        $r.status='not-public'
    }
}
$parityBefore = Test-MigrationParity -Source $SourceRoot -EngineRoot $EngineRoot -Requirements $requirements

Write-Host "Applying safe additive migration fixes..." -ForegroundColor Cyan
$safeActions = Invoke-SafeMigrationActions -Source $SourceRoot -EngineRoot $EngineRoot -Requirements $requirements -ParityResults $parityBefore -ReportRoot $reportRoot

Write-Host "Reconciling legacy public publication status..." -ForegroundColor Cyan
$publicationStatus = Invoke-PublicationStatusReconciliation -Source $SourceRoot -EngineRoot $EngineRoot -ReportRoot $reportRoot

Write-Host "Checking legacy public URLs and generating compatibility sitemaps..." -ForegroundColor Cyan
$urlParity = Invoke-UrlAndSitemapParity -Source $SourceRoot -EngineRoot $EngineRoot -ReportRoot $reportRoot

Write-Host "Tracing any missing legacy URLs..." -ForegroundColor Cyan
$missingUrlTrace = Write-MissingUrlTraceReport -Source $SourceRoot -EngineRoot $EngineRoot -ReportRoot $reportRoot -UrlParity $urlParity

Write-Host "Re-checking parity after safe fixes and sitemap generation..." -ForegroundColor Cyan
$parity = Test-MigrationParity -Source $SourceRoot -EngineRoot $EngineRoot -Requirements $requirements
Write-Host "Running M1.7.1 semantic parity checks..." -ForegroundColor Cyan
$m17Semantic = Invoke-M17SemanticParity -Source $SourceRoot -EngineRoot $EngineRoot -ReportRoot $reportRoot -ParityResults $parity
$parity = @($m17Semantic.parity)
$requirementsReport = Write-MigrationRequirementsReport -Source $SourceRoot -EngineRoot $EngineRoot -ReportRoot $reportRoot -Requirements $requirements -ParityResults $parity

$gate = if($requirementsReport.deploymentReady){'PASS'}else{'BLOCKED'}
$buildNote = if($publicationStatus.buildRequired){"`nPublication-status fixes: $($publicationStatus.corrected)`nIMPORTANT: run Build, then run Migrator M1.7 once more to verify URL parity.`n"}else{"`nPublication-status fixes: $($publicationStatus.corrected)`n"}
$summary = "RP 0.8 - Migrator M1.7 completed.`n`nSafe fixes applied: $($safeActions.applied)`nSafe fixes failed: $($safeActions.skipped)`nM1.7.1 semantic promotions: $($m17Semantic.promoted)$buildNote`nLegacy page URLs retained: $($urlParity.pages.retainedCount)/$($urlParity.pages.sourceCount)`nLegacy document URLs retained: $($urlParity.documents.retainedCount)/$($urlParity.documents.sourceCount)`n`nMigration requirements: $($requirementsReport.counts.requirements)`nPASS: $($requirementsReport.counts.pass)`nPARTIAL: $($requirementsReport.counts.partial)`nPENDING: $($requirementsReport.counts.pending)`nFAIL: $($requirementsReport.counts.fail)`n`nDeployment gate: $gate`n`nSource remains READ-ONLY.`nDeployment fixes are backed up before overwrite.`n`nOpen the report folder?"
$answer = Show-RpMessage $summary 'Rhizome Publisher 0.8 - Migrator M1.7' 'YesNo' 'Information'
if($answer -eq [System.Windows.Forms.DialogResult]::Yes) {
    Start-Process explorer.exe -ArgumentList @($reportRoot) | Out-Null
}
exit 0
# Generic site inventory.
$webTextExt = @('.html','.htm','.php','.md','.markdown','.css','.js','.json','.xml','.txt')
$mediaExt = @('.jpg','.jpeg','.png','.gif','.webp','.svg','.avif','.mp3','.ogg','.wav','.mp4','.webm','.pdf','.epub','.doc','.docx')
$mediaFiles = @($scanFiles | Where-Object { $_.Extension.ToLowerInvariant() -in $mediaExt })
$configFiles = @($scanFiles | Where-Object { $_.Name -match '^(?i:project|site|config|settings|metadata|graph|sitemap|robots|feed|llms)' -or $_.Extension.ToLowerInvariant() -in @('.yaml','.yml','.toml') })

# Detect a site adapter. Generic always remains available.
$adapter = 'generic'
$adapterConfidence = 'certain'
$wowGraphPath = Join-Path $SourceRoot 'brain\graph\graph.json'
$wowThoughtsPath = Join-Path $SourceRoot 'brain\raw\thoughts.json'
$wowLinksPath = Join-Path $SourceRoot 'brain\raw\links.json'
if ((Test-Path -LiteralPath $wowGraphPath) -and (Test-Path -LiteralPath $wowThoughtsPath) -and (Test-Path -LiteralPath $wowLinksPath) -and (Test-Path -LiteralPath (Join-Path $SourceRoot 'themes\wow'))) {
    $adapter = 'WOW'
    $adapterConfidence = 'certain'
}

# Classify graph sources instead of calling every Brain note a graph candidate.
$graphSources = New-Object System.Collections.ArrayList
if (Test-Path -LiteralPath $wowGraphPath) { [void]$graphSources.Add([ordered]@{path='brain/graph/graph.json'; role='compiled-graph'; authority='preferred'; confidence='certain'}) }
foreach ($x in @(@($wowThoughtsPath,'brain/raw/thoughts.json','brain-nodes'),@($wowLinksPath,'brain/raw/links.json','brain-relations'))) {
    if (Test-Path -LiteralPath $x[0]) { [void]$graphSources.Add([ordered]@{path=$x[1]; role=$x[2]; authority='source'; confidence='certain'}) }
}
$noteFiles = @($scanFiles | Where-Object { (Get-RelativePath $SourceRoot $_.FullName) -match '^brain/raw/[^/]+/Notes\.md$' })
if ($noteFiles.Count) { [void]$graphSources.Add([ordered]@{path='brain/raw/<thought-id>/Notes.md'; role='node-content-metadata'; authority='source'; confidence='certain'; files=$noteFiles.Count}) }
if ($graphSources.Count -eq 0) {
    foreach ($f in @($scanFiles | Where-Object { $_.Name -ieq 'graph.json' })) {
        [void]$graphSources.Add([ordered]@{path=(Get-RelativePath $SourceRoot $f.FullName); role='graph-candidate'; authority='candidate'; confidence='probable'})
    }
}

# WOW adapter: compiled graph is authoritative for page identity/URLs and node metadata.
$adapterNodes = New-Object System.Collections.ArrayList
$adapterRelations = New-Object System.Collections.ArrayList
$adapterStats = [ordered]@{}
if ($adapter -eq 'WOW') {
    try {
        $g = Get-Content -LiteralPath $wowGraphPath -Raw -Encoding UTF8 | ConvertFrom-Json
        $nodeProps = @($g.nodes.PSObject.Properties)
        foreach ($np in $nodeProps) {
            $n=$np.Value
            [void]$adapterNodes.Add([ordered]@{id=$n.id; title=$n.title; url=$n.page; type=$n.type; status=$n.status; hidden=[bool]$n.hidden; image=$n.image; noteSource=if($n.noteSource){'brain/raw/'+$n.id+'/Notes.md'}else{$null}})
        }
        foreach ($e in @($g.edges)) { [void]$adapterRelations.Add([ordered]@{id=$e.id; from=$e.nodeA; to=$e.nodeB; relationCode=$e.relationCode; directionCode=$e.directionCode; meaningCode=$e.meaningCode; kindCode=$e.kindCode}) }
        $adapterStats = [ordered]@{nodes=$adapterNodes.Count; relations=$adapterRelations.Count; unresolvedEdges=@($g.unresolvedEdges).Count; graphWarnings=@($g.warnings).Count}
    } catch {
        $adapterStats = [ordered]@{error=$_.Exception.Message}
    }
}

# Generic page candidates: physical web pages, excluding source Brain notes and documentation.
$pageFiles = @($scanFiles | Where-Object {
    $rel=Get-RelativePath $SourceRoot $_.FullName
    ($_.Extension.ToLowerInvariant() -in @('.html','.htm','.php','.md','.markdown')) -and
    $rel -notmatch '^(?i:brain/|docs/|site-template/|storage/|includes/|templates/|themes?/|app/|installer/|tools/)' -and
    $_.Name -notmatch '^(?i:README|CHANGELOG)\.md$'
})
$pages = New-Object System.Collections.ArrayList
foreach($f in $pageFiles){
    $rel=Get-RelativePath $SourceRoot $f.FullName; $txt=Get-TextSafe $f.FullName; $url=$null; $title=$null
    if ($txt -match '(?m)^\s*url\s*:\s*["'']?([^"'']+?)["'']?\s*$') {$url=$matches[1].Trim()}
    elseif ($txt -match '(?im)<link[^>]+rel=["'']canonical["''][^>]+href=["'']([^"'']+)') {$url=$matches[1].Trim()}
    if ($txt -match '(?m)^\s*title\s*:\s*["'']?(.+?)["'']?\s*$') {$title=$matches[1].Trim()}
    elseif ($txt -match '(?im)<title>\s*(.*?)\s*</title>') {$title=$matches[1].Trim()}
    [void]$pages.Add([ordered]@{path=$rel; title=$title; url=$url; bytes=$f.Length})
}

# Asset references from all relevant web text, including PHP/CSS/JS and Brain notes.
$assetRefs=New-Object System.Collections.ArrayList; $assetSeen=@{}
$assetPattern='(?i)(?<ref>(?:https?://[^\s"'')]+|/?(?:[A-Za-z0-9_.~!$&''()*+,;=:@%/-]+))\.(?:jpg|jpeg|png|gif|webp|svg|avif|mp3|ogg|wav|mp4|webm|pdf|epub|docx?)(?:\?[^\s"'')]+)?)'
foreach($f in @($scanFiles | Where-Object {$_.Extension.ToLowerInvariant() -in $webTextExt})){
    $rel=Get-RelativePath $SourceRoot $f.FullName; $txt=Get-TextSafe $f.FullName
    foreach($m in [regex]::Matches($txt,$assetPattern)){
        $r=$m.Groups['ref'].Value.Trim(); if($r.Length -gt 2){Add-Unique $assetRefs $assetSeen ([ordered]@{file=$rel; reference=$r}) ($rel+'|'+$r)}
    }
}

# Existing implementation classified for migration decisions.
$implementation=New-Object System.Collections.ArrayList
foreach($f in @($scanFiles | Where-Object {$_.Extension.ToLowerInvariant() -in @('.php','.js','.css') -or (Get-RelativePath $SourceRoot $_.FullName) -match '^(?i:templates/|includes/|themes?/)'})){
    $rel=Get-RelativePath $SourceRoot $f.FullName; $class='needs-review'; $reason='Site implementation may contain behaviour or presentation that RP must reproduce.'
    if($rel -match '^(?i:storage/legacy/)'){ $class='legacy-ignore'; $reason='Legacy/backup implementation.' }
    elseif($rel -match '^(?i:brain/(tools/|.*\.php$)|app/core/|app/config/|installer/|tools/)'){ $class='replace-by-rp-core'; $reason='Build/runtime infrastructure should not be copied into the migrated content project.' }
    elseif($rel -match '^(?i:themes/wow/|css/|js/|templates/|includes/)'){ $class='theme-or-feature'; $reason='WOW presentation/interaction feature; adapt or reproduce in the RP WOW theme.' }
    elseif($rel -match '^(?i:content/.*\.php$)'){ $class='content-wrapper'; $reason='Physical page wrapper; URL/content identity should come from graph/content rather than copying PHP runtime.' }
    [void]$implementation.Add([ordered]@{path=$rel; classification=$class; reason=$reason})
}

# Migration plan with confidence. v0.2 does not execute it.
$urlMap=New-Object System.Collections.ArrayList
if($adapter -eq 'WOW'){
    foreach($n in @($adapterNodes | Where-Object {$_.url})){
        [void]$urlMap.Add([ordered]@{nodeId=$n.id; title=$n.title; url=$n.url; confidence='certain'; source='WOW compiled graph'})
    }
}
$plan=[ordered]@{
    status='analysis-only'
    createProject=$false
    proposedProjectId=if($adapter -eq 'WOW'){'WOW-Migration'}else{'Site-Migration'}
    canonicalTarget='graph.json'
    actions=@(
        [ordered]@{action='preserve-urls'; items=$urlMap.Count; confidence=if($adapter -eq 'WOW'){'certain'}else{'requires-analysis'}},
        [ordered]@{action='convert-nodes'; items=$adapterNodes.Count; confidence=if($adapter -eq 'WOW'){'certain'}else{'requires-analysis'}},
        [ordered]@{action='convert-relations'; items=$adapterRelations.Count; confidence=if($adapter -eq 'WOW'){'certain'}else{'requires-analysis'}},
        [ordered]@{action='map-assets'; references=$assetRefs.Count; presentFiles=$mediaFiles.Count; confidence='probable'},
        [ordered]@{action='review-implementation'; items=$implementation.Count; confidence='manual-review'}
    )
}

$warnings=New-Object System.Collections.ArrayList
if(-not(Test-Path -LiteralPath (Join-Path $SourceRoot 'images'))){[void]$warnings.Add('Top-level /images folder is not present. Image migration cannot yet be validated completely.')}
if($graphSources.Count -eq 0){[void]$warnings.Add('No explicit graph source detected; generic migration will need to infer relations from site structure and links.')}
if($adapter -eq 'WOW' -and $adapterNodes.Count -eq 0){[void]$warnings.Add('WOW adapter detected, but no nodes could be read from brain/graph/graph.json.')}

$report=[ordered]@{
 schemaVersion='M1.7.1'; scanner='Rhizome Publisher Migrator'; mode='migration preparation + read-only analysis with opt-in adapter-specific migration'; scannedAt=(Get-Date).ToString('o'); sourceRoot=$SourceRoot
 safety=[ordered]@{sourceModified=$false; projectCreated=$false; outputRoot=$reportRoot; ignored=$ignoredPrefixes}
 sourceProfile=[ordered]@{adapter=$adapter; adapterConfidence=$adapterConfidence; technologies=@($scanFiles.Extension | ForEach-Object {$_.ToLowerInvariant()} | Sort-Object -Unique)}
 preparation=[ordered]@{report=$preparationReport.json;counts=$preparationReport.counts;decisionNeeded=$preparationReport.counts.decisionNeeded;unverifiedReplacements=$preparationReport.blockers}
 counts=[ordered]@{files=$scanFiles.Count; directories=$allDirs.Count; physicalPageCandidates=$pages.Count; authoritativeUrlMappings=$urlMap.Count; mediaFilesPresent=$mediaFiles.Count; assetReferences=$assetRefs.Count; configCandidates=$configFiles.Count; graphSources=$graphSources.Count; adapterNodes=$adapterNodes.Count; adapterRelations=$adapterRelations.Count; implementationFiles=$implementation.Count; warnings=$warnings.Count}
 graphSources=@($graphSources); adapterAnalysis=[ordered]@{name=$adapter; statistics=$adapterStats}; migrationPlan=$plan; urlMap=@($urlMap); physicalPages=@($pages); assetReferences=@($assetRefs); implementation=@($implementation); warnings=@($warnings)
}
$jsonPath=Join-Path $reportRoot 'migration-analysis.json'; $txtPath=Join-Path $reportRoot 'MIGRATION-ANALYSIS.txt'
$report | ConvertTo-Json -Depth 10 | Set-Content -LiteralPath $jsonPath -Encoding UTF8

$lines=New-Object System.Collections.ArrayList
foreach($x in @('RHIZOME PUBLISHER - MIGRATION ANALYSIS','======================================','',"Source: $SourceRoot",'Mode: READ-ONLY MIGRATION ANALYSIS','Source modified: NO','RP project created: NO','',"Adapter: $adapter ($adapterConfidence)",'','COUNTS','------')){[void]$lines.Add($x)}
foreach($p in $report.counts.GetEnumerator()){[void]$lines.Add(("{0}: {1}" -f $p.Key,$p.Value))}
[void]$lines.Add('');[void]$lines.Add('GRAPH SOURCES');[void]$lines.Add('-------------'); foreach($x in $graphSources){[void]$lines.Add(("{0} | {1} | {2}" -f $x.role,$x.authority,$x.path))}
[void]$lines.Add('');[void]$lines.Add('MIGRATION PLAN (NOT EXECUTED)');[void]$lines.Add('-----------------------------'); foreach($a in $plan.actions){[void]$lines.Add(($a | ConvertTo-Json -Compress))}
[void]$lines.Add('');[void]$lines.Add('WARNINGS');[void]$lines.Add('--------'); if($warnings.Count){foreach($x in $warnings){[void]$lines.Add("* $x")}}else{[void]$lines.Add('(none)')}
[void]$lines.Add('');[void]$lines.Add('NEXT STEP');[void]$lines.Add('---------');[void]$lines.Add('Review this analysis. v0.2 does NOT create or modify an RP project.')
$lines | Set-Content -LiteralPath $txtPath -Encoding UTF8
Start-Process explorer.exe -ArgumentList @($reportRoot) | Out-Null

if($adapter -ne 'WOW') {
    Show-RpMessage "Migration analysis completed.`n`nAdapter: $adapter`nSource remained read-only.`n`nProject/content migration v0.4 is currently enabled only for the validated WOW adapter.`n`nReport:`n$reportRoot" 'Rhizome Publisher - Migrator v0.4' 'OK' 'Information' | Out-Null
    exit 0
}

$existingTarget = Join-Path $EngineRoot 'projects\WOW-Migration'
if (Test-Path -LiteralPath $existingTarget -PathType Container) {
    try {
        $existingManifestPath = Join-Path $existingTarget 'MIGRATION-MANIFEST.json'
        $existingManifest = Get-Content -LiteralPath $existingManifestPath -Raw -Encoding UTF8 | ConvertFrom-Json
        if ([string]$existingManifest.schemaVersion -eq '0.6' -or $existingManifest.PSObject.Properties['themeAssetsMigration']) {
            $ready = Invoke-WowBuildReadiness -Root $EngineRoot -Source $SourceRoot -ProjectId 'WOW-Migration'
            if ($ready.applied) {
                Show-RpMessage "WOW-Migration build-readiness pass completed safely.`n`nDocuments: $($ready.docs)`nImages: $($ready.images)`nStructured pages: $($ready.special)`nDocument references normalized: $($ready.rewrites)`nSource modified: NO`n`nBuild ready: $($ready.buildReady)" 'Rhizome Publisher - Migrator v0.7' 'OK' 'Information' | Out-Null
                Start-Process explorer.exe -ArgumentList @($ready.target) | Out-Null
            }
            exit 0
        }
        if ([string]$existingManifest.schemaVersion -eq '0.5' -or $existingManifest.PSObject.Properties['specialPagesMigration']) {
            $assets = Invoke-WowThemeAssetsMigration -Root $EngineRoot -Source $SourceRoot -ProjectId 'WOW-Migration'
            if ($assets.applied) {
                Show-RpMessage "WOW-Migration theme/assets pass completed safely.`n`nPrivate WOW theme: validated`nDocuments copied: $($assets.copied.documents)`nLegacy CSS/JS/fonts staged: $($assets.copied.css)/$($assets.copied.js)/$($assets.copied.fonts)`nImages copied: $($assets.copied.images)`nSource modified: NO`n`nBuild remains intentionally blocked until media/reference readiness is validated." 'Rhizome Publisher - Migrator v0.6' 'OK' 'Information' | Out-Null
                Start-Process explorer.exe -ArgumentList @($assets.target) | Out-Null
            }
            exit 0
        }
        if ([string]$existingManifest.schemaVersion -eq '0.4' -or $existingManifest.PSObject.Properties['contentMigration']) {
            $special = Invoke-WowSpecialPagesMigration -Root $EngineRoot -Source $SourceRoot -ProjectId 'WOW-Migration' -ReportRoot $reportRoot
            if ($special.applied) {
                [System.Windows.Forms.MessageBox]::Show("WOW-Migration special-page pass completed safely.`n`nSpecial pages modeled: 6`nSource modified: NO`nGraph relations and URLs unchanged.`n`nNext: WOW theme + assets/media before Build.",'Rhizome Publisher - Migrator v0.5','OK','Information') | Out-Null
                Start-Process explorer.exe -ArgumentList @($special.target) | Out-Null
            }
            exit 0
        }
        $result = Invoke-WowContentMigration -Root $EngineRoot -Source $SourceRoot -ProjectId 'WOW-Migration' -ReportRoot $reportRoot
        if ($result.applied) {
            Show-RpMessage "WOW-Migration content pass completed safely.`n`nPage wrappers imported: $($result.updated)`nSource modified: NO`nGraph structure and URLs unchanged.`n`nNext: inspect the migration report/content before Build." 'Rhizome Publisher - Migrator v0.4' 'OK' 'Information' | Out-Null
            Start-Process explorer.exe -ArgumentList @($result.target) | Out-Null
        }
        exit 0
    } catch {
        Show-RpMessage "Content migration stopped safely.`n`n$($_.Exception.Message)`n`nThe source website was not modified." 'Rhizome Publisher - Migrator v0.4' 'OK' 'Error' | Out-Null
        exit 1
    }
}

$answer=Show-RpMessage "Migration analysis completed successfully.`n`nWOW graph: $($adapterNodes.Count) nodes / $($adapterRelations.Count) relations`nURLs to preserve: $($urlMap.Count)`nSource remains READ-ONLY.`n`nCreate a separate RP project named WOW-Migration now?`n`nNothing will be written into the source website." 'Rhizome Publisher - Migrator v0.4' 'YesNo' 'Question'
if($answer -ne [System.Windows.Forms.DialogResult]::Yes){ exit 0 }

try {
    $target=New-MigratedProject -Root $EngineRoot -ProjectId 'WOW-Migration' -Nodes $adapterNodes -Relations $adapterRelations -Adapter $adapter -Source $SourceRoot -ReportRoot $reportRoot
    $next=Show-RpMessage "WOW-Migration created successfully.`n`n$target`n`nSource modified: NO`nLive WOW untouched.`n`nRun the content migration pass now?" 'Rhizome Publisher - Migrator v0.4' 'YesNo' 'Question'
    if($next -eq [System.Windows.Forms.DialogResult]::Yes) {
        $result=Invoke-WowContentMigration -Root $EngineRoot -Source $SourceRoot -ProjectId 'WOW-Migration' -ReportRoot $reportRoot
        if($result.applied){Show-RpMessage "WOW-Migration content pass completed safely.`n`nPage wrappers imported: $($result.updated)`nSource modified: NO`n`nNext: inspect content before Build." 'Rhizome Publisher - Migrator v0.4' 'OK' 'Information' | Out-Null}
    } else {
        Show-RpMessage "WOW-Migration created. Content migration was not applied.`n`nNext: inspect graph.json or rerun Migrator v0.4 later." 'Rhizome Publisher - Migrator v0.4' 'OK' 'Information' | Out-Null
    }
    Start-Process explorer.exe -ArgumentList @($target) | Out-Null
} catch {
    Show-RpMessage "Migration stopped safely.`n`n$($_.Exception.Message)`n`nThe source website was not modified." 'Rhizome Publisher - Migrator v0.4' 'OK' 'Error' | Out-Null
    exit 1
}
