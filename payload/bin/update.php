<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This updater is intended for command-line use.\n");
    exit(2);
}

$root = dirname(__DIR__);
$site = require $root . '/app/config/site.php';
require_once $root . '/app/core/PublisherUpdate.php';

$update = new PublisherUpdate($root, $site);
$status = $update->status();

fwrite(STDOUT, "WOW Publisher Update · 8C.6.1\n");
fwrite(STDOUT, "================================\n\n");
fwrite(STDOUT, 'Site: ' . (string)($site['name'] ?? basename($root)) . "\n");
fwrite(STDOUT, 'Export ready: ' . ($status['export_ready'] ? 'yes' : 'no') . "\n");
fwrite(STDOUT, 'Approved snapshot: ' . ($status['raw_ready'] ? 'yes' : 'no') . "\n");
fwrite(STDOUT, 'Last update: ' . (string)($status['last_update'] ?? 'not recorded yet') . "\n\n");

if (!$status['export_ready']) {
    fwrite(STDERR, "No complete TheBrain export was found in brain/export.\n");
    fwrite(STDERR, "Export the Brain there first, then run Update Website again.\n");
    exit(1);
}

try {
    $result = $update->run();
    fwrite(STDOUT, "Update completed successfully.\n");
    fwrite(STDOUT, 'Thoughts: ' . (string)$result['thoughts'] . "\n");
    fwrite(STDOUT, 'Links: ' . (string)$result['links'] . "\n");
    fwrite(STDOUT, 'Notes: ' . (string)$result['notes'] . "\n");
    fwrite(STDOUT, "brain/export is empty again.\n");
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, "UPDATE STOPPED\n" . $e->getMessage() . "\n");
    fwrite(STDERR, "The existing approved snapshot was not intentionally replaced.\n");
    exit(1);
}
