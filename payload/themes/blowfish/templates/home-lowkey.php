<?php declare(strict_types=1);
$title=(string)($page['title']??$site['name']??'');
$sub=trim((string)($site['description']??$seoDescription??''));
$lang=(string)($entityModel['language']['locale']??$entityModel['language']['code']??'en');
$dir=(string)($entityModel['language']['direction']??'ltr'); if(!in_array($dir,['ltr','rtl'],true))$dir='ltr';
$nav=is_array($navigationTree??null)?$navigationTree:[];
$homeStyle='lowkey';
$colorMode=(string)($themeSettings['color_mode']??'auto'); if(!in_array($colorMode,['auto','light','dark'],true))$colorMode='auto';
?>
<!doctype html><html lang="<?=htmlspecialchars($lang,ENT_QUOTES,'UTF-8')?>" dir="<?=$dir?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=htmlspecialchars($seoTitle,ENT_QUOTES,'UTF-8')?> · <?=htmlspecialchars((string)$site['name'],ENT_QUOTES,'UTF-8')?></title><?php if($seoDescription!==''):?><meta name="description" content="<?=htmlspecialchars($seoDescription,ENT_QUOTES,'UTF-8')?>"><?php endif;?><link rel="canonical" href="<?=htmlspecialchars($pageCanonical,ENT_QUOTES,'UTF-8')?>"><link rel="stylesheet" href="<?=htmlspecialchars(($basePath?:'').'/_bwp/assets/accessibility.css',ENT_QUOTES,'UTF-8')?>"><?php foreach($themeStyleUrls as $u):?><link rel="stylesheet" href="<?=htmlspecialchars($u,ENT_QUOTES,'UTF-8')?>"><?php endforeach;?></head>
<body class="bf-home bf-home-profile bf-home-<?=htmlspecialchars($homeStyle,ENT_QUOTES,'UTF-8')?> bf-color-<?=htmlspecialchars($colorMode,ENT_QUOTES,'UTF-8')?>"><a class="bwp-skip-link" href="#main-content"><?= (strtolower(substr((string)($lang ?? $site['website_language'] ?? $site['language'] ?? 'en'),0,2))==='nl') ? 'Ga naar de inhoud' : 'Skip to main content' ?></a><?php require $themeResolver->component('nav');?>
<?php if($homeStyle==='lowkey'):?>
<main id="main-content" tabindex="-1" class="bf-lowkey-main">
  <section class="bf-lowkey-profile" aria-labelledby="bf-home-title">
    <div class="bf-lowkey-profile-media<?= $displayImageIsFallback ? ' bf-theme-fallback' : '' ?>"><?php if($displayImage):?><img src="<?=htmlspecialchars($displayImage,ENT_QUOTES,'UTF-8')?>" alt="<?=htmlspecialchars($displayImageAlt,ENT_QUOTES,'UTF-8')?>"><?php else:?><span class="bf-visually-hidden">Blowfish theme preview image</span><?php endif;?></div>
    <div class="bf-lowkey-profile-copy">
      <h1 id="bf-home-title"><?=htmlspecialchars($title,ENT_QUOTES,'UTF-8')?></h1>
      <?php if($sub!==''):?><p class="bf-lowkey-headline"><?=htmlspecialchars($sub,ENT_QUOTES,'UTF-8')?></p><?php endif;?>
    </div>
  </section>
  <section class="bf-content bf-lowkey-content" data-reading-content><?= $readingArticle((string)$content) ?></section>
  <?php if($nav):?>
  <section class="bf-lowkey-recent" aria-labelledby="bf-recent-title">
    <div class="bf-lowkey-section-head"><h2 id="bf-recent-title">Recent</h2></div>
    <div class="bf-lowkey-grid">
    <?php $i=0; foreach($nav as $n):$href=trim((string)($n['url']??''));$label=trim((string)($n['title']??''));if($href===''||$label==='')continue;$i++;?>
      <article class="bf-lowkey-card">
        <a class="bf-lowkey-card-link" href="<?=htmlspecialchars($url($href),ENT_QUOTES,'UTF-8')?>">
          <span class="bf-lowkey-card-no"><?=str_pad((string)$i,2,'0',STR_PAD_LEFT)?></span>
          <span class="bf-lowkey-card-body"><strong><?=htmlspecialchars($label,ENT_QUOTES,'UTF-8')?></strong><small>Page</small></span>
          <span class="bf-lowkey-card-arrow" aria-hidden="true">↗</span>
        </a>
      </article>
    <?php endforeach;?>
    </div>
  </section>
  <?php endif;?>
</main>
<?php else:?>
<main id="main-content" tabindex="-1" class="bf-lite-main">
  <article class="bf-lite-profile">
    <header class="bf-lite-profile-head">
      <?php if($displayImage):?><img class="bf-lite-avatar" src="<?=htmlspecialchars($displayImage,ENT_QUOTES,'UTF-8')?>" alt="<?=htmlspecialchars($displayImageAlt,ENT_QUOTES,'UTF-8')?>"><?php endif;?>
      <h1><?=htmlspecialchars($title,ENT_QUOTES,'UTF-8')?></h1>
      <?php if($sub!==''):?><p class="bf-lite-headline"><?=htmlspecialchars($sub,ENT_QUOTES,'UTF-8')?></p><?php endif;?>
    </header>
    <section class="bf-content bf-lite-content" data-reading-content><?= $readingArticle((string)$content) ?></section>
  </article>
  <?php if($nav):?>
  <section class="bf-lite-recent" aria-labelledby="bf-recent-title"><h2 id="bf-recent-title">Recent</h2><div class="bf-lite-recent-list">
    <?php foreach($nav as $n):$href=trim((string)($n['url']??''));$label=trim((string)($n['title']??''));if($href===''||$label==='')continue;?>
      <article class="bf-lite-recent-item"><h3><a href="<?=htmlspecialchars($url($href),ENT_QUOTES,'UTF-8')?>"><?=htmlspecialchars($label,ENT_QUOTES,'UTF-8')?></a></h3><p class="bf-lite-meta">Page</p></article>
    <?php endforeach;?>
  </div></section><?php endif;?>
</main>
<?php endif;?>
<?php require $themeResolver->component('footer');?><?php require $themeResolver->component('reading-tools');?><script src="<?=htmlspecialchars(($basePath?:'').'/_bwp/assets/accessibility.js',ENT_QUOTES,'UTF-8')?>" defer></script><?php foreach($themeScriptUrls as $u):?><script src="<?=htmlspecialchars($u,ENT_QUOTES,'UTF-8')?>" defer></script><?php endforeach;?></body></html>
