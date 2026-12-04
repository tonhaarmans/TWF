<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);

$engine = dirname(__DIR__);
$id = trim((string)($argv[1] ?? ''));
if ($id === '') { fwrite(STDERR, "Project id required.\n"); exit(2); }
require_once $engine.'/app/core/ProjectConfig.php';
require_once $engine.'/app/core/WebsiteWorkspace.php';
$project = ProjectConfig::root($engine,ProjectConfig::canonicalId($engine,$id));
$graphFile = $project . '/graph.json';
if (!is_file($graphFile)) { fwrite(STDERR, "No canonical graph.json for {$id}.\n"); exit(0); }

function loadJson(string $file): array {
    $raw = (string)file_get_contents($file);
    $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
    $j = json_decode($raw, true);
    if (!is_array($j)) throw new RuntimeException("Invalid JSON: {$file}");
    return $j;
}

function activeThemeId(string $project): string {
    $cfgFile=$project.'/project.json';
    if(!is_file($cfgFile)) return 'default';
    $cfg=loadJson($cfgFile);
    $theme=strtolower(trim((string)($cfg['theme']??'default')));
    if($theme==='' || !preg_match('/^[a-z0-9._-]+$/',$theme)) return 'default';
    return $theme;
}
function themeMediaAliases(string $engine,string $themeId): array {
    $manifestFile=$engine.'/themes/'.$themeId.'/media/media-library.json';
    if(!is_file($manifestFile)) return [];
    $manifest=loadJson($manifestFile);
    $aliases=is_array($manifest['aliases']??null)?$manifest['aliases']:[];
    $out=[];
    foreach($aliases as $alias=>$entry){
        if(!is_array($entry)) continue;
        $file=ltrim(str_replace('\\','/',trim((string)($entry['file']??''))),'/');
        if($file==='' || str_contains($file,'..')) continue;
        $source=$engine.'/themes/'.$themeId.'/media/'.$file;
        if(!is_file($source)) continue;
        $key='@'.strtolower($themeId).'/'.strtolower(trim((string)$alias));
        $out[$key]='theme-media/'.$themeId.'/'.$file;
    }
    return $out;
}

