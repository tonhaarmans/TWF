<?php declare(strict_types=1);$lang=(string)($entityModel['language']['locale']??$entityModel['language']['code']??'en');$dir=(string)($entityModel['language']['direction']??'ltr');if(!in_array($dir,['ltr','rtl'],true))$dir='ltr';$title=(string)($page['title']??'');
$displayContent=$content;
if(preg_match('/^\s*<h1(?:\s[^>]*)?>(.*?)<\/h1>\s*/is',$displayContent,$m)){
    $h1Text=trim(html_entity_decode(strip_tags($m[1]),ENT_QUOTES|ENT_HTML5,'UTF-8'));
    if($h1Text===trim($title)){$displayContent=substr($displayContent,strlen($m[0]));}
}
?>
<!doctype html><html lang="<?=htmlspecialchars($lang,ENT_QUOTES,'UTF-8')?>" dir="<?=$dir?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=htmlspecialchars($seoTitle,ENT_QUOTES,'UTF-8')?> · <?=htmlspecialchars((string)$site['name'],ENT_QUOTES,'UTF-8')?></title><?php if($seoDescription!==''):?><meta name="description" content="<?=htmlspecialchars($seoDescription,ENT_QUOTES,'UTF-8')?>"><?php endif;?><link rel="canonical" href="<?=htmlspecialchars($pageCanonical,ENT_QUOTES,'UTF-8')?>"><link rel="stylesheet" href="<?=htmlspecialchars(($basePath?:'').'/_bwp/assets/accessibility.css',ENT_QUOTES,'UTF-8')?>"><?php foreach($themeStyleUrls as $u):?><link rel="stylesheet" href="<?=htmlspecialchars($u,ENT_QUOTES,'UTF-8')?>"><?php endforeach;?></head><body class="sf-site sf-page sf-mode-<?=htmlspecialchars((string)($themeSettings['color_mode']??'auto'),ENT_QUOTES,'UTF-8')?>"<?= !empty($themeCssVariables) ? ' style="'.htmlspecialchars($themeCssVariables,ENT_QUOTES,'UTF-8').'"' : '' ?>><a class="bwp-skip-link" href="#main-content"><?= (strtolower(substr((string)($entityModel['language']['code'] ?? $entityModel['language']['locale'] ?? $site['language'] ?? 'en'), 0, 2)) === 'nl') ? 'Ga naar de inhoud' : 'Skip to main content' ?></a><?php require $themeResolver->component('nav');?><header class="sf-header sf-page-header<?= $pageImage?' has-image':''?>"><?php if($pageImage):?><div data-twf-gallery><a class="sf-feature-link" href="<?=htmlspecialchars($pageImage,ENT_QUOTES,'UTF-8')?>"><img class="sf-article-photo" src="<?=htmlspecialchars($pageImage,ENT_QUOTES,'UTF-8')?>" alt="<?=htmlspecialchars((string)($pageImageAlt??''),ENT_QUOTES,'UTF-8')?>"></a></div><?php endif;?><div class="sf-header-overlay"><div class="sf-heading"><h1><?=htmlspecialchars($title,ENT_QUOTES,'UTF-8')?></h1></div></div></header><main id="main-content" tabindex="-1"><?php
$panelStyle=(string)($themeSettings['panel_style']??'flat');
if(!in_array($panelStyle,['flat','bordered','soft'],true))$panelStyle='flat';
$contentWidthStyle=(string)($themeSettings['content_width_style']??'standard');
if(!in_array($contentWidthStyle,['narrow','standard','wide'],true))$contentWidthStyle='standard';
$spacingStyle=(string)($themeSettings['spacing_style']??'comfortable');
if(!in_array($spacingStyle,['compact','comfortable','spacious'],true))$spacingStyle='comfortable';
$typographyStyle=(string)($themeSettings['typography_style']??'classic');
if(!in_array($typographyStyle,['classic','humanist','modern'],true))$typographyStyle='classic';
$linkStyle=(string)($themeSettings['link_style']??'underlined');
if(!in_array($linkStyle,['underlined','subtle','minimal'],true))$linkStyle='underlined';
$accentColor=(string)($themeSettings['accent_color']??'neutral');
if(!in_array($accentColor,['neutral','blue','teal'],true))$accentColor='neutral';
?>
<article class="sf-content sf-accent-<?=htmlspecialchars($accentColor,ENT_QUOTES,'UTF-8')?> sf-links-<?=htmlspecialchars($linkStyle,ENT_QUOTES,'UTF-8')?> sf-type-<?=htmlspecialchars($typographyStyle,ENT_QUOTES,'UTF-8')?> sf-width-<?=htmlspecialchars($contentWidthStyle,ENT_QUOTES,'UTF-8')?> sf-spacing-<?=htmlspecialchars($spacingStyle,ENT_QUOTES,'UTF-8')?> sf-panels-<?=htmlspecialchars($panelStyle,ENT_QUOTES,'UTF-8')?>" data-reading-content>
<?= $readingArticle((string)$displayContent) ?>
<?php
$relationGroups=[
    'parents'=>['label'=>(strtolower(substr((string)($entityModel['language']['code'] ?? $entityModel['language']['locale'] ?? $site['language'] ?? 'en'), 0, 2)) === 'nl') ? 'Onderdeel van' : 'Part of','items'=>$brainNavigation['parents']??[]],
    'children'=>['label'=>(strtolower(substr((string)($entityModel['language']['code'] ?? $entityModel['language']['locale'] ?? $site['language'] ?? 'en'), 0, 2)) === 'nl') ? 'Bevat' : 'Contains','items'=>$brainNavigation['children']??[]],
    'siblings'=>['label'=>(strtolower(substr((string)($entityModel['language']['code'] ?? $entityModel['language']['locale'] ?? $site['language'] ?? 'en'), 0, 2)) === 'nl') ? 'Daarnaast' : 'Alongside','items'=>$brainNavigation['siblings']??[]],
    'jumps'=>['label'=>(strtolower(substr((string)($entityModel['language']['code'] ?? $entityModel['language']['locale'] ?? $site['language'] ?? 'en'), 0, 2)) === 'nl') ? 'Verwant' : 'Related','items'=>$brainNavigation['jumps']??[]],
];
$hasRelations=false;
foreach($relationGroups as $group){if(!empty($group['items'])){$hasRelations=true;break;}}
if($hasRelations):
?>
<nav class="tlf-relations" aria-label="Page relations">
<?php foreach($relationGroups as $group): if(empty($group['items']))continue; ?>
<section class="tlf-relation-group">
<h2><?=htmlspecialchars($group['label'],ENT_QUOTES,'UTF-8')?></h2>
<div class="tlf-relation-cards">
<?php foreach($group['items'] as $item):
    $relationTitle=(string)($item['title']??'');
    $relationUrl=$item['url']??null;
    $relationImage=''; foreach(($navigation??[]) as $candidate){if(rtrim((string)($candidate['url']??''),'/')===rtrim((string)$relationUrl,'/')){$relationImage=$cardImage($candidate);break;}}
