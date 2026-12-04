<?php
declare(strict_types=1);
$tree=is_array($navigationTree??null)?$navigationTree:[];$home=is_array($navigationHome??null)?$navigationHome:null;$navLayout=(string)($themeSettings['navigation_layout']??'top');if(!in_array($navLayout,['top','menu','drawer'],true))$navLayout='top';
// In TLF, a plain MENU button is overflow behaviour, not a permanent desktop layout.
// Keep the explicit drawer option, but normalize legacy 'menu' to responsive top navigation.
if($navLayout==='menu')$navLayout='top';
$brand=trim((string)($site['name']??$home['title']??'Home'));$homeHref=$home&&!empty($home['url'])?$url((string)$home['url']):$url('/');
$bjMeta=[];foreach(($navigation??[]) as $p){$bjMeta[$p['id']]=$p['meta']??[];} $render=function(array $nodes) use (&$render,$url,$page,$bjMeta):void {
 echo '<ul class="bj-nav-list">';
 foreach($nodes as $n){$href=trim((string)($n['url']??''));$title=trim((string)($bjMeta[$n['id']??'']['bj-label']??$n['title']??''));$children=is_array($n['children']??null)?$n['children']:[];
 if($title===''||($href===''&&!$children))continue;
 $current=$href!==''&&rtrim($href,'/')===rtrim((string)($page['url']??''),'/');echo '<li>';
 if($href!=='')echo '<a'.($current?' class="active" aria-current="page"':'').' href="'.htmlspecialchars($url($href),ENT_QUOTES,'UTF-8').'">'.htmlspecialchars($title,ENT_QUOTES,'UTF-8').'</a>';
 else echo '<span>'.htmlspecialchars($title,ENT_QUOTES,'UTF-8').'</span>';
 if($children)$render($children);echo '</li>';}
 echo '</ul>';};
?>
<nav class="bj-navbar bj-nav-layout-<?=htmlspecialchars($navLayout,ENT_QUOTES,'UTF-8')?>" data-bj-nav-layout="<?=htmlspecialchars($navLayout,ENT_QUOTES,'UTF-8')?>" aria-label="Main navigation"><div class="bj-nav-inner"><a class="bj-brand" href="<?=htmlspecialchars($homeHref,ENT_QUOTES,'UTF-8')?>"><svg viewBox="0 0 48 30" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M1 27 15 12l6 6L32 3l15 24M9 27l6-7 5 5M25 14l7-4 7 10"/></svg><?=htmlspecialchars($brand,ENT_QUOTES,'UTF-8')?></a><div class="bj-desktop-nav"><?php $render($tree);?></div><button class="bj-menu-button" type="button" aria-expanded="false" aria-controls="bjMobileNav" data-bj-toggle>Menu</button><div class="bj-mobile-nav" id="bjMobileNav" data-bj-mobile><?php $render($tree);?></div><div class="bj-tools"><?= $languageSwitchHtml??'' ?><?php require $themeResolver->component('reading-tools'); ?></div></div><?php if($navLayout==='drawer'):?><div class="bj-nav-backdrop" data-bj-backdrop></div><?php endif;?></nav>
