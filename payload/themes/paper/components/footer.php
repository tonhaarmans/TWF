<?php
declare(strict_types=1);

$footerText = trim((string)($themeSettings['footer_text'] ?? ''));
if ($footerText === '') {
    $siteName = trim((string)($site['name'] ?? $site['title'] ?? ''));
    if ($siteName === '') {
        $siteName = trim((string)($entityModel['site']['name'] ?? $entityModel['site']['title'] ?? ''));
    }
    $f=is_array($site['footer']??null)?$site['footer']:[];
    $year=trim((string)($f['copyright']??'')) ?: date('Y');
    $owner = trim((string)($f['owner'] ?? ''));
    if ($owner === '') {
        $owner = $siteName === '' || $siteName === 'The Lucid Factory'
            ? 'TransLucid Web Factory'
            : $siteName;
    }
    $footerText = '© ' . $year . ' ' . $owner;
}
?>
<footer class="paper-footer">
  <div class="paper-footer-content">
    <span><?= htmlspecialchars($footerText, ENT_QUOTES, 'UTF-8') ?></span>
  </div>
</footer>
