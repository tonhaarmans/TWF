<?php
declare(strict_types=1);
$title = trim((string)($page['title'] ?? $site['name'] ?? ''));
$sub = trim((string)($site['description'] ?? $seoDescription ?? ''));
$paperNav = (string)($themeSettings['navigation_layout'] ?? 'legacy');
$paperHeader = ['sidebar'=>'full','top'=>'top','drawer'=>'compact'][$paperNav] ?? (string)($themeSettings['header_style'] ?? 'full');
$paperTypography = (string)($themeSettings['typography_style'] ?? 'classic');
$paperWidth = (string)($themeSettings['website_width'] ?? 'legacy');
$paperLinkStyle = (string)($themeSettings['text_link_style'] ?? 'legacy');
$paperListStyle = (string)($themeSettings['navigation_list_style'] ?? 'legacy');
$paperImageMode = (string)($themeSettings['page_image'] ?? 'above_content');
$paperDir = (string)($entityModel['language']['direction'] ?? 'ltr');
if (!in_array($paperDir, ['ltr','rtl'], true)) $paperDir = 'ltr';
$displayContent = $content;
// Paper uses its own quiet photographic fallback on demo/reference pages.
// A genuine project image always wins.
$paperImage = $pageImage;
$paperImageAlt = $pageImageAlt;
$pageImageName = strtolower(basename((string)$pageImage));
$isThemeReference = strcasecmp($title, 'TLF Theme Reference') === 0 || strcasecmp(trim((string)($site['name'] ?? '')), 'TLF Theme Reference') === 0;
$isDemoFallback = $isThemeReference && ($pageImageName === '' || str_contains($pageImageName, 'theme-demo-preview') || str_contains($pageImageName, 'social-default') || str_contains($pageImageName, 'fallback'));
if ($isDemoFallback && !empty($themeStyleUrls)) {
    $paperImage = preg_replace('~/css/site\.css(?:\?.*)?$~', '/images/paper-fallback-hero.jpg', (string)$themeStyleUrls[0]);
    $paperImageAlt = '';
}
if ($title !== '' && preg_match('/^\s*<h1(?:\s[^>]*)?>(.*?)<\/h1>\s*/is', $displayContent, $m)) {
    $h1Text = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($h1Text === $title) $displayContent = substr($displayContent, strlen($m[0]));
}
?>
<!doctype html><html lang="<?= htmlspecialchars((string)($entityModel['language']['locale'] ?? $entityModel['language']['code'] ?? 'en'),ENT_QUOTES,'UTF-8') ?>" dir="<?= htmlspecialchars($paperDir,ENT_QUOTES,'UTF-8') ?>" id="top"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= htmlspecialchars($seoTitle,ENT_QUOTES,'UTF-8') ?> · <?= htmlspecialchars((string)$site['name'],ENT_QUOTES,'UTF-8') ?></title><?php if($seoDescription!==''): ?><meta name="description" content="<?= htmlspecialchars($seoDescription,ENT_QUOTES,'UTF-8') ?>"><?php endif; ?><link rel="canonical" href="<?= htmlspecialchars($pageCanonical,ENT_QUOTES,'UTF-8') ?>"><meta property="og:type" content="website"><meta property="og:title" content="<?= htmlspecialchars($socialTitle,ENT_QUOTES,'UTF-8') ?>"><meta property="og:url" content="<?= htmlspecialchars($pageCanonical,ENT_QUOTES,'UTF-8') ?>"><?php if($socialDescription!==''): ?><meta property="og:description" content="<?= htmlspecialchars($socialDescription,ENT_QUOTES,'UTF-8') ?>"><?php endif; ?><?php if($publishedDate!==''): ?><meta property="article:published_time" content="<?= htmlspecialchars($publishedDate,ENT_QUOTES,'UTF-8') ?>"><?php endif; ?><?php if($updatedDate!==''): ?><meta property="article:modified_time" content="<?= htmlspecialchars($updatedDate,ENT_QUOTES,'UTF-8') ?>"><?php endif; ?><meta property="og:image" content="<?= htmlspecialchars($socialImageAbsolute,ENT_QUOTES,'UTF-8') ?>"><meta name="twitter:card" content="summary_large_image"><meta name="twitter:title" content="<?= htmlspecialchars($socialTitle,ENT_QUOTES,'UTF-8') ?>"><?php if($socialDescription!==''): ?><meta name="twitter:description" content="<?= htmlspecialchars($socialDescription,ENT_QUOTES,'UTF-8') ?>"><?php endif; ?><meta name="twitter:image" content="<?= htmlspecialchars($socialImageAbsolute,ENT_QUOTES,'UTF-8') ?>"><link rel="stylesheet" href="<?= htmlspecialchars(($basePath ?: '') . '/_bwp/assets/accessibility.css', ENT_QUOTES, 'UTF-8') ?>"><?php foreach ($themeStyleUrls as $themeStyleUrl): ?><link rel="stylesheet" href="<?= htmlspecialchars($themeStyleUrl,ENT_QUOTES,'UTF-8') ?>"><?php endforeach; ?><link rel="alternate" type="application/rss+xml" title="<?= htmlspecialchars((string)($site['name'] ?? 'RSS'), ENT_QUOTES) ?> RSS" href="<?= htmlspecialchars($feedUrl, ENT_QUOTES) ?>">
<?php if (!empty($siteJsonLdJson)): ?><script type="application/ld+json"><?= $siteJsonLdJson ?></script><?php endif; ?><script type="application/ld+json"><?= $jsonLdJson ?></script>
<?php foreach (($pageCss ?? []) as $pageCssUrl): ?>
<link rel="stylesheet" href="<?= htmlspecialchars($pageCssUrl, ENT_QUOTES, 'UTF-8') ?>">
<?php endforeach; ?>
</head><body data-page-type="home" class="header-<?= htmlspecialchars($paperHeader,ENT_QUOTES,'UTF-8') ?> paper-type-<?= htmlspecialchars($paperTypography,ENT_QUOTES,'UTF-8') ?> paper-width-<?= htmlspecialchars($paperWidth,ENT_QUOTES,'UTF-8') ?> paper-links-<?= htmlspecialchars($paperLinkStyle,ENT_QUOTES,'UTF-8') ?> paper-lists-<?= htmlspecialchars($paperListStyle,ENT_QUOTES,'UTF-8') ?>"<?= $themeCssVariables !== '' ? ' style="' . htmlspecialchars($themeCssVariables,ENT_QUOTES,'UTF-8') . '"' : '' ?>>
<a class="bwp-skip-link" href="#main-content">Skip to main content</a>
<div class="paper-shell"><?php require $themeResolver->component('nav'); ?>
<main id="main-content" class="site-content" tabindex="-1" data-reading-content><?php if($title !== ''): ?><header class="paper-title-block"><h1><?= htmlspecialchars($title,ENT_QUOTES,'UTF-8') ?></h1><?php if($sub !== ''): ?><p class="sub"><?= htmlspecialchars($sub,ENT_QUOTES,'UTF-8') ?></p><?php endif; ?></header><?php endif; ?><?php if($paperImage): ?><figure class="page-image paper-fallback-aware"><img src="<?= htmlspecialchars((string)$paperImage,ENT_QUOTES,'UTF-8') ?>" alt="<?= htmlspecialchars((string)$paperImageAlt,ENT_QUOTES,'UTF-8') ?>"><?php if($pageImageCaption !== ''): ?><figcaption><?= htmlspecialchars($pageImageCaption,ENT_QUOTES,'UTF-8') ?></figcaption><?php endif; ?></figure><?php endif; ?><?= $readingArticle((string)$displayContent) ?></main></div>
<?php require $themeResolver->component('footer'); ?>
<script src="<?= htmlspecialchars(($basePath ?: '') . '/_bwp/assets/accessibility.js', ENT_QUOTES, 'UTF-8') ?>" defer></script>
<?php foreach ($themeScriptUrls as $themeScriptUrl): ?><script src="<?= htmlspecialchars($themeScriptUrl,ENT_QUOTES,'UTF-8') ?>" defer></script><?php endforeach; ?>
<?php foreach (($pageJs ?? []) as $pageJsUrl): ?>
<script src="<?= htmlspecialchars($pageJsUrl, ENT_QUOTES, 'UTF-8') ?>" defer></script>
<?php endforeach; ?>
<script src="<?= htmlspecialchars(($basePath ?: '') . '/_bwp/assets/gallery.js', ENT_QUOTES, 'UTF-8') ?>" defer></script>
<script src="<?= htmlspecialchars(($basePath ?: '') . '/_bwp/assets/tables.js', ENT_QUOTES, 'UTF-8') ?>" defer></script>
<script src="<?= htmlspecialchars(($basePath ?: '') . '/_bwp/assets/forms.js', ENT_QUOTES, 'UTF-8') ?>" defer></script>
</body></html>
