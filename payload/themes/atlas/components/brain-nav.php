<?php
declare(strict_types=1);
if (empty($brainNavigation) || !$page) return;
$mode = (string)($themeSettings['brain_navigation'] ?? 'connections');
if ($mode === 'off') return;

$atlasNl = strtolower(explode('-', (string)($pageLanguage ?? $site['website_language'] ?? 'en'))[0]) === 'nl';
$available = [
 'parents'=>['label'=>$atlasNl?'Een niveau hoger':'Up one level','items'=>$brainNavigation['parents'] ?? []],
 'children'=>['label'=>$atlasNl?'In dit onderdeel':'In this section','items'=>$brainNavigation['children'] ?? []],
 'siblings'=>['label'=>$atlasNl?'Op hetzelfde niveau':'Alongside this','items'=>$brainNavigation['siblings'] ?? []],
 'jumps'=>['label'=>$atlasNl?'Verwante onderwerpen':'Explore related','items'=>$brainNavigation['jumps'] ?? []],
];
$keys = match($mode) {
 'hierarchy'=>['parents','children'],
 'connections'=>['parents','children','jumps'],
 default=>['parents','children','siblings','jumps'],
};
$isPublicAtlasRelation = static function(array $item): bool {
    $title = trim((string)($item['title'] ?? ''));
    $normalized = strtolower(trim($title, " \t\n\r\0\x0B[]"));
    return $normalized !== 'admin';
};
$groups=[];
foreach($keys as $key) {
    $items = array_values(array_filter((array)($available[$key]['items'] ?? []), $isPublicAtlasRelation));
    if ($items) {
        $group = $available[$key];
        $group['items'] = $items;
        $groups[] = $group;
    }
}
if(!$groups) return;
?>
<aside class="atlas-connections" aria-label="<?= $atlasNl ? 'Paginaverbanden' : 'Page connections' ?>">
<div class="atlas-section-kicker"><?= $atlasNl ? 'Verbanden' : 'Connections' ?></div>
<h2><?= $atlasNl ? 'Verken deze pagina' : 'Explore this page' ?></h2>
<div class="atlas-connection-grid">
<?php foreach($groups as $group): ?>
<section><h3><?= htmlspecialchars($group['label'],ENT_QUOTES,'UTF-8') ?></h3><ul>
<?php foreach($group['items'] as $item): ?>
<li><?php if($item['published'] && $item['url'] !== null): ?>
<a href="<?= htmlspecialchars($url($item['url']),ENT_QUOTES,'UTF-8') ?>"><?= htmlspecialchars($item['title'],ENT_QUOTES,'UTF-8') ?> <span aria-hidden="true">↗</span></a>
<?php else: ?><span><?= htmlspecialchars($item['title'],ENT_QUOTES,'UTF-8') ?></span><?php endif; ?></li>
<?php endforeach; ?>
</ul></section>
<?php endforeach; ?>
</div></aside>
