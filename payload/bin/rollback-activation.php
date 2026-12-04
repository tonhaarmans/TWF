<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
$engine = dirname(__DIR__);
require_once $engine . '/app/core/ProjectConfig.php';
require_once $engine . '/app/core/DeploymentBoundary.php';
require_once $engine . '/app/core/StagingDeployment.php';
require_once $engine . '/app/core/SafeActivation.php';
$id = trim((string)($argv[1] ?? ''));
if ($id === '') { fwrite(STDERR, "Project id required.\n"); exit(2); }
try {
    $p = ProjectConfig::load($engine, $id);
    $forms = is_array($p['site']['forms'] ?? null) ? $p['site']['forms'] : [];
    $formsEnabled = !empty($forms['enabled']) && strtolower(trim((string)($forms['provider'] ?? ''))) === 'php';
    echo "BWP Local Deployment Rollback - {$id}\n";
    echo "================================" . str_repeat('=', strlen($id)) . "\n\nREMOTE : NOT TOUCHED\n\n";
    $result = SafeActivation::rollback($p['root'], $formsEnabled);
    echo "[OK] Previous release passed boundary validation.\n";
    echo "[OK] Current release secured before rollback.\n";
    echo "[OK] Previous release activated and verified.\n";
    echo "[OK] Former current retained as previous (rollback is reversible).\n";
    echo "\nFiles   : {$result['files']}\nBytes   : {$result['bytes']}\nSHA-256 : {$result['inventory_sha256']}\n";
    echo "\nSAFE ROLLBACK PASSED\nNo remote server or production document root was modified.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "\n[FAIL] " . $e->getMessage() . "\n\nROLLBACK BLOCKED\n");
    exit(2);
}
