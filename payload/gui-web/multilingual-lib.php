<?php
declare(strict_types=1);
require_once __DIR__.'/document-lib.php';
function tlf_multilingual_file(string $root,string $path):string {
 if(!preg_match('~^source/[a-zA-Z0-9_.-]+\.(docx|odt)$~',$path))throw new RuntimeException('Language source must be a DOCX or ODT file inside source/.');
 $file=$root.'/'.$path;if(!is_file($file))throw new RuntimeException('Missing language source: '.$path);return $file;
}
function tlf_multilingual_graph(string $root,array $cfg,array $overrides=[],?array &$assets=null):array {
 $langs=$cfg['multilingual_documents']??[];if(!is_array($langs)||count($langs)<1||count($langs)>20)throw new RuntimeException('Configure between 1 and 20 document languages.');
 if(!isset($langs['en']))throw new RuntimeException('Configure English (en) as the documentation fallback language.');
 $keys=$cfg['documentation_sections']??['start','workspace','pages','media','galleries','publishing'];if(!is_array($keys)||!$keys||count($keys)!==count(array_unique($keys)))throw new RuntimeException('Configure documentation section keys.');
 foreach($keys as $key)if(!is_string($key)||!preg_match('/^[a-z0-9-]+$/',$key))throw new RuntimeException('Invalid documentation section key.');
 $assets=[];$graphs=[];foreach($langs as $code=>$lang){if(!preg_match('/^[a-z]{2,3}(?:-[A-Z]{2})?$/',(string)$code)||!is_array($lang))throw new RuntimeException('Invalid language configuration.');$f=$overrides[$code]??tlf_multilingual_file($root,(string)($lang['file']??''));$out=tlf_document_to_graph($f,(string)($lang['title']??$lang['label']??$code),pathinfo((string)$lang['file'],PATHINFO_EXTENSION));if(count($out['graph']['nodes'])!==count($keys))throw new RuntimeException('Language '.$code.' must contain '.count($keys).' sections. Keep the same chapter order in every translation.');$graphs[$code]=$out['graph'];$assets=array_replace($assets,$out['assets']);}
 $base='/'.trim((string)($cfg['base_path']??''),'/');if($base==='/')$base='';
 $rootContent='<p>Choose your language / Kies je taal</p><p><a href="'.htmlspecialchars($base.'/en/',ENT_QUOTES,'UTF-8').'">Continue in English</a></p><ul>';foreach($langs as $code=>$lang)$rootContent.='<li><a lang="'.htmlspecialchars($code).'" hreflang="'.htmlspecialchars($code).'" href="'.$base.'/'.$code.'/">'.htmlspecialchars((string)($lang['label']??$code)).'</a></li>';$rootContent.='</ul>';
 $graph=['schemaVersion'=>'1.0','nodes'=>[['id'=>'docs-home','title'=>'TransLucid Web Factory User Guide','home'=>true,'pageDefined'=>true,'published'=>true,'url'=>'/','content'=>$rootContent,'content_format'=>'html','type'=>'page','meta'=>['locale'=>'en','documentation-language'=>'','documentation-key'=>'start']]],'relations'=>[]];
 foreach($graphs as $code=>$languageGraph){$map=[];foreach($languageGraph['nodes'] as $i=>$n)$map[(string)$n['id']]='docs-'.$code.'-'.$keys[$i];
  foreach($languageGraph['nodes'] as $i=>$n){$key=$keys[$i];$n['id']=$map[(string)$n['id']];$n['home']=false;$n['url']='/'.$code.($i===0?'':'/'.$key);$n['published']=true;$n['navigation']='yes';$n['order']=$i*10;$n['meta']['locale']=$code;$n['meta']['documentation-language']=$code;$n['meta']['documentation-key']=$key;
   $switch='<nav class="tlf-language-switch" aria-label="'.($code==='nl'?'Taal':'Language').'"><strong>'.($code==='nl'?'Taal':'Language').': </strong>';
   foreach($langs as $other=>$lang){$url=$base.'/'.$other.($i===0?'':'/'.$key).'/';$switch.='<a lang="'.htmlspecialchars($other).'" hreflang="'.htmlspecialchars($other).'"'.($other===$code?' aria-current="page"':'').' href="'.$url.'">'.htmlspecialchars((string)($lang['label']??$other)).'</a> ';}$switch.='</nav>';
   $n['content']=$switch.(string)$n['content'];$n['content_format']='html';$n['contentFormat']='html';$graph['nodes'][]=$n;
  }
  $graph['relations'][]=['from'=>'docs-home','to'=>'docs-'.$code.'-'.$keys[0],'type'=>'child'];
  foreach($languageGraph['relations'] as $r){$r['from']=$map[$r['from']];$r['to']=$map[$r['to']];$graph['relations'][]=$r;}
 }
 return $graph;
}
function tlf_multilingual_prepare(string $root,array $cfg):array {
 @mkdir($root.'/storage/rp',0775,true);$lock=fopen($root.'/storage/rp/document-import.lock','c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))throw new RuntimeException('A document update is running. Try again shortly.');
 try{$graph=tlf_multilingual_graph($root,$cfg,[],$assets);tlf_multilingual_images($root,$assets);$target=$root.'/graph.json';$bytes=json_encode($graph,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
 if(!is_file($target)||file_get_contents($target)!==$bytes){$backup=$root.'/storage/rp/document-backups/'.date('Ymd-His').'-'.bin2hex(random_bytes(4));if(!mkdir($backup,0775,true))throw new RuntimeException('Could not preserve multilingual graph.');if(is_file($target)&&!copy($target,$backup.'/graph.json'))throw new RuntimeException('Could not preserve previous graph.');$stage=$backup.'/next-graph.json';if(file_put_contents($stage,$bytes,LOCK_EX)===false)throw new RuntimeException('Could not prepare multilingual graph.');$had=is_file($target);if($had&&!unlink($target))throw new RuntimeException('Could not activate multilingual graph.');if(!rename($stage,$target)){if($had)copy($backup.'/graph.json',$target);throw new RuntimeException('Could not activate multilingual graph.');}}
 return ['pages'=>count($graph['nodes']),'languages'=>array_keys($cfg['multilingual_documents'])];
 }finally{flock($lock,LOCK_UN);fclose($lock);}
}
function tlf_multilingual_import(array $p,array $data,array $upload):array {
 $cfg=read_json_file($p['root'].'/project.json')?:[];$code=(string)($data['language']??'');$lang=$cfg['multilingual_documents'][$code]??null;if(!is_array($lang))throw new RuntimeException('Choose the document language first.');
 $target=tlf_multilingual_file($p['root'],(string)$lang['file']);$ext=pathinfo($target,PATHINFO_EXTENSION);if(strtolower(pathinfo((string)($upload['name']??''),PATHINFO_EXTENSION))!==$ext)throw new RuntimeException('Choose a '.$ext.' document for this language.');
 @mkdir($p['root'].'/storage/rp',0775,true);$lock=fopen($p['root'].'/storage/rp/document-import.lock','c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))throw new RuntimeException('Another document update is running.');
 $stage=$p['root'].'/source/.language-'.bin2hex(random_bytes(8));$backup=$p['root'].'/storage/rp/document-backups/'.date('Ymd-His').'-'.bin2hex(random_bytes(4));
 try{mkdir($stage);$out=tlf_document_upload($upload,$stage,(string)($lang['title']??$p['name']));$f=$stage.'/document.'.$ext;$graph=tlf_multilingual_graph($p['root'],$cfg,[$code=>$f],$assets);tlf_multilingual_images($p['root'],$assets);if(!mkdir($backup,0775,true)||!copy($target,$backup.'/previous-source.'.$ext)||!copy($p['root'].'/graph.json',$backup.'/graph.json'))throw new RuntimeException('Could not preserve language source.');
  try{if(!unlink($target)||!rename($f,$target))throw new RuntimeException('Could not replace language source.');tlf_document_write_json($p['root'].'/graph.json',$graph);}catch(Throwable $e){copy($backup.'/previous-source.'.$ext,$target);copy($backup.'/graph.json',$p['root'].'/graph.json');throw $e;}
  $state=$out['state'];$state['path']=(string)$lang['file'];$state['language']=$code;$state['message']=($lang['label']??$code).' document updated.';tlf_document_write_json($p['root'].'/storage/rp/document-source.json',$state);
  rp_invalidate_after_source_change($p);return ['message'=>($lang['label']??$code).' document updated. Build publishes every configured language.','summary'=>['pages'=>count($graph['nodes']),'languages'=>count($cfg['multilingual_documents'])]];
 }finally{if(is_dir($stage))rp_remove_tree_permanently($stage);flock($lock,LOCK_UN);fclose($lock);}
}

function tlf_multilingual_images(string $root,array $assets):void {
 if(!$assets)return;$dir=$root.'/images/document';if(!is_dir($dir)&&!mkdir($dir,0775,true))throw new RuntimeException('Could not store document images.');
 foreach($assets as $name=>$raw){$file=$dir.'/'.$name;if(is_file($file)&&hash_file('sha256',$file)===hash('sha256',$raw))continue;$stage=$file.'.new-'.bin2hex(random_bytes(4));if(file_put_contents($stage,$raw,LOCK_EX)===false)throw new RuntimeException('Could not stage document image.');if(is_file($file)&&!unlink($file)){unlink($stage);throw new RuntimeException('Could not replace document image.');}if(!rename($stage,$file)){unlink($stage);throw new RuntimeException('Could not activate document image.');}}
}
