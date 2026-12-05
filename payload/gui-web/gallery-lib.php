<?php
declare(strict_types=1);
function tlf_gallery_options(array $p):array {
 $g=read_json_file($p['root'].'/gallery.json')?:['page'=>'@home','layout'=>'masonry','title'=>'','items'=>[]];
 $graph=read_json_file($p['root'].'/graph.json')?:[];require_once dirname(__DIR__).'/app/core/FactoryPages.php';$graph=FactoryPages::merge($graph,$p['root']);$pages=[['id'=>'@home','title'=>'Homepage']];
 foreach($graph['nodes']??[] as $n)if(!empty($n['id']))$pages[]=['id'=>(string)$n['id'],'title'=>(string)($n['title']??$n['id'])];
 foreach($g['items'] as &$i)$i['preview']='api.php?action=gallery-preview&projectId='.rawurlencode($p['id']).'&image='.rawurlencode($i['id']);unset($i);
 return ['gallery'=>$g,'pages'=>$pages,'images'=>tlf_document_hero_options($p)['images']];
}
function tlf_gallery_save(array $p,array $data,array $files):array {
 $g=json_decode((string)($data['gallery']??''),true);if(!is_array($g)||!in_array($g['layout']??'',['grid','masonry','slideshow'],true)||!is_array($g['items']??null)||count($g['items'])>200)throw new RuntimeException('Invalid gallery. Maximum 200 photos.');
 $page=(string)($g['page']??'@home');if(strlen($page)>500||strlen((string)($g['title']??''))>1000)throw new RuntimeException('Gallery text is too long.');
 $old=read_json_file($p['root'].'/gallery.json')?:[];$known=[];foreach($old['items']??[] as $i)$known[$i['id']]=true;
 $raws=[];$items=[];$total=0;
 foreach($g['items'] as $i){
  $id=(string)($i['id']??'');$raw=false;
  if(isset($i['uploadToken'])){$token=(string)$i['uploadToken'];if(!preg_match('/^[a-f0-9]{32}$/',$token))throw new RuntimeException('Invalid staged photo.');$file=$p['root'].'/storage/rp/gallery-uploads/'.$token.'.bin';if(!is_file($file)||filesize($file)>8*1024*1024)throw new RuntimeException('Staged photo expired. Choose the photo again.');$raw=file_get_contents($file);}
  elseif(isset($i['upload'])){$k=(int)$i['upload'];if(($files['error'][$k]??-1)!==UPLOAD_ERR_OK||!is_uploaded_file($files['tmp_name'][$k]??''))throw new RuntimeException('A photo upload failed. Upload a smaller batch.');if(filesize($files['tmp_name'][$k])>8*1024*1024)throw new RuntimeException('Each photo must be under 8 MB.');$raw=file_get_contents($files['tmp_name'][$k]);}
  elseif(isset($i['media'])){$raw=file_get_contents(tlf_media_path($p,(string)$i['media']));}
  elseif(isset($i['document'])){$n=(string)$i['document'];if(!preg_match('/^[a-f0-9]{64}\.(png|jpg|gif|webp)$/',$n))throw new RuntimeException('Invalid document photo.');$raw=@file_get_contents($p['root'].'/images/document/'.$n);}
  elseif(isset($known[$id])&&preg_match('/^[a-f0-9]{64}\.(png|jpg|gif|webp)$/',$id))$raw=@file_get_contents($p['root'].'/images/gallery/'.$id);
  if(!is_string($raw))throw new RuntimeException('Photo unavailable.');$total+=strlen($raw);if($total>100*1024*1024)throw new RuntimeException('Gallery exceeds 100 MB.');
  $size=@getimagesizefromstring($raw);$ext=['image/png'=>'png','image/jpeg'=>'jpg','image/gif'=>'gif','image/webp'=>'webp'][$size['mime']??'']??'';
  if(!$ext||$size[0]>20000||$size[1]>20000||$size[0]*$size[1]>100000000)throw new RuntimeException('Use valid PNG, JPEG, GIF or WebP photos.');
  $id=hash('sha256',$raw).'.'.$ext;$raws[$id]=$raw;$alt=(string)($i['alt']??'');$caption=(string)($i['caption']??'');if(strlen($alt)>2000||strlen($caption)>4000)throw new RuntimeException('Photo description is too long.');
  $items[]=['id'=>$id,'alt'=>$alt,'caption'=>$caption,'width'=>$size[0],'height'=>$size[1]];
 }
 $g=['page'=>$page,'layout'=>$g['layout'],'title'=>(string)($g['title']??''),'items'=>$items];
 $root=$p['root'];@mkdir($root.'/images',0775,true);@mkdir($root.'/storage/rp/gallery-backups',0775,true);
 $backup=$root.'/storage/rp/gallery-backups/'.date('Ymd-His').'-'.bin2hex(random_bytes(4));if(!mkdir($backup,0775,true))throw new RuntimeException('Could not create gallery recovery point.');
 $stage=$backup.'/next-images';mkdir($stage);$target=$root.'/images/gallery';$json=$root.'/gallery.json';$moved=false;$installed=false;$had=is_file($json);
 try{
  foreach($raws as $id=>$raw)if(file_put_contents($stage.'/'.$id,$raw)===false)throw new RuntimeException('Could not save photo.');
  tlf_document_write_json($backup.'/next-gallery.json',$g);if($had&&!copy($json,$backup.'/gallery.json'))throw new RuntimeException('Could not back up gallery.');
  if(is_dir($target)){if(!rename($target,$backup.'/images'))throw new RuntimeException('Could not preserve gallery photos.');$moved=true;}
  if(!rename($stage,$target))throw new RuntimeException('Could not activate gallery photos.');$installed=true;
  if($had&&!unlink($json))throw new RuntimeException('Could not replace gallery settings.');if(!rename($backup.'/next-gallery.json',$json))throw new RuntimeException('Could not activate gallery settings.');
 }catch(Throwable $e){if($installed)rp_remove_tree_permanently($target);if($moved)rename($backup.'/images',$target);if($had)copy($backup.'/gallery.json',$json);else @unlink($json);throw $e;}
 foreach(json_decode((string)$data['gallery'],true)['items'] as $i){if(isset($i['uploadToken'])&&preg_match('/^[a-f0-9]{32}$/',(string)$i['uploadToken']))@unlink($root.'/storage/rp/gallery-uploads/'.$i['uploadToken'].'.bin');}
 rp_invalidate_after_source_change($p);return ['message'=>'Gallery saved. Run Preflight → Build → Preview.'];
}

