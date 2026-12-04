<?php
declare(strict_types=1);
if (empty($brainNavigation) || !$page) return;

$navigationMode = (string)($themeSettings['brain_navigation'] ?? 'all');
if ($navigationMode === 'off') return;

$availableGroups = [
    'parents' => ['label' => (strtolower(substr((string)($entityModel['language']['code'] ?? $entityModel['language']['locale'] ?? $site['language'] ?? 'en'), 0, 2)) === 'nl') ? 'Bovenliggend' : 'Up', 'items' => $brainNavigation['parents'] ?? []],
    'children' => ['label' => (strtolower(substr((string)($entityModel['language']['code'] ?? $entityModel['language']['locale'] ?? $site['language'] ?? 'en'), 0, 2)) === 'nl') ? 'In dit onderdeel' : 'In this section', 'items' => $brainNavigation['children'] ?? []],
    'siblings' => ['label' => (strtolower(substr((string)($entityModel['language']['code'] ?? $entityModel['language']['locale'] ?? $site['language'] ?? 'en'), 0, 2)) === 'nl') ? 'Ook hier' : 'Also here', 'items' => $brainNavigation['siblings'] ?? []],
    'jumps' => ['label' => (strtolower(substr((string)($entityModel['language']['code'] ?? $entityModel['language']['locale'] ?? $site['language'] ?? 'en'), 0, 2)) === 'nl') ? 'Verwant' : 'Related', 'items' => $brainNavigation['jumps'] ?? []],
];

$visibleKeys = match ($navigationMode) {
    'hierarchy' => ['parents', 'children'],
    'connections' => ['parents', 'children', 'jumps'],
    default => ['parents', 'children', 'siblings', 'jumps'],
};

$groups = [];
foreach ($visibleKeys as $key) {
    $group = $availableGroups[$key];
    if (!empty($group['items'])) $groups[] = $group;
}
if (!$groups) return;
?>
<aside class="brain-nav" aria-label="<?= (strtolower(substr((string)($entityModel['language']['code'] ?? $entityModel['language']['locale'] ?? $site['language'] ?? 'en'), 0, 2)) === 'nl') ? 'Ontdek' : 'Explore' ?>">
    <h2><?= (strtolower(substr((string)($entityModel['language']['code'] ?? $entityModel['language']['locale'] ?? $site['language'] ?? 'en'), 0, 2)) === 'nl') ? 'Ontdek' : 'Explore' ?></h2>
    <div class="brain-nav-groups">
    <?php foreach ($groups as $group): ?>
        <section>
            <h3><?= htmlspecialchars($group['label'], ENT_QUOTES, 'UTF-8') ?></h3>
            <ul>
            <?php foreach ($group['items'] as $item): ?>
                <?php
                $itemUrl = $item['url'] !== null ? (string)$item['url'] : '';
                $currentUrl = (string)($page['url'] ?? '');
                $isCurrent = $itemUrl !== '' && rtrim($itemUrl, '/') === rtrim($currentUrl, '/');
                ?>
                <li<?= $isCurrent ? ' class="is-current"' : '' ?>>
                <?php if ($item['published'] && $item['url'] !== null): ?>
                    <a href="<?= htmlspecialchars($url($item['url']), ENT_QUOTES, 'UTF-8') ?>"<?= $isCurrent ? ' class="is-current" aria-current="page"' : '' ?>><?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?></a>
                <?php else: ?>
                    <span<?= $isCurrent ? ' class="is-current" aria-current="page"' : '' ?>><?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?></span>
                <?php endif; ?>
                </li>
            <?php endforeach; ?>
            </ul>
        </section>
    <?php endforeach; ?>
    </div>
</aside>
