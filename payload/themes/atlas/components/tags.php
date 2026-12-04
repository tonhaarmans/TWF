<?php
declare(strict_types=1);

$atlasTags = $page['tags'] ?? ($page['meta']['tags'] ?? []);
if (is_string($atlasTags)) {
    $atlasTags = preg_split('/\s*[;,|]\s*/', trim($atlasTags)) ?: [];
}
if (!is_array($atlasTags)) {
    $atlasTags = [];
}
$atlasTags = array_values(array_unique(array_filter(array_map(
    static fn($tag): string => trim((string)$tag),
    $atlasTags
), static fn(string $tag): bool => $tag !== '')));
?>
<?php if ($atlasTags): ?>
<div class="atlas-tags" aria-label="Tags">
    <span class="atlas-tags-label">Tags</span>
    <ul>
        <?php foreach ($atlasTags as $tag): ?>
        <li><?= htmlspecialchars($tag, ENT_QUOTES, 'UTF-8') ?></li>
        <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>
