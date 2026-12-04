<nav class="site-nav" aria-label="<?= (strtolower(substr((string)($entityModel['language']['code'] ?? $entityModel['language']['locale'] ?? $site['language'] ?? 'en'), 0, 2)) === 'nl') ? 'Hoofdnavigatie' : 'Main navigation' ?>">
<?php foreach ($navigation as $item): ?>
<a href="<?= htmlspecialchars($url($item['url']), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?></a>
<?php endforeach; ?>
</nav>