function normPath(string $v): string { return ltrim(str_replace('\\','/', rawurldecode(trim($v))), '/'); }
function normalizeStem(string $v): string {
    $s = strtolower(pathinfo(basename($v), PATHINFO_FILENAME));
    return preg_replace('~[^a-z0-9]+~', '', $s) ?? $s;
}
function publicCandidates(string $project, string $name, string $kind): array {
    $name = normPath($name); if ($name === '' || str_contains($name, '..')) return [];
    $roots = $kind === 'image' ? ['images','site-assets/images','media/images'] : ['site-assets/documents','documents','media'];
    $out=[];
    foreach ($roots as $root) {
        $direct = $project . '/' . $root . '/' . $name;
        if (is_file($direct)) $out[] = $root . '/' . $name;
        $dir = $project . '/' . $root;
        if (!is_dir($dir)) continue;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile() || strcasecmp($f->getFilename(), basename($name)) !== 0) continue;
            $full=str_replace('\\','/',$f->getPathname()); $base=rtrim(str_replace('\\','/',$project),'/');
            if (str_starts_with($full,$base.'/')) $out[]=substr($full,strlen($base)+1);
        }
    }
    return array_values(array_unique($out));
}
function directPublicCandidate(string $project, string $name, string $kind): ?string {
    $name = normPath($name); if ($name === '' || str_contains($name, '..')) return null;
    $website=WebsiteWorkspace::folder($project);
    if($website!==''){
        $paths=[$name];
        foreach(($kind==='image'?['images','site-assets/images','media/images']:['documents','site-assets/documents','media'])as $prefix)$paths[]=$prefix.'/'.$name;
        foreach($paths as $path)if(is_file($website.'/'.$path))return $path;
    }

    if ($kind !== 'image' && preg_match('~^(?:media|documents|site-assets)/~i', $name) && is_file($project.'/'.$name)) return $name;
    $roots = $kind === 'image' ? ['images','site-assets/images','media/images'] : ['site-assets/documents','documents','media'];
    foreach ($roots as $root) {
        $rel=$root.'/'.$name;
        if (is_file($project.'/'.$rel)) return $rel;
    }
    return null;
}
function contentDownloadRefs(array $node): array {
    $content=(string)($node['content']??$node['markdown']??'');
    if($content==='') return [];
    $allowed=['pdf','zip','doc','docx','xls','xlsx','ppt','pptx','odt','ods','odp','epub','csv','txt','rtf'];
    $refs=[];
    if(preg_match_all('~(?<!!)\\[[^\\]]*\\]\\(([^)\\s]+)(?:\\s+"[^"]*")?\\)~',$content,$m)){
        foreach($m[1] as $href){
            $href=html_entity_decode((string)$href,ENT_QUOTES|ENT_HTML5,'UTF-8');
            if(preg_match('~^[a-z][a-z0-9+.-]*:~i',$href) || str_starts_with($href,'//') || str_starts_with($href,'#')) continue;
            $path=(string)(parse_url($href,PHP_URL_PATH)?:'');
            if(in_array(strtolower(pathinfo($path,PATHINFO_EXTENSION)),$allowed,true)) $refs[]=normPath($path);
        }
    }
    if(preg_match_all('~href\\s*=\\s*["\\\']([^"\\\']+)["\\\']~i',$content,$m)){
        foreach($m[1] as $href){
            $href=html_entity_decode((string)$href,ENT_QUOTES|ENT_HTML5,'UTF-8');
            if(preg_match('~^[a-z][a-z0-9+.-]*:~i',$href) || str_starts_with($href,'//') || str_starts_with($href,'#')) continue;
            $path=(string)(parse_url($href,PHP_URL_PATH)?:'');
            if(in_array(strtolower(pathinfo($path,PATHINFO_EXTENSION)),$allowed,true)) $refs[]=normPath($path);
        }
    }
    return array_values(array_unique(array_filter($refs,static fn(string $v): bool=>$v!=='')));
}

