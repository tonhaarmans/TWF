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
$simulate = in_array('--simulate-failure', $argv, true);

try {
    $p = ProjectConfig::load($engine, $id);
    $site = $p['site'];
    $forms = is_array($site['forms'] ?? null) ? $site['forms'] : [];
    $formsEnabled = !empty($forms['enabled']) && strtolower(trim((string)($forms['provider'] ?? ''))) === 'php';

    echo "BWP Safe Local Activation - {$id}\n";
    echo "============================" . str_repeat('=', strlen($id)) . "\n\n";
    echo "Source : projects/{$id}/storage/deployment/staging/current\n";
    echo "Target : projects/{$id}/storage/deployment/activation/current\n";
    echo "REMOTE : NOT TOUCHED\n\n";

    $result = SafeActivation::activate($p['root'], $formsEnabled, $simulate);
    echo "[OK] Verified staging release copied to isolated activation candidate.\n";
    echo "[OK] Candidate inventory and deployment boundary verified.\n";
    echo "[OK] Previous current secured before switch.\n";
    echo "[OK] Candidate activated and verified after switch.\n";
    if (!empty($result['has_previous'])) echo "[OK] Previous local release retained for rollback.\n";
    echo "\nRelease : {$result['release_id']}\nFiles   : {$result['files']}\nBytes   : {$result['bytes']}\nSHA-256 : {$result['inventory_sha256']}\n";
    echo "\nSAFE LOCAL ACTIVATION PASSED\nNo remote server or production document root was modified.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "\n[FAIL] " . $e->getMessage() . "\n\nACTIVATION BLOCKED / ROLLED BACK\n");
    exit($simulate ? 9 : 2);
}
