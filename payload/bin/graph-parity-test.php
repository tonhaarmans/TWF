<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);

$engine = dirname(__DIR__);
require_once $engine . '/app/core/ProjectConfig.php';
require_once $engine . '/app/core/BrainRepository.php';
require_once $engine . '/app/core/TheBrainGraphAdapter.php';
require_once $engine . '/app/core/NativeGraphAdapter.php';

$projectId = 'BBB';
$tmpRoot = $engine . '/storage/graph-parity/BBB-' . date('Ymd-His') . '-' . bin2hex(random_bytes(2));

function rrmdir(string $p): void {
    if (!is_dir($p)) return;
    foreach (scandir($p) ?: [] as $x) {
        if ($x === '.' || $x === '..') continue;
        $q = $p . '/' . $x;
        is_dir($q) ? rrmdir($q) : @unlink($q);
    }
    @rmdir($p);
}

function normPage(array $p): array {
    $keys = ['id','thought','title','type','url','summary','published_date','updated','published','markdown'];
    $out = [];
    foreach ($keys as $k) $out[$k] = $p[$k] ?? null;

    $meta = is_array($p['explicit_meta'] ?? null) ? $p['explicit_meta'] : [];
    ksort($meta, SORT_STRING);
    $out['explicit_meta'] = $meta;
    return $out;
}

function normNav(array $nav): array {
    $out = [];
    foreach (['parents','children','siblings','jumps'] as $type) {
        $items = [];
        foreach (($nav[$type] ?? []) as $item) {
            $items[] = [
                'id' => (string)($item['id'] ?? ''),
                'title' => (string)($item['title'] ?? ''),
                'url' => $item['url'] ?? null,
                'published' => (bool)($item['published'] ?? false),
            ];
        }
        usort($items, static fn(array $a,array $b): int => strcmp($a['id'],$b['id']));
        $out[$type] = $items;
    }
    return $out;
}

function indexPages(BrainRepository $repo): array {
    $out = [];
    foreach ($repo->allPages() as $p) $out[(string)$p['id']] = $p;
    ksort($out, SORT_STRING);
    return $out;
}

