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
    $activationRoot = $p['root'] . '/storage/deployment/activation';
    $current = $activationRoot . '/current';

    echo "BWP Activation Fail-Safe Test - {$id}\n";
    echo "================================" . str_repeat('=', strlen($id)) . "\n\n";
    echo "REMOTE : NOT TOUCHED\n\n";

    if (!is_dir($current)) {
        echo "[INFO] No local current exists yet; creating first verified activation.\n";
        SafeActivation::activate($p['root'], $formsEnabled, false);
    }
    $before = StagingDeployment::inventory($current);
    $beforeJson = json_encode($before, JSON_UNESCAPED_SLASHES);
    if ($beforeJson === false) throw new RuntimeException('Could not encode pre-test inventory.');
    $beforeHash = hash('sha256', $beforeJson);

    $failedAsExpected = false;
    try {
        SafeActivation::activate($p['root'], $formsEnabled, true);
    } catch (RuntimeException $e) {
        if (str_contains($e->getMessage(), 'SIMULATED activation failure')) $failedAsExpected = true;
        else throw $e;
    }
    if (!$failedAsExpected) throw new RuntimeException('Simulated failure did not occur as expected.');
    if (!is_dir($current)) throw new RuntimeException('FAIL-SAFE FAILURE: current release is missing after simulated failure.');

    $after = StagingDeployment::inventory($current);
    $afterJson = json_encode($after, JSON_UNESCAPED_SLASHES);
    if ($afterJson === false) throw new RuntimeException('Could not encode post-test inventory.');
    $afterHash = hash('sha256', $afterJson);
    if ($before !== $after || $beforeHash !== $afterHash) throw new RuntimeException('FAIL-SAFE FAILURE: current release changed after simulated activation failure.');

    echo "[OK] Existing current release recorded before test.\n";
    echo "[OK] Failure deliberately triggered after current was secured.\n";
    echo "[OK] Activation aborted.\n";
    echo "[OK] Previous current automatically restored.\n";
    echo "[OK] SHA-256 inventory is identical before and after failure.\n";
    echo "\nSHA-256 : {$afterHash}\n";
    echo "\nFAIL-SAFE ROLLBACK TEST PASSED\nA failed activation did not damage the last working local release.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "\n[FAIL] " . $e->getMessage() . "\n\nFAIL-SAFE TEST FAILED\n");
    exit(2);
}
