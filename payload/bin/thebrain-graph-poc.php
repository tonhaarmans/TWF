<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);

$engine = dirname(__DIR__);
require_once $engine . '/app/core/TheBrainGraphAdapter.php';
require_once $engine . '/app/core/NativeGraphAdapter.php';
require_once $engine . '/app/core/ProductionBuilder.php';

$sourceId = 'BBB';
$id = 'TheBrainGraphPOC';
$src = $engine . '/projects/' . $sourceId . '/brain/raw';
$root = $engine . '/projects/' . $id;
$marker = $root . '/.bwp-disposable-poc';

function safeRemoveTree(string $path): void {
    if (!is_dir($path)) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        if ($item->isDir()) {
            if (!rmdir($item->getPathname())) {
                throw new RuntimeException('Could not remove test directory: ' . $item->getPathname());
            }
        } else {
            if (!unlink($item->getPathname())) {
                throw new RuntimeException('Could not remove test file: ' . $item->getPathname());
            }
        }
    }
    if (!rmdir($path)) {
        throw new RuntimeException('Could not remove test project: ' . $path);
    }
}

function isRecognizedPoc(string $root, string $marker): bool {
    if (is_file($marker)) {
        $value = trim((string)file_get_contents($marker));
        if ($value === 'BWP:TheBrainGraphPOC:disposable') return true;
    }

    $projectFile = $root . '/project.json';
    if (!is_file($projectFile)) return false;

    $cfg = json_decode((string)file_get_contents($projectFile), true);
    if (!is_array($cfg)) return false;

    return ($cfg['project_id'] ?? null) === 'TheBrainGraphPOC'
        && ($cfg['project_type'] ?? null) === 'thebrain-graph-poc';
}

try {
    echo "BWP 9.1.4a - TheBrain -> Canonical graph.json POC\n";
    echo "==================================================\n\n";

    if (!is_file($src . '/thoughts.json')) {
        throw new RuntimeException('BBB approved snapshot not found. BBB itself will not be changed.');
    }

    if (is_dir($root)) {
        if (!isRecognizedPoc($root, $marker)) {
            throw new RuntimeException(
                "Safety stop: projects/$id exists but is not positively identified as BWP's disposable POC.\n" .
                "Nothing was removed. BBB, Extra and WOW were not modified."
            );
        }
        echo "Existing disposable TheBrainGraphPOC recognized.\n";
        echo "Resetting only that test project...\n";
        safeRemoveTree($root);
        echo "Safe POC reset: PASS\n\n";
    }

    foreach ([
        $root,
        $root . '/brain/raw',
        $root . '/brain/graph',
        $root . '/build',
        $root . '/storage',
        $root . '/media',
        $root . '/site-assets',
        $root . '/images'
    ] as $d) {
        if (!is_dir($d) && !mkdir($d, 0775, true)) {
            throw new RuntimeException("Could not create $d");
        }
    }

    file_put_contents($marker, "BWP:TheBrainGraphPOC:disposable\n");

    $g = TheBrainGraphAdapter::write($src, $root . '/graph.json', 'BWP TheBrain Graph POC');

    $cfg = [
        'schema_version' => 1,
        'project_id' => $id,
        'name' => 'BWP TheBrain Graph POC',
        'base_url' => '',
        'base_path' => '',
        'theme' => 'default',
        'content_mode' => 'note',
        'theme_settings' => new stdClass(),
        'page_defaults' => ['type' => 'page'],
        'preview' => ['port' => 8787],
        'build' => ['directory' => 'build'],
        'forms' => ['enabled' => false],
        'deployment' => ['manual_transfer' => true],
        'project_type' => 'thebrain-graph-poc',
        'content_source' => 'thebrain',
        'graph_file' => 'graph.json'
    ];
    file_put_contents(
        $root . '/project.json',
        json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL
    );

    $r = NativeGraphAdapter::materialize(
        $root . '/graph.json',
        $root . '/brain/raw',
        $root . '/brain/graph'
    );

    $b = new ProductionBuilder($engine, $id);
    $out = $b->build();

    $types = [];
    foreach ($g['relations'] as $rel) {
        $types[$rel['type']] = ($types[$rel['type']] ?? 0) + 1;
    }

    echo 'Source project: BBB (READ ONLY)' . PHP_EOL;
    echo 'Canonical graph: ' . $root . '\\graph.json' . PHP_EOL;
    echo 'Nodes: ' . count($g['nodes']) . PHP_EOL;
    echo 'Relations: ' . count($g['relations']) . ' ' . json_encode($types) . PHP_EOL;
    echo "Compatibility materialization: {$r['nodes']} nodes, {$r['relations']} relations.\n";
    echo 'Production build: PASS' . PHP_EOL;
    echo 'Pages: ' . ($out['pages'] ?? '?') . PHP_EOL;
    echo 'Output: ' . ($out['deploy'] ?? $root . '/dist') . PHP_EOL;
    echo "\nBBB, Extra and WOW were not modified.\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(
        STDERR,
        "POC STOPPED\n" . $e->getMessage() .
        "\nBBB, Extra and WOW were not modified.\n"
    );
    exit(1);
}