function tlf_gallery_chunk(array $p,array $data,array $upload):array {
 if(($upload['error']??-1)!==UPLOAD_ERR_OK||!is_uploaded_file($upload['tmp_name']??''))throw new RuntimeException('Photo upload failed. Check the PHP upload limit.');
 $bytes=file_get_contents($upload['tmp_name']);if(!is_string($bytes)||strlen($bytes)>512*1024||strlen($bytes)===0)throw new RuntimeException('Invalid photo upload chunk.');
 $dir=$p['root'].'/storage/rp/gallery-uploads';if(!is_dir($dir)&&!mkdir($dir,0775,true))throw new RuntimeException('Could not stage photo upload.');
 $total=0;foreach(glob($dir.'/*.bin')?:[] as $f){if(filemtime($f)<time()-86400){@unlink($f);continue;}$total+=filesize($f);}if($total+strlen($bytes)>110*1024*1024)throw new RuntimeException('Temporary photo uploads exceed 110 MB. Save the current gallery before adding more photos.');
 $token=(string)($data['token']??'');$offset=filter_var($data['offset']??null,FILTER_VALIDATE_INT);if($offset===false||$offset<0||$offset+strlen($bytes)>8*1024*1024)throw new RuntimeException('Photo exceeds 8 MB or upload offset is invalid.');
 $new=$token==='';if($new){if($offset!==0)throw new RuntimeException('Start the photo upload again.');$token=bin2hex(random_bytes(16));}
 if(!preg_match('/^[a-f0-9]{32}$/',$token))throw new RuntimeException('Invalid photo upload token.');$path=$dir.'/'.$token.'.bin';
 $handle=fopen($path,$new?'x+b':'r+b');if(!$handle)throw new RuntimeException('Photo upload expired. Choose the file again.');
 try{if(!flock($handle,LOCK_EX))throw new RuntimeException('Could not lock photo upload.');$stat=fstat($handle);if($stat['size']!==$offset)throw new RuntimeException('Photo upload is out of sequence. Try saving again.');fseek($handle,0,SEEK_END);if(fwrite($handle,$bytes)!==strlen($bytes))throw new RuntimeException('Could not store photo upload.');fflush($handle);}finally{flock($handle,LOCK_UN);fclose($handle);}
 return ['token'=>$token,'offset'=>$offset+strlen($bytes)];
}

