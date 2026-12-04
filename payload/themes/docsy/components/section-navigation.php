<?php declare(strict_types=1);
$tree=is_array($navigationTree??null)?$navigationTree:[];
// Keep one sidebar occurrence per URL, preferring the shallowest path.
// This affects the sidebar only, never the source graph or relationship cards.
$canonicalPaths=[];
$sideKey=static function(array $n):string {
    $id=trim((string)($n['id']??''));
    if($id!=='')return 'id:'.$id;
    $h=trim((string)($n['url']??''));
    return $h!==''?'url:'.rtrim($h,'/'):'';
};
$indexSide=function(array $nodes,array $path=[]) use (&$indexSide,&$canonicalPaths,$sideKey):void {foreach($nodes as $i=>$n){$next=array_merge($path,[$i]);$key=$sideKey($n);if($key!==''){if(!isset($canonicalPaths[$key])||count($next)<count($canonicalPaths[$key]))$canonicalPaths[$key]=$next;}if(is_array($n['children']??null))$indexSide($n['children'],$next);}};
$indexSide($tree);
$pruneSide=function(array $nodes,array $path=[]) use (&$pruneSide,$canonicalPaths,$sideKey):array {$out=[];foreach($nodes as $i=>$n){$next=array_merge($path,[$i]);$key=$sideKey($n);$children=$pruneSide(is_array($n['children']??null)?$n['children']:[],$next);if($key!==''&&($canonicalPaths[$key]??$next)!==$next){foreach($children as $child)$out[]=$child;continue;}$n['children']=$children;$out[]=$n;}return $out;};
$sidebarTree=$pruneSide($tree);
$activeUrl=rtrim((string)($page['url']??''),'/');
// Prefer the shortest visible path; ties follow the original navigation order.
$bestPath=null;
$findPath=function(array $nodes,array $path=[]) use (&$findPath,&$bestPath,$activeUrl):void {foreach($nodes as $i=>$n){$next=array_merge($path,[$i]);$h=trim((string)($n['url']??''));if($h!==''&&rtrim($h,'/')===$activeUrl&&($bestPath===null||count($next)<count($bestPath)))$bestPath=$next;if(is_array($n['children']??null))$findPath($n['children'],$next);}};
$findPath($sidebarTree);
$renderSide=function(array $nodes,array $path=[]) use (&$renderSide,$url,$activeUrl,$bestPath):void {echo '<ul>';foreach($nodes as $i=>$n){$next=array_merge($path,[$i]);$t=trim((string)($n['title']??''));$h=trim((string)($n['url']??''));if($t==='')continue;$c=is_array($n['children']??null)?$n['children']:[];$cur=$h!==''&&rtrim($h,'/')===$activeUrl;$chosen=$bestPath!==null&&$next===array_slice($bestPath,0,count($next));$label=htmlspecialchars($t,ENT_QUOTES,'UTF-8');$link=$h!==''?'<a'.($cur?' class="active" aria-current="page"':'').($cur&&$chosen?' data-td-primary-current':'').' href="'.htmlspecialchars($url($h),ENT_QUOTES,'UTF-8').'">'.$label.'</a>':'<span>'.$label.'</span>';echo '<li>';if($c){echo '<details'.($chosen?' open':'').'><summary>'.$link.'</summary>';$renderSide($c,$next);echo '</details>';}else echo $link;echo '</li>';}echo '</ul>';};
$tdNavLabel=strtolower(substr($lang,0,2))==='nl'?'Navigatie':'Navigation';
?><aside class="td-sidebar<?= !empty($tdMobileOnly)?' td-sidebar-mobile-only':'' ?>" aria-label="<?=htmlspecialchars($tdNavLabel,ENT_QUOTES,'UTF-8')?>"><details class="td-section-toggle"<?=empty($tdMobileOnly)?' open':''?>><summary><?=htmlspecialchars($tdNavLabel,ENT_QUOTES,'UTF-8')?></summary><?php $renderSide($sidebarTree);?></details></aside>
