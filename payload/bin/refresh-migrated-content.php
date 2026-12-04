<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);

$engine = dirname(__DIR__);
$projectId = trim((string)($argv[1] ?? ''));
if ($projectId === '') {
    fwrite(STDERR, "Usage: php refresh-migrated-content.php <project-id>\n");
    exit(2);
}

$project = $engine . '/projects/' . $projectId;
$graphFile = $project . '/graph.json';
$manifestFile = $project . '/MIGRATION-MANIFEST.json';

function readJsonFileStrict(string $file): array {
    $raw = (string)file_get_contents($file);
    $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
    $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($data)) throw new RuntimeException('Expected JSON object in ' . $file);
    return $data;
}
function normaliseFsPath(string $path): string {
    return rtrim(str_replace('\\', '/', trim($path)), '/');
}
function legacyWrapperPathForUrl(string $sourceRoot, string $url): string {
    if ($url === '/') return $sourceRoot . '/index.php';
    return $sourceRoot . '/' . trim($url, '/') . '.php';
}
function editableHtmlPathForUrl(string $editableRoot, string $url): string {
    if ($url === '/') return $editableRoot . '/index.html';
    return $editableRoot . '/' . trim($url, '/') . '/index.html';
}
function detectEditableRoot(string $sourceRoot, array $manifest): ?string {
    // In the promoted WOW project the manifest sourceRoot now points to the
    // current editable migrated HTML site itself. Prefer an explicit setting,
    // otherwise use that recorded root directly.
    foreach (['editableRoot','editableSiteRoot','migratedSiteRoot'] as $key) {
        $v = normaliseFsPath((string)($manifest[$key] ?? ''));
        if ($v !== '' && is_dir($v)) return $v;
    }
    return is_dir($sourceRoot) ? $sourceRoot : null;
}
function legacySourceRoot(string $editableRoot): ?string {
    // WOW keeps the pre-migration PHP source beside the editable site as WOW_org.
    // This is read-only fallback material for old pages only.
    $candidate = $editableRoot . '_org';
    return is_dir($candidate) ? $candidate : null;
}
function starterHtml(string $title): string {
    $safe = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return "<!doctype html>\n<html lang=\"en\">\n<head>\n<meta charset=\"utf-8\">\n<title>{$safe}</title>\n</head>\n<body>\n<section class=\"page-section\">\n\n</section>\n</body>\n</html>\n";
}
function readTextSafe(string $file): string {
    $raw = @file_get_contents($file);
    if (!is_string($raw)) return '';
    $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
    return $raw;
}
/**
 * Exact PHP equivalent of the original WOW migrator's Get-WowPageSection().
 * The first successful migration used this contract, so refresh must use the
 * same contract rather than a second rendered-page parser.
 */
function getWowPageSection(string $path): array {
    if (!is_file($path)) return ['status'=>'missing','content'=>'','includesRemoved'=>0];
    $txt = readTextSafe($path);
    if ($txt === '') return ['status'=>'missing','content'=>'','includesRemoved'=>0];

    // Safety contract: import only explicitly marked author-owned content.
    if (preg_match('~<!--\s*RP:CONTENT-START\s*-->(.*?)<!--\s*RP:CONTENT-END\s*-->~is', $txt, $m)) {
        return ['status'=>'static','content'=>trim((string)$m[1]),'includesRemoved'=>0];
    }
    return ['status'=>'no-section','content'=>'','includesRemoved'=>0];
}