function deployedPageImageRefs(string $project, string $url): array {
    $path=parse_url($url,PHP_URL_PATH) ?: '/';
    $rel=trim($path,'/');
    $page=$project.'/dist/deploy/public/'.($rel===''?'':$rel.'/').'index.html';
    if (!is_file($page)) return [];
    $html=(string)file_get_contents($page); $refs=[];
    if (preg_match_all('~<img[^>]+src=["\\\']([^"\\\']+)["\\\'][^>]*>~i',$html,$m)) {
        foreach($m[1] as $src) {
            $p=parse_url(html_entity_decode((string)$src,ENT_QUOTES|ENT_HTML5,'UTF-8'),PHP_URL_PATH) ?: '';
            $p=normPath($p); if ($p!=='' && is_file($project.'/'.$p)) $refs[]=$p;
        }
    }
    // Some migrated pages intentionally have no inline image but do have the
    // correct existing social/hero reference in their last known-good output.
    if (!$refs && preg_match_all('~<meta[^>]+property=["\\\']og:image["\\\'][^>]+content=["\\\']([^"\\\']+)["\\\'][^>]*>~i',$html,$m)) {
        foreach($m[1] as $src) {
            $p=parse_url(html_entity_decode((string)$src,ENT_QUOTES|ENT_HTML5,'UTF-8'),PHP_URL_PATH) ?: '';
            $p=normPath($p); if ($p!=='' && is_file($project.'/'.$p)) $refs[]=$p;
        }
    }
    return array_values(array_unique($refs));
}
function wrapperForUrl(string $sourceRoot, string $url): ?string {
    $path = parse_url($url, PHP_URL_PATH) ?: '/';
    if ($path === '/') $rel='index.php';
    elseif (str_ends_with($path,'/')) $rel=trim($path,'/') . '/index.php';
    else $rel=trim($path,'/') . '.php';
    $file=rtrim($sourceRoot,"/\\") . '/' . str_replace('\\','/',$rel);
    return is_file($file) ? $file : null;
}
function sourceImageRefs(string $wrapper): array {
    $s=(string)file_get_contents($wrapper); $refs=[];
    if (preg_match_all('~(?:["\'\(])(/images/[^"\'\)\s?#>]+)~i',$s,$m)) {
        foreach ($m[1] as $r) {
            $r=html_entity_decode(rawurldecode((string)$r), ENT_QUOTES|ENT_HTML5, 'UTF-8');
            if (!preg_match('~\.(?:png|jpe?g|gif|webp|svg)$~i',$r)) continue;
            $refs[]=ltrim(substr($r,strlen('/images/')),'/');
        }
    }
    return array_values(array_unique($refs));
}
function chooseRef(array $refs, string $requested, array $node): array {
    // Ignore social-card derivatives. If the working source page contains exactly
    // one remaining image reference, that reference is authoritative for migration.
    $refs=array_values(array_filter($refs,fn($ref)=>!str_starts_with(strtolower((string)$ref),'social/')));
    if (count($refs)===1) return [$refs[0]];
    $requestedN=normalizeStem($requested); $slugN=normalizeStem((string)basename(trim((string)($node['url']??''),'/'))); $titleN=normalizeStem((string)($node['title']??''));
    $scored=[];
    foreach ($refs as $ref) {
        $n=normalizeStem($ref); $score=0;
        if ($requestedN!=='' && $n===$requestedN) $score+=250;
        elseif ($requestedN!=='' && (str_contains($n,$requestedN)||str_contains($requestedN,$n))) $score+=140;
        if ($slugN!=='' && str_contains($n,$slugN)) $score+=100;
        if ($titleN!=='' && str_contains($n,$titleN)) $score+=70;
        if (str_starts_with(strtolower(basename($ref)),'essay-')) $score+=15;
        $scored[]=['ref'=>$ref,'score'=>$score];
    }
    usort($scored,fn($a,$b)=>$b['score']<=>$a['score']);
    if (!$scored || $scored[0]['score']<=0) return [];
    if (isset($scored[1]) && $scored[1]['score']===$scored[0]['score']) return [];
    return [$scored[0]['ref']];
}

