<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/core/MaterialsArchive.php';
function tlf_media_path(array $p,string $id):string {
 if(!preg_match('/^[a-f0-9]{64}\.(png|jpg|gif|webp)$/',$id))throw new RuntimeException('Invalid media image.');
 $f=$p['root'].'/images/library/'.$id;if(!is_file($f))throw new RuntimeException('Image is no longer available.');return $f;
}
function tlf_media_write(array $p,array $index):void {
 $file=$p['root'].'/media-library.json';$dir=$p['root'].'/storage/rp/media-backups';if(!is_dir($dir)&&!mkdir($dir,0775,true))throw new RuntimeException('Could not create media recovery folder.');
 $backup=$dir.'/'.date('Ymd-His').'-'.bin2hex(random_bytes(4)).'.json';$had=is_file($file);if($had&&!copy($file,$backup))throw new RuntimeException('Could not preserve media index.');
 $stage=$file.'.'.bin2hex(random_bytes(8)).'.tmp';
 try{tlf_document_write_json($stage,$index);if($had&&!unlink($file))throw new RuntimeException('Could not replace media index.');if(!rename($stage,$file))throw new RuntimeException('Could not activate media index.');}
 catch(Throwable $e){if($had&&!copy($backup,$file))throw new RuntimeException('Could not restore media index. Recovery: '.$backup,0,$e);@unlink($stage);throw $e;}
}
function tlf_media_index(array $p):array {return read_json_file($p['root'].'/media-library.json')?:['items'=>[]];}
function tlf_media_add(array $p,array &$index,string $raw,string $name,string $origin):string {
 if(strlen($raw)>20*1024*1024)throw new RuntimeException('Image exceeds the size limit.');
 $size=@getimagesizefromstring($raw);$ext=['image/png'=>'png','image/jpeg'=>'jpg','image/gif'=>'gif','image/webp'=>'webp'][$size['mime']??'']??'';
 if(!$ext||$size[0]>20000||$size[1]>20000||$size[0]*$size[1]>100000000)throw new RuntimeException('Use PNG, JPEG, GIF or WebP images.');
 $id=hash('sha256',$raw).'.'.$ext;
 foreach($index['items'] as $i)if($i['id']===$id)return $id;
 if(count($index['items'])>=500)throw new RuntimeException('Library limit: 500 images.');
 $total=strlen($raw);foreach($index['items'] as $i)$total+=(int)($i['bytes']??0);if($total>250*1024*1024)throw new RuntimeException('Library limit: 250 MB.');
 $dir=$p['root'].'/images/library';if(!is_dir($dir)&&!mkdir($dir,0775,true))throw new RuntimeException('Could not create media folder.');
 if(!is_file($dir.'/'.$id)&&file_put_contents($dir.'/'.$id,$raw,LOCK_EX)!==strlen($raw))throw new RuntimeException('Could not save image.');
 $index['items'][]=['id'=>$id,'name'=>tlf_media_short_name($name),'alt'=>'','credits'=>'','origin'=>$origin,'width'=>$size[0],'height'=>$size[1],'bytes'=>strlen($raw)];return $id;
}
function tlf_media_short_name(string $s):string {return function_exists('mb_substr')?mb_substr($s,0,200):substr($s,0,200);}
function tlf_media_usage(array $p,string $id):array {
 $used=[];$g=read_json_file($p['root'].'/gallery.json')?:[];foreach($g['items']??[] as $i)if(($i['id']??'')===$id){$used[]='Photo gallery';break;}
 $cfg=read_json_file($p['root'].'/project.json')?:[];$hero=$cfg['document_hero']??[];
 if(($hero['sourceMedia']??'')===$id)$used[]='Main image';
 elseif(preg_match('~^images/document-cover/main\.(png|jpg|gif|webp)$~',(string)($hero['path']??''))&&is_file($p['root'].'/'.$hero['path'])&&hash_file('sha256',$p['root'].'/'.$hero['path'])===explode('.',$id)[0])$used[]='Main image';
 $graph=read_json_file($p['root'].'/graph.json')?:[];foreach($graph['nodes']??[] as $n)if(str_contains(json_encode($n,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)?:'',$id))$used[]='Page: '.($n['title']??$n['id']);
 return array_values(array_unique($used));
}
function tlf_media_options(array $p):array {
 $index=tlf_media_index($p);foreach($index['items'] as &$i){$i['usage']=tlf_media_usage($p,$i['id']);$i['preview']='api.php?action=media-preview&projectId='.rawurlencode($p['id']).'&image='.rawurlencode($i['id']);}unset($i);return $index;
}
function tlf_media_mutate(array $p,string $action,array $data):array {
 $index=tlf_media_index($p);$previous=$index;
 if($action==='media-sync'){
  foreach(['document','source-import','gallery','document-cover'] as $dir)foreach(glob($p['root'].'/images/'.$dir.'/*')?:[] as $f){if(!is_file($f)||!preg_match('/\.(png|jpg|gif|webp)$/',basename($f)))continue;tlf_media_add($p,$index,(string)file_get_contents($f),$dir==='document-cover'?'Main image':($dir==='source-import'?'Markdown':ucfirst($dir)).' image '.(count($index['items'])+1),$dir);}
 }elseif($action==='media-import'){
  $token=(string)($data['token']??'');if(!preg_match('/^[a-f0-9]{32}$/',$token))throw new RuntimeException('Invalid upload.');$f=$p['root'].'/storage/rp/gallery-uploads/'.$token.'.bin';if(!is_file($f)||filesize($f)>8*1024*1024)throw new RuntimeException('Upload expired or exceeds 8 MB.');
  tlf_media_add($p,$index,(string)file_get_contents($f),basename((string)($data['name']??'Photo')),'upload');
 }else{
  $id=(string)($data['image']??'');tlf_media_path($p,$id);$found=false;
  foreach($index['items'] as &$i)if($i['id']===$id){$found=true;if($action==='media-update'){foreach(['name'=>500,'alt'=>2000,'credits'=>1000] as $k=>$limit){$v=trim((string)($data[$k]??''));if(strlen($v)>$limit)throw new RuntimeException('Media text is too long.');$i[$k]=$v;}}}unset($i);
  if(!$found)throw new RuntimeException('Unknown library image.');
  if($action==='media-delete'){if(tlf_media_usage($p,$id))throw new RuntimeException('This image is in use. Remove it from the page, gallery or main image first.');MaterialsArchive::preserveFile($p['root'],'images/library/'.$id,tlf_media_path($p,$id));$index['items']=array_values(array_filter($index['items'],fn($i)=>$i['id']!==$id));}
 }
 tlf_media_write($p,$index);
 if($action==='media-import')@unlink($f);
 if($action==='media-delete'&&!unlink(tlf_media_path($p,$id))){tlf_media_write($p,$previous);throw new RuntimeException('Could not delete image. Close previews and try again.');}
 return ['message'=>'Media library updated.']+tlf_media_options($p);
}
