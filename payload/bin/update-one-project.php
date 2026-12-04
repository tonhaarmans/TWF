<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(2);

$engine = dirname(__DIR__);
require_once $engine . '/app/core/ProjectConfig.php';
require_once $engine . '/app/core/PublisherUpdate.php';

$id = trim((string)($argv[1] ?? ''));
if ($id === '') {
    fwrite(STDERR, "Project id is required.\n");
    exit(2);
}

try {
    $p = ProjectConfig::load($engine, $id);
    $update = new PublisherUpdate($p['root'], $p['site']);
    $status = $update->status();

    echo "TransLucid Web Factory - Update {$id}\n";
    echo "====================================\n\n";
    echo "Project: {$id} | " . $p['config']['name'] . "\n";
    echo "Export ready: " . ($status['export_ready'] ? 'yes' : 'no') . "\n";
    echo "Approved snapshot: " . ($status['raw_ready'] ? 'yes' : 'no') . "\n\n";

    if (!$status['export_ready']) {
        throw new RuntimeException("No complete TheBrain export found in projects/{$id}/brain/export.");
    }

    $result = $update->run();

    echo "UPDATE COMPLETED SUCCESSFULLY\n";
    echo "-----------------------------\n";
    echo "Thoughts: " . ($result['thoughts'] ?? '?') . "\n";
    echo "Links:    " . ($result['links'] ?? '?') . "\n";
    echo "Notes:    " . ($result['notes'] ?? '?') . "\n";
    echo "Export inbox cleared: yes\n";
    echo "\nREADY FOR PREVIEW\n";
    exit(0);

} catch (Throwable $e) {
    fwrite(STDERR, "UPDATE STOPPED\n");
    fwrite(STDERR, $e->getMessage() . "\n");
    fwrite(STDERR, "The previous approved snapshot remains the recovery point.\n");
    exit(1);
}
