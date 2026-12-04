<?php
declare(strict_types=1);
$tree=is_array($navigationTree??null)?$navigationTree:[];$home=is_array($navigationHome??null)?$navigationHome:null;$navLayout=(string)($themeSettings['navigation_layout']??'top');if(!in_array($navLayout,['top','menu','drawer'],true))$navLayout='top';
// In TLF, a plain MENU button is overflow behaviour, not a permanent desktop layout.
// Keep the explicit drawer option, but normalize legacy 'menu' to responsive top navigation.
if($navLayout==='menu')$navLayout='top';
$brand=trim((string)($site['name']??$home['title']??'Home'));$homeHref=$home&&!empty($home['url'])?$url((string)$home['url']):$url('/');
$sfMeta=[];foreach(($navigation??[]) as $p){$sfMeta[$p['id']]=$p['meta']??[];} $render=function(array $nodes) use (&$render,$url,$page,$sfMeta):void {
 echo '<ul class="sf-nav-list">';
 foreach($nodes as $n){$href=trim((string)($n['url']??''));$title=trim((string)($sfMeta[$n['id']??'']['sf-label']??$n['title']??''));$children=is_array($n['children']??null)?$n['children']:[];
 if($title===''||($href===''&&!$children))continue;
 $current=$href!==''&&rtrim($href,'/')===rtrim((string)($page['url']??''),'/');echo '<li>';
 if($href!=='')echo '<a'.($current?' class="active" aria-current="page"':'').' href="'.htmlspecialchars($url($href),ENT_QUOTES,'UTF-8').'">'.htmlspecialchars($title,ENT_QUOTES,'UTF-8').'</a>';
 else echo '<span>'.htmlspecialchars($title,ENT_QUOTES,'UTF-8').'</span>';
 if($children)$render($children);echo '</li>';}
 echo '</ul>';};
?>
<nav class="sf-navbar sf-nav-layout-<?=htmlspecialchars($navLayout,ENT_QUOTES,'UTF-8')?>" data-sf-nav-layout="<?=htmlspecialchars($navLayout,ENT_QUOTES,'UTF-8')?>" aria-label="Main navigation"><div class="sf-nav-inner"><a class="sf-brand" href="<?=htmlspecialchars($homeHref,ENT_QUOTES,'UTF-8')?>"><svg viewBox="0 0 48 30" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 4H30L16 26H3Z" fill="currentColor" stroke="none"/><path d="M34 4H46L32 26H20Z" fill="currentColor" stroke="none"/></svg><?=htmlspecialchars($brand,ENT_QUOTES,'UTF-8')?></a><div class="sf-desktop-nav"><?php $render($tree);?></div><button class="sf-menu-button" type="button" aria-expanded="false" aria-controls="sfMobileNav" data-sf-toggle>Menu</button><div class="sf-mobile-nav" id="sfMobileNav" data-sf-mobile><?php $render($tree);?></div><div class="sf-tools"><?= $languageSwitchHtml??'' ?><?php require __DIR__.'/reading-tools-studio.php'; ?></div></div><?php if($navLayout==='drawer'):?><div class="sf-nav-backdrop" data-sf-backdrop></div><?php endif;?></nav>
