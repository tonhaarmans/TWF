<?php
declare(strict_types=1);
// The guide has its own endpoint and archive; it never serves the Factory root.
$requested=$_GET['file']??'index.html';
if(!is_string($requested)){http_response_code(404);exit;}
$file=$requested;
if(!preg_match('~^[a-zA-Z0-9_./-]+$~',$file)||str_contains($file,'..')){http_response_code(404);exit;}
// The archived root index is a copy of the Dutch landing page, with links
// relative to nl/. Enter through a language-qualified page instead, and also
// recover old bookmarks produced by that misplaced root page.
if($file==='index.html'||preg_match('~^(workspace|pages|media|galleries|publishing)/index\.html$~',$file)){
 $preferences=[];
 foreach(explode(',',(string)($_SERVER['HTTP_ACCEPT_LANGUAGE']??'')) as $position=>$preference){
  $parts=explode(';',trim($preference));$tag=strtolower(trim($parts[0]));$quality=1.0;
  foreach(array_slice($parts,1) as $parameter)if(preg_match('~^\s*q\s*=\s*([0-9.]+)\s*$~i',$parameter,$match))$quality=(float)$match[1];
  if($quality>0)$preferences[]=['language'=>explode('-',$tag)[0],'quality'=>$quality,'position'=>$position];
 }
 usort($preferences,static fn($a,$b)=>($b['quality']<=>$a['quality'])?:($a['position']<=>$b['position']));
 $language='en';foreach($preferences as $preference)if(in_array($preference['language'],['en','nl'],true)){$language=$preference['language'];break;}
 header('Cache-Control: no-store');header('Vary: Accept-Language');
 header('Location: guide.php?file='.rawurlencode($language.'/'.$file),true,302);exit;
}
$extension=strtolower(pathinfo($file,PATHINFO_EXTENSION));
$types=['html'=>'text/html; charset=utf-8','css'=>'text/css; charset=utf-8','js'=>'application/javascript; charset=utf-8','png'=>'image/png','jpg'=>'image/jpeg','svg'=>'image/svg+xml','ico'=>'image/x-icon','woff'=>'font/woff','woff2'=>'font/woff2','json'=>'application/json; charset=utf-8','xml'=>'application/xml; charset=utf-8'];
if(!isset($types[$extension])){http_response_code(404);exit;}
try{
 $bundle=__DIR__.'/tlf-user-guide.bundle.zip';
 if(class_exists('ZipArchive')){$zip=new ZipArchive();if($zip->open($bundle)!==true)throw new RuntimeException('Guide archive is unavailable.');$raw=$zip->getFromName($file);$zip->close();}
 else{$zip=new PharData($bundle);$raw=isset($zip[$file])?$zip[$file]->getContent():false;}
 if($raw===false){http_response_code(404);exit;}
 $resolve=static function(string $url)use($file):string{
  if($url===''||$url[0]==='#'||str_starts_with($url,'//')||preg_match('~^[a-z][a-z0-9+.-]*:~i',$url))return $url;
  $parts=parse_url($url);$path=$parts['path']??'';if($path==='')return $url;
  $segments=[];$candidate=($path[0]==='/'?'':dirname($file).'/').$path;
  foreach(explode('/',$candidate) as $segment){if($segment===''||$segment==='.')continue;if($segment==='..'){array_pop($segments);continue;}$segments[]=$segment;}
  $target=implode('/',$segments);if(str_ends_with($path,'/'))$target=($target!==''?$target.'/':'').'index.html';
  return 'guide.php?file='.rawurlencode($target).(isset($parts['fragment'])?'#'.$parts['fragment']:'');
 };
 if($extension==='html'){
  $raw=preg_replace_callback('~((?:href|src|action)=["\'])([^"\']*)(["\'])~i',static fn($m)=>$m[1].htmlspecialchars($resolve(html_entity_decode($m[2],ENT_QUOTES,'UTF-8')),ENT_QUOTES,'UTF-8').$m[3],$raw);
  $raw=preg_replace_callback('~(<script id="tlf-documentation-languages" type="application/json">)(.*?)(</script>)~s',static function($m)use($resolve){$cfg=json_decode($m[2],true,512,JSON_THROW_ON_ERROR);foreach($cfg['urls'] as &$url)$url=$resolve($url);return $m[1].json_encode($cfg,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR).$m[3];},$raw);
  $raw=str_replace('target.search = window.location.search;', 'for(const [key,value] of new URLSearchParams(window.location.search)){if(key!=="file")target.searchParams.set(key,value);}', $raw);
  $raw=str_replace('</head>','<meta name="robots" content="noindex"></head>',$raw);
 }
 if($extension==='css')$raw=preg_replace_callback('~url\((["\']?)([^)"\']+)(["\']?)\)~',static fn($m)=>'url("'.$resolve($m[2]).'")',$raw);
 header('Content-Type: '.$types[$extension]);header('X-Content-Type-Options: nosniff');header('Cache-Control: no-cache');echo $raw;
}catch(Throwable $e){http_response_code(503);header('Content-Type: text/plain; charset=utf-8');echo 'The user guide could not be loaded. Reinstall the Direct User Guide repair update.';}
