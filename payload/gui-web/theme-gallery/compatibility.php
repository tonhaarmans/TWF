<?php
declare(strict_types=1);

/** Source-neutral shop requirements; the existing demo uses project_type=default. */
function tlf_project_requires_shop(array $config, ?array $graph = null): bool {
    if (in_array(strtolower((string)($config['project_type'] ?? '')), ['shop','webshop'], true)) return true;
    if (is_array($config['shop'] ?? null)) return true;
    foreach (($graph['nodes'] ?? []) as $node) {
        if (!is_array($node)) continue;
        if (is_array($node['product'] ?? null) || is_array($node['shop'] ?? null)) return true;
        $type = strtolower((string)($node['type'] ?? $node['meta']['type'] ?? ''));
        if (in_array($type, ['product','shop-home','product-list'], true)) return true;
    }
    return false;
}

function tlf_theme_has_shop(array $manifest): bool {
    return ($manifest['capabilities']['shop'] ?? false) === true;
}

function tlf_theme_shop_status(string $engineRoot, string $id): bool {
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $id)) return false;
    $file = $engineRoot . '/themes/' . $id . '/theme.php';
    if (!is_file($file)) return false;
    try { $manifest = require $file; } catch (Throwable $e) { return false; }
    return is_array($manifest) && tlf_theme_has_shop($manifest);
}
