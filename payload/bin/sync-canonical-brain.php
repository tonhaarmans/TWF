<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);

$engine=dirname(__DIR__);
require_once $engine.'/app/core/BrainModeDetector.php';
require_once $engine.'/app/core/TheBrainPublication.php';
require_once $engine.'/app/core/TheBrainNoteRecovery.php';

$projectId=trim((string)($argv[1]??''));
$source=trim((string)($argv[2]??''));
if($projectId===''||$source===''){fwrite(STDERR,"Usage: php sync-canonical-brain.php <project-id> <brain-export-folder>\n");exit(2);}

$project=$engine.'/projects/'.$projectId;
$graphFile=$project.'/graph.json';
$initialImport=!is_file($graphFile);
$source=rtrim(str_replace('\\','/',$source),'/');
if(is_dir($source.'/export') && is_file($source.'/export/thoughts.json')) $source.='/export';
foreach(['thoughts.json','links.json'] as $f) if(!is_file($source.'/'.$f)){fwrite(STDERR,"Brain export is missing {$f}.\n");exit(1);}

function readNdjson(string $file): array {
    $out=[];
    foreach(file($file,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES)?:[] as $line){
        $line=preg_replace('/^\xEF\xBB\xBF/','',$line)??$line;
        $j=json_decode($line,true);
        if(is_array($j))$out[]=$j;
    }
    return $out;
}
function statusState(array $meta): ?bool {
    $s=strtolower(trim((string)($meta['status']??'')));
    if(in_array($s,['draft','unpublished','private'],true))return false;
    if(in_array($s,['published','publish','public'],true))return true;
    if(array_key_exists('published',$meta))return filter_var($meta['published'],FILTER_VALIDATE_BOOLEAN,FILTER_NULL_ON_FAILURE);
    return null;
}
function normaliseUrl(string $url): string {
    $url='/' . trim($url,'/');
    return $url==='/'?'/':$url.'/';
}
function uniqueContentUrl(string $title,string $id,array &$used): string {
    $slug=BrainModeDetector::slug($title,'page');
    $url='/'.$slug.'/';
    if(isset($used[$url])){
        $suffix=substr(preg_replace('/[^a-zA-Z0-9]/','',$id)??'',0,8);
        if($suffix==='')$suffix=substr(sha1($id),0,8);
        $url='/'.$slug.'-'.$suffix.'/';
    }
    $used[$url]=true;
    return $url;
}


/**
 * Read the original website source recorded by the RP migrator.
 * The migrated source is always treated as read-only.
 */
function migratedSourceRoot(string $project): ?string {
    // RP 1.0 Phase 2.2: project.json is the authoritative current project
    // configuration. The old migration manifest is retained only as a legacy
    // fallback so Update and Build resolve the same user-owned source tree.
    $projectFile=$project.'/project.json';
    if(is_file($projectFile)){
        try{
            $cfg=json_decode((string)file_get_contents($projectFile),true,512,JSON_THROW_ON_ERROR);
            $root=trim((string)($cfg['migration']['sourceRoot']??''));
            if($root!==''){
                $root=rtrim(str_replace('\\','/',$root),'/');
                if(is_dir($root)) return $root;
            }
        }catch(Throwable){
            // Fall through to the legacy manifest.
        }
    }

    $manifestFile=$project.'/MIGRATION-MANIFEST.json';
    if(!is_file($manifestFile)) return null;
    try{
        $m=json_decode((string)file_get_contents($manifestFile),true,512,JSON_THROW_ON_ERROR);
    }catch(Throwable){ return null; }
    $root=trim((string)($m['sourceRoot']??''));
    return $root!==''&&is_dir($root)?rtrim(str_replace('\\','/',$root),'/'):null;
}

function migratedWrapperPath(string $sourceRoot,string $url): ?string {
    $url=trim($url);
    if($url==='') return null;
    if($url==='/') return $sourceRoot.'/index.php';
    $path=trim($url,'/');
    return $sourceRoot.'/'.$path.(str_ends_with($url,'/')?'/index.php':'.php');
}

/** Editable user-owned HTML source for a canonical URL. */
function editableHtmlPath(string $sourceRoot,string $url): ?string {
    $url=trim($url);
    if($url==='') return null;
    if($url==='/') return $sourceRoot.'/index.html';
    $path=trim($url,'/');
    // Canonical RP/WOW URLs end in a slash and are materialized as
    // directory/index.html.  Extension-style URLs remain flat .html files.
    return str_ends_with($url,'/')
        ? $sourceRoot.'/'.$path.'/index.html'
        : $sourceRoot.'/'.$path.'.html';
}


/**
 * Extract the static HTML inside <section class="page-section">.
 * PHP include/require component calls are stripped, but executable/dynamic PHP
 * makes the wrapper ineligible for automatic refresh.
 */
