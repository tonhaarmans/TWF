<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
$engine = dirname(__DIR__);
require_once $engine . '/app/core/ProjectConfig.php';
require_once $engine . '/app/core/DeploymentBoundary.php';
require_once $engine . '/app/core/StagingDeployment.php';
require_once $engine . '/app/core/DeploymentPackageBuilder.php';

$requestedId = trim((string)($argv[1] ?? ''));
if ($requestedId === '') { fwrite(STDERR, "Project id required.\n"); exit(2); }

try {
    $id = ProjectConfig::canonicalId($engine, $requestedId);
    $p = ProjectConfig::load($engine, $id);
    $site = $p['site'];
    $forms = is_array($site['forms'] ?? null) ? $site['forms'] : [];
    $formsEnabled = !empty($forms['enabled']) && strtolower(trim((string)($forms['provider'] ?? ''))) === 'php';
    $baseUrl = trim((string)($site['base_url'] ?? ''));
    $deployment = is_array($p['config']['deployment'] ?? null) ? $p['config']['deployment'] : [];

    echo "BWP Deployment Package Builder - {$id}\n";
    echo "=================================" . str_repeat('=', strlen($id)) . "\n\n";
    echo "Project: {$id}\n";
    echo "Source : verified local staging release\n";
    echo "Network: NOT USED\n";
    echo "FTP    : USER CONTROLLED\n\n";

    $result = DeploymentPackageBuilder::build($p['root'], $id, $formsEnabled, $baseUrl, $deployment);
    echo "[OK] Verified staging release passed deployment boundary validation.\n";
    echo "[OK] Public and private upload zones copied and SHA-256 verified.\n";
    echo "[OK] Release manifest and per-file checksums created.\n";
    echo "[OK] Manual upload map and pre/post deployment checklists created.\n";
    echo "[OK] No hosting credentials stored or requested.\n\n";
    echo "Release : {$result['release_id']}\n";
    echo "Public  : {$result['public']['files']} files / {$result['public']['bytes']} bytes\n";
    echo "Private : {$result['private']['files']} files / {$result['private']['bytes']} bytes\n";
    echo "Folder  : " . str_replace('\\', '/', substr($result['path'], strlen($engine) + 1)) . "\n";
    echo "ZIP name: {$result['zip_name']}\n\n";
    echo "DEPLOYMENT PACKAGE PASSED\n";
    echo "Next: create the ZIP and upload it manually with your preferred FTP/SFTP/FTPS tool.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "\n[FAIL] Deployment package blocked: " . $e->getMessage() . "\n\nPACKAGE NOT CREATED\n"); exit(2);
}
