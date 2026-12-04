<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(2);

$engine = dirname(__DIR__);
$projectId = trim((string)($argv[1] ?? ''));
$export = trim((string)($argv[2] ?? ''));

if ($projectId === '' || $export === '') {
    fwrite(STDERR, "Usage: php materialize-thebrain-note-media.php <project-id> <brain-export-folder>\n");
    exit(2);
}

$project = $engine . '/projects/' . $projectId;
$graphFile = $project . '/graph.json';
$export = rtrim(str_replace('\\', '/', $export), '/');

if (!is_file($graphFile)) {
    fwrite(STDERR, "Canonical graph.json not found for {$projectId}.\n");
    exit(1);
}
if (!is_dir($export)) {
    fwrite(STDERR, "TheBrain export folder was not found.\n");
    exit(1);
}

function rp_slugify(string $name): string {
    $name = trim($name);
    if (function_exists('iconv')) {
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
        if (is_string($ascii) && $ascii !== '') $name = $ascii;
    }
    $name = strtolower($name);
    $name = preg_replace('/[^a-z0-9]+/', '-', $name) ?? $name;
    $name = trim($name, '-');
    return $name !== '' ? $name : 'page';
}

function media_page_path(array $node): string {
    $url = trim((string)($node['url'] ?? ''), '/');
    if ($url === '') return 'home';
    $segments = array_values(array_filter(explode('/', $url), static fn(string $v): bool => $v !== ''));
    $segments = array_map(static fn(string $v): string => rp_slugify(rawurldecode($v)), $segments);
    return implode('/', $segments) ?: 'home';
}

function mkdir_safe(string $dir): void {
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not create directory: ' . $dir);
    }
}

