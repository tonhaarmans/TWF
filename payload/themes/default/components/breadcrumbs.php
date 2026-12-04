<?php
declare(strict_types=1);

$crumbs = isset($breadcrumbs) && is_array($breadcrumbs) ? $breadcrumbs : [];
if (count($crumbs) < 2) return;
?>
<nav class="breadcrumbs" aria-label="Breadcrumb">
  <ol>
    <?php foreach ($crumbs as $crumb): ?>
      <li<?= !empty($crumb['current']) ? ' class="is-current"' : (!empty($crumb['structural']) ? ' class="is-structural"' : '') ?>>
        <?php if (!empty($crumb['url']) && empty($crumb['current'])): ?>
          <a href="<?= htmlspecialchars($url((string)$crumb['url']), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string)$crumb['title'], ENT_QUOTES, 'UTF-8') ?></a>
        <?php else: ?>
          <span<?= !empty($crumb['current']) ? ' aria-current="page"' : '' ?>><?= htmlspecialchars((string)$crumb['title'], ENT_QUOTES, 'UTF-8') ?></span>
        <?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ol>
</nav>
