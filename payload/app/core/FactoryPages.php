<?php
declare(strict_types=1);
final class FactoryPages {
 public static function merge(array $graph,string $root):array {
  $f=$root.'/factory-pages.json';if(!is_file($f))return $graph;
  $managed=json_decode((string)file_get_contents($f),true,512,JSON_THROW_ON_ERROR);
  // Registry owns managed nodes and their parent links; stale merged copies must not win.
  $managedIds=[];foreach($managed['nodes']??[] as $n)$managedIds[(string)$n['id']]=true;
  $graph['nodes']=array_values(array_filter($graph['nodes']??[],fn($n)=>!isset($managedIds[(string)$n['id']])));
  // Only the incoming menu parent of a managed node belongs to the registry.
  // Keep jumps, translation/other relations, and managed parents of source nodes.
  $graph['relations']=array_values(array_filter($graph['relations']??[],fn($r)=>($r['type']??'')!=='child'||!isset($managedIds[(string)($r['to']??'')])));
  $ids=[];$urls=[];$home='';
  foreach($graph['nodes']??[] as $n){$ids[(string)$n['id']]=true;$urls[rtrim((string)($n['url']??''),'/')]=(string)$n['id'];
   $flag=$n['home']??$n['meta']['home']??false;
   if(in_array(strtolower((string)$flag),['1','true','yes'],true))$home=(string)$n['id'];
  }
  if($home==='')foreach($graph['nodes']??[] as $n)if(($n['url']??$n['meta']['url']??null)==='/'){$home=(string)$n['id'];break;}
  if($home===''){
   $children=[];foreach($graph['relations']??[] as $r)if(($r['type']??'')==='child')$children[(string)$r['to']]=true;
   foreach($graph['nodes']??[] as $n)if(!isset($children[(string)$n['id']])){$home=(string)$n['id'];break;}
  }
  if($home==='')foreach($managed['nodes']??[] as $n)if(!empty($n['home'])||($n['url']??'')==='/'){$home=(string)$n['id'];break;}
  // Use the same homepage for the repository's navigation root and managed links.
  foreach($graph['nodes'] as &$n)if((string)$n['id']===$home)$n['home']=true;unset($n);
  foreach($managed['nodes']??[] as $managedNode)$ids[(string)$managedNode['id']]=true;
  foreach($managed['nodes']??[] as $n){
   $id=(string)$n['id'];$parent=(string)($n['factory_parent']??'@home');if($parent==='@home'||!isset($ids[$parent]))$parent=$home;$nav=(string)($n['navigation']??'yes');$n['navigation']=$nav;$n['meta']['navigation']=$nav;
   {if(isset($urls[rtrim($n['url'],'/')]))throw new RuntimeException('A source page conflicts with a TLF-created page URL: '.$n['url']);$graph['nodes'][]=$n;$ids[$id]=true;$urls[rtrim($n['url'],'/')]=$id;}
   
   $linked=false;foreach($graph['relations']??[] as $rel)if(($rel['from']??'')===$parent&&($rel['to']??'')===$id&&($rel['type']??'')==='child')$linked=true;
   if($parent!==''&&$parent!==$id&&!$linked)$graph['relations'][]=['from'=>$parent,'to'=>$id,'type'=>'child'];
  }
  return $graph;
 }
}