function clean_relative_media_ref(string $ref): ?string {
    $ref = html_entity_decode(trim($ref), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if ($ref === '' || str_starts_with($ref, '#')) return null;
    if (preg_match('~^(?:[a-z][a-z0-9+.-]*:)?//~i', $ref)) return null;

    $path = parse_url($ref, PHP_URL_PATH);
    if (!is_string($path) || $path === '') return null;

    $path = rawurldecode(str_replace('\\', '/', $path));
    if (str_starts_with($path, '/')) return null;
    $path = ltrim($path, './');

    // This helper owns TheBrain Note-internal media only. Other RP/project
    // assets remain the responsibility of the normal asset pipeline.
    if (!str_starts_with($path, 'data/md-images/') && !str_starts_with($path, '.data/md-images/')) {
        return null;
    }
    if (str_starts_with($path, 'data/md-images/')) $path = '.' . $path;

    if (str_contains($path, '..')) return null;

    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    if (!in_array($ext, ['png','jpg','jpeg','gif','webp','svg','avif'], true)) return null;

    return $path;
}

function note_media_refs(string $content): array {
    $refs = [];

    // Markdown images: ![alt](path "optional title")
    if (preg_match_all('~!\[[^\]]*\]\(\s*(?:<([^>]+)>|([^\s\)]+))(?:\s+["\'][^"\']*["\'])?\s*\)~u', $content, $m, PREG_SET_ORDER)) {
        foreach ($m as $match) {
            $raw = (string)(($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? ''));
            $clean = clean_relative_media_ref($raw);
            if ($clean !== null) $refs[$clean] = true;
        }
    }

    // HTML images occasionally survive rich-text conversion.
    if (preg_match_all('~<img\b[^>]*\bsrc\s*=\s*["\']([^"\']+)["\'][^>]*>~iu', $content, $m)) {
        foreach ($m[1] as $raw) {
            $clean = clean_relative_media_ref((string)$raw);
            if ($clean !== null) $refs[$clean] = true;
        }
    }

    return array_keys($refs);
}

function remove_empty_parents(string $path, string $stop): void {
    $stop = rtrim(str_replace('\\', '/', $stop), '/');
    $dir = dirname($path);
    while ($dir !== '' && $dir !== '.' && str_starts_with(str_replace('\\', '/', $dir), $stop)) {
        if (str_replace('\\', '/', $dir) === $stop) break;
        $items = @scandir($dir);
        if (!is_array($items) || count($items) > 2) break;
        @rmdir($dir);
        $dir = dirname($dir);
    }
}

try {
    $raw = (string)file_get_contents($graphFile);
    $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
    $graph = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    $nodes = $graph['nodes'] ?? null;
    if (!is_array($nodes)) throw new RuntimeException('Canonical graph.json has no nodes array.');

    $stateDir = $project . '/storage/rp';
    mkdir_safe($stateDir);

    $manifestFile = $stateDir . '/thebrain-note-media.json';
    $previous = [];
    if (is_file($manifestFile)) {
        $decoded = json_decode((string)file_get_contents($manifestFile), true);
        if (is_array($decoded) && is_array($decoded['files'] ?? null)) {
            $previous = array_values(array_filter(array_map('strval', $decoded['files'])));
        }
    }

    $stageRoot = $stateDir . '/thebrain-note-media-staging-' . date('Ymd-His') . '-' . bin2hex(random_bytes(2));
    mkdir_safe($stageRoot);

    $planned = [];
    $missing = [];
    $pagesWithMedia = 0;

    foreach ($nodes as $node) {
        if (!is_array($node)) continue;
        if (empty($node['pageDefined']) && empty($node['home']) && !array_key_exists('url', $node)) continue;

        $id = trim((string)($node['id'] ?? ''));
        if ($id === '') continue;

        $content = (string)($node['content'] ?? '');
        if ($content === '') continue;

        $refs = note_media_refs($content);
        if (!$refs) continue;
        $pagesWithMedia++;

        $pagePath = media_page_path($node);

        foreach ($refs as $ref) {
            $sourceFile = $export . '/' . $id . '/' . $ref;
            if (!is_file($sourceFile)) {
                $missing[] = [
                    'thoughtId' => $id,
                    'title' => (string)($node['title'] ?? ''),
                    'reference' => $ref,
                    'expected' => $sourceFile,
                ];
                continue;
            }

            $targetRel = 'media/images/' . $pagePath . '/' . $ref;
            $stageFile = $stageRoot . '/' . $targetRel;
            mkdir_safe(dirname($stageFile));
            if (!@copy($sourceFile, $stageFile)) {
                throw new RuntimeException('Could not stage TheBrain Note media: ' . $sourceFile);
            }
            $planned[$targetRel] = [
                'thoughtId' => $id,
                'source' => $sourceFile,
                'size' => filesize($sourceFile) ?: 0,
            ];
        }
    }

    if ($missing) {
        $report = [
            'schemaVersion' => '1.0',
            'projectId' => $projectId,
            'status' => 'failed',
            'generatedAt' => date(DATE_ATOM),
            'missing' => $missing,
        ];
        file_put_contents(
            $stateDir . '/thebrain-note-media-error.json',
            json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL
        );
        throw new RuntimeException(
            'TheBrain Note media is incomplete: ' . count($missing) .
            ' referenced image(s) were not found in the export. See storage/rp/thebrain-note-media-error.json.'
        );
    }

    // All referenced source media has been validated and staged before we touch
    // the currently working project-owned copies.
    foreach ($planned as $targetRel => $meta) {
        $src = $stageRoot . '/' . $targetRel;
        $dst = $project . '/' . $targetRel;
        mkdir_safe(dirname($dst));
        $tmp = $dst . '.rp-new';
        if (!@copy($src, $tmp)) throw new RuntimeException('Could not prepare RP media target: ' . $dst);
        if (is_file($dst) && !@unlink($dst)) throw new RuntimeException('Could not replace old RP media target: ' . $dst);
        if (!@rename($tmp, $dst)) {
            @unlink($tmp);
            throw new RuntimeException('Could not activate RP media target: ' . $dst);
        }
    }

    // Delete only files that were previously managed by this helper and are no
    // longer referenced. Never delete unrelated project media.
    $current = array_keys($planned);
    $currentSet = array_fill_keys($current, true);
    $mediaRoot = $project . '/media/images';
    foreach ($previous as $oldRel) {
        $oldRel = str_replace('\\', '/', ltrim($oldRel, '/'));
        if (!str_starts_with($oldRel, 'media/images/') || isset($currentSet[$oldRel]) || str_contains($oldRel, '..')) continue;
        $oldFile = $project . '/' . $oldRel;
        if (is_file($oldFile)) {
            @unlink($oldFile);
            remove_empty_parents($oldFile, $mediaRoot);
        }
    }

    $manifest = [
        'schemaVersion' => '1.0',
        'projectId' => $projectId,
        'sourceType' => 'thebrain',
        'generatedAt' => date(DATE_ATOM),
        'pagesWithNoteMedia' => $pagesWithMedia,
        'fileCount' => count($current),
        'files' => $current,
    ];
    $tmpManifest = $manifestFile . '.tmp';
    file_put_contents(
        $tmpManifest,
        json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL,
        LOCK_EX
    );
    if (is_file($manifestFile)) @unlink($manifestFile);
    if (!@rename($tmpManifest, $manifestFile)) throw new RuntimeException('Could not activate TheBrain Note media manifest.');

    // Clean staging after successful activation.
    if (is_dir($stageRoot)) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($stageRoot, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($stageRoot);
    }
    @unlink($stateDir . '/thebrain-note-media-error.json');

    echo "TheBrain Note media materialized.\n";
    echo "Pages with Note media: {$pagesWithMedia}\n";
    echo "Images copied: " . count($current) . "\n";
    echo "Manifest: {$manifestFile}\n";
    exit(0);

} catch (Throwable $e) {
    fwrite(STDERR, "TheBrain Note media step failed: " . $e->getMessage() . "\n");
    exit(1);
}
