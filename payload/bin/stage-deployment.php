<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
$engine = dirname(__DIR__);
require_once $engine . '/app/core/ProjectConfig.php';
require_once $engine . '/app/core/DeploymentBoundary.php';
require_once $engine . '/app/core/StagingDeployment.php';

$id = trim((string)($argv[1] ?? ''));
if ($id === '') { fwrite(STDERR, "Project id required.\n"); exit(2); }

try {
    $p = ProjectConfig::load($engine, $id);
    // From this point onward use only the canonical project id.
    $id = (string)$p['config']['project_id'];
    $site = $p['site'];
    $forms = is_array($site['forms'] ?? null) ? $site['forms'] : [];
    $formsEnabled = !empty($forms['enabled']) && strtolower(trim((string)($forms['provider'] ?? ''))) === 'php';

    echo "BWP Safe Staging Deployment - {$id}\n";
    echo "================================" . str_repeat('=', strlen($id)) . "\n\n";
    echo "Source : projects/{$id}/dist/deploy\n";
    echo "Target : projects/{$id}/storage/deployment/staging/current\n";
    echo "LIVE   : NOT TOUCHED\n\n";

    $source = $p['root'] . '/dist/deploy';
    if (!is_dir($source)) {
        echo "[FAIL] No production deployment exists. Run Publish Project first.\n\nSTAGING BLOCKED\n";
        exit(1);
    }

    $boundaryErrors = DeploymentBoundary::validate($source, $formsEnabled);
    if ($boundaryErrors) {
        foreach ($boundaryErrors as $error) echo "[FAIL] {$error}\n";
        echo "\nSTAGING BLOCKED\n";
        exit(1);
    }
    echo "[OK] Source production deployment passed boundary validation.\n";

    $result = StagingDeployment::stage($p['root'], $formsEnabled);
    echo "[OK] Deployment copied to an isolated local staging candidate.\n";
    echo "[OK] Source and staging SHA-256 inventories are identical.\n";
    echo "[OK] Staged copy passed deployment boundary validation again.\n";
    echo "[OK] Verified candidate activated as current staging release.\n";
    if (!empty($result['has_previous'])) echo "[OK] Previous staging release retained for local rollback/testing.\n";

    echo "\nRelease : {$result['release_id']}\n";
    echo "Files   : {$result['files']}\n";
    echo "Bytes   : {$result['bytes']}\n";
    echo "SHA-256 : {$result['inventory_sha256']}\n";
    echo "\nSAFE STAGING PASSED\n";
    echo "No live server or production document root was modified.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "\n[FAIL] Safe staging failed: " . $e->getMessage() . "\n\nSTAGING BLOCKED\n");
    exit(2);
}
