<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/core/FactoryPages.php';
function tlf_pages_options(array $p):array {
 $graph=FactoryPages::merge(read_json_file($p['root'].'/graph.json')?:['nodes'=>[],'relations'=>[]],$p['root']);$managed=read_json_file($p['root'].'/factory-pages.json')?:['nodes'=>[]];$own=array_column($managed['nodes'],'id');$parents=[];
 foreach($graph['relations']??[] as $r)if(($r['type']??'')==='child'&&!isset($parents[(string)$r['to']]))$parents[(string)$r['to']]=(string)$r['from'];
 $pages=[];foreach($graph['nodes']??[] as $n){$id=(string)$n['id'];$home=in_array(strtolower((string)($n['home']??$n['meta']['home']??false)),['1','yes','true'],true)||($n['url']??'')==='/';$pages[]=['id'=>$id,'title'=>(string)($n['title']??$id),'url'=>(string)($n['url']??''),'bodyText'=>(string)($n['factory_text']??''),'managed'=>in_array($id,$own,true),'home'=>$home,'parent'=>$parents[$id]??'','order'=>(int)($n['order']??$n['meta']['order']??100),'navigation'=>(string)($n['navigation']??$n['meta']['navigation']??'yes')];}
 return ['pages'=>$pages];
}
function tlf_pages_mutate(array $p,string $action,array $data):array {
 if($action==='pages-create'){tlf_gallery_new_page($p,$data);return ['message'=>'Page created. Rebuild to update your website.']+tlf_pages_options($p);}
 $registry=read_json_file($p['root'].'/factory-pages.json')?:['nodes'=>[]];$id=(string)($data['pageId']??'');$idx=null;foreach($registry['nodes'] as $k=>$n)if((string)$n['id']===$id)$idx=$k;
 if($idx===null)throw new RuntimeException('Source pages are managed in their original source. Select a TLF-created page.');
 $graph=FactoryPages::merge(read_json_file($p['root'].'/graph.json')?:[],$p['root']);$gallery=read_json_file($p['root'].'/gallery.json')?:[];
 $isHome=!empty($registry['nodes'][$idx]['home'])||($registry['nodes'][$idx]['url']??'')==='/';
 if($action==='pages-delete'){
  if($isHome)throw new RuntimeException('The homepage cannot be deleted.');
  if(($gallery['page']??'')===$id)throw new RuntimeException('This page contains the gallery. Assign the gallery to another page and save it first.');
  foreach($graph['relations']??[] as $r)if(($r['type']??'')==='child'&&($r['from']??'')===$id)throw new RuntimeException('Move this page’s child pages elsewhere before deleting it.');
  array_splice($registry['nodes'],$idx,1);
 }else{
  $title=trim((string)($data['title']??''));if($title===''||strlen($title)>500)throw new RuntimeException('Enter a page name (maximum 500 bytes).');
  $parent=(string)($data['parent']??'@home');if($isHome&&$parent!=='@home')throw new RuntimeException('The homepage must stay at the root.');$known=array_column($graph['nodes'],'id');if($parent!=='@home'&&!in_array($parent,$known,true))throw new RuntimeException('Choose an existing menu parent.');
  $descendants=[$id=>true];do{$changed=false;foreach($graph['relations']??[] as $r)if(($r['type']??'')==='child'&&isset($descendants[(string)$r['from']])&&!isset($descendants[(string)$r['to']])){$descendants[(string)$r['to']]=true;$changed=true;}}while($changed);
  if(isset($descendants[$parent]))throw new RuntimeException('A page cannot be placed inside itself or its descendants.');
  $order=filter_var($data['order']??100,FILTER_VALIDATE_INT);if($order===false||$order<0||$order>9999)throw new RuntimeException('Menu order must be between 0 and 9999.');
  $nav=(string)($data['navigation']??'yes');if(!in_array($nav,['yes','no'],true))throw new RuntimeException('Invalid menu visibility.');
  $text=(string)($data['bodyText']??$registry['nodes'][$idx]['factory_text']??'');if(strlen($text)>100000)throw new RuntimeException('Page text is too long.');$registry['nodes'][$idx]['factory_text']=$text;$registry['nodes'][$idx]['content']=$text===''?'':'<p>'.nl2br(htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')).'</p>';
  $registry['nodes'][$idx]['contentFormat']='html';$registry['nodes'][$idx]['content_format']='html';$registry['nodes'][$idx]['title']=$title;$registry['nodes'][$idx]['factory_parent']=$parent;$registry['nodes'][$idx]['order']=$order;$registry['nodes'][$idx]['navigation']=$nav;$registry['nodes'][$idx]['meta']['navigation']=$nav;
 }
 // Remove the old canonical copy even when the registry entry has just been deleted.
 $graph['nodes']=array_values(array_filter($graph['nodes'],fn($n)=>(string)$n['id']!==$id));$graph['relations']=array_values(array_filter($graph['relations']??[],fn($r)=>(string)($r['from']??'')!==$id&&(string)($r['to']??'')!==$id));
 $backup=$p['root'].'/storage/rp/page-backups/'.date('Ymd-His').'-'.bin2hex(random_bytes(4));if(!mkdir($backup,0775,true)||!copy($p['root'].'/graph.json',$backup.'/graph.json')||!copy($p['root'].'/factory-pages.json',$backup.'/factory-pages.json'))throw new RuntimeException('Could not preserve page recovery files.');
 try{tlf_document_write_json($p['root'].'/factory-pages.json',$registry);$graph=FactoryPages::merge($graph,$p['root']);tlf_document_write_json($p['root'].'/graph.json',$graph);}catch(Throwable $e){$ok=copy($backup.'/factory-pages.json',$p['root'].'/factory-pages.json')&&copy($backup.'/graph.json',$p['root'].'/graph.json');if(!$ok)throw new RuntimeException('Page recovery needs attention: '.$backup,0,$e);throw $e;}
 rp_invalidate_after_source_change($p);return ['message'=>$action==='pages-delete'?'Page deleted. Rebuild to remove it from your website.':'Page saved. Its URL stays unchanged. Rebuild to update the menu.']+tlf_pages_options($p);
}