try {
    foreach ([$project, $graphFile, $manifestFile] as $required) {
        if (!file_exists($required)) throw new RuntimeException('Required migrated project item not found: ' . $required);
    }

    $manifest = readJsonFileStrict($manifestFile);
    $sourceRoot = normaliseFsPath((string)($manifest['sourceRoot'] ?? ''));
    if ($sourceRoot === '') throw new RuntimeException('Migration manifest has no sourceRoot.');
    if (!is_dir($sourceRoot)) throw new RuntimeException('Recorded migrated sourceRoot is not available: ' . $sourceRoot);
    $editableRoot = detectEditableRoot($sourceRoot, $manifest);
    $legacyRoot = $editableRoot !== null ? legacySourceRoot($editableRoot) : null;

    $graph = readJsonFileStrict($graphFile);
    $nodes = $graph['nodes'] ?? null;
    if (!is_array($nodes)) throw new RuntimeException('graph.json has no nodes array.');

    $backupRoot = $project . '/storage/rp/migrated-content-refresh-backups';
    $stamp = date('Ymd-His');
    $backupDir = $backupRoot . '/' . $stamp;
    if (!is_dir($backupDir) && !mkdir($backupDir, 0777, true) && !is_dir($backupDir)) {
        throw new RuntimeException('Could not create backup directory: ' . $backupDir);
    }
    if (!copy($graphFile, $backupDir . '/graph.json')) throw new RuntimeException('Could not back up graph.json.');

    $updated = 0; $static = 0; $includesOnly = 0; $missing = 0; $noSection = 0; $dynamic = 0;
    $created = 0; $createdFiles = [];
    $details = [];

    // Safety: refresh never creates or modifies website files.
    $created = 0; $createdFiles = [];

    foreach ($graph['nodes'] as &$node) {
        if (!is_array($node)) continue;
        if (($node['contentSource'] ?? '') !== 'wow-page-section') continue;
        if (!($node['pageDefined'] ?? false)) continue;
        $url = trim((string)($node['url'] ?? ''));
        if ($url === '') continue;

        // The migrated editable HTML site is authoritative once a page exists
        // there. Fall back to the original PHP migration source for legacy pages.
        $editable = $editableRoot !== null ? editableHtmlPathForUrl($editableRoot, $url) : null;
        $legacy = $legacyRoot !== null ? legacyWrapperPathForUrl($legacyRoot, $url) : null;
        $wrapper = ($editable !== null && is_file($editable)) ? $editable : $legacy;
        $x = $wrapper !== null ? getWowPageSection($wrapper) : ['status'=>'missing','content'=>'','includesRemoved'=>0];
        $status = (string)$x['status'];
        if ($status === 'static') $static++;
        elseif ($status === 'includes-only') $includesOnly++;
        elseif ($status === 'missing') $missing++;
        elseif ($status === 'no-section') $noSection++;
        elseif ($status === 'dynamic') $dynamic++;

        if ($status !== 'static' && $status !== 'includes-only') {
            $details[] = ['id'=>$node['id'] ?? null,'url'=>$url,'status'=>$status,'updated'=>false];
            continue;
        }

        // Critical rule: refresh ONLY the fields that the original v0.4 content
        // migration owned. Presentation/meta fields (image, background, tags,
        // title, structuredPage, etc.) are left untouched.
        $newContent = (string)$x['content'];
        $changed = ((string)($node['content'] ?? '') !== $newContent)
            || (($node['contentFormat'] ?? '') !== 'html')
            || (($node['contentSource'] ?? '') !== 'wow-page-section');
        $node['content'] = $newContent;
        $node['contentFormat'] = 'html';
        $node['contentSource'] = 'wow-page-section';
        if ($changed) $updated++;
        $details[] = ['id'=>$node['id'] ?? null,'url'=>$url,'status'=>$status,'updated'=>$changed,'includesRemoved'=>$x['includesRemoved'] ?? 0];
    }
    unset($node);

    $tmp = $project . '/graph.json.refresh.tmp';
    $encoded = json_encode($graph, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if (file_put_contents($tmp, $encoded . PHP_EOL) === false) throw new RuntimeException('Could not write temporary graph.');
    $verify = readJsonFileStrict($tmp);
    if (count($verify['nodes'] ?? []) !== count($nodes) || count($verify['relations'] ?? []) !== count($graph['relations'] ?? [])) {
        @unlink($tmp);
        throw new RuntimeException('Temporary graph validation failed.');
    }
    if (!copy($tmp, $graphFile)) { @unlink($tmp); throw new RuntimeException('Could not activate refreshed graph.'); }
    @unlink($tmp);

    $report = [
        'schemaVersion'=>'0.9-original-migrator-refresh',
        'projectId'=>$projectId,
        'sourceRoot'=>$sourceRoot,
        'sourceReadOnly'=>true,
        'editableRoot'=>$editableRoot,
        'legacySourceRoot'=>$legacyRoot,
        'editableCreated'=>$created,
        'editableCreatedFiles'=>$createdFiles,
        'policy'=>'Refresh wow-page-section nodes using the exact page-section extraction contract from the original successful WOW migrator; change content/contentFormat/contentSource only; preserve all presentation and metadata fields.',
        'updatedNodes'=>$updated,
        'static'=>$static,
        'includesOnly'=>$includesOnly,
        'dynamicSkipped'=>$dynamic,
        'noSectionSkipped'=>$noSection,
        'missingSkipped'=>$missing,
        'backup'=>$backupDir,
        'details'=>$details,
        'finishedAt'=>date(DATE_ATOM),
    ];
    file_put_contents($project . '/MIGRATED-CONTENT-REFRESH-REPORT.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL);

    echo "Migrated content refresh completed using original WOW migrator logic.\n";
    echo "Updated nodes: {$updated}\n";
    echo "Editable HTML pages created: {$created}\n";
    if ($editableRoot !== null) echo "Editable HTML root: {$editableRoot}\n";
    echo "Static: {$static}; includes-only: {$includesOnly}; dynamic skipped: {$dynamic}; no-section: {$noSection}; missing: {$missing}\n";
    echo "Backup: {$backupDir}\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Migrated content refresh stopped: ' . $e->getMessage() . "\n");
    exit(1);
}
