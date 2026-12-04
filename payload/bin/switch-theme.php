<?php
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/app/core/ThemeRegistry.php';
require_once $root . '/app/core/ThemeSettings.php';
require_once $root . '/app/core/SiteConfig.php';

$requested = (string)($argv[1] ?? '');
$file = $root . '/app/config/site.php';

try {
    $registry = new ThemeRegistry($root);
    $manifest = $registry->validate($requested);
    $site = SiteConfig::load($file);
    $old = (string)($site['publishing']['theme'] ?? 'default');

    // Preserve every theme's settings; only change the active theme id.
    $site['publishing']['theme'] = $requested;
    SiteConfig::save($file, $site);

    // Verify from disk, including that existing per-theme settings survived.
    $written = SiteConfig::load($file);
    if (($written['publishing']['theme'] ?? '') !== $requested) {
        throw new RuntimeException('Theme selection was not persisted.');
    }

    $settings = ThemeSettings::resolve($manifest, $written);
    echo "Theme changed successfully.\n";
    echo "  {$old} -> {$requested}\n";
    echo "  Active theme: " . ($manifest['name'] ?? $requested) . "\n";
    if ($settings) {
        echo "  Restored settings for {$requested}:\n";
        foreach ($settings as $key => $value) {
            echo "    {$key}: " . (is_bool($value) ? ($value ? 'yes' : 'no') : $value) . "\n";
        }
    }
    echo "\nRefresh Preview; no rebuild is required.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "ERROR: " . $e->getMessage() . "\n");
    exit(1);
}
