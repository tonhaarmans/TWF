<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
$engine=dirname(__DIR__);$id=trim((string)($argv[1]??''));if($id===''){fwrite(STDERR,"Usage: php project-preflight.php <project-id>\n");exit(2);}
$p=$engine.'/projects/'.$id;$cf=$p.'/project.json';$gf=$p.'/graph.json';$fail=[];$warn=[];$pass=[];$info=[];
function a(&$b,$l,$m){$b[]=[$l,$m];}
function j($f){$r=(string)file_get_contents($f);$r=preg_replace('/^\xEF\xBB\xBF/','',$r)??$r;$v=json_decode($r,true,512,JSON_THROW_ON_ERROR);if(!is_array($v))throw new RuntimeException("$f is not a JSON object.");return $v;}
function u($x){$x=trim((string)$x);if($x==='')return '';if(!str_starts_with($x,'/'))$x='/'.$x;return $x==='/'?'/':rtrim($x,'/');}

// RP 0.9 source-neutral Navigation + Metadata contracts. Preflight is the
// enforcement point: contract errors block Build/Publish; warnings remain advisory.
$navigationContractFile=$engine.'/app/core/NavigationContract.php';
$metadataSeoContractFile=$engine.'/app/core/MetadataSeoContract.php';
$themeContractFile=$engine.'/app/core/ThemeContract.php';
if(is_file($navigationContractFile)) require_once $navigationContractFile;
if(is_file($metadataSeoContractFile)) require_once $metadataSeoContractFile;
if(is_file($themeContractFile)) require_once $themeContractFile;
try{
 if(!is_dir($p))a($fail,'Project',"Project folder is missing: $p");
 if(!is_file($cf))a($fail,'Project','project.json is missing.');
 $c=is_file($cf)?j($cf):[];
 if($c){$cid=trim((string)($c['project_id']??''));if($cid==='')a($fail,'Project','project_id is missing.');elseif($cid!==$id)a($fail,'Project',"project_id '$cid' does not match '$id'.");else a($pass,'Project',"Project identity: $id");$theme=trim((string)($c['theme']??''));$theme===''?a($warn,'Project','No theme configured.'):a($pass,'Project',"Theme configured: $theme");}
 $source=strtolower(trim((string)($c['content_source']??'')));$mode=strtolower(trim((string)($c['source_sync']['mode']??'')));
 $requiresCanonical=($mode==='canonical-graph'||strtolower(trim((string)($c['content_mode']??'')))==='graph');
 if(!is_file($gf)){
   if($requiresCanonical)a($fail,'Graph','Canonical graph.json is required for this project but is missing.');
   else a($info,'Graph','No canonical graph.json; using the project legacy/source-specific publication path.');
 }
 else{$g=j($gf);$ns=$g['nodes']??null;$rs=$g['relations']??null;
  if(!is_array($ns)||!is_array($rs))a($fail,'Graph','graph.json must contain nodes and relations arrays.');
  else{a($pass,'Graph','Canonical graph.json parses correctly.');$ids=[];$urls=[];$homes=[];$cnt=['draft'=>0,'private'=>0,'unpublished'=>0];$pub=0;
   foreach($ns as $i=>$n){if(!is_array($n)){a($fail,'Graph',"Node #$i is not an object.");continue;}$nid=trim((string)($n['id']??''));if($nid===''){a($fail,'Graph',"Node #$i has no id.");continue;}if(isset($ids[$nid]))a($fail,'Graph',"Duplicate node id: $nid");$ids[$nid]=1;$s=strtolower(trim((string)($n['status']??'')));if(isset($cnt[$s]))$cnt[$s]++;$is=!empty($n['published']);if($is)$pub++;if(in_array($s,['draft','private','unpublished'],true)&&$is)a($fail,'Publication',"Editorially excluded node is marked published: ".($n['title']??$nid));$pageDefined=!empty($n['pageDefined'])||array_key_exists('url',$n)||!empty($n['home']);$url=u($n['url']??'');if($is&&$pageDefined){if($url==='')a($fail,'Publication',"Published page has no URL: ".($n['title']??$nid));elseif(isset($urls[$url]))a($fail,'Publication',"Duplicate published URL: $url");else$urls[$url]=$nid;}if($is&&$pageDefined&&(!empty($n['home'])||$url==='/'))$homes[$nid]=$url;}
   if(count($homes)!==1)a($fail,'Graph','Exactly one homepage is required; found '.count($homes).'.');else{$hid=array_key_first($homes);($homes[$hid]??'')==='/'?a($pass,'Graph','Homepage identity and URL are valid.'):a($fail,'Graph','Homepage must use URL /.');}
   foreach($rs as $i=>$r){if(!is_array($r)){a($fail,'Relations',"Relation #$i is not an object.");continue;}$f=(string)($r['from']??'');$t=(string)($r['to']??'');if($f===''||$t==='')a($fail,'Relations',"Relation #$i has an empty endpoint.");elseif(!isset($ids[$f])||!isset($ids[$t]))a($fail,'Relations',"Relation #$i references a missing node.");}
   a($info,'Graph',count($ns).' nodes; '.count($rs).' relations.');a($info,'Publication',"$pub public nodes; {$cnt['draft']} draft; {$cnt['private']} private; {$cnt['unpublished']} unpublished.");
  }}
 // Theme Contract 0.9: validate the installed theme before content-specific contracts.
 $themeId=trim((string)($c['theme']??''));
 if($themeId!=='') {
   if(!class_exists('ThemeContract')) {
     a($fail,'Theme','ThemeContract.php is missing or could not be loaded.');
   } else {
     $themeCheck=ThemeContract::inspect($engine,$themeId);
     foreach(($themeCheck['errors']??[]) as $message) a($fail,'Theme',(string)$message);
     foreach(($themeCheck['warnings']??[]) as $message) a($warn,'Theme',(string)$message);
     if(!($themeCheck['errors']??[])) {
       $sum=is_array($themeCheck['summary']??null)?$themeCheck['summary']:[];
       a($pass,'Theme','Theme Contract '.($themeCheck['contractVersion']??'?').' passed for '.(string)($sum['name']??$themeId).'.');
       if(!empty($sum['projectSpecific'])) a($info,'Theme','Theme is project-specific.');
       if(trim((string)($sum['extends']??''))!=='') a($info,'Theme','Extends: '.(string)$sum['extends']);
     }
   }
 }

 if($source==='thebrain'&&$mode==='canonical-graph'){is_file($engine.'/bin/sync-canonical-brain.php')?a($pass,'Source','TheBrain -> canonical graph sync helper is available.'):a($fail,'Source','Configured TheBrain sync helper is missing.');$rep=$p.'/GRAPH-SYNC-REPORT.json';if(is_file($rep)){try{$x=j($rep);a($info,'Source','Last canonical sync: '.($x['syncedAt']??'unknown'));}catch(Throwable $e){a($warn,'Source','GRAPH-SYNC-REPORT.json is invalid.');}}else a($warn,'Source','No GRAPH-SYNC-REPORT.json found yet.');}
 elseif($source==='thebrain'){
   $candidates=[$p.'/brain/export/thoughts.json',$p.'/brain/raw/thoughts.json'];
   $found=false;foreach($candidates as $candidate){if(is_file($candidate)){$found=true;a($pass,'Source','TheBrain source snapshot is available.');break;}}
   if(!$found)a($warn,'Source','TheBrain is configured; no local thoughts.json snapshot was found in the standard legacy locations.');
 } elseif($source!=='')a($info,'Source',"Configured source: $source");else a($info,'Source','Canonical project data is authoritative.');
 // Canonical navigation and metadata contracts. These intentionally run after the
 // basic graph/source checks: the basic checks explain malformed input, while the
 // contracts enforce RP's source-neutral publication rules.
 if(is_file($gf)) {
   if(!class_exists('NavigationContract')) {
     a($fail,'Navigation','NavigationContract.php is missing or could not be loaded.');
   } else {
     $nav=NavigationContract::inspectProject($p);
     foreach(($nav['errors']??[]) as $message) a($fail,'Navigation',(string)$message);
     foreach(($nav['warnings']??[]) as $message) a($warn,'Navigation',(string)$message);
     if(!($nav['errors']??[])) {
       $sum=is_array($nav['summary']??null)?$nav['summary']:[];
       a($pass,'Navigation','Navigation Contract '.($nav['contractVersion']??'?').' passed: '.
         (int)($sum['nodes']??0).' nodes; '.(int)($sum['childRelations']??0).' child relations; '.
         (int)($sum['jumpRelations']??0).' jump relations.');
       a($info,'Navigation',(int)($sum['navigationHidden']??0).' navigation-hidden; '.
         (int)($sum['structuralNodes']??0).' structural; '.(int)($sum['explicitlyOrdered']??0).' explicitly ordered.');
     }
   }

   if(!class_exists('MetadataSeoContract')) {
     a($fail,'Metadata','MetadataSeoContract.php is missing or could not be loaded.');
   } else {
     $meta=MetadataSeoContract::inspectProject($p);
     foreach(($meta['errors']??[]) as $message) a($fail,'Metadata',(string)$message);
     foreach(($meta['warnings']??[]) as $message) a($warn,'Metadata',(string)$message);
     foreach(($meta['notes']??[]) as $message) a($info,'Metadata',(string)$message);
     if(!($meta['errors']??[])) {
       $sum=is_array($meta['summary']??null)?$meta['summary']:[];
       a($pass,'Metadata','Metadata & SEO Contract '.($meta['contractVersion']??'?').' passed: '.
         (int)($sum['publishedPages']??0).' published page(s); '.
         (int)($sum['describedPages']??0).' with description/summary.');
       if(trim((string)($sum['baseUrl']??''))!=='') a($info,'Metadata','Canonical base URL: '.(string)$sum['baseUrl']);
     }
   }
 }

 // Media & attachment integrity for canonical projects. Reuse the existing asset resolver
 // so Preflight and Build apply the same deterministic mappings and ambiguity rules.
 if(is_file($gf)){
   $assetResolver=$engine.'/bin/resolve-project-assets.php';
   if(!is_file($assetResolver)){
     a($fail,'Media','Asset resolver is missing.');
   } else {
     $cmd=escapeshellarg(PHP_BINARY).' '.escapeshellarg($assetResolver).' '.escapeshellarg($id).' 2>&1';
     $assetOutput=[];$assetRc=0;exec($cmd,$assetOutput,$assetRc);
     $assetReport=$p.'/ASSET-AUDIT-REPORT.json';
     if($assetRc!==0){
       $detail='Asset audit failed.';
       if(is_file($assetReport)){
         try{
           $ar=j($assetReport);
           $n=(int)($ar['summary']['unresolved']??0);
           $detail=$n>0?"$n unresolved or ambiguous media/download reference(s). See ASSET-AUDIT-REPORT.txt.":$detail;
         }catch(Throwable $ignored){}
       } elseif($assetOutput){ $detail=trim((string)end($assetOutput)); }
       a($fail,'Media',$detail);
     } else {
       $checked=0;$resolved=0;
       if(is_file($assetReport)){
         try{$ar=j($assetReport);$checked=(int)($ar['summary']['checked']??0);$resolved=(int)($ar['summary']['resolved']??0);}catch(Throwable $ignored){}
       }
       $optionalImages=0;
       if(is_file($assetReport)){
         try{
           $ar=j($assetReport);
           foreach((array)($ar['unresolved']??[]) as $u){
             if(($u['kind']??'')==='image'){
               $optionalImages++;
               a($warn,'Media','Optional image not found for '.(string)($u['url']??$u['title']??'page').': '.(string)($u['requested']??'').'. Page will be published without this image.');
             }
           }
         }catch(Throwable $ignored){}
       }
       a($pass,'Media',"Asset audit passed: $resolved of $checked referenced media/download asset(s) resolved".($optionalImages?"; $optionalImages optional image(s) omitted.":'.'));
     }
   }
 }
 $bd=trim((string)($c['build']['directory']??'build'));$bp=$p.'/'.($bd!==''?$bd:'build');is_dir($bp)?a($info,'Build','Existing build directory found.'):a($info,'Build','No existing build directory found; not a failure.');
}catch(Throwable $e){a($fail,'Preflight',$e->getMessage());}
echo "RP PROJECT PREFLIGHT - $id\n".str_repeat('=',24+strlen($id))."\n";foreach($pass as[$l,$m])echo"[PASS] $l: $m\n";foreach($info as[$l,$m])echo"[INFO] $l: $m\n";foreach($warn as[$l,$m])echo"[WARN] $l: $m\n";foreach($fail as[$l,$m])echo"[FAIL] $l: $m\n";echo"\nRESULT: ".($fail?'FAIL':'PASS')."\n";if($warn)echo"Warnings: ".count($warn)."\n";exit($fail?1:0);