?>
<?php if(is_string($relationUrl)&&$relationUrl!==''): ?>
<a class="tlf-relation-card" href="<?=htmlspecialchars(($basePath?:'').$relationUrl,ENT_QUOTES,'UTF-8')?>"><?php if($relationImage!==''):?><img class="sf-related-photo" src="<?=htmlspecialchars($relationImage,ENT_QUOTES,'UTF-8')?>" alt="" loading="lazy"><?php endif;?><span><?=htmlspecialchars($relationTitle,ENT_QUOTES,'UTF-8')?></span><span class="tlf-relation-arrow" aria-hidden="true"><svg class="sf-direction" viewBox="0 0 30 24" aria-hidden="true"><path d="M2 20L20 2H28V10L10 24Z" fill="currentColor"/><path d="M16 2H28V14" fill="none" stroke="currentColor" stroke-width="2"/></svg></span></a>
<?php else: ?>
<div class="tlf-relation-card tlf-relation-card-static"><span><?=htmlspecialchars($relationTitle,ENT_QUOTES,'UTF-8')?></span></div>
<?php endif; ?>
<?php endforeach; ?>
</div>
</section>
<?php endforeach; ?>
</nav>
<?php endif; ?>
</article></main><?php require $themeResolver->component('footer');?><script src="<?=htmlspecialchars(($basePath?:'').'/_bwp/assets/accessibility.js',ENT_QUOTES,'UTF-8')?>" defer></script><?php foreach($themeScriptUrls as $u):?><script src="<?=htmlspecialchars($u,ENT_QUOTES,'UTF-8')?>" defer></script><?php endforeach;?></body></html>
