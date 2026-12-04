<?php declare(strict_types=1); $atlasNl = strtolower(explode('-', (string)($pageLanguage ?? $site['website_language'] ?? 'en'))[0]) === 'nl'; ?>
<!doctype html><html lang="<?= htmlspecialchars((string)($entityModel['language']['locale'] ?? $entityModel['language']['code'] ?? $pageLanguage ?? $site['website_language'] ?? 'en'),ENT_QUOTES,'UTF-8') ?>" id="top"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="generator" content="TransLucid Web Factory">
<title><?= htmlspecialchars($seoTitle,ENT_QUOTES,'UTF-8') ?> · <?= htmlspecialchars((string)$site['name'],ENT_QUOTES,'UTF-8') ?></title>
<?php if($seoDescription!==''): ?><meta name="description" content="<?= htmlspecialchars($seoDescription,ENT_QUOTES,'UTF-8') ?>"><?php endif; ?>
<link rel="canonical" href="<?= htmlspecialchars($pageCanonical,ENT_QUOTES,'UTF-8') ?>">
<meta property="og:type" content="website"><meta property="og:title" content="<?= htmlspecialchars($socialTitle,ENT_QUOTES,'UTF-8') ?>"><meta property="og:url" content="<?= htmlspecialchars($pageCanonical,ENT_QUOTES,'UTF-8') ?>">
<?php if($socialDescription!==''): ?><meta property="og:description" content="<?= htmlspecialchars($socialDescription,ENT_QUOTES,'UTF-8') ?>"><?php endif; ?>
<meta property="og:image" content="<?= htmlspecialchars($socialImageAbsolute,ENT_QUOTES,'UTF-8') ?>">
<meta name="twitter:card" content="summary_large_image">
<link rel="stylesheet" href="<?= htmlspecialchars(($basePath ?: '') . '/_bwp/assets/accessibility.css', ENT_QUOTES, 'UTF-8') ?>">
<?php foreach ($themeStyleUrls as $themeStyleUrl): ?><link rel="stylesheet" href="<?= htmlspecialchars($themeStyleUrl,ENT_QUOTES,'UTF-8') ?>"><?php endforeach; ?>
<link rel="alternate" type="application/rss+xml" title="<?= htmlspecialchars((string)($site['name'] ?? 'RSS'), ENT_QUOTES) ?> RSS" href="<?= htmlspecialchars($feedUrl, ENT_QUOTES) ?>">
<?php if (!empty($siteJsonLdJson)): ?><script type="application/ld+json"><?= $siteJsonLdJson ?></script><?php endif; ?><script type="application/ld+json"><?= $jsonLdJson ?></script>
<?php foreach (($pageCss ?? []) as $pageCssUrl): ?><link rel="stylesheet" href="<?= htmlspecialchars($pageCssUrl, ENT_QUOTES, 'UTF-8') ?>"><?php endforeach; ?></head>
<?php $heroStyle=(string)($site['theme_settings']['_capabilities']['atlas']['hero_style'] ?? 'full'); ?>
<body class="atlas-theme<?= $heroStyle==='diagonal' ? ' atlas-diagonal-mode' : '' ?> width-<?= htmlspecialchars((string)($site['theme_settings']['_capabilities']['atlas']['content_width_style'] ?? 'standard'),ENT_QUOTES,'UTF-8') ?> spacing-<?= htmlspecialchars((string)($site['theme_settings']['_capabilities']['atlas']['spacing_style'] ?? 'comfortable'),ENT_QUOTES,'UTF-8') ?> panels-<?= htmlspecialchars((string)($site['theme_settings']['_capabilities']['atlas']['panel_style'] ?? 'soft'),ENT_QUOTES,'UTF-8') ?> typography-<?= htmlspecialchars((string)($site['theme_settings']['_capabilities']['atlas']['typography_style'] ?? 'modern'),ENT_QUOTES,'UTF-8') ?> links-<?= htmlspecialchars((string)($site['theme_settings']['_capabilities']['atlas']['link_style'] ?? 'underlined'),ENT_QUOTES,'UTF-8') ?>"<?= $themeCssVariables !== '' ? ' style="' . htmlspecialchars($themeCssVariables,ENT_QUOTES,'UTF-8') . '"' : '' ?>>
<a class="bwp-skip-link" href="#main-content"><?= $atlasNl ? 'Direct naar inhoud' : 'Skip to main content' ?></a>
<?php if($heroStyle!=='diagonal') require __DIR__.'/../components/masthead.php'; ?>