function shortDiff(mixed $a, mixed $b): string {
    $ja = json_encode($a, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    $jb = json_encode($b, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    if (strlen((string)$ja) > 260) $ja = substr((string)$ja,0,257).'...';
    if (strlen((string)$jb) > 260) $jb = substr((string)$jb,0,257).'...';
    return "OLD=$ja\nNEW=$jb";
}

try {
    echo "BWP 9.1.5 - Graph Parity Test\n";
    echo "==============================\n\n";
    echo "Source project: BBB (READ ONLY)\n";
    echo "Purpose: compare the current TheBrain repository interpretation with\n";
    echo "         TheBrain -> graph.json -> compatibility interpretation.\n\n";

    $cfg = ProjectConfig::load($engine, $projectId);
    $bbbRoot = $cfg['root'];
    $site = $cfg['site'];
    $raw = $bbbRoot . '/brain/raw';

    if (!is_file($raw . '/thoughts.json')) {
        throw new RuntimeException('BBB approved snapshot is missing.');
    }

    $legacy = new BrainRepository($bbbRoot, $site);

    if (!mkdir($tmpRoot . '/brain/raw', 0775, true) && !is_dir($tmpRoot . '/brain/raw')) {
        throw new RuntimeException('Could not create isolated parity workspace.');
    }
    mkdir($tmpRoot . '/brain/graph', 0775, true);

    $graphFile = $tmpRoot . '/graph.json';
    $graph = TheBrainGraphAdapter::write($raw, $graphFile, 'BBB Graph Parity');
    NativeGraphAdapter::materialize($graphFile, $tmpRoot . '/brain/raw', $tmpRoot . '/brain/graph');

    $viaGraph = new BrainRepository($tmpRoot, $site);

    $oldPages = indexPages($legacy);
    $newPages = indexPages($viaGraph);
    $failures = [];
    $warnings = [];

    $oldIds = array_keys($oldPages);
    $newIds = array_keys($newPages);
    if ($oldIds !== $newIds) {
        $failures[] = "Page ID set differs.\n" . shortDiff($oldIds,$newIds);
    }

    $allIds = array_values(array_unique(array_merge($oldIds,$newIds)));
    sort($allIds,SORT_STRING);

    $pageDiffs = 0;
    $navDiffs = 0;
    foreach ($allIds as $id) {
        if (!isset($oldPages[$id],$newPages[$id])) continue;
        $a = normPage($oldPages[$id]);
        $b = normPage($newPages[$id]);
        if ($a !== $b) {
            $pageDiffs++;
            if ($pageDiffs <= 8) {
                $failures[] = "Page metadata/content differs for ID $id:\n" . shortDiff($a,$b);
            }
        }

        $na = normNav($legacy->brainNavigationForPage($oldPages[$id]));
        $nb = normNav($viaGraph->brainNavigationForPage($newPages[$id]));
        if ($na !== $nb) {
            $navDiffs++;
            if ($navDiffs <= 8) {
                $failures[] = "Navigation relations differ for ID $id:\n" . shortDiff($na,$nb);
            }
        }
    }
    if ($pageDiffs > 8) $failures[] = 'Additional page differences not shown: ' . ($pageDiffs - 8);
    if ($navDiffs > 8) $failures[] = 'Additional navigation differences not shown: ' . ($navDiffs - 8);

    $oldSitemap = array_map(static fn(array $p): string => (string)$p['url'], $legacy->sitemapPages());
    $newSitemap = array_map(static fn(array $p): string => (string)$p['url'], $viaGraph->sitemapPages());
    sort($oldSitemap,SORT_STRING); sort($newSitemap,SORT_STRING);
    if ($oldSitemap !== $newSitemap) {
        $failures[] = "Published URL/sitemap set differs.\n" . shortDiff($oldSitemap,$newSitemap);
    }

    $oldTree = $legacy->navigationTree();
    $newTree = $viaGraph->navigationTree();
    if ($oldTree !== $newTree) {
        $failures[] = "Hierarchical navigation tree differs.\n" . shortDiff($oldTree,$newTree);
    }

    echo 'Canonical graph nodes: ' . count($graph['nodes']) . PHP_EOL;
    echo 'Canonical graph relations: ' . count($graph['relations']) . PHP_EOL;
    echo 'Legacy repository pages: ' . count($oldPages) . PHP_EOL;
    echo 'Graph repository pages: ' . count($newPages) . PHP_EOL;
    echo 'Legacy published URLs: ' . count($oldSitemap) . PHP_EOL;
    echo 'Graph published URLs: ' . count($newSitemap) . PHP_EOL;
    echo 'Page/content differences: ' . $pageDiffs . PHP_EOL;
    echo 'Navigation differences: ' . $navDiffs . PHP_EOL;
    echo PHP_EOL;

    if ($failures) {
        echo "PARITY: FAIL\n";
        echo "------------\n";
        foreach ($failures as $i => $f) {
            echo '[' . ($i+1) . '] ' . $f . "\n\n";
        }
        echo "No real project was modified. This FAIL is diagnostic: it tells us what\n";
        echo "the adapter must preserve before any production project can switch.\n";
        exit(1);
    }

    echo "PARITY: PASS\n";
    echo "------------\n";
    echo "Pages, published URLs, selected metadata/content, hierarchical navigation,\n";
    echo "and per-page parent/child/sibling/jump navigation are equivalent.\n\n";
    echo "BBB, Extra and WOW were not modified.\n";
    exit(0);

} catch (Throwable $e) {
    fwrite(STDERR, "PARITY TEST STOPPED\n" . $e->getMessage() . "\n");
    fwrite(STDERR, "BBB, Extra and WOW were not modified.\n");
    exit(2);
} finally {
    rrmdir($tmpRoot);
}