function migratedPageSection(string $file): array {
    if(!is_file($file)) return ['status'=>'missing','content'=>''];
    $txt=(string)file_get_contents($file);

    // RP 0.9 safety contract: only explicitly marked author-owned content
    // may flow from an editable HTML page back into graph.json.
    if(preg_match('~<!--\s*RP:CONTENT-START\s*-->(.*?)<!--\s*RP:CONTENT-END\s*-->~is',$txt,$m)){
        return ['status'=>'static','content'=>trim((string)$m[1])];
    }

    // Existing unmarked WOW pages are deliberately left untouched.
    return ['status'=>'no-section','content'=>''];
}

/**
 * Editable page-source workflow for migrated/custom projects.
 *
 * If a project already uses wow-page-section wrappers, that is treated as an
 * opt-in signal for editable PHP page sources. New published page nodes get a
 * wrapper only when the target file does not exist. Existing files are NEVER
 * overwritten.
 */
function contentSyncStateFile(string $project): string { return $project.'/storage/rp/content-sync-state.json'; }
function contentSyncHash(string $content): string { return hash('sha256',str_replace(["\r\n","\r"],"\n",trim($content))); }
function loadContentSyncState(string $project): array {
    $file=contentSyncStateFile($project);
    if(!is_file($file)) return ['schemaVersion'=>'2.0','pages'=>[]];
    try{
        $x=json_decode((string)file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
        // Phase 2.3 deliberately starts a fresh baseline. Version 1 hashes may
        // have been derived after editable content was merged into graph.json,
        // so they cannot safely prove what TheBrain contained.
        if(!is_array($x)||(string)($x['schemaVersion']??'')!=='2.0') return ['schemaVersion'=>'2.0','pages'=>[]];
        return $x;
    }catch(Throwable){return ['schemaVersion'=>'2.0','pages'=>[]];}
}
function editableContentForUrl(string $project,string $url): ?string {
    $root=migratedSourceRoot($project); if($root===null)return null;
    $file=editableHtmlPath($root,$url); if($file===null||!is_file($file))return null;
    $x=migratedPageSection($file); return (($x['status']??'')==='static')?(string)$x['content']:null;
}
function inspectContentSync(array $nodes,string $project,array $state,array $sourceNotes): array {
    $old=is_array($state['pages']??null)?$state['pages']:[];$decisions=[];$conflicts=[];$pages=[];
    foreach($nodes as $n){
        if(!is_array($n))continue;
        $id=(string)($n['id']??'');$url=trim((string)($n['url']??''));
        if($id===''||$url==='')continue;

        // Phase 2.3 ownership rule: sourceHash is calculated directly from the
        // freshly exported TheBrain Notes.md body, never from graph.json or a
        // node after migrated/editable content has been merged into it.
        $sourceEntry=is_array($sourceNotes[$id]??null)?$sourceNotes[$id]:[];
        $source=(string)($sourceEntry['body']??'');
        $editable=editableContentForUrl($project,$url);
        $sh=contentSyncHash($source);$eh=$editable===null?null:contentSyncHash($editable);
        $base=is_array($old[$id]??null)?$old[$id]:null;
        $override=false;$sc=false;$ec=false;

        if($base===null){
            $decision=$editable===null?'source':'seed';
        }else{
            $sc=$sh!==(string)($base['sourceHash']??'');
            $prevEh=$base['editableHash']??null;
            $ec=$eh!==$prevEh;
            $override=(bool)($base['editableOverride']??false);
            if($sc&&($ec||$override))$decision='conflict';
            elseif($sc)$decision='source';
            elseif($ec){$decision='editable';$override=true;}
            else $decision='unchanged';
        }

        $decisions[$id]=$decision;
        $pages[$id]=[
            'url'=>$url,
            'sourceHash'=>$sh,
            'sourceKind'=>'thebrain-notes-body',
            'editableHash'=>$eh,
            'editableOverride'=>$override,
            'decision'=>$decision
        ];
        if($decision==='conflict')$conflicts[]=[
            'id'=>$id,'title'=>(string)($n['title']??''),'url'=>$url,
            'sourceChanged'=>$sc,'editableChanged'=>$ec,'editableOverride'=>$override,
            'sourceKind'=>'thebrain-notes-body',
            // Local conflict UI payload. sourceContent is the normalized content
            // RP would place in graph.json; editableContent is exactly the
            // marker-owned HTML. Neither value is written anywhere on failure.
            'sourceHash'=>$sh,'editableHash'=>$eh,
            'sourceContent'=>(string)($n['content']??''),
            'editableContent'=>$editable
        ];
    }
    return ['decisions'=>$decisions,'conflicts'=>$conflicts,'pages'=>$pages];
}
function saveContentSyncState(string $project,array $pages): void {
    $file=contentSyncStateFile($project);$dir=dirname($file);if(!is_dir($dir)&&!mkdir($dir,0777,true)&&!is_dir($dir))throw new RuntimeException('Could not create content sync state folder.');
    $data=['schemaVersion'=>'2.0','updatedAt'=>date(DATE_ATOM),'pages'=>$pages];$tmp=$file.'.tmp';file_put_contents($tmp,json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n");if(!rename($tmp,$file)){@unlink($tmp);throw new RuntimeException('Could not activate content sync state.');}
}

function ensureEditablePageSources(array &$nodes,string $project): array {
    // Safety first: canonical sync never creates or modifies user-owned website
    // files. New-page creation will be implemented separately from sync/build.
    return [
        'enabled'=>false,
        'sourceRoot'=>migratedSourceRoot($project),
        'created'=>0,
        'existing'=>0,
        'skipped'=>count($nodes),
        'createdFiles'=>[],
        'diagnostics'=>[]
    ];
}

/**
 * Refresh content previously imported from a migrated website without touching
 * TheBrain-owned metadata, relations, publication state or URLs.
 */
function refreshMigratedPageSections(array &$nodes,string $project,array $decisions=[]): array {
    $stats=['enabled'=>false,'sourceRoot'=>null,'checked'=>0,'refreshed'=>0,'unchanged'=>0,'missing'=>0,'noSection'=>0,'dynamic'=>0];
    $root=migratedSourceRoot($project);
    if($root===null) return $stats;
    $stats['enabled']=true;$stats['sourceRoot']=$root;
    foreach($nodes as &$node){
        if(!is_array($node)||((string)($node['contentSource']??''))!=='wow-page-section') continue;
        $url=trim((string)($node['url']??''));
        if($url==='') continue;
        $stats['checked']++;
        $id=(string)($node['id']??'');
        if(($decisions[$id]??'')==='source'){ $stats['unchanged']++; continue; }
        $legacy=migratedWrapperPath($root,$url);
        $html=editableHtmlPath($root,$url);
        $wrapper=($html!==null&&is_file($html))?$html:$legacy;
        $x=$wrapper===null?['status'=>'missing','content'=>'']:migratedPageSection($wrapper);
        $status=(string)($x['status']??'missing');
        if($status==='static'||$status==='includes-only'){
            $new=(string)($x['content']??'');
            if($new!==(string)($node['content']??'')){$node['content']=$new;$stats['refreshed']++;}
            else $stats['unchanged']++;
            $node['contentFormat']='html';
            $node['contentSource']='wow-page-section';
        }elseif($status==='dynamic')$stats['dynamic']++;
        elseif($status==='no-section')$stats['noSection']++;
        else $stats['missing']++;
    }
    unset($node);
    return $stats;
}

/**
 * TheBrain encodes Thought GUIDs in brain:// links as base64url using the
 * Windows/.NET GUID byte order (little-endian for the first 3 GUID fields).
 * Decode that token back to the canonical UUID used by thoughts.json.
 */
function brainTokenToUuid(string $token): ?string {
    $token=trim($token);
    if($token==='') return null;
    $b64=strtr($token,'-_','+/');
    $pad=strlen($b64)%4;
    if($pad!==0)$b64.=str_repeat('=',4-$pad);
    $raw=base64_decode($b64,true);
    if(!is_string($raw)||strlen($raw)!==16)return null;

    $hex=bin2hex($raw);
    $rev=static function(string $h): string {
        return implode('',array_reverse(str_split($h,2)));
    };
    return strtolower(
        $rev(substr($hex,0,8)).'-'.
        $rev(substr($hex,8,4)).'-'.
        $rev(substr($hex,12,4)).'-'.
        substr($hex,16,4).'-'.
        substr($hex,20,12)
    );
}

/**
 * Return the target Thought UUID encoded by a TheBrain link.
 *
 * Supported forms observed in TheBrain Notes:
 *   brain://<thought-token>/<slug>
 *   brain://api.thebrain.com/<brain-token>/<thought-token>/<slug>
 */
function brainUrlTargetUuid(string $url): ?string {
    $url=trim($url);
    if(preg_match('~^brain://api\.thebrain\.com/[^/]+/([^/]+)(?:/|$)~i',$url,$m)){
        return brainTokenToUuid((string)$m[1]);
    }
    if(preg_match('~^brain://([^/]+)(?:/|$)~i',$url,$m)){
        return brainTokenToUuid((string)$m[1]);
    }
    return null;
}

/**
 * Rewrite only local, published Thought links. Links to another Brain, missing
 * Thoughts, or structural/unpublished Thoughts are intentionally preserved.
 */

/**
 * Remove TheBrain-specific inline style wrappers from exported Note Markdown.
 *
 * Examples:
 *   :{Text:(style="color:#123456"):}:  -> Text
 *   :{:{★:(style="background-color:#fff"):}::(style="color:#222"):}: -> ★
 *
 * This deliberately strips presentation only. The visible text remains.
 */
function normalizeTheBrainNoteMarkup(string $content,array &$stats): string {
    if($content==='') return $content;

    $before=$content;
    $stats['styleWrappersRemoved']=$stats['styleWrappersRemoved']??0;
    $stats['layoutMarkersRemoved']=$stats['layoutMarkersRemoved']??0;

    if(str_contains($content,':{')){
        $pattern='~:\{((?:(?!:\{).)*?):\(style\s*=\s*(["\']).*?\2\):\}:~si';

        // TheBrain can nest style wrappers, so remove innermost wrappers repeatedly.
        for($i=0;$i<12;$i++){
            $next=preg_replace_callback(
                $pattern,
                static function(array $m) use (&$stats): string {
                    $stats['styleWrappersRemoved']++;
                    return (string)$m[1];
                },
                $content
            );
            if(!is_string($next)||$next===$content) break;
            $content=$next;
        }
    }

    // TheBrain exports centered/layout paragraphs with a visible ":-:" prefix.
    // Treat it only as a line-level layout marker: remove the marker while
    // preserving the image, Markdown, link or text that follows it.
    $content=preg_replace_callback(
        '~(?m)^[\x{00A0}\t ]*:-:[\t ]?~u',
        static function(array $m) use (&$stats): string {
            $stats['layoutMarkersRemoved']++;
            return '';
        },
        $content
    ) ?? $content;

    // Small cleanup for artifacts left by adjacent/nested style wrappers.
    $content=str_replace('::',':',$content);

    // Marker-only lines become blank lines; collapse excessive blank lines
    // without otherwise rewriting the author's Markdown.
    $content=preg_replace("~(?:\r?\n[ \t]*){4,}~", "\n\n\n", $content) ?? $content;

    if($content!==$before)$stats['notesChanged']=($stats['notesChanged']??0)+1;
    return $content;
}

function rewriteBrainLinks(string $content,array $pageUrlById,array $allSourceIds,array &$stats): string {
    if($content===''||stripos($content,'brain://')===false)return $content;

    $resolve=static function(string $url) use($pageUrlById,$allSourceIds,&$stats): string {
        $stats['found']++;
        $target=brainUrlTargetUuid($url);
        if($target===null){
            $stats['unrecognized']++;
            return $url;
        }
        if(isset($pageUrlById[$target])){
            $stats['converted']++;
            return (string)$pageUrlById[$target];
        }
        if(isset($allSourceIds[$target]))$stats['internalWithoutPublicPage']++;
        else $stats['externalOrMissing']++;
        return $url;
    };

    // Markdown links: [label](brain://...)
    $content=preg_replace_callback(
        '~(\[[^\]]*\]\()\s*(brain://[^)\s]+)(\))~i',
        static function(array $m) use($resolve): string {
            return $m[1].$resolve((string)$m[2]).$m[3];
        },
        $content
    ) ?? $content;

    // HTML links that may occur in Note source.
    $content=preg_replace_callback(
        '~(<a\b[^>]*\bhref\s*=\s*)(["\'])(brain://[^"\']+)\2~i',
        static function(array $m) use($resolve): string {
            return $m[1].$m[2].$resolve((string)$m[3]).$m[2];
        },
        $content
    ) ?? $content;

    return $content;
}

try{
    $legacyGraphFile=$project.'/brain/graph/graph.json';
    if($initialImport){
        // Older projects contain only a TheBrain relation index. Rebuild the
        // canonical nodes/content from the fresh export; do not copy that index
        // into graph.json, since its schema is different.
        $graph=['schemaVersion'=>'1.0','nodes'=>[],'relations'=>[]];
        if(is_file($legacyGraphFile)){
            $legacyRaw=(string)file_get_contents($legacyGraphFile);
            $legacy=json_decode(preg_replace('/^\xEF\xBB\xBF/','',$legacyRaw)??$legacyRaw,true,512,JSON_THROW_ON_ERROR);
            if(!is_array($legacy))throw new RuntimeException('Legacy Brain graph is invalid. No graph was changed.');
            if(is_array($legacy['nodes']??null)&&is_array($legacy['relations']??null))$graph=$legacy;
            else{
                $legacyHome=trim((string)($legacy['rootThoughtId']??''));
                if($legacyHome!=='')$graph['nodes'][]=['id'=>$legacyHome,'home'=>true,'url'=>'/','content'=>''];
            }
        }
    }else{
        $raw=(string)file_get_contents($graphFile);
        $raw=preg_replace('/^\xEF\xBB\xBF/','',$raw)??$raw;
        $graph=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    }
    if(!is_array($graph)||!is_array($graph['nodes']??null)||!is_array($graph['relations']??null))throw new RuntimeException('Existing graph.json has invalid canonical structure.');

    $oldNodes=$graph['nodes'];
    $oldBy=[];$homeCandidates=[];
    foreach($oldNodes as $i=>$n){
        if(!is_array($n)||!isset($n['id']))continue;
        $nid=(string)$n['id'];$oldBy[$nid]=[$i,$n];
        $structuredHome=strtolower(trim((string)($n['structuredPage']['kind']??$n['structured_page']['kind']??'')))==='home';
        if(!empty($n['home'])||((string)($n['url']??''))==='/'||$structuredHome)$homeCandidates[$nid]=true;
    }
    if(count($homeCandidates)>1)throw new RuntimeException('Safety stop: existing graph has more than one homepage candidate. No graph was changed.');
    $preservedHomeId=array_key_first($homeCandidates);

    $thoughts=readNdjson($source.'/thoughts.json');
    // Forgotten Thoughts remain in TheBrain exports but are outside the active source.
    $thoughts=array_values(array_filter($thoughts,static function(array $thought): bool {
        $forgotten=trim((string)($thought['ForgottenDateTime']??''));
        return $forgotten==='' || str_starts_with($forgotten,'0001-01-01');
    }));
    $links=TheBrainPublication::orderedLinks(readNdjson($source.'/links.json'));
    if($thoughts===[])throw new RuntimeException('TheBrain export contains no Thoughts.');

    $recoveredNotes=TheBrainNoteRecovery::files($source,$thoughts,$project);
    $detected=BrainModeDetector::detect($source);
    foreach($recoveredNotes as $recoveredFile){[$recoveredMeta]=BrainModeDetector::readNote($recoveredFile);if($recoveredMeta)$detected['mode']='rp-aware';}
    if($recoveredNotes)echo 'Recovered '.count($recoveredNotes).' missing exported note(s) from configured local Brain folder.'.PHP_EOL;
    $brainMode=(string)$detected['mode'];

    $sourceIds=[];$thoughtBy=[];
    foreach($thoughts as $t){$id=trim((string)($t['Id']??''));if($id==='')continue;$sourceIds[$id]=true;$thoughtBy[$id]=$t;}

    // Build relations first so content-only mode can choose a sensible root Thought.
    $relations=[];$seen=[];$hasNormalParent=[];
    foreach($links as $l){
        $code=(int)($l['Relation']??0);$a=(string)($l['ThoughtIdA']??'');$b=(string)($l['ThoughtIdB']??'');
        if($a===''||$b===''||!isset($sourceIds[$a])||!isset($sourceIds[$b]))continue;
        if($code===1){$from=$a;$to=$b;$type='child';}
        elseif($code===2){$from=$b;$to=$a;$type='child';}
        elseif($code===3){$from=$a;$to=$b;$type='jump';}
        else continue;
        $key=$type.'|'.$from.'|'.$to;if(isset($seen[$key]))continue;$seen[$key]=true;
        $relations[]=['from'=>$from,'to'=>$to,'type'=>$type,'sourceRelationCode'=>$code];
        if($type==='child'&&(int)($thoughtBy[$from]['Kind']??1)===1&&(int)($thoughtBy[$to]['Kind']??1)===1)$hasNormalParent[$to]=true;
    }

    $noteBy=[];$explicitHomeIds=[];$excluded=[];
    foreach($thoughts as $t){
        $id=trim((string)($t['Id']??''));if($id==='')continue;
        $file=$recoveredNotes[$id]??($source.'/'.$id.'/Notes.md');
        [$meta,$body]=BrainModeDetector::readNote($file);
        $noteBy[$id]=['exists'=>is_file($file),'meta'=>$meta,'body'=>$body];
        if(TheBrainPublication::isPrivate($t) || ($brainMode==='rp-aware' && statusState($meta)===false))$excluded[$id]=true;
        if($brainMode==='rp-aware'&&(BrainModeDetector::yes($meta['home']??null) || (isset($meta['url']) && trim((string)$meta['url'])!=='' && normaliseUrl((string)$meta['url'])==='/')))$explicitHomeIds[]=$id;
    }
    if(count($explicitHomeIds)>1)throw new RuntimeException('More than one Thought is marked as the homepage. Choose one homepage in the publishing settings before importing. No graph was changed.');
    // In publication-aware mode, never select a homepage inside an excluded branch.
    if($brainMode==='rp-aware'){
        do{$changed=false;foreach($relations as $rel){if($rel['type']==='child'&&isset($excluded[$rel['from']])&&!isset($excluded[$rel['to']])){$excluded[$rel['to']]=true;$changed=true;}}}while($changed);
    }
    $eligible=function(string $id)use($thoughtBy,$noteBy,$excluded,$brainMode):bool{
        if(!isset($thoughtBy[$id])||isset($excluded[$id])||(int)($thoughtBy[$id]['Kind']??1)!==1)return false;
        $m=$noteBy[$id]['meta']??[];
        return $brainMode!=='rp-aware'||!in_array(strtolower(trim((string)($m['page']??''))),['no','false','0','off'],true);
    };
    $sourceHomeId=TheBrainPublication::rootId($thoughts,$hasNormalParent);
    $projectSettings=is_file($project.'/project.json')?json_decode((string)file_get_contents($project.'/project.json'),true):[];
    $existingHome=$preservedHomeId!==null&&isset($sourceIds[$preservedHomeId]);
    $repairAutomaticHome=($projectSettings['homepage_policy']??'automatic')!=='preserve' && $brainMode==='content-only' && ($initialImport || !$existingHome || (($graph['homepageSelection']['mode']??'')==='automatic-content-only' && ($graph['homepageSelection']['selectedId']??null)===$preservedHomeId));
    $homeId=$existingHome&&!$repairAutomaticHome?$preservedHomeId:($explicitHomeIds[0]??null);
    if($homeId!==null&&!$eligible($homeId))throw new RuntimeException('The selected homepage is private, unpublished or not a page. Choose a public homepage before importing. No graph was changed.');
    if($existingHome&&$explicitHomeIds&&$explicitHomeIds[0]!==$preservedHomeId&&!$repairAutomaticHome)throw new RuntimeException('The source specifies a different homepage from the existing website. No graph was changed.');
    if($homeId===null){
        // Prefer a public root; cyclic graphs or restricted roots may have none.
        foreach([true,false] as $rootOnly){
            foreach($thoughts as $t){
                $id=trim((string)($t['Id']??''));if(!$eligible($id)||($rootOnly&&isset($hasNormalParent[$id])))continue;
                $m=$noteBy[$id]['meta'];
                if($brainMode==='rp-aware'&&trim((string)($m['url']??''))!=='')continue;
                $homeId=$id;break 2;
            }
        }
    }
    if($homeId===null)throw new RuntimeException('No public homepage could be selected. A public Thought is needed to start the website. No graph was changed.');
    if($brainMode==='rp-aware'&&trim((string)($noteBy[$homeId]['meta']['url']??''))!==''&&normaliseUrl((string)$noteBy[$homeId]['meta']['url'])!=='/')throw new RuntimeException('The selected homepage has a different explicit URL. Set its homepage URL to / before importing. No graph was changed.');

    $newNodes=[];$updated=0;$added=0;$usedUrls=['/'=>true];
    foreach($thoughts as $t){
        $id=trim((string)($t['Id']??''));if($id==='')continue;
        $title=(string)($t['Name']??$id);
        $note=$noteBy[$id]??['exists'=>false,'meta'=>[],'body'=>''];
        $meta=(array)$note['meta'];
        $old=$oldBy[$id][1]??null;
        $node=is_array($old)?$old:['id'=>$id,'content'=>'','contentFormat'=>'markdown'];
        $node['id']=$id;$node['kind']=(int)($t['Kind']??1);
        $markupStats=$markupStats??['notesChanged'=>0,'styleWrappersRemoved'=>0,'layoutMarkersRemoved'=>0];
        $noteBody=normalizeTheBrainNoteMarkup((string)$note['body'],$markupStats);
        $migratedContentSource=(string)($old['contentSource']??'');
        $preserveMigratedBody=trim($noteBody)==='' && in_array($migratedContentSource,['wow-page-section','wow-special-static','wow-special-intro'],true);
        if(!$preserveMigratedBody){
            $node['content']=$noteBody;
            $node['contentFormat']='markdown';
        }

        if($brainMode==='content-only'){
            // Ordinary Brain: Note = page. No Note = structural Thought. No RP metadata required.
            $node['title']=$title;
            unset($node['status'],$node['page'],$node['meta'],$node['type'],$node['summary'],$node['description'],$node['tags'],$node['navigation'],$node['redirect-from'],$node['feed'],$node['feed-date'],$node['published-date'],$node['updated'],$node['page-css'],$node['page-js'],$node['image']);
            $isHome=$id===$homeId;
            $pageDefined=(int)($t['Kind']??1)===1;
            $node['pageDefined']=$pageDefined;$node['home']=$isHome;$node['published']=$pageDefined;
            if($isHome)$node['url']='/';
            elseif($pageDefined){
                $oldUrl=trim((string)($old['url']??''));
                if($oldUrl!==''&&$oldUrl!=='/'&&!isset($usedUrls[normaliseUrl($oldUrl)])){$url=normaliseUrl($oldUrl);$usedUrls[$url]=true;}
                else $url=uniqueContentUrl($title,$id,$usedUrls);
                $node['url']=$url;
            }else unset($node['url']);
        }else{
            // Preserve all entity, localization and theme metadata; UUID remains node identity.
            $node['meta']=$meta;
            // RP-aware Brain: explicit metadata remains authoritative.
            $node['title']=(string)($meta['title']??$title);
            $status=trim((string)($meta['status']??''));if($status!=='')$node['status']=$status;else unset($node['status']);
            $pageRaw=strtolower(trim((string)($meta['page']??'')));
            $explicitPageNo=in_array($pageRaw,['no','false','0','off'],true);
            $explicitPageYes=in_array($pageRaw,['yes','true','1','on'],true);
            $hasExplicitUrl=array_key_exists('url',$meta)&&trim((string)$meta['url'])!=='';
            $url=$hasExplicitUrl?normaliseUrl((string)$meta['url']):trim((string)($node['url']??''));
            // Published category entities need an overview page even with metadata-only notes.
            if (!$explicitPageNo && strtolower((string)($meta['type']??''))==='category' && statusState($meta)===true && $url==='') {
                $url='/categories/'.BrainModeDetector::slug((string)($meta['id']??$title),'category').'/';
            }
            $isPreservedHome=$id===$homeId;
            if($isPreservedHome&&!$hasExplicitUrl)$url='/';
            $pageDefined=$explicitPageNo?false:($explicitPageYes||$hasExplicitUrl||$url!==''||trim($noteBody)!==''||$isPreservedHome);
            $node['pageDefined']=$pageDefined;
            if($pageRaw!=='')$node['page']=$pageRaw;else unset($node['page']);
            $publication=statusState($meta);
            $node['published']=$explicitPageNo?false:($publication??($pageDefined&&$url!==''));
            $node['home']=$explicitPageNo?false:($url==='/'||$isPreservedHome);
            if($pageDefined&&$url!=='')$node['url']=normaliseUrl($url);elseif(!$pageDefined)unset($node['url']);
            foreach(['type','summary','description','tags','navigation','redirect-from','feed','feed-date','published-date','updated','page-css','page-js'] as $k){
                if(array_key_exists($k,$meta)&&trim((string)$meta[$k])!=='')$node[$k]=$meta[$k];else unset($node[$k]);
            }
            if(array_key_exists('image',$meta)&&trim((string)$meta['image'])!=='')$node['image']=trim((string)$meta['image']);else unset($node['image']);
        }

        if(TheBrainPublication::isPrivate($t)){ $node['status']='private'; $node['published']=false; $node['home']=false; }
        $node['sourceAccess']=(int)($t['ACType']??0);
        $newNodes[]=$node;if($old===null)$added++;else$updated++;
    }

    $graph['sourceHomeId']=$sourceHomeId;
    $missing=[];foreach($oldBy as $id=>[$i,$n])if(!isset($sourceIds[$id]))$missing[]=$id;
    $removed=count($missing);

    // Draft/private/unpublished parent excludes its complete child branch in RP-aware mode.
    if($brainMode==='rp-aware'){
        $excluded=[];
        foreach($newNodes as $n){$s=strtolower(trim((string)($n['status']??'')));if(in_array($s,['draft','unpublished','private'],true))$excluded[(string)$n['id']]=true;}
        $changed=true;
        while($changed){$changed=false;foreach($relations as $r){if(($r['type']??'')!=='child')continue;$from=(string)($r['from']??'');$to=(string)($r['to']??'');if(isset($excluded[$from])&&!isset($excluded[$to])){$excluded[$to]=true;$changed=true;}}}
        foreach($newNodes as &$n){if(isset($excluded[(string)$n['id']]))$n['published']=false;}unset($n);
    }

    $homes=array_values(array_filter($newNodes,static fn(array $n):bool=>!empty($n['home'])&&!empty($n['published'])&&!empty($n['pageDefined'])&&((string)($n['url']??''))==='/'));
    if(count($homes)!==1)throw new RuntimeException('Safety stop: synchronized graph must contain exactly one homepage with URL /. No graph was changed.');
    if(!$repairAutomaticHome&&$preservedHomeId!==null&&isset($sourceIds[$preservedHomeId])&&(string)$homes[0]['id']!==$preservedHomeId)throw new RuntimeException('Safety stop: synchronized homepage identity changed. No graph was changed.');

    // RP 1.0 Phase 2: compare incoming source content with editable content
    // against the last successful Update baseline. Never silently choose when
    // both sides changed.
    $contentSyncState=loadContentSyncState($project);
    $contentSync=inspectContentSync($newNodes,$project,$contentSyncState,$noteBy);
    if(!empty($contentSync['conflicts'])){
        $conflictReport=['schemaVersion'=>'1.0','projectId'=>$projectId,'detectedAt'=>date(DATE_ATOM),'status'=>'conflict','policy'=>'No graph or editable source was changed. Resolve source-vs-editable conflicts explicitly before Update.','conflicts'=>$contentSync['conflicts']];
        file_put_contents($project.'/CONTENT-SYNC-CONFLICTS.json',json_encode($conflictReport,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n");
        $c=$contentSync['conflicts'][0];
        throw new RuntimeException('Content conflict: source and editable page both changed for '.($c['title']!==''?$c['title']:$c['url']).'. No graph was changed. See CONTENT-SYNC-CONFLICTS.json.');
    }

    // Editable page-source workflow: create a skeleton for every new published
    // page before refreshing migrated content. Existing source pages are sacred.
    $editablePageSources=ensureEditablePageSources($newNodes,$project);

    // Refresh editable/migrated page HTML after TheBrain metadata/relations sync.
    $migratedContentRefresh=refreshMigratedPageSections($newNodes,$project,$contentSync['decisions']);

    // Convert TheBrain-internal Note links into ordinary website links.
    // This is generic for every TheBrain source mode: RP-aware and content-only.
    $pageUrlById=[];
    foreach($newNodes as $n){
        $nid=strtolower(trim((string)($n['id']??'')));
        $url=trim((string)($n['url']??''));
        if($nid!==''&&!empty($n['pageDefined'])&&!empty($n['published'])&&$url!==''){
            $pageUrlById[$nid]=normaliseUrl($url);
        }
    }
    $sourceIdsLower=[];
    foreach(array_keys($sourceIds) as $sid)$sourceIdsLower[strtolower((string)$sid)]=true;
    $brainLinkStats=[
        'found'=>0,
        'converted'=>0,
        'internalWithoutPublicPage'=>0,
        'externalOrMissing'=>0,
        'unrecognized'=>0
    ];
    foreach($newNodes as &$n){
        if(!is_array($n))continue;
        $n['content']=rewriteBrainLinks(
            (string)($n['content']??''),
            $pageUrlById,
            $sourceIdsLower,
            $brainLinkStats
        );
    }
    unset($n);

    $graph['nodes']=$newNodes;$graph['relations']=$relations;
    $graph['source']=array_replace((array)($graph['source']??[]),['type'=>'thebrain','mode'=>$brainMode]);

    $stamp=date('Ymd-His');$backupDir=$project.'/storage/rp/graph-sync-backups/'.$stamp;
    if(!is_dir($backupDir)&&!mkdir($backupDir,0777,true)&&!is_dir($backupDir))throw new RuntimeException('Could not create graph sync backup folder.');
    if(!$initialImport&&!copy($graphFile,$backupDir.'/graph.json'))throw new RuntimeException('Could not preserve previous graph.');
    if($initialImport&&is_file($legacyGraphFile)&&!copy($legacyGraphFile,$backupDir.'/legacy-brain-graph.json'))throw new RuntimeException('Could not preserve legacy Brain graph.');

    $tmp=$graphFile.'.sync.tmp';
    $json=json_encode($graph,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
    if(file_put_contents($tmp,$json)===false)throw new RuntimeException('Could not write temporary graph.');
    json_decode((string)file_get_contents($tmp),true,512,JSON_THROW_ON_ERROR);
    if(!rename($tmp,$graphFile)){@unlink($tmp);throw new RuntimeException('Could not activate synchronized graph.');}
    saveContentSyncState($project,$contentSync['pages']);
    @unlink($project.'/CONTENT-SYNC-CONFLICTS.json');

    $report=[
        'schemaVersion'=>'1.0','projectId'=>$projectId,'initialCanonicalImport'=>$initialImport,'syncedAt'=>date(DATE_ATOM),'sourceReadOnly'=>true,'source'=>$source,
        'brainMode'=>$brainMode,'brainModeDetails'=>$detected,
        'editablePageSources'=>$editablePageSources,
        'migratedContentRefresh'=>$migratedContentRefresh,
        'contentSync'=>['stateFile'=>contentSyncStateFile($project),'conflicts'=>0,'decisions'=>array_count_values($contentSync['decisions'])],
        'brainLinks'=>$brainLinkStats,
        'noteMarkup'=>$markupStats??['notesChanged'=>0,'styleWrappersRemoved'=>0,'layoutMarkersRemoved'=>0],
        'summary'=>['nodes'=>count($newNodes),'updated'=>$updated,'added'=>$added,'removed'=>$removed,'relations'=>count($relations)],
        'removedNodeIds'=>$missing,'backup'=>$backupDir
    ];
    file_put_contents($project.'/GRAPH-SYNC-REPORT.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n");

    $label=$brainMode==='content-only'?'Content-only Brain':'RP-aware Brain';
    $editableDiagLine='';
    foreach(($editablePageSources['diagnostics']??[]) as $d){
        $title=(string)($d['title']??'');
        $url=(string)($d['url']??'');
        if(stripos($title,'Relational Quantum')!==false || stripos($url,'relational-quantum-mechanics')!==false){
            $editableDiagLine="Editable HTML diagnostic:\n".
                "  title: ".$title."\n".
                "  published: ".(!empty($d['published'])?'yes':'no')."\n".
                "  pageDefined: ".(!empty($d['pageDefined'])?'yes':'no')."\n".
                "  contentSource: ".((string)($d['contentSource']??''))."\n".
                "  url: ".$url."\n".
                "  legacy: ".((string)($d['legacyPath']??''))." [".(!empty($d['legacyExists'])?'exists':'missing')."]\n".
                "  html: ".((string)($d['htmlPath']??''))." [".(!empty($d['htmlExists'])?'exists':'missing')."]\n".
                "  decision: ".((string)($d['decision']??''))."\n";
            break;
        }
    }
    $migratedLine='';
    if(!empty($migratedContentRefresh['enabled'])){
        $migratedLine="Migrated content: ".$migratedContentRefresh['refreshed']." refreshed, ".$migratedContentRefresh['unchanged']." unchanged, ".($migratedContentRefresh['missing']+$migratedContentRefresh['noSection']+$migratedContentRefresh['dynamic'])." skipped\n";
    }
    echo $editableDiagLine."Canonical Brain sync completed.\nMode: {$label}\nNodes: ".count($newNodes)." (updated {$updated}, added {$added}, removed {$removed})\nRelations: ".count($relations)."\n".$migratedLine."Brain links: ".$brainLinkStats['converted']." converted of ".$brainLinkStats['found']." found\nNote markup: ".(($markupStats['styleWrappersRemoved']??0))." style wrappers removed\nBackup: {$backupDir}\n";
}catch(Throwable $e){fwrite(STDERR,"Canonical Brain sync stopped: ".$e->getMessage()."\n");exit(1);}
