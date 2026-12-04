<?php
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/app/core/ThemeRegistry.php';
require_once $root . '/app/core/SiteConfig.php';

try {
    $registry = new ThemeRegistry($root);
    $all = $registry->discover();
    $themes = [];
    foreach ($all as $id => $manifest) {
        if (($manifest['valid'] ?? false) === true) {
            $themes[$id] = $manifest;
        }
    }
    if (!$themes) {
        throw new RuntimeException('No valid themes were found in /themes.');
    }

    $site = SiteConfig::load($root . '/app/config/site.php');
    $active = (string)($site['publishing']['theme'] ?? 'default');

    echo "\nWOW BrainWebPublisher - Theme Switcher - BBB-Phase5a\n\n";
    echo "Installed themes are discovered automatically from /themes.\n";
    echo "Active theme: {$active}\n\n";

    $ids = array_keys($themes);
    foreach ($ids as $i => $id) {
        $m = $themes[$id];
        $marker = $id === $active ? ' *' : '';
        $description = trim((string)($m['description'] ?? ''));
        echo sprintf("  %d. %s - %s%s\n", $i + 1, $id, (string)$m['name'], $marker);
        if ($description !== '') echo "     {$description}\n";
    }

    echo "\nChoose theme [1-" . count($ids) . "] (Enter = cancel): ";
    $line = trim((string)fgets(STDIN));
    if ($line === '') {
        echo "No change.\n";
        exit(0);
    }
    if (!ctype_digit($line)) throw new RuntimeException('Invalid choice.');
    $index = (int)$line - 1;
    if (!isset($ids[$index])) throw new RuntimeException('Invalid choice.');

    $requested = $ids[$index];
    if ($requested === $active) {
        echo "\n'{$requested}' is already active.\n";
        exit(0);
    }

    // Delegate persistence and validation to the existing switcher.
    $php = PHP_BINARY;
    $script = $root . '/bin/switch-theme.php';
    $cmd = escapeshellarg($php) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($requested);
    passthru($cmd, $status);
    exit((int)$status);
} catch (Throwable $e) {
    fwrite(STDERR, "ERROR: " . $e->getMessage() . "\n");
    exit(1);
}
