<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(2);

$engine = dirname(__DIR__);
require_once $engine . '/app/core/ProjectConfig.php';

$id = trim((string)($argv[1] ?? ''));
if ($id === '') {
    fwrite(STDERR, "Project id required.\n");
    exit(2);
}

try {
    $p = ProjectConfig::load($engine, $id);
    $root = $p['root'];
    $cfg = $p['config'];
    if(!empty($cfg['multilingual_documents'])){require_once $engine.'/gui-web/multilingual-lib.php';$report=tlf_multilingual_prepare($root,$cfg);echo 'Multilingual documents: '.implode(', ',$report['languages']).' -> '.$report['pages']." pages\n";}
    $source = strtolower(trim((string)($cfg['content_source'] ?? '')));

    // Resolve canonical graph first. Migrated/native projects may predate the
    // content_source setting but already have an authoritative root graph.json.
    // An explicit TheBrain source keeps the approved-snapshot workflow.
    $graphName = trim((string)($cfg['graph_file'] ?? 'graph.json'));
    if ($graphName === '') $graphName = 'graph.json';
    $graph = $root . '/' . str_replace('\\', '/', $graphName);
    $hasCanonicalGraph = is_file($graph);

    if ($source === 'thebrain' || ($source === '' && !$hasCanonicalGraph)) {
        echo "Source preparation: TheBrain approved snapshot path\n";
        exit(0);
    }

    if ($source === '') {
        $source = 'canonical-graph';
    }

    if (!$hasCanonicalGraph) {
        throw new RuntimeException(
            "Canonical graph is missing for source '{$source}': projects/{$id}/{$graphName}. " .
            "Import/update the source first."
        );
    }

    // Windows PowerShell 5.1 writes UTF-8 with BOM. PHP json_decode rejects
    // that BOM, so accept it once and normalize graph.json to BOM-free UTF-8.
    $graphBytes = (string)file_get_contents($graph);
    $hadBom = strncmp($graphBytes, "\xEF\xBB\xBF", 3) === 0;
    if ($hadBom) {
        $graphBytes = substr($graphBytes, 3);
    }

    // Validate completely before changing graph.json or compatibility output.
    json_decode($graphBytes, true, 512, JSON_THROW_ON_ERROR);

    if ($hadBom) {
        $tmp = $graph . '.utf8-new';
        if (file_put_contents($tmp, $graphBytes, LOCK_EX) === false) {
            throw new RuntimeException("Could not normalize graph.json UTF-8 encoding.");
        }
        if (!@rename($tmp, $graph)) {
            @unlink($tmp);
            throw new RuntimeException("Could not activate normalized graph.json.");
        }
        echo "Canonical graph encoding: UTF-8 BOM removed\n";
    }

    echo "Source preparation: {$source} -> canonical graph.json (direct)\n";
    echo "Compatibility snapshot: not required\n";
    exit(0);

} catch (Throwable $e) {
    fwrite(STDERR, "SOURCE PREPARATION STOPPED\n");
    fwrite(STDERR, $e->getMessage() . "\n");
    fwrite(STDERR, "No build or preview was started.\n");
    exit(1);
}
