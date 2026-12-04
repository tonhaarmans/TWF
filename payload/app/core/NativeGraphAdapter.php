<?php
declare(strict_types=1);
require_once __DIR__.'/BrainGraph.php';
/** 9.1.2 POC: adapt source-independent BWP JSON to the current approved snapshot contract.
 * This compatibility adapter is deliberately temporary: it proves the publisher can be fed
 * without TheBrain before the repository layer itself is renamed/generalised.
 */
final class NativeGraphAdapter {
 public static function materialize(string $jsonFile,string $rawRoot,string $graphRoot): array {
  $data=json_decode((string)file_get_contents($jsonFile),true,512,JSON_THROW_ON_ERROR);
  if(!in_array((string)($data['schemaVersion']??''),['1.0','0.1.0-poc'],true)) throw new RuntimeException('Unsupported BWP graph schema.');
  $nodes=$data['nodes']??[]; $rels=$data['relations']??[]; if(!is_array($nodes)||!is_array($rels)||!$nodes) throw new RuntimeException('BWP graph needs nodes and relations.');
  $ids=[]; foreach($nodes as $n){$id=trim((string)($n['id']??'')); if($id===''||isset($ids[$id])) throw new RuntimeException('Node ids must be unique and non-empty.'); $ids[$id]=true;}
  $tmp=$rawRoot.'.tmp-'.bin2hex(random_bytes(4)); if(!mkdir($tmp,0775,true)) throw new RuntimeException('Could not create temporary snapshot.');
  try {
   $tf=fopen($tmp.'/thoughts.json','wb'); $lf=fopen($tmp.'/links.json','wb'); if(!$tf||!$lf) throw new RuntimeException('Could not create compatibility snapshot.');
   foreach($nodes as $n){$id=(string)$n['id']; fwrite($tf,json_encode(['Id'=>$id,'Name'=>(string)($n['title']??$id),'Kind'=>(int)($n['kind']??1)],JSON_UNESCAPED_SLASHES).PHP_EOL); $pageDefined=array_key_exists('pageDefined',$n)?(bool)$n['pageDefined']:true; if(!$pageDefined)continue; $dir=$tmp.'/'.$id; mkdir($dir,0775,true); $meta=[]; foreach((array)($n['meta']??[]) as $k=>$v){$meta[]=(string)$k.': '.(string)$v;} if(!empty($n['home'])&&!array_key_exists('home',(array)($n['meta']??[])))$meta[]='home: yes'; if(isset($n['url'])&&!array_key_exists('url',(array)($n['meta']??[])))$meta[]='url: '.(string)$n['url']; $body=(string)($n['content']??''); if(isset($n['structuredPage']) && is_array($n['structuredPage'])) $body.=self::renderStructuredPage($n,$nodes,$jsonFile); file_put_contents($dir.'/Notes.md',"---\n".implode("\n",$meta)."\n---\n\n".$body."\n"); }
   foreach($rels as $i=>$r){$a=(string)($r['from']??'');$b=(string)($r['to']??'');if(!isset($ids[$a],$ids[$b]))throw new RuntimeException('Relation references unknown node.');$type=(string)($r['type']??'');$relation=$type==='child'?1:($type==='jump'?3:($type==='sibling'?4:0));if(!$relation)throw new RuntimeException('Relation type must be child, jump or sibling.');fwrite($lf,json_encode(['Id'=>'rel-'.($i+1),'ThoughtIdA'=>$a,'ThoughtIdB'=>$b,'Kind'=>1,'Relation'=>$relation,'Meaning'=>1],JSON_UNESCAPED_SLASHES).PHP_EOL);}
   fclose($tf);fclose($lf); file_put_contents($tmp.'/meta.json',json_encode(['source'=>'bwp-graph-json','schemaVersion'=>$data['schemaVersion']],JSON_PRETTY_PRINT).PHP_EOL);
   if(is_dir($rawRoot)) self::rrmdir($rawRoot); if(!rename($tmp,$rawRoot))throw new RuntimeException('Could not activate native snapshot.'); BrainGraph::write($rawRoot,$graphRoot);
  } catch(Throwable $e){self::rrmdir($tmp);throw $e;}
  return ['nodes'=>count($nodes),'relations'=>count($rels)];
 }

 private static function renderStructuredPage(array $node,array $nodes,string $jsonFile): string {
  $sp=(array)($node['structuredPage']??[]); $kind=(string)($sp['kind']??'');
  if($kind==='collection'){
   $items=[]; $q=(array)($sp['query']??[]); $wantType=(string)($q['type']??'');
   foreach($nodes as $x){if(empty($x['pageDefined'])||($x['id']??'')===($node['id']??''))continue;$status=(string)($x['status']??($x['meta']['status']??'published'));if(isset($q['status'])&&$status!==(string)$q['status'])continue;$type=(string)($x['type']??($x['meta']['type']??''));if($wantType!==''&&$type!==$wantType)continue;$url=(string)($x['url']??'');if($url==='')continue;$items[]=$x;}
   usort($items,fn($a,$b)=>strcasecmp((string)($a['title']??''),(string)($b['title']??'')));
   if(!$items)return "\n<p class=\"rp-collection-empty\">No published items found.</p>\n";
   $h="\n<div class=\"rp-collection\"><ul>";foreach($items as $x){$h.='<li><a href="'.htmlspecialchars((string)$x['url'],ENT_QUOTES,'UTF-8').'">'.htmlspecialchars((string)($x['title']??''),ENT_QUOTES,'UTF-8').'</a></li>';}$h.='</ul></div>';return $h."\n";
  }
  if($kind==='downloads'){
   $root=dirname($jsonFile).'/site-assets/documents'; $files=is_dir($root)?glob($root.'/*')?:[]:[]; $h="\n<div class=\"rp-downloads\"><ul>";foreach($files as $f){if(!is_file($f))continue;$name=basename($f);$label=pathinfo($name,PATHINFO_FILENAME);$h.='<li><a href="/documents/'.rawurlencode($name).'">'.htmlspecialchars($label,ENT_QUOTES,'UTF-8').'</a></li>';}$h.='</ul></div>';return $h."\n";
  }
  return '';
 }
 private static function rrmdir(string $p):void{if(!is_dir($p))return;foreach(scandir($p)?:[] as $x){if($x==='.'||$x==='..')continue;$q=$p.'/'.$x;is_dir($q)?self::rrmdir($q):@unlink($q);}@rmdir($p);}
}
