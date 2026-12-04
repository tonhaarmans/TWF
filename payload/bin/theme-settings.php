<?php
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/app/core/ThemeRegistry.php';
require_once $root . '/app/core/ThemeSettings.php';
require_once $root . '/app/core/SiteConfig.php';

$configFile = $root . '/app/config/site.php';
$site = SiteConfig::load($configFile);
$themeId = (string)($site['publishing']['theme'] ?? 'default');

$registry = new ThemeRegistry($root);
$manifest = $registry->validate($themeId);
$schema = ThemeSettings::schema($manifest);
$current = ThemeSettings::resolve($manifest, $site);

echo "Theme: " . ($manifest['name'] ?? $themeId) . " ({$themeId})\n\n";
if (!$schema) {
    echo "This theme exposes no settings.\n";
    exit(0);
}

$changes = [];
foreach ($schema as $key => $def) {
    $old = $current[$key] ?? ($def['default'] ?? null);
    echo ($def['label'] ?? $key) . " [current: " . self_value($old) . "]\n";

    if (($def['type'] ?? '') === 'select') {
        foreach (($def['options'] ?? []) as $value => $label) {
            echo "  {$value} = {$label}\n";
        }
    } elseif (($def['type'] ?? '') === 'number') {
        echo "  range: " . ($def['min'] ?? '') . " - " . ($def['max'] ?? '') . "\n";
    }

    $input = trim((string)readline("New value (Enter keeps current): "));
    if ($input === '') {
        echo "\n";
        continue;
    }

    $candidateSite = $site;
    $candidateSite['theme_settings'][$themeId][$key] = $input;
    $validated = ThemeSettings::resolve($manifest, $candidateSite)[$key] ?? $old;

    $site['theme_settings'][$themeId][$key] = $validated;
    $changes[$key] = [$old, $validated, (string)($def['label'] ?? $key)];
    echo "\n";
}

if (!$changes) {
    echo "No changes made.\n";
    exit(0);
}

try {
    SiteConfig::save($configFile, $site);
} catch (Throwable $e) {
    fwrite(STDERR, "ERROR: " . $e->getMessage() . "\n");
    exit(1);
}

/* Read back from disk and verify every changed value. */
$written = SiteConfig::load($configFile);
$verified = ThemeSettings::resolve($manifest, $written);
foreach ($changes as $key => [$old, $new, $label]) {
    if (!array_key_exists($key, $verified) || (string)$verified[$key] !== (string)$new) {
        fwrite(STDERR, "ERROR: {$label} was not persisted correctly.\n");
        exit(1);
    }
}

echo "Settings saved successfully.\n";
foreach ($changes as $key => [$old, $new, $label]) {
    echo "  {$label}: " . self_value($old) . " -> " . self_value($new) . "\n";
}
echo "\nIf Preview is already running, leave it running and refresh the browser.\n";

function self_value(mixed $value): string
{
    if (is_bool($value)) return $value ? 'yes' : 'no';
    return (string)$value;
}
