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

<main id="main-content" class="atlas-main atlas-page<?= $heroStyle==='diagonal' ? ' atlas-page-diagonal' : '' ?>" tabindex="-1">
<?php if($heroStyle==='diagonal'): ?>
<?php
$atlasPageImageUrl=(string)$pageImage;
$atlasPageImageProbe=strtolower($atlasPageImageUrl.' '.(string)$pageImageAlt);
$atlasPageGeneric=$atlasPageImageUrl!=='' && (str_contains($atlasPageImageProbe,'placeholder') || str_contains($atlasPageImageProbe,'fallback') || str_contains($atlasPageImageProbe,'theme-test') || str_contains($atlasPageImageProbe,'test-image'));
$atlasIsThemeReference=strcasecmp(trim((string)($site['name'] ?? '')), 'TLF Theme Reference')===0;
$atlasPageUseImage=$atlasPageImageUrl!=='' && !$atlasPageGeneric && !$atlasIsThemeReference;
?>
<section class="atlas-diagonal-hero compact">
  <figure class="atlas-diagonal-hero-media">
    <?php if($atlasPageUseImage): ?>
    <img src="<?= htmlspecialchars($atlasPageImageUrl,ENT_QUOTES,'UTF-8') ?>" alt="<?= htmlspecialchars($pageImageAlt,ENT_QUOTES,'UTF-8') ?>">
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
<div class="atlas-inner-after-hero"><?php require $themeResolver->component('breadcrumbs'); ?></div>
<?php else: ?>
<?php require $themeResolver->component('breadcrumbs'); ?>
<?php endif; ?>
<div class="atlas-page-layout">
  <article class="atlas-article">
    <?php if($heroStyle!=='diagonal'): ?><header class="atlas-page-header">
      <?php if(!empty($page['meta']['atlas-category'])): ?><div class="atlas-category"><?= htmlspecialchars((string)$page['meta']['atlas-category'],ENT_QUOTES,'UTF-8') ?></div><?php endif; ?>

      <h1><?= htmlspecialchars((string)($page['title'] ?? $seoTitle),ENT_QUOTES,'UTF-8') ?></h1>
      <?php if(!empty($page['summary'])): ?><p class="atlas-article-intro"><?= htmlspecialchars(trim(strip_tags((string)$page['summary'])),ENT_QUOTES,'UTF-8') ?></p><?php endif; ?>
      <?php if(!empty($page['published_date']) || !empty($page['meta']['author'])): ?><p class="atlas-byline"><?= htmlspecialchars(implode(' · ',array_filter([(string)($page['meta']['author']??''),(string)($page['published_date']??'')])),ENT_QUOTES,'UTF-8') ?></p><?php endif; ?>
    </header><?php endif; ?>

    <?php $pageImageStyle=(string)($site['theme_settings']['_capabilities']['atlas']['page_image'] ?? 'above-content'); ?>
    <?php if($pageImage && $pageImageStyle !== 'none' && $heroStyle !== 'diagonal'): ?>
    <figure class="atlas-feature-image">
      <img src="<?= htmlspecialchars($pageImage,ENT_QUOTES,'UTF-8') ?>" alt="<?= htmlspecialchars($pageImageAlt,ENT_QUOTES,'UTF-8') ?>">
      <?php if($pageImageCaption !== ''): ?><figcaption><?= htmlspecialchars($pageImageCaption,ENT_QUOTES,'UTF-8') ?></figcaption><?php endif; ?>
    </figure>
    <?php endif; ?>

    <?php
    $atlasPageContent = $content;
    if ($heroStyle === 'diagonal') {
        $atlasPageTitleText = trim(html_entity_decode(strip_tags((string)($page['title'] ?? $seoTitle)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $atlasPageContent = preg_replace_callback(
            '/<h1\b[^>]*>(.*?)<\/h1>/is',
            static function(array $match) use ($atlasPageTitleText): string {
                $headingText = trim(html_entity_decode(strip_tags($match[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                return $headingText === $atlasPageTitleText ? '' : $match[0];
            },
            $atlasPageContent,
            1
        );
    }
    ?>
    <div class="atlas-content atlas-page-content"><?= $readingArticle((string)$atlasPageContent) ?></div>
    <?php require __DIR__.'/../components/published-form-output.php'; ?>
    <?php require $themeResolver->component('tags'); ?>

    <?php if($pageMedia): ?><section class="page-media" aria-label="Media"><?php foreach($pageMedia as $media): ?><?php $mediaHref=$publishedMediaUrl($page,(string)$media['type'],(string)$media['location']); if($mediaHref==='') continue; ?><?php if($media['type']==='audio'): ?><div class="media-item media-audio"><p class="media-title"><?= htmlspecialchars((string)$media['name'],ENT_QUOTES,'UTF-8') ?></p><audio controls preload="metadata" src="<?= htmlspecialchars($mediaHref,ENT_QUOTES,'UTF-8') ?>"></audio></div><?php else: ?><figure class="media-item media-video"><video controls preload="metadata" src="<?= htmlspecialchars($mediaHref,ENT_QUOTES,'UTF-8') ?>"></video><figcaption><?= htmlspecialchars((string)$media['name'],ENT_QUOTES,'UTF-8') ?></figcaption></figure><?php endif; ?><?php endforeach; ?></section><?php endif; ?>

    <?php if($pageDownloads): ?><section class="page-downloads"><h2>Downloads</h2><ul><?php foreach($pageDownloads as $download): ?><?php $downloadHref=$downloadUrl($page,(string)$download['location']); ?><li><a href="<?= htmlspecialchars($downloadHref,ENT_QUOTES,'UTF-8') ?>" download><?= htmlspecialchars((string)$download['name'],ENT_QUOTES,'UTF-8') ?></a></li><?php endforeach; ?></ul></section><?php endif; ?>
  </article>

  <?php if($children): ?>
  <aside class="atlas-local">
    <div class="atlas-section-kicker">In this section</div>
    <?php foreach($children as $child): ?>
      <a href="<?= htmlspecialchars($url($child['url']),ENT_QUOTES,'UTF-8') ?>">
        <strong><?= htmlspecialchars($child['title'],ENT_QUOTES,'UTF-8') ?></strong>
        <?php if($child['summary']!==''): ?><small><?= htmlspecialchars($child['summary'],ENT_QUOTES,'UTF-8') ?></small><?php endif; ?>
      </a>
    <?php endforeach; ?>
  </aside>
  <?php endif; ?>
</div>

<?php $relatedStyle=(string)($site['theme_settings']['_capabilities']['atlas']['related_items'] ?? 'links'); $relatedItems=is_array($brainNavigation['jumps'] ?? null)?$brainNavigation['jumps']:[]; ?>
<?php if($relatedStyle!=='none' && $relatedItems): ?><section class="atlas-related"><div class="atlas-section-kicker"><?= $atlasNl ? 'Gerelateerd' : 'Related' ?></div><h2><?= $atlasNl ? 'Verwante onderwerpen' : 'Related items' ?></h2><?php if($relatedStyle==='cards'): ?><div class="atlas-related-card-grid"><?php foreach($relatedItems as $related): ?><?php $ru=trim((string)($related['url']??'')); if($ru==='') continue; ?><a class="atlas-related-card" href="<?= htmlspecialchars($url($ru),ENT_QUOTES,'UTF-8') ?>"><?= htmlspecialchars((string)($related['title']??''),ENT_QUOTES,'UTF-8') ?><span aria-hidden="true">→</span></a><?php endforeach; ?></div><?php else: ?><ul><?php foreach($relatedItems as $related): ?><?php $ru=trim((string)($related['url']??'')); if($ru==='') continue; ?><li><a href="<?= htmlspecialchars($url($ru),ENT_QUOTES,'UTF-8') ?>"><?= htmlspecialchars((string)($related['title']??''),ENT_QUOTES,'UTF-8') ?></a></li><?php endforeach; ?></ul><?php endif; ?></section><?php endif; ?>

<?php require $themeResolver->component('brain-nav'); ?>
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