function tlf_gallery_new_page(array $p,array $data,?string $htmlSource=null):array {
 $title=trim((string)($data['title']??''));if($title===''||strlen($title)>500)throw new RuntimeException('Enter a page title (maximum 500 bytes).');
 require_once dirname(__DIR__).'/app/core/FactoryPages.php';
 $graph=read_json_file($p['root'].'/graph.json');if(!$graph||empty($graph['nodes']))throw new RuntimeException('This project needs an existing homepage first.');$graph=FactoryPages::merge($graph,$p['root']);
 $slug=strtolower($title);if(function_exists('iconv')){$ascii=@iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$slug);if(is_string($ascii))$slug=$ascii;}$slug=trim(preg_replace('/[^a-z0-9]+/','-',$slug)??'','-');if($slug==='')$slug='photos';$base=$slug;$suffix=2;$urls=[];foreach($graph['nodes'] as $n)$urls[rtrim((string)($n['url']??''),'/')]=true;while(isset($urls['/'.$slug]))$slug=$base.'-'.$suffix++;
 $node=['id'=>'factory-page-'.bin2hex(random_bytes(8)),'title'=>$title,'url'=>'/'.$slug,'pageDefined'=>true,'published'=>true,'home'=>false,'status'=>'published','content'=>'','content_format'=>'html','contentFormat'=>'html','type'=>'page'];
 $parent=(string)($data['parent']??'@home');$known=array_column($graph['nodes'],'id');if($parent!=='@home'&&!in_array($parent,$known,true))throw new RuntimeException('Choose an existing menu parent.');
 $order=filter_var($data['order']??100,FILTER_VALIDATE_INT);if($order===false||$order<0||$order>9999)throw new RuntimeException('Menu order must be between 0 and 9999.');
 $nav=(string)($data['navigation']??'yes');if(!in_array($nav,['yes','no'],true))throw new RuntimeException('Invalid menu visibility.');if($htmlSource!==null){$node['content']=$htmlSource;}else{$text=(string)($data['bodyText']??'');if(strlen($text)>100000)throw new RuntimeException('Page text is too long.');$node['factory_text']=$text;$node['content']=$text===''?'':'<p>'.nl2br(htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')).'</p>';}$node['navigation']=$nav;$node['factory_parent']=$parent;$node['order']=$order;
 $managed=read_json_file($p['root'].'/factory-pages.json')?:['nodes'=>[]];$managed['nodes'][]=$node;
 $backup=$p['root'].'/storage/rp/page-backups/'.date('Ymd-His').'-'.bin2hex(random_bytes(4));if(!mkdir($backup,0775,true))throw new RuntimeException('Could not preserve project pages.');
 $oldManaged=is_file($p['root'].'/factory-pages.json');if(!copy($p['root'].'/graph.json',$backup.'/graph.json')||($oldManaged&&!copy($p['root'].'/factory-pages.json',$backup.'/factory-pages.json')))throw new RuntimeException('Could not back up project pages.');
 try{
  tlf_document_write_json($p['root'].'/factory-pages.json',$managed);$graph=FactoryPages::merge($graph,$p['root']);tlf_document_write_json($p['root'].'/graph.json',$graph);
 }catch(Throwable $e){copy($backup.'/graph.json',$p['root'].'/graph.json');if($oldManaged)copy($backup.'/factory-pages.json',$p['root'].'/factory-pages.json');else @unlink($p['root'].'/factory-pages.json');throw $e;}
 rp_invalidate_after_source_change($p);return ['page'=>['id'=>$node['id'],'title'=>$title],'message'=>'Page created. Save the gallery to place it on this page.'];
}
