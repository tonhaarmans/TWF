<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
$engine = dirname(__DIR__);
require_once $engine . '/app/core/ProjectConfig.php';
require_once $engine . '/app/core/DeploymentBoundary.php';
$id = trim((string)($argv[1] ?? ''));
if ($id === '') { fwrite(STDERR, "Project id required.\n"); exit(2); }
try {
    $p = ProjectConfig::load($engine, $id);
    $site = $p['site'];
    $forms = is_array($site['forms'] ?? null) ? $site['forms'] : [];
    $formsEnabled = !empty($forms['enabled']) && strtolower(trim((string)($forms['provider'] ?? ''))) === 'php';
    $deploy = $p['root'] . '/dist/deploy';
    echo "BWP Deployment Boundary Check - {$id}\n";
    echo "================================" . str_repeat('=', strlen($id)) . "\n\n";
    echo "PUBLIC     deploy/public   Web document root\n";
    echo "SECRET     deploy/private  Outside document root; forms runtime only\n";
    echo "LOCAL_ONLY BWP/project     Never deploy\n";
    echo "TEMPORARY  backups/logs    Never deploy\n\n";
    if (!is_dir($deploy)) { echo "[FAIL] No production deployment exists. Run Publish Project first.\n"; exit(1); }
    $errors = DeploymentBoundary::validate($deploy, $formsEnabled);
    if ($errors) {
        foreach ($errors as $e) echo "[FAIL] {$e}\n";
        echo "\nDEPLOYMENT BLOCKED\n";
        exit(1);
    }
    echo "[OK] Deployment contains only permitted boundary content.\n";
    echo "[OK] PUBLIC and SECRET zones are separated.\n";
    echo "[OK] Known local/temporary/authoring material is absent.\n\n";
    echo "BOUNDARY CHECK PASSED\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Boundary check failed: " . $e->getMessage() . "\n"); exit(2);
}