try {
    $graph=loadJson($graphFile);
    $activeTheme=activeThemeId($project);
    $themeAliases=themeMediaAliases($engine,$activeTheme);
    $nodes=$graph['nodes']??[]; if (is_array($nodes) && !array_is_list($nodes)) $nodes=array_values($nodes);
    $manifestFile=$project.'/MIGRATION-MANIFEST.json'; $sourceRoot='';
    if (is_file($manifestFile)) { $m=loadJson($manifestFile); $sourceRoot=(string)($m['sourceRoot']??''); }
    $mapping=['image'=>[],'download'=>[]]; $items=[]; $unresolved=[]; $resolvedCount=0; $exactCount=0; $sourceCount=0; $persistedCount=0; $deployedOutputCount=0; $themeAliasCount=0;
    // A migrated RP project must remain buildable after the original website is gone.
    // Reuse mappings from the last successful audit when their project-local target
    // still exists. The source website is only a migration-time fallback.
    $previousMappings=['image'=>[],'download'=>[]];
    $previousMapFile=$project.'/storage/rp/asset-map.json';
    if (is_file($previousMapFile)) {
        try {
            $previous=loadJson($previousMapFile);
            if (isset($previous['mappings']) && is_array($previous['mappings'])) {
                $previousMappings=array_replace($previousMappings,$previous['mappings']);
            }
        } catch (Throwable $ignored) { /* A stale audit must never break a fresh audit. */ }
    }

    foreach ((array)$nodes as $node) {
        if (!is_array($node)) continue;
        $nodeId=(string)($node['id']??''); if ($nodeId==='') continue;
        $status=strtolower(trim((string)($node['status']??(($node['meta']['status']??'')))));
        $editoriallyExcluded=in_array($status,['draft','unpublished','private'],true);
        $published=!$editoriallyExcluded && (!empty($node['home']) || !empty($node['published']));
        if (!$published) continue;
        $requested=(string)($node['image']??'');
        if ($requested!=='') {
            $status='unresolved'; $resolved=null; $method=null;

            // RP Theme Media Library: @theme/alias is resolved only against the
            // active theme and only when the declared library file actually exists.
            if(str_starts_with(trim($requested),'@')){
                $aliasKey=strtolower(trim($requested));
                $prefix='@'.$activeTheme.'/';
                if(!str_starts_with($aliasKey,$prefix)){
                    $status='wrong-theme-alias';
                } elseif(isset($themeAliases[$aliasKey])){
                    $resolved=$themeAliases[$aliasKey];
                    $status='resolved';
                    $method='theme-media-alias';
                    $themeAliasCount++;
                } else {
                    $status='unresolved-theme-media-alias';
                }
            }

            $direct=!str_starts_with(trim($requested),'@')?directPublicCandidate($project,$requested,'image'):null;
            if($resolved===null&&$direct!==null){$resolved=$direct;$status='resolved';$method='exact-current-file';$exactCount++;}
            $persisted=(string)($previousMappings['image'][$nodeId][$requested]??'');
            if($resolved===null && !str_starts_with(trim($requested),'@') && $persisted!=='' && is_file($project.'/'.normPath($persisted))) {
                $resolved=normPath($persisted); $status='resolved'; $method='persisted-project-mapping'; $persistedCount++;
            }
            $direct=($resolved===null && !str_starts_with(trim($requested),'@')) ? directPublicCandidate($project,$requested,'image') : null;
            if ($resolved===null && $direct!==null) { $resolved=$direct; $status='resolved'; $method='direct-project-path'; $exactCount++; }
            $matches=($resolved===null && !str_starts_with(trim($requested),'@')) ? publicCandidates($project,$requested,'image') : [];
            if ($resolved===null && count($matches)===1) { $resolved=$matches[0]; $status='resolved'; $method='exact-or-unique-basename'; $exactCount++; }
            elseif ($resolved===null && count($matches)>1) { $status='ambiguous'; }
            if ($resolved===null && !str_starts_with(trim($requested),'@') && $sourceRoot!=='' && is_dir($sourceRoot)) {
                $wrapper=wrapperForUrl($sourceRoot,(string)($node['url']??''));
                if ($wrapper) {
                    $refs=sourceImageRefs($wrapper); $chosen=chooseRef($refs,$requested,$node);
                    if (count($chosen)===1) {
                        // For a migrated site the working source wrapper is authoritative.
                        // Prefer the same relative path under project/images before any
                        // basename-wide search, which can be ambiguous across copied roots.
                        $sourceRef=normPath($chosen[0]);
                        $direct=$project.'/images/'.$sourceRef;
                        if (is_file($direct)) {
                            $resolved='images/'.$sourceRef; $status='resolved';
                            $method='source-wrapper-authoritative'; $sourceCount++;
                        } else {
                            $m2=publicCandidates($project,$sourceRef,'image');
                            if (count($m2)===1) { $resolved=$m2[0]; $status='resolved'; $method='source-wrapper-reference'; $sourceCount++; }
                        }
                    }
                }
            }
            if ($resolved===null && !str_starts_with(trim($requested),'@')) {
                // A migrated site's last known-good deployment is an authoritative
                // one-time source for resolving renamed legacy assets. Once found,
                // the mapping is persisted to project storage and future clean builds
                // no longer need the old source website or this old deployment.
                $refs=deployedPageImageRefs($project,(string)($node['url']??''));
                if (count($refs)===1) {
                    $resolved=$refs[0]; $status='resolved'; $method='migrated-deployment-reference'; $deployedOutputCount++;
                } elseif (count($refs)>1) {
                    $chosen=chooseRef($refs,$requested,$node);
                    if (count($chosen)===1) { $resolved=$chosen[0]; $status='resolved'; $method='migrated-deployment-reference'; $deployedOutputCount++; }
                }
            }
            if ($resolved!==null) { $mapping['image'][$nodeId][$requested]=$resolved; $resolvedCount++; }
            else $unresolved[]=['kind'=>'image','nodeId'=>$nodeId,'title'=>(string)($node['title']??''),'url'=>(string)($node['url']??''),'requested'=>$requested,'status'=>$status];
            $items[]=['kind'=>'image','nodeId'=>$nodeId,'title'=>(string)($node['title']??''),'url'=>(string)($node['url']??''),'requested'=>$requested,'resolved'=>$resolved,'status'=>$status,'method'=>$method];
        }
        foreach ((array)($node['downloads']??[]) as $dl) {
            if (!is_array($dl)) continue; $requested=(string)($dl['location']??''); if ($requested==='') continue;
            $persisted=(string)($previousMappings['download'][$nodeId][$requested]??''); $resolved=null; $method=null;
            if ($persisted!=='' && is_file($project.'/'.normPath($persisted))) { $resolved=normPath($persisted); $method='persisted-project-mapping'; $persistedCount++; }
            $direct=$resolved===null ? directPublicCandidate($project,$requested,'download') : null; if ($resolved===null && $direct!==null) { $resolved=$direct; $method='direct-project-path'; }
            $matches=$resolved===null ? publicCandidates($project,$requested,'download') : []; if ($resolved===null && count($matches)===1) { $resolved=$matches[0]; $method='exact-or-unique-basename'; }
            $status=$resolved?'resolved':(count($matches)>1?'ambiguous':'unresolved');
            if ($resolved) { $mapping['download'][$nodeId][$requested]=$resolved; $resolvedCount++; } else $unresolved[]=['kind'=>'download','nodeId'=>$nodeId,'title'=>(string)($node['title']??''),'url'=>(string)($node['url']??''),'requested'=>$requested,'status'=>$status];
            $items[]=['kind'=>'download','nodeId'=>$nodeId,'title'=>(string)($node['title']??''),'url'=>(string)($node['url']??''),'requested'=>$requested,'resolved'=>$resolved,'status'=>$status,'method'=>$method];
        }

        foreach (contentDownloadRefs($node) as $requested) {
            if (isset($mapping['download'][$nodeId][$requested])) continue;
            $persisted=(string)($previousMappings['download'][$nodeId][$requested]??''); $resolved=null; $method=null;
            if ($persisted!=='' && is_file($project.'/'.normPath($persisted))) { $resolved=normPath($persisted); $method='persisted-project-mapping'; $persistedCount++; }
            $direct=$resolved===null ? directPublicCandidate($project,$requested,'download') : null;
            if ($resolved===null && $direct!==null) { $resolved=$direct; $method='content-direct-project-path'; }
            $matches=$resolved===null ? publicCandidates($project,$requested,'download') : [];
            if ($resolved===null && count($matches)===1) { $resolved=$matches[0]; $method='content-exact-or-unique-basename'; }
            $status=$resolved?'resolved':(count($matches)>1?'ambiguous':'unresolved-content-link');
            if ($resolved) { $mapping['download'][$nodeId][$requested]=$resolved; $resolvedCount++; }
            else $unresolved[]=['kind'=>'download','nodeId'=>$nodeId,'title'=>(string)($node['title']??''),'url'=>(string)($node['url']??''),'requested'=>$requested,'status'=>$status];
            $items[]=['kind'=>'download','nodeId'=>$nodeId,'title'=>(string)($node['title']??''),'url'=>(string)($node['url']??''),'requested'=>$requested,'resolved'=>$resolved,'status'=>$status,'method'=>$method];
        }
    }

    $outDir=$project.'/storage/rp'; if (!is_dir($outDir) && !mkdir($outDir,0777,true) && !is_dir($outDir)) throw new RuntimeException('Cannot create storage/rp.');
    $report=[
        'schemaVersion'=>'1.0','projectId'=>$id,'generatedAt'=>date(DATE_ATOM),'sourceRoot'=>$sourceRoot,
        'summary'=>['checked'=>count($items),'resolved'=>$resolvedCount,'unresolved'=>count($unresolved),'exactOrUnique'=>$exactCount,'sourceWrapperMappings'=>$sourceCount,'persistedProjectMappings'=>$persistedCount,'migratedDeploymentMappings'=>$deployedOutputCount,'themeMediaAliases'=>$themeAliasCount],
        'mappings'=>$mapping,'unresolved'=>$unresolved,'items'=>$items
    ];
    $json=json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE); if($json===false) throw new RuntimeException('Could not encode asset report.');
    // Missing page images are non-blocking: publish the page without an image.
    // Missing/ambiguous downloads remain blocking because they are explicit content links.
    $blockingUnresolved=array_values(array_filter($unresolved,static fn($u)=>($u['kind']??'')!=='image'));
    $optionalImageWarnings=array_values(array_filter($unresolved,static fn($u)=>($u['kind']??'')==='image'));
    if ($blockingUnresolved) {
        file_put_contents($outDir.'/asset-map.candidate.json',$json."\n");
    } else {
        $tmp=$outDir.'/asset-map.json.tmp'; file_put_contents($tmp,$json."\n",LOCK_EX);
        if (is_file($outDir.'/asset-map.json')) @unlink($outDir.'/asset-map.json');
        if (!@rename($tmp,$outDir.'/asset-map.json')) throw new RuntimeException('Could not activate verified asset map.');
        if (is_file($outDir.'/asset-map.candidate.json')) @unlink($outDir.'/asset-map.candidate.json');
    }
    file_put_contents($project.'/ASSET-AUDIT-REPORT.json',$json."\n");
    $txt="RP Asset Audit & Resolution\r\n===========================\r\nProject: {$id}\r\nActive theme: {$activeTheme}\r\nChecked: ".count($items)."\r\nResolved: {$resolvedCount}\r\nUnresolved: ".count($unresolved)."\r\nTheme media aliases: {$themeAliasCount}\r\nSource-wrapper mappings: {$sourceCount}\r\nPersisted project mappings: {$persistedCount}\r\nMigrated deployment mappings: {$deployedOutputCount}\r\n";
    if ($unresolved) { $txt.="\r\nUNRESOLVED\r\n"; foreach($unresolved as $u) $txt.=" - {$u['title']} [{$u['kind']}]: {$u['requested']} ({$u['status']})\r\n"; }
    file_put_contents($project.'/ASSET-AUDIT-REPORT.txt',$txt);
    echo "Asset audit: ".count($items)." references checked; {$resolvedCount} resolved; ".count($unresolved)." unresolved.\n";
    echo "Asset map: {$outDir}/asset-map.json\n";
    echo "Report: {$project}/ASSET-AUDIT-REPORT.json\n";
    if ($optionalImageWarnings) { fwrite(STDERR,"Asset warning: ".count($optionalImageWarnings)." unresolved/ambiguous image reference(s); affected pages will be published without those images.\n"); }
    if ($blockingUnresolved) { fwrite(STDERR,"Asset preflight failed: ".count($blockingUnresolved)." unresolved/ambiguous required download reference(s) remain.\n"); exit(1); }
    exit(0);
} catch (Throwable $e) { fwrite(STDERR,"Asset audit failed: ".$e->getMessage()."\n"); exit(1); }
