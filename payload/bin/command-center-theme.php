<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);

$engine = dirname(__DIR__);
require_once $engine . '/app/core/ProjectConfig.php';
require_once $engine . '/app/core/ThemeRegistry.php';

$id = trim((string)($argv[1] ?? ''));
if ($id === '') {
    fwrite(STDERR, "Project id is required.\n");
    exit(2);
}

try {
    $project = ProjectConfig::load($engine, $id);
    $registry = new ThemeRegistry($engine);

    $themes = [];
    foreach ($registry->discover() as $themeId => $manifest) {
        if (($manifest['valid'] ?? false) === true) {
            $themes[$themeId] = $manifest;
        }
    }
    if (!$themes) throw new RuntimeException('No valid installed themes found.');

    $current = (string)($project['config']['theme'] ?? 'default');

    echo "Change theme - " . $project['config']['name'] . "\n";
    echo str_repeat('=', 15 + strlen((string)$project['config']['name'])) . "\n\n";

    $ids = array_keys($themes);
    foreach ($ids as $i => $themeId) {
        $m = $themes[$themeId];
        $marker = $themeId === $current ? '  [current]' : '';
        echo sprintf("[%d] %s - %s%s\n", $i + 1, $themeId, (string)$m['name'], $marker);
        $description = trim((string)($m['description'] ?? ''));
        if ($description !== '') echo "    {$description}\n";
    }

    echo "\n[0] Cancel\n\n";
    echo "Choose [0-" . count($ids) . "] or theme id: ";
    $answer = trim((string)fgets(STDIN));

    if ($answer === '' || $answer === '0') {
        echo "No change.\n";
        exit(0);
    }

    $requested = '';
    if (ctype_digit($answer)) {
        $index = (int)$answer - 1;
        if (!isset($ids[$index])) throw new RuntimeException('Invalid choice.');
        $requested = $ids[$index];
    } else {
        foreach ($ids as $themeId) {
            if (strcasecmp($answer, $themeId) === 0) {
                $requested = $themeId;
                break;
            }
        }
        if ($requested === '') throw new RuntimeException('Invalid choice.');
    }
    $reapply = ($requested === $current);

    // Validate once more immediately before persistence.
    $manifest = $registry->validate($requested);

    $config = $project['config'];
    $config['theme'] = $requested;
    ProjectConfig::save($engine, $id, $config);

    // Verify from disk.
    $written = ProjectConfig::load($engine, $id);
    if ((string)($written['config']['theme'] ?? '') !== $requested) {
        throw new RuntimeException('Theme change was not persisted.');
    }

    echo "\n";
    if ($reapply) {
        echo "Theme applied again successfully.\n";
        echo "  {$requested} (" . ($manifest['name'] ?? $requested) . ")\n";
    } else {
        echo "Theme changed successfully.\n";
        echo "  {$current} -> {$requested} (" . ($manifest['name'] ?? $requested) . ")\n";
    }
    echo "\nYou can preview the site directly from the Command Center.\n";

    // Success code for the Command Center: theme apply/reapply completed.
    exit(10);
} catch (Throwable $e) {
    fwrite(STDERR, "ERROR: " . $e->getMessage() . "\n");
    exit(1);
}
