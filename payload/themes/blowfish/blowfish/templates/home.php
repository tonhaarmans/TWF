<?php
declare(strict_types=1);
$title=(string)($page['title']??$site['name']??'');
$sub=trim((string)($site['description']??$seoDescription??''));
$lang=(string)($entityModel['language']['locale']??$entityModel['language']['code']??'en');
$dir=(string)($entityModel['language']['direction']??'ltr'); if(!in_array($dir,['ltr','rtl'],true))$dir='ltr';
$nav=is_array($navigationTree??null)?$navigationTree:[];
$homeLayout=(string)($themeSettings['homepage_layout']??'hero'); if(!in_array($homeLayout,['hero','card','page'],true))$homeLayout='hero';
?>
<!doctype html><html lang="<?=htmlspecialchars($lang,ENT_QUOTES,'UTF-8')?>" dir="<?=$dir?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=htmlspecialchars($seoTitle,ENT_QUOTES,'UTF-8')?> · <?=htmlspecialchars((string)$site['name'],ENT_QUOTES,'UTF-8')?></title><?php if($seoDescription!==''):?><meta name="description" content="<?=htmlspecialchars($seoDescription,ENT_QUOTES,'UTF-8')?>"><?php endif;?><link rel="canonical" href="<?=htmlspecialchars($pageCanonical,ENT_QUOTES,'UTF-8')?>"><link rel="stylesheet" href="<?=htmlspecialchars(($basePath?:'').'/_bwp/assets/accessibility.css',ENT_QUOTES,'UTF-8')?>"><?php foreach($themeStyleUrls as $u):?><link rel="stylesheet" href="<?=htmlspecialchars($u,ENT_QUOTES,'UTF-8')?>"><?php endforeach;?></head>
<body data-page-type="home" class="bf-home bf-home-<?=htmlspecialchars($homeLayout,ENT_QUOTES,'UTF-8')?>"><a class="bwp-skip-link" href="#main-content">Skip to main content</a><?php require $themeResolver->component('nav');?>
<main id="main-content" tabindex="-1">
<?php if($homeLayout==='hero' && $pageImage):?>
<section class="bf-home-hero"><div class="bf-home-hero-media"><img src="<?=htmlspecialchars($pageImage,ENT_QUOTES,'UTF-8')?>" alt="<?=htmlspecialchars($pageImageAlt,ENT_QUOTES,'UTF-8')?>"><div class="bf-home-hero-filter"></div></div><div class="bf-home-hero-copy"><h1><?=htmlspecialchars($title,ENT_QUOTES,'UTF-8')?></h1><?php if($sub!==''):?><p><?=htmlspecialchars($sub,ENT_QUOTES,'UTF-8')?></p><?php endif;?></div></section>
<?php elseif($homeLayout==='card' && $pageImage):?>
<section class="bf-home-card"><div class="bf-home-card-copy"><h1><?=htmlspecialchars($title,ENT_QUOTES,'UTF-8')?></h1><?php if($sub!==''):?><p class="bf-lead"><?=htmlspecialchars($sub,ENT_QUOTES,'UTF-8')?></p><?php endif;?></div><img src="<?=htmlspecialchars($pageImage,ENT_QUOTES,'UTF-8')?>" alt="<?=htmlspecialchars($pageImageAlt,ENT_QUOTES,'UTF-8')?>"></section>
<?php endif;?>
<article class="bf-content bf-home-content" data-reading-content><?php if((!$pageImage || $homeLayout==='page') && !preg_match('/<h1\b/i',(string)$content)):?><header class="bf-page-header"><h1><?=htmlspecialchars($title,ENT_QUOTES,'UTF-8')?></h1></header><?php endif;?><?=$content?></article>
<?php if($nav):?><section class="bf-recent" aria-labelledby="bf-sections-title"><div class="bf-recent-head"><p class="bf-kicker">Explore</p><h2 id="bf-sections-title">Continue reading</h2></div><div class="bf-recent-grid"><?php foreach($nav as $n):$href=trim((string)($n['url']??''));$label=trim((string)($n['title']??''));if($href===''||$label==='')continue;?><article class="bf-article-card"><a href="<?=htmlspecialchars($url($href),ENT_QUOTES,'UTF-8')?>"><span class="bf-card-mark" aria-hidden="true">↗</span><h3><?=htmlspecialchars($label,ENT_QUOTES,'UTF-8')?></h3><p>Open this section</p></a></article><?php endforeach;?></div></section><?php endif;?>
</main><?php require $themeResolver->component('footer');?><?php require $themeResolver->component('reading-tools');?><script src="<?=htmlspecialchars(($basePath?:'').'/_bwp/assets/accessibility.js',ENT_QUOTES,'UTF-8')?>" defer></script><?php foreach($themeScriptUrls as $u):?><script src="<?=htmlspecialchars($u,ENT_QUOTES,'UTF-8')?>" defer></script><?php endforeach;?></body></html>
