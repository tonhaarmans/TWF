<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/core/UpdatePackageBuilder.php';

$projectId = $argv[1] ?? 'WOW';
$arg2 = $argv[2] ?? null;
$arg3 = $argv[3] ?? null;

$baseline = null;
$targetKey = null;

/*
 * Friendly CLI:
 *   php build-update-package.php WOW local
 *   php build-update-package.php WOW dev
 * or explicitly:
 *   php build-update-package.php WOW <baseline-release-id> <target-key>
 */
if ($arg3 !== null && $arg3 !== '') {
    $baseline = ($arg2 !== null && $arg2 !== '') ? $arg2 : null;
    $targetKey = $arg3;
} elseif ($arg2 !== null && $arg2 !== '') {
    if (in_array($arg2, ['local', 'dev', 'live'], true)) {
        $targetKey = $arg2;
    } else {
        $baseline = $arg2;
    }
}

$projectRoot = 'C:\\RP\\projects\\' . $projectId;

try {
    $r = UpdatePackageBuilder::build($projectRoot, $baseline, $targetKey);
    echo "[PASS] UPDATE PACKAGE PASSED\n";
    echo "Project: {$projectId}\n";
    if (!empty($r['target_key'])) echo "Target: {$r['target_key']}\n";
    echo "Baseline: {$r['baseline_release_id']}\n";
    echo "Release: {$r['release_id']}\n";
    echo "Added: {$r['counts']['added']}\n";
    echo "Changed: {$r['counts']['changed']}\n";
    echo "Deleted: {$r['counts']['deleted']}\n";
    echo "Unchanged: {$r['counts']['unchanged']}\n";
    echo "Folder: {$r['folder']}\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, "[FAIL] " . $e->getMessage() . "\n");
    exit(1);
}
