<?php
$atlasNavNl = strtolower(explode('-', (string)($pageLanguage ?? $site['website_language'] ?? 'en'))[0]) === 'nl';
$atlasNavTree=is_array($navigationTree??null)?$navigationTree:[];
if(!$atlasNavTree)$atlasNavTree=$navigation??[];
$atlasNavMeta=[];foreach(($navigation??[]) as $item){if(isset($item['id']))$atlasNavMeta[$item['id']]=$item['meta']??[];}
$atlasRenderNav=function(array $nodes)use(&$atlasRenderNav,$url,$currentPage,$page,$atlasNavMeta):void{
 echo '<ul class="atlas-nav-list">';foreach($nodes as $node){$href=trim((string)($node['url']??''));$title=trim((string)($atlasNavMeta[$node['id']??'']['atlas-nav-label']??$node['meta']['atlas-nav-label']??$node['title']??''));$children=is_array($node['children']??null)?$node['children']:[];if($title===''||($href===''&&!$children))continue;
 echo '<li>';if($href!=='')echo '<a'.(rtrim($href,'/')===rtrim((string)($currentPage['url']??$page['url']??'/'),'/')?' aria-current="page"':'').' href="'.htmlspecialchars($url($href),ENT_QUOTES,'UTF-8').'">'.htmlspecialchars($title,ENT_QUOTES,'UTF-8').'</a>';else echo '<span>'.htmlspecialchars($title,ENT_QUOTES,'UTF-8').'</span>';if($children)$atlasRenderNav($children);echo '</li>';}
 echo '</ul>';};
?>
<nav class="atlas-nav" aria-label="<?= $atlasNavNl?'Hoofdnavigatie':'Main navigation' ?>"><button class="atlas-menu-toggle" type="button" aria-expanded="false" aria-controls="atlas-nav-panel" aria-label="<?= $atlasNavNl?'Menu openen':'Open menu' ?>" hidden>☰</button><div class="atlas-nav-panel" id="atlas-nav-panel"><?php $atlasRenderNav($atlasNavTree);?></div></nav>