<main id="main-content" class="atlas-main atlas-home" tabindex="-1">
<?php
$atlasImageUrl = (string)$pageImage;
$atlasUsePageImage = $atlasImageUrl !== '' && !preg_match('~(?:^|/)atlas-fallback\.(?:jpg|svg)(?:[?#].*)?$~i', $atlasImageUrl);
$atlasHomeContent = preg_replace_callback('/<h1\b[^>]*>(.*?)<\/h1>/is', static function(array $m) use ($page,$seoTitle): string {
    $normalize = static fn($v): string => trim(html_entity_decode(strip_tags((string)$v), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    return $normalize($m[1]) === $normalize($page['title'] ?? $seoTitle) ? '' : $m[0];
}, $content, 1);
?>
<?php if($heroStyle==='diagonal'): ?>
<section class="atlas-diagonal-hero">
  <figure class="atlas-diagonal-hero-media">
    <?php if($atlasUsePageImage): ?>
    <img src="<?= htmlspecialchars($atlasImageUrl,ENT_QUOTES,'UTF-8') ?>" alt="<?= htmlspecialchars($pageImageAlt,ENT_QUOTES,'UTF-8') ?>">
    <?php else: ?>
<img src="<?= htmlspecialchars(($basePath ?: '') . '/theme-media/atlas/atlas-fallback.jpg',ENT_QUOTES,'UTF-8') ?>" alt="">

    <?php endif; ?>
  </figure>
  <div class="atlas-diagonal-hero-inner">
    <div class="atlas-diagonal-nav">
      <div class="atlas-brand-row"><a class="atlas-brand atlas-home-link" href="<?= htmlspecialchars($url('/'),ENT_QUOTES,'UTF-8') ?>" aria-label="<?= $atlasNl ? 'Startpagina' : 'Home' ?>"><span class="atlas-mark" aria-hidden="true"><svg viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="M3 11.5 12 4l9 7.5v8a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/></svg></span><span class="atlas-home-label"><?= htmlspecialchars((string)($site['name'] ?? 'Home'),ENT_QUOTES,'UTF-8') ?></span></a></div>
      <?php require $themeResolver->component('nav'); ?>
    </div>
    <div class="atlas-diagonal-title"><h1><?= htmlspecialchars((string)($page['title'] ?? $seoTitle),ENT_QUOTES,'UTF-8') ?></h1></div>
  </div>
</section>
<?php
$atlasDiagonalContent = $content;
$atlasPageTitleText = trim(html_entity_decode(strip_tags((string)($page['title'] ?? $seoTitle)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
$atlasDiagonalContent = preg_replace_callback(
    '/<h1\b[^>]*>(.*?)<\/h1>/is',
    static function(array $match) use ($atlasPageTitleText): string {
        $headingText = trim(html_entity_decode(strip_tags($match[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return $headingText === $atlasPageTitleText ? '' : $match[0];
    },
    $atlasDiagonalContent,
    1
);
?>
<section class="atlas-diagonal-intro">
  <div class="atlas-content atlas-home-content">
    <?= $readingArticle((string)$atlasDiagonalContent) ?>
    <?php require $themeResolver->component('tags'); ?>
  </div>
</section>
<?php else: ?>
<section class="atlas-home-hero hero-<?= htmlspecialchars($heroStyle,ENT_QUOTES,'UTF-8') ?><?= $atlasUsePageImage && $heroStyle!=='none' ? ' has-image' : ' no-image' ?>">
  <div class="atlas-home-copy">
    
    <div class="atlas-content atlas-home-content">
      <?php if(!empty($page['meta']['atlas-category'])): ?><div class="atlas-category"><?= htmlspecialchars((string)$page['meta']['atlas-category'],ENT_QUOTES,'UTF-8') ?></div><?php endif; ?>
      <h1><?= htmlspecialchars((string)($page['title'] ?? $seoTitle),ENT_QUOTES,'UTF-8') ?></h1>
      <?= $readingArticle((string)$atlasHomeContent) ?>
      <?php require $themeResolver->component('tags'); ?>
    </div>
  </div>
  <?php if($atlasUsePageImage && $heroStyle!=='none'): ?>
  <figure class="atlas-home-visual">
    <img src="<?= htmlspecialchars($atlasImageUrl,ENT_QUOTES,'UTF-8') ?>" alt="<?= htmlspecialchars($pageImageAlt,ENT_QUOTES,'UTF-8') ?>">
    <?php if($pageImageCaption !== ''): ?><figcaption><?= htmlspecialchars($pageImageCaption,ENT_QUOTES,'UTF-8') ?></figcaption><?php endif; ?>
  </figure>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php $homeCards=(string)($site['theme_settings']['_capabilities']['atlas']['home_cards'] ?? 'detailed'); ?>
<?php if($homeCards!=='none' && $children): ?>
<?php $atlasCards=array_values(array_filter($children, static fn($c)=>strtolower((string)($c['meta']['atlas-editorial']??'yes'))!=='no')); $atlasSide=count($atlasCards)>3; ?>
<section class="atlas-section atlas-sections" aria-label="<?= $atlasNl?'Hoofdonderdelen':'Main sections' ?>">
<div class="atlas-editorial-grid<?= $atlasSide?' has-sidebar':'' ?>"><div class="atlas-card-grid">
<?php foreach(array_slice($atlasCards,0,$atlasSide?3:count($atlasCards)) as $child): $childImage=$cardImage($child); ?>
<a class="atlas-card<?= $childImage?' has-image':'' ?>" href="<?= htmlspecialchars($url($child['url']),ENT_QUOTES,'UTF-8') ?>">
<?php if($childImage): ?><img class="atlas-card-image" src="<?= htmlspecialchars($childImage,ENT_QUOTES,'UTF-8') ?>" alt="<?= htmlspecialchars((string)($child['image_alt']??''),ENT_QUOTES,'UTF-8') ?>"><?php endif; ?>
<div class="atlas-card-body"><?php if(!empty($child['meta']['atlas-category'])): ?><div class="atlas-category"><?= htmlspecialchars((string)$child['meta']['atlas-category'],ENT_QUOTES,'UTF-8') ?></div><?php endif; ?><h3><?= htmlspecialchars($child['title'],ENT_QUOTES,'UTF-8') ?></h3><?php if($homeCards==='detailed' && !empty($child['summary'])): ?><p><?= htmlspecialchars($child['summary'],ENT_QUOTES,'UTF-8') ?></p><?php endif; ?><b aria-hidden="true">→</b></div></a>
<?php endforeach; ?></div>
<?php if($atlasSide): ?><aside class="atlas-editorial-side"><h2><?= $atlasNl?'Meer om te lezen':'More to explore' ?></h2><?php foreach(array_slice($atlasCards,3) as $child): $childImage=$cardImage($child); ?><a class="atlas-side-story" href="<?= htmlspecialchars($url($child['url']),ENT_QUOTES,'UTF-8') ?>"><?php if($childImage): ?><img src="<?= htmlspecialchars($childImage,ENT_QUOTES,'UTF-8') ?>" alt=""><?php endif; ?><span><?= htmlspecialchars($child['title'],ENT_QUOTES,'UTF-8') ?></span></a><?php endforeach; ?></aside><?php endif; ?>
</div></section>
<?php endif; ?>


</main>
<?php $footerStyle=(string)($site['theme_settings']['_capabilities']['atlas']['footer_style'] ?? 'none'); ?>
<?php if($footerStyle!=='none'): ?>
<footer class="atlas-footer"><div>
  <span><?= htmlspecialchars((string)$site['name'],ENT_QUOTES,'UTF-8') ?></span>
  
</div></footer>
<?php endif; ?>
<script src="<?= htmlspecialchars(($basePath ?: '') . '/_bwp/assets/accessibility.js', ENT_QUOTES, 'UTF-8') ?>" defer></script>
<?php foreach ($themeScriptUrls as $themeScriptUrl): ?><script src="<?= htmlspecialchars($themeScriptUrl,ENT_QUOTES,'UTF-8') ?>" defer></script><?php endforeach; ?>
<?php foreach (($pageJs ?? []) as $pageJsUrl): ?><script src="<?= htmlspecialchars($pageJsUrl, ENT_QUOTES, 'UTF-8') ?>" defer></script><?php endforeach; ?>
<script src="<?= htmlspecialchars(($basePath ?: '') . '/_bwp/assets/gallery.js', ENT_QUOTES, 'UTF-8') ?>" defer></script>
<script src="<?= htmlspecialchars(($basePath ?: '') . '/_bwp/assets/tables.js', ENT_QUOTES, 'UTF-8') ?>" defer></script>
<script src="<?= htmlspecialchars(($basePath ?: '') . '/_bwp/assets/forms.js', ENT_QUOTES, 'UTF-8') ?>" defer></script></body></html>