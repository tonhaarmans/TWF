<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// TLF API responses must always remain valid JSON, even when PHP is configured
// to display warnings/notices as HTML (common in local Laragon setups).
ini_set('display_errors', '0');
ini_set('html_errors', '0');
error_reporting(E_ALL);

$GLOBALS['rp_response_sent'] = false;

set_exception_handler(function (Throwable $e): void {
    if (($GLOBALS['rp_response_sent'] ?? false) === true) return;
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo json_encode([
        'ok' => false,
        'error' => 'TLF backend error: ' . $e->getMessage(),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
});

$engineRoot = dirname(__DIR__);
require_once __DIR__.'/build-freshness.php';
require_once __DIR__.'/build-reliability.php';
require_once __DIR__.'/inspector-preview-lib.php';
require_once $engineRoot . '/app/core/TlfPaths.php';
require_once $engineRoot . '/app/core/WebsiteWorkspace.php';
$projectsRoot = TlfPaths::projectsRoot($engineRoot);
$currentFile = TlfPaths::currentProjectFile($engineRoot);
require_once __DIR__ . '/spreadsheet-lib.php';
require_once __DIR__ . '/spreadsheet-transaction.php';
require_once __DIR__ . '/document-lib.php';
require_once __DIR__ . '/text-source-lib.php';
require_once __DIR__ . '/document-hero-lib.php';
require_once __DIR__ . '/favicon-lib.php';
require_once __DIR__ . '/media-lib.php';
require_once $engineRoot . '/app/core/MaterialsArchive.php';
require_once __DIR__ . '/gallery-lib.php';
require_once __DIR__ . '/pages-lib.php';
require_once __DIR__ . '/multilingual-lib.php';
require_once __DIR__ . '/project-reset-lib.php';
require_once __DIR__ . '/theme-gallery/registry.php';
require_once __DIR__ . '/theme-gallery/compatibility.php';
require_once $engineRoot . '/app/core/ThemeContract.php';
require_once $engineRoot . '/app/core/NavigationContract.php';
require_once $engineRoot . '/app/core/MetadataSeoContract.php';

function respond(array $data, int $status = 200) {
    if(isset($GLOBALS['qaJob']))$GLOBALS['qaReply']=$data;
    $GLOBALS['rp_response_sent'] = true;
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function body_json(): array {
    if(isset($GLOBALS['qaInput']))return $GLOBALS['qaInput'];
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') return [];
    $data = json_decode($raw, true);
    if (!is_array($data)) respond(['ok'=>false,'error'=>'Invalid JSON body.'], 400);
    return $data;
}

function read_json_file(string $file): ?array {
    if (!is_file($file)) return null;
    $raw = @file_get_contents($file);
    if ($raw === false) return null;
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}


function theme_capability_configuration(string $engineRoot, string $themeId): array {
    $themeId = trim($themeId);
    if ($themeId === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $themeId)) return [];
    $file = $engineRoot . DIRECTORY_SEPARATOR . 'themes' . DIRECTORY_SEPARATOR . $themeId . DIRECTORY_SEPARATOR . 'capabilities.php';
    if (!is_file($file)) return [];
    try { $data = require $file; } catch (Throwable $e) { return []; }
    if (!is_array($data)) return [];
    $out = [];
    foreach ($data as $key => $def) {
        if (!is_string($key) || !is_array($def)) continue;
        $type = (string)($def['type'] ?? 'select');
        if (($themeId === 'modern-business' && in_array($type, ['color','number','text'], true) || in_array($themeId, ['paper','shop'], true) && $type === 'color')) {
            $out[$key] = ['group'=>(string)($def['group'] ?? 'General'), 'label'=>(string)($def['label'] ?? $key), 'description'=>(string)($def['description'] ?? ''), 'type'=>$type, 'default'=>$def['default'] ?? ''];
            if ($type === 'number') { $out[$key]['min'] = $def['min']; $out[$key]['max'] = $def['max']; }
            continue;
        }
        if ($type !== 'select') continue;
        $options = [];
        foreach (($def['options'] ?? []) as $value => $label) {
            if (is_int($value)) { $value = (string)$label; }
            $value = trim((string)$value); $label = trim((string)$label);
            if ($value !== '') $options[$value] = $label !== '' ? $label : $value;
        }
        if (!$options) continue;
        $default = (string)($def['default'] ?? array_key_first($options));
        if (!array_key_exists($default, $options)) $default = (string)array_key_first($options);
        $out[$key] = [
            'group'=>(string)($def['group'] ?? 'General'),
            'label'=>(string)($def['label'] ?? $key),
            'description'=>(string)($def['description'] ?? ''),
            'type'=>'select','options'=>$options,'default'=>$default,
        ];
    }
    return $out;
}

function project_theme_capability_values(array $project, string $themeId): array {
    $cfg = read_json_file($project['root'] . DIRECTORY_SEPARATOR . 'project.json') ?: [];
    $settings = $cfg['theme_settings']['_capabilities'][$themeId] ?? [];
    $legacy = $cfg['theme_settings'][$themeId] ?? [];
    return array_replace(is_array($legacy) ? $legacy : [], is_array($settings) ? $settings : []);
}

function installed_project_themes(string $engineRoot, string $currentTheme = ""): array {
    $themesRoot = $engineRoot . DIRECTORY_SEPARATOR . 'themes';
    if (!is_dir($themesRoot)) return [];

    $themes = [];
    foreach (scandir($themesRoot) ?: [] as $folder) {
        if ($folder === '.' || $folder === '..') continue;

        $dir = $themesRoot . DIRECTORY_SEPARATOR . $folder;
        $themeFile = $dir . DIRECTORY_SEPARATOR . 'theme.php';
        if (!is_dir($dir) || !is_file($themeFile)) continue;

        try {
            $meta = require $themeFile;
        } catch (Throwable $e) {
            continue;
        }

        if (!is_array($meta)) continue;

        $id = trim((string)($meta['id'] ?? $folder));
        if ($id === '') continue;

        // All locally installed themes are selectable; project_specific still
        // controls the theme contract, not visibility in the gallery.

        $name = trim((string)($meta['name'] ?? $id));
        $description = trim((string)($meta['description'] ?? ''));

        $themes[] = [
            'id' => $id,
            'name' => $name !== '' ? $name : $id,
            'description' => $description,
            'supportsShop' => tlf_theme_has_shop($meta),
            ...tlf_gallery_public($engineRoot, $folder, $meta),
        ];
    }

    usort($themes, function(array $a, array $b): int {
        // Default first; other themes remain alphabetical.
        return (($b['id'] === 'default') <=> ($a['id'] === 'default')) ?: strcasecmp($a['name'], $b['name']);
    });

    return $themes;
}

function theme_media_library_data(string $engineRoot, string $themeId): array {
    $themeId = trim($themeId);
    if ($themeId === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $themeId)) {
        throw new RuntimeException('Invalid theme id.');
    }

    $themeRoot = $engineRoot . DIRECTORY_SEPARATOR . 'themes' . DIRECTORY_SEPARATOR . $themeId;
    if (!is_dir($themeRoot)) {
        throw new RuntimeException('Theme not found: ' . $themeId);
    }

    $manifestFile = $themeRoot . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . 'media-library.json';
    $guidelinesFile = $themeRoot . DIRECTORY_SEPARATOR . 'IMAGE-GUIDELINES.txt';
    $aliases = [];

    if (is_file($manifestFile)) {
        $manifest = read_json_file($manifestFile);
        if (!$manifest) throw new RuntimeException('Theme Media Library manifest is invalid.');

        $declared = is_array($manifest['aliases'] ?? null) ? $manifest['aliases'] : [];
        foreach ($declared as $alias => $entry) {
            if (!is_array($entry)) continue;
            $alias = trim((string)$alias);
            if ($alias === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $alias)) continue;

            $file = ltrim(str_replace('\\', '/', trim((string)($entry['file'] ?? ''))), '/');
            if ($file === '' || str_contains($file, '..')) continue;

            $full = $themeRoot . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR
                . str_replace('/', DIRECTORY_SEPARATOR, $file);
            $exists = is_file($full);

            $aliases[] = [
                'path' => 'media/'.$file,
                'alias' => $alias,
                'label' => trim((string)($entry['label'] ?? $alias)),
                'file' => $file,
                'exists' => $exists,
                'reference' => '@' . strtolower($themeId) . '/' . strtolower($alias),
                'previewUrl' => $exists
                    ? '/api.php?action=theme-media-preview&theme=' . rawurlencode($themeId) . '&alias=' . rawurlencode($alias)
                    : '',
            ];
        }
    }

    $seen=array_column($aliases,'path');
    foreach(['assets/images','media'] as $folder){
        $directory=$themeRoot.'/'.$folder;
        if(!is_dir($directory))continue;
        foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory,FilesystemIterator::SKIP_DOTS)) as $item){
            if(!$item->isFile())continue;
            $relative=str_replace('\\','/',substr($item->getPathname(),strlen($themeRoot)+1));
            if(in_array($relative,$seen,true) || str_contains($relative,'/preview/') || !preg_match('/\.(png|jpe?g|gif|webp|svg)$/i',$relative))continue;
            $alias='asset-'.substr(hash('sha256',$relative),0,16);
            $aliases[]=['alias'=>$alias,'label'=>ucwords(str_replace(['-','_'],' ',pathinfo($relative,PATHINFO_FILENAME))),'file'=>$relative,'path'=>$relative,'exists'=>true,'reference'=>'','previewUrl'=>'api.php?action=theme-media-preview&theme='.rawurlencode($themeId).'&alias='.$alias];
        }
    }
    $heroes=[
        'atlas'=>'media/atlas-fallback.jpg',
        'paper'=>'assets/images/paper-fallback-hero.jpg',
        'beautiful-jekyll'=>'assets/images/beautiful-jekyll-fallback-hero.jpg',
        'modern-business'=>'assets/images/modern-business-fallback.svg',
        'blowfish'=>'assets/images/blowfish-preview.jpg',
    ];
    foreach($aliases as &$image){
        $image['selectable']=true;
        $image['role']=($image['path']===($heroes[$themeId]??''))?'Default hero':(str_contains($image['path'],'fallback')||str_contains($image['path'],'/slides/')?'Hero image':'Theme image');
    }
    unset($image);
    usort($aliases,fn($a,$b)=>strcmp(($a['role']==='Default hero'?'0':($a['role']==='Hero image'?'1':'2')).$a['label'],($b['role']==='Default hero'?'0':($b['role']==='Hero image'?'1':'2')).$b['label']));
    $guidelines = '';
    if (is_file($guidelinesFile)) {
        $guidelines = trim((string)@file_get_contents($guidelinesFile));
    }

    return [
        'theme' => $themeId,
        'hasManifest' => is_file($manifestFile),
        'defaultHero' => $heroes[$themeId]??'',
        'aliases' => $aliases,
        'guidelines' => $guidelines,
    ];
}

function theme_media_preview_file(string $engineRoot, string $themeId, string $alias): array {
    $library = theme_media_library_data($engineRoot, $themeId);
    foreach ($library['aliases'] as $item) {
        if (strcasecmp((string)$item['alias'], $alias) !== 0 || empty($item['exists'])) continue;
        $file = (string)$item['path'];
        $themeRoot=realpath($engineRoot.'/themes/'.$themeId);
        $full=realpath($themeRoot.'/'.str_replace('/',DIRECTORY_SEPARATOR,$file));
        if($themeRoot===false || $full===false || !str_starts_with($full,$themeRoot.DIRECTORY_SEPARATOR))throw new RuntimeException('Invalid theme image path.');
        return ['path'=>$full, 'file'=>$file];
    }
    throw new RuntimeException('Theme media image not found.');
}

function project_source(array $cfg, string $dir): string {
    if (!empty($cfg['content_source'])) {
        $raw = strtolower((string)$cfg['content_source']);
        if ($raw === 'thebrain') return 'TheBrain';
        if ($raw === 'spreadsheet') return 'Spreadsheet';
        if ($raw === 'document') return 'Office document';
        if ($raw === 'markdown') return 'Markdown';
        if ($raw === 'opml') return 'OPML';
        if ($raw === 'blank') return 'Blank project';
        if (in_array($raw, ['rpjson','rp-json','json'], true)) return 'RP JSON';
        if (in_array($raw, ['native','graph'], true)) return 'graph.json';
        return (string)$cfg['content_source'];
    }
    if (is_file($dir . '/brain/raw/thoughts.json')) return 'TheBrain';
    if (is_file($dir . '/graph.json')) return 'graph.json';
    return 'graph.json';
}

function get_projects(string $projectsRoot): array {
    if (!is_dir($projectsRoot)) return [];
    $hidden = ['NativeGraphPOC','TheBrainGraphPOC','SpreadsheetPOC','test','TLFThemePreview','tlf-documentation'];
    $items = [];

    foreach (scandir($projectsRoot) ?: [] as $name) {
        if ($name === '.' || $name === '..') continue;
        $dir = $projectsRoot . DIRECTORY_SEPARATOR . $name;
        if (!is_dir($dir)) continue;

        $cfg = read_json_file($dir . DIRECTORY_SEPARATOR . 'project.json');
        if (!$cfg) continue;
        if ((string)($cfg['project_id'] ?? '') !== $name) continue;

        $type = (string)($cfg['project_type'] ?? 'legacy');
        $displayName = trim((string)($cfg['name'] ?? $name));
        if (in_array($name, $hidden, true)) continue;

        // Theme Preview projects are disposable internal clones and must never
        // appear as normal Factory projects. Also hides preview clones created
        // by older builds under a different folder/project id.
        if (
            preg_match('/(?:\\s+—\\s+|\\s+-\\s+)Theme Preview$/iu', $displayName)
            || preg_match('/(?:[-_])ThemePreview$/i', $name)
        ) continue;

        if (preg_match('/(^|[-_\s])(poc|test|internal|development)([-_\s]|$)/i', $type)) continue;

        // Existing projects acquire a local archive when writable; do not hide read-only projects.
        try { MaterialsArchive::ensure($dir); } catch (RuntimeException $e) { error_log($e->getMessage()); }
        $port = 8787;
        if (isset($cfg['preview']['port']) && is_numeric($cfg['preview']['port'])) {
            $port = (int)$cfg['preview']['port'];
        }

        $items[] = [
            'id' => $name,
            'name' => (string)($cfg['name'] ?? $name),
            'theme' => (string)($cfg['theme'] ?? 'default'),
            'type' => $type,
            'source' => project_source($cfg, $dir),
            'port' => $port,
            'root' => $dir,
        ];
    }

    usort($items, fn($a,$b) => strcasecmp($a['name'], $b['name']));
    return $items;
}

function current_id(string $currentFile): string {
    if (!is_file($currentFile)) return '';
    return trim((string)@file_get_contents($currentFile));
}

function set_current_id(string $currentFile, string $id): void {
    file_put_contents($currentFile, $id . PHP_EOL, LOCK_EX);
}

function find_project(array $projects, string $id): ?array {
    foreach ($projects as $p) if ($p['id'] === $id) return $p;
    return null;
}



/**
 * RP 0.9s — permanent cleanup of a retired TheBrain export.
 * This deliberately bypasses the Windows Recycle Bin.
 */

function rp_spreadsheet_media_rel(string $path): string {
    $path = str_replace('\\', '/', trim($path));
    $path = preg_replace('~/+~', '/', $path) ?? $path;
    $path = ltrim($path, '/');
    if ($path === '' || str_contains($path, '..')) throw new RuntimeException('Unsafe Spreadsheet media path.');
    return $path;
}

function rp_spreadsheet_media_files(string $root): array {
    $out = [];
    if (!is_dir($root)) return $out;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $item) {
        if (!$item->isFile()) continue;
        $full = str_replace('\\', '/', $item->getPathname());
        $base = rtrim(str_replace('\\', '/', $root), '/');
        if (!str_starts_with($full, $base . '/')) continue;
        $rel = substr($full, strlen($base) + 1);
        $out[strtolower($rel)] = true;
    }
    return $out;
}

function rp_spreadsheet_uploaded_media(string $field='spreadsheetMedia', string $pathsField='spreadsheetMediaPaths'): array {
    if (!isset($_FILES[$field]) || !is_array($_FILES[$field])) return [];
    $files = $_FILES[$field];
    $names = is_array($files['name'] ?? null) ? $files['name'] : [];
    $tmpNames = is_array($files['tmp_name'] ?? null) ? $files['tmp_name'] : [];
    $errors = is_array($files['error'] ?? null) ? $files['error'] : [];
    $pathsRaw = (string)($_POST[$pathsField] ?? '[]');
    $paths = json_decode($pathsRaw, true);
    if (!is_array($paths)) $paths = [];

    $allowed = ['png','jpg','jpeg','gif','webp','svg','avif'];
    $out = [];
    foreach ($names as $i => $name) {
        $error = (int)($errors[$i] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_NO_FILE) continue;
        if ($error !== UPLOAD_ERR_OK) throw new RuntimeException('A Spreadsheet media file could not be uploaded.');
        $tmp = (string)($tmpNames[$i] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) throw new RuntimeException('A Spreadsheet media upload is invalid.');
        $rel = rp_spreadsheet_media_rel((string)($paths[$i] ?? basename((string)$name)));
        $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
        if (!in_array($ext, $allowed, true)) continue; // Ignore non-image files from a selected folder.
        $out[] = ['tmp'=>$tmp, 'rel'=>$rel];
    }
    return $out;
}

function rp_stage_spreadsheet_media(array $uploads, string $stageRoot): array {
    if (is_dir($stageRoot)) rp_remove_tree_permanently($stageRoot);
    if (!mkdir($stageRoot, 0775, true) && !is_dir($stageRoot)) throw new RuntimeException('Could not create Spreadsheet media staging folder.');
    $manifest = [];
    foreach ($uploads as $upload) {
        $rel = rp_spreadsheet_media_rel((string)$upload['rel']);
        $dest = $stageRoot . '/' . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        $dir = dirname($dest);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) throw new RuntimeException('Could not create Spreadsheet media subfolder.');
        if (!move_uploaded_file((string)$upload['tmp'], $dest)) throw new RuntimeException('Could not store Spreadsheet media: ' . $rel);
        $manifest[strtolower($rel)] = true;
    }
    return $manifest;
}

function rp_remove_tree_permanently(string $path): void {
    if (!file_exists($path) && !is_link($path)) return;

    if (is_dir($path) && !is_link($path)) {
        $items = scandir($path);
        if ($items === false) throw new RuntimeException('Could not read old TheBrain export safety copy.');
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            rp_remove_tree_permanently($path . DIRECTORY_SEPARATOR . $item);
        }
        if (!@rmdir($path)) throw new RuntimeException('Could not remove old TheBrain export safety folder.');
        return;
    }

    if (!@unlink($path)) throw new RuntimeException('Could not remove an old TheBrain export file.');
}

function rp_directory_has_entries(string $path): bool {
    if (!is_dir($path)) return false;
    $items = scandir($path);
    if ($items === false) throw new RuntimeException('Could not read TheBrain export folder.');
    foreach ($items as $item) {
        if ($item !== '.' && $item !== '..') return true;
    }
    return false;
}

/**
 * RP JSON Source
 * A canonical RP JSON file is already in RP's normalized graph format.
 * It is validated and copied into the project; no mapping or source conversion is performed.
 */
function rp_validate_canonical_graph(array $graph): array {
    if (!array_key_exists('nodes', $graph) || !is_array($graph['nodes'])) {
        throw new RuntimeException('Canonical RP JSON requires a top-level "nodes" array.');
    }
    if (!array_key_exists('relations', $graph) || !is_array($graph['relations'])) {
        throw new RuntimeException('Canonical RP JSON requires a top-level "relations" array.');
    }

    $nodes = $graph['nodes'];
    $relations = $graph['relations'];
    $ids = [];
    $warnings = [];
    $homeCount = 0;

    foreach ($nodes as $i => $node) {
        if (!is_array($node)) {
            throw new RuntimeException('Node ' . ($i + 1) . ' is not an object.');
        }
        $id = trim((string)($node['id'] ?? ''));
        if ($id === '') {
            throw new RuntimeException('Node ' . ($i + 1) . ' has no id.');
        }
        if (isset($ids[$id])) {
            throw new RuntimeException('Duplicate node id: ' . $id);
        }
        $ids[$id] = true;

        $title = trim((string)($node['title'] ?? $node['name'] ?? ''));
        if ($title === '') $warnings[] = 'Node "' . $id . '" has no title.';
        if (!empty($node['home'])) $homeCount++;
    }

    foreach ($relations as $i => $rel) {
        if (!is_array($rel)) {
            throw new RuntimeException('Relation ' . ($i + 1) . ' is not an object.');
        }
        $from = trim((string)($rel['from'] ?? ''));
        $to = trim((string)($rel['to'] ?? ''));
        $type = strtolower(trim((string)($rel['type'] ?? '')));

        if ($from === '' || $to === '') {
            throw new RuntimeException('Relation ' . ($i + 1) . ' requires both "from" and "to".');
        }
        if (!isset($ids[$from])) {
            throw new RuntimeException('Relation ' . ($i + 1) . ' refers to missing node "' . $from . '".');
        }
        if (!isset($ids[$to])) {
            throw new RuntimeException('Relation ' . ($i + 1) . ' refers to missing node "' . $to . '".');
        }
        if (!in_array($type, ['child','jump'], true)) {
            throw new RuntimeException('Relation ' . ($i + 1) . ' has unsupported type "' . ($type !== '' ? $type : '(empty)') . '". Canonical RP JSON currently supports child and jump.');
        }
    }

    if (count($nodes) > 0 && $homeCount === 0) {
        $warnings[] = 'No node is marked as the homepage. Preflight may require a homepage before publishing.';
    } elseif ($homeCount > 1) {
        $warnings[] = $homeCount . ' nodes are marked as home. Preflight will determine whether the project can be published.';
    }

    return [
        'nodes'=>count($nodes),
        'relations'=>count($relations),
        'warnings'=>array_values(array_unique($warnings)),
    ];
}

function rp_json_source_state(array $p): array {
    $state = read_json_file($p['root'] . '/storage/rp/rpjson-source.json') ?: [];
    $graph = $p['root'] . DIRECTORY_SEPARATOR . 'graph.json';
    $path = trim((string)($state['path'] ?? ''));
    $ready = is_file($graph) && $path !== '' && is_file($path);
    return [
        'ready'=>$ready,
        'path'=>$path !== '' ? $path : ($p['root'] . '/source'),
        'status'=>(string)($state['status'] ?? ($ready ? 'success' : 'idle')),
        'message'=>(string)($state['message'] ?? ($ready ? 'Canonical RP JSON is active as graph.json.' : 'Choose a canonical RP JSON file.')),
        'finishedAt'=>(string)($state['finishedAt'] ?? ''),
    ];
}

function rp_preserve_website_changes(array $p): void {
    require_once dirname(__DIR__) . '/app/core/WebsiteWorkspace.php';
    try { WebsiteWorkspace::capture($p['root']); }
    catch (Throwable $e) { respond(['ok'=>false,'error'=>$e->getMessage()],400); }
}

function rp_invalidate_after_source_change(array $p): void {
    $stateDir = $p['root'] . '/storage/rp';
    if (!is_dir($stateDir)) @mkdir($stateDir, 0775, true);
    file_put_contents($stateDir . '/build-state.txt', 'source-changed' . PHP_EOL, LOCK_EX);
    @unlink($stateDir . '/preflight-state.json');
    @unlink($stateDir . '/preview-state.txt');
    @unlink($stateDir . '/local-production-state.txt');
    rp_preserve_website_changes($p);
    @unlink($stateDir . '/publish-state.json');
}

function rp_activate_json_source_upload(array $p, array $upload): array {
    if ((int)($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('RP JSON upload failed.');
    }

    $originalName = basename((string)($upload['name'] ?? 'source.json'));
    if (strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) !== 'json') {
        throw new RuntimeException('RP JSON Source requires a .json file.');
    }

    $tmpName = (string)($upload['tmp_name'] ?? '');
    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        throw new RuntimeException('The uploaded RP JSON file is invalid.');
    }

    $raw = @file_get_contents($tmpName);
    if ($raw === false || trim($raw) === '') {
        throw new RuntimeException('The RP JSON file is empty or could not be read.');
    }

    try {
        $graph = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        throw new RuntimeException('The file is not valid JSON: ' . $e->getMessage());
    }
    if (!is_array($graph)) {
        throw new RuntimeException('Canonical RP JSON must contain a JSON object at the top level.');
    }

    $summary = rp_validate_canonical_graph($graph);

    $sourceDir = $p['root'] . '/source';
    $stateDir = $p['root'] . '/storage/rp';
    foreach ([$sourceDir,$stateDir] as $dir) {
        if (!is_dir($dir) && !mkdir($dir,0775,true) && !is_dir($dir)) {
            throw new RuntimeException('Could not create RP JSON Source storage.');
        }
    }

    $backupDir = $stateDir . '/rpjson-backups/' . date('Ymd-His');
    $currentState = read_json_file($stateDir . '/rpjson-source.json') ?: [];
    $oldSource = trim((string)($currentState['path'] ?? ''));

    if (is_file($p['root'] . '/graph.json') || ($oldSource !== '' && is_file($oldSource))) {
        if (!is_dir($backupDir) && !mkdir($backupDir,0775,true) && !is_dir($backupDir)) {
            throw new RuntimeException('Could not create RP JSON backup folder.');
        }
        if (is_file($p['root'] . '/graph.json')) {
            if (!copy($p['root'] . '/graph.json', $backupDir . '/graph.json')) {
                throw new RuntimeException('Could not back up the previous graph.json.');
            }
        }
        if ($oldSource !== '' && is_file($oldSource)) {
            @copy($oldSource, $backupDir . '/' . basename($oldSource));
        }
    }

    $managed = $sourceDir . '/' . $originalName;
    foreach (glob($sourceDir . '/*.json') ?: [] as $existing) {
        if (!is_file($existing) || $existing === $managed) continue;
        if (!is_dir($backupDir) && !mkdir($backupDir,0775,true) && !is_dir($backupDir)) {
            throw new RuntimeException('Could not create RP JSON backup folder.');
        }
        @rename($existing, $backupDir . '/' . basename($existing));
    }
    if (is_file($managed)) {
        if (!is_dir($backupDir) && !mkdir($backupDir,0775,true) && !is_dir($backupDir)) {
            throw new RuntimeException('Could not create RP JSON backup folder.');
        }
        @rename($managed, $backupDir . '/' . basename($managed));
    }

    $incoming = $sourceDir . '/.incoming-' . bin2hex(random_bytes(4)) . '.json';
    if (!move_uploaded_file($tmpName, $incoming)) {
        throw new RuntimeException('Could not store the uploaded RP JSON file.');
    }

    $canonicalJson = json_encode(
        $graph,
        JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR
    ) . PHP_EOL;
    $graphTmp = $p['root'] . '/graph.json.rpjson-new';
    if (file_put_contents($graphTmp, $canonicalJson, LOCK_EX) === false) {
        @unlink($incoming);
        throw new RuntimeException('Could not write the validated graph.json.');
    }

    if (!rename($incoming, $managed)) {
        @unlink($graphTmp);
        throw new RuntimeException('Could not activate the RP JSON source file.');
    }
    if (!rename($graphTmp, $p['root'] . '/graph.json')) {
        throw new RuntimeException('Could not activate the validated graph.json.');
    }

    $message = 'RP JSON validated: ' . $summary['nodes'] . ' nodes, ' . $summary['relations'] . ' relations.';
    $state = [
        'status'=>'success',
        'message'=>$message,
        'finishedAt'=>date(DATE_ATOM),
        'path'=>$managed,
        'sourceName'=>$originalName,
        'summary'=>['nodes'=>$summary['nodes'],'relations'=>$summary['relations']],
        'warnings'=>$summary['warnings'],
    ];
    file_put_contents(
        $stateDir . '/rpjson-source.json',
        json_encode($state,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE) . PHP_EOL,
        LOCK_EX
    );

    rp_invalidate_after_source_change($p);

    return [
        'message'=>$message,
        'summary'=>$state['summary'],
        'warnings'=>$summary['warnings'],
        'path'=>$managed,
    ];
}

function office_source_path(string $root, string $path): string {
    $normalized = str_replace('\\', '/', $path);
    if (preg_match('~^source/[^/]+\.(docx|odt)$~i', $normalized)) {
        return $root.'/'.$normalized;
    }
    // Older copies recorded the full path to their managed Office source.
    if (preg_match('~/source/(document\.(docx|odt))$~i', $normalized, $match)) {
        $local = $root.'/source/'.$match[1];
        if (is_file($local)) return $local;
    }
    return $path;
}

function source_state(array $p): array {
    if(in_array($p['source'],['Markdown','OPML'],true)){
        $state=read_json_file($p['root'].'/storage/rp/text-source.json')?:[];
        $ready=is_file($p['root'].'/graph.json') && is_dir($p['root'].'/source/text-source');
        return ['ready'=>$ready,'path'=>$p['root'].'/source/text-source','status'=>$ready?'success':'idle','message'=>$state['message']??'Choose a source file.','finishedAt'=>$state['finishedAt']??'','warnings'=>$state['warnings']??[]];
    }
    if ($p['source'] === 'Office document') {
        $state=read_json_file($p['root'].'/storage/rp/document-source.json') ?: [];
        $cfg=read_json_file($p['root'].'/project.json')?:[];
        if(!empty($cfg['multilingual_documents'])){try{foreach($cfg['multilingual_documents'] as $lang)tlf_multilingual_file($p['root'],(string)($lang['file']??''));$ready=is_file($p['root'].'/graph.json');$message='Configured document languages: '.implode(', ',array_keys($cfg['multilingual_documents'])).'. Build includes all languages.';}catch(Throwable $e){$ready=false;$message=$e->getMessage();}return ['ready'=>$ready,'path'=>$p['root'].'/source','status'=>$ready?'success':'idle','message'=>$message,'finishedAt'=>(string)($state['finishedAt']??''),'warnings'=>[]];}
        $path=office_source_path($p['root'],(string)($state['path']??''));
        $ready=is_file($p['root'].'/graph.json') && $path!=='' && is_file($path);
        return ['ready'=>$ready,'path'=>$path,'status'=>$ready?'success':'idle',
            'message'=>(string)($state['message']??'Choose a DOCX or ODT document.'),
            'finishedAt'=>(string)($state['finishedAt']??''),'warnings'=>$state['warnings']??[]];
    }
    if ($p['source'] === 'RP JSON') {
        return rp_json_source_state($p);
    }
    if ($p['source'] === 'Spreadsheet') {
        $state = read_json_file($p['root'] . '/storage/rp/spreadsheet-source.json') ?: [];
        $graph = $p['root'] . DIRECTORY_SEPARATOR . 'graph.json';
        $path = trim((string)($state['path'] ?? ''));
        $ready = is_file($graph) && $path !== '' && is_file($path);
        return [
            'ready'=>$ready,
            'path'=>$path !== '' ? $path : ($p['root'] . '/source'),
            'status'=>(string)($state['status'] ?? ($ready ? 'success' : 'idle')),
            'message'=>(string)($state['message'] ?? ($ready ? 'Spreadsheet imported.' : 'Choose a spreadsheet source.')),
            'warnings'=>$state['warnings']??[],
            'finishedAt'=>(string)($state['finishedAt'] ?? '')
        ];
    }
    if ($p['source'] !== 'TheBrain') {
        $graph = $p['root'] . DIRECTORY_SEPARATOR . 'graph.json';
        $ready = is_file($graph);
        return [
            'ready'=>$ready,
            'path'=>$graph,
            'status'=>'idle',
            'message'=>$ready ? 'graph.json is the direct project source.' : 'graph.json is missing.',
            'finishedAt'=>''
        ];
    }

    $export = $p['root'] . '/brain/export';
    $thoughts = $export . '/thoughts.json';
    $links = $export . '/links.json';
    $ready = is_file($thoughts) && is_file($links);
    $file = $p['root'] . '/storage/rp/source-sync-state.json';
    $data = read_json_file($file) ?: [];
    return [
        'ready'=>$ready, 'path'=>$export,
        'status'=>(string)($data['status'] ?? 'idle'),
        'message'=>(string)($data['message'] ?? ($ready ? 'TheBrain export found.' : 'Expected thoughts.json and links.json in brain/export.')),
        'finishedAt'=>(string)($data['finishedAt'] ?? '')
    ];
}

function write_source_state(array $p, array $data): void {
    $dir=$p['root'].'/storage/rp'; if(!is_dir($dir)) mkdir($dir,0777,true);
    $file=$dir.'/source-sync-state.json'; $tmp=$file.'.tmp';
    file_put_contents($tmp,json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE),LOCK_EX);
    @rename($tmp,$file);
}


function rp_content_conflict_data(array $p): ?array {
    $file=$p['root'].'/CONTENT-SYNC-CONFLICTS.json';
    $report=read_json_file($file);
    if(!$report || (string)($report['status']??'')!=='conflict') return null;
    $items=is_array($report['conflicts']??null)?$report['conflicts']:[];
    if(!$items) return null;
    $out=[];
    foreach($items as $c){
        if(!is_array($c)) continue;
        $out[]=[
            'id'=>(string)($c['id']??''),
            'title'=>(string)($c['title']??''),
            'url'=>(string)($c['url']??''),
            'sourceContent'=>array_key_exists('sourceContent',$c)?(string)$c['sourceContent']:null,
            'editableContent'=>array_key_exists('editableContent',$c)?(string)$c['editableContent']:null,
            'detailsReady'=>array_key_exists('sourceContent',$c)&&array_key_exists('editableContent',$c),
        ];
    }
    return $out ? ['detectedAt'=>(string)($report['detectedAt']??''),'conflicts'=>$out] : null;
}

function rp_project_editable_root(array $p): ?string {
    $cfg=read_json_file($p['root'].'/project.json') ?: [];
    $migration=is_array($cfg['migration']??null)?$cfg['migration']:[];
    if(empty($migration['sourceReadOnly'])) return null;
    $root=rtrim(str_replace('\\','/',trim((string)($migration['sourceRoot']??''))),'/');
    return $root!==''&&is_dir($root)?$root:null;
}

function rp_editable_file_for_url(array $p,string $url): ?string {
    $root=rp_project_editable_root($p); if($root===null) return null;
    $path=trim((string)(parse_url($url,PHP_URL_PATH)??$url),'/');
    $file=$path===''?$root.'/index.html':$root.'/'.$path.'/index.html';
    return is_file($file)?$file:null;
}

function rp_content_hash(string $content): string {
    return hash('sha256',str_replace(["\r\n","\r"],"\n",trim($content)));
}

function rp_replace_marker_content(string $file,string $content): void {
    $html=(string)@file_get_contents($file);
    if($html==='') throw new RuntimeException('Editable page could not be read.');
    $pattern='~(<!--\\s*RP:CONTENT-START\\s*-->)(.*?)(<!--\\s*RP:CONTENT-END\\s*-->)~is';
    if(!preg_match($pattern,$html)) throw new RuntimeException('Editable page has no RP content markers; RP will not overwrite it.');
    $replacement='$1'."\n".trim($content)."\n".'$3';
    $new=preg_replace_callback($pattern,static fn($m)=>$m[1]."\n".trim($content)."\n".$m[3],$html,1,$count);
    if($new===null||$count!==1) throw new RuntimeException('Editable page content markers could not be updated safely.');
    $tmp=$file.'.rp-conflict.tmp';
    if(file_put_contents($tmp,$new,LOCK_EX)===false) throw new RuntimeException('Could not stage editable page update.');
    if(!@rename($tmp,$file)){@unlink($tmp);throw new RuntimeException('Could not activate editable page update.');}
}

function rp_save_content_sync_state(string $projectRoot,array $state): void {
    $file=$projectRoot.'/storage/rp/content-sync-state.json';$dir=dirname($file);
    if(!is_dir($dir)&&!@mkdir($dir,0777,true)&&!is_dir($dir)) throw new RuntimeException('Could not create content sync state folder.');
    $state['schemaVersion']='2.0';$state['updatedAt']=date(DATE_ATOM);
    $tmp=$file.'.tmp';
    if(file_put_contents($tmp,json_encode($state,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n",LOCK_EX)===false) throw new RuntimeException('Could not stage content sync state.');
    if(!@rename($tmp,$file)){@unlink($tmp);throw new RuntimeException('Could not activate content sync state.');}
}


function rp_count_files_recursive(string $dir): int {
    if (!is_dir($dir)) return 0;
    $count = 0;
    try {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($it as $file) if ($file->isFile()) $count++;
    } catch (Throwable $e) {
        return 0;
    }
    return $count;
}

function import_report_data(array $p): array {
    if ($p['source'] !== 'TheBrain') {
        throw new RuntimeException('Import report is currently available for TheBrain sources.');
    }

    $syncState = read_json_file($p['root'] . '/storage/rp/source-sync-state.json') ?: [];
    if ((string)($syncState['status'] ?? '') !== 'success') {
        throw new RuntimeException('Run “Update website content” successfully before opening the import report.');
    }

    $graph = read_json_file($p['root'] . '/graph.json') ?: [];
    $syncReport = read_json_file($p['root'] . '/GRAPH-SYNC-REPORT.json') ?: [];

    $nodes = is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [];
    $relations = is_array($graph['relations'] ?? null) ? $graph['relations'] : [];
    $summary = is_array($syncReport['summary'] ?? null) ? $syncReport['summary'] : [];

    $mode = trim((string)($syncReport['brainMode'] ?? ($graph['source']['mode'] ?? '')));
    if ($mode === 'content-only') $modeLabel = 'Standard Brain';
    elseif ($mode === 'rp-aware') $modeLabel = 'Brain with publishing settings';
    else $modeLabel = $mode !== '' ? $mode : 'TheBrain';

    $homeTitle = '';
    $homeId = '';
    foreach ($nodes as $node) {
        if (!is_array($node)) continue;
        if (!empty($node['home']) && (string)($node['url'] ?? '') === '/') {
            $homeTitle = trim((string)($node['title'] ?? $node['name'] ?? ''));
            $homeId = trim((string)($node['id'] ?? ''));
            break;
        }
    }

    $removedIds = is_array($syncReport['removedNodeIds'] ?? null) ? $syncReport['removedNodeIds'] : [];
    $mediaCount = rp_count_files_recursive($p['root'] . '/media');

    // Recommendations are advisory only. They describe source characteristics
    // that may matter on a website; RP never writes these changes back to TheBrain.
    $recommendations = [];
    $pageCount = 0;
    $structuralCount = 0;
    $emptyPageCount = 0;
    $adminLikePages = [];
    $inChild = [];
    $outChild = [];
    $homeIdForReachability = '';

    foreach ($nodes as $node) {
        if (!is_array($node)) continue;
        $nid = trim((string)($node['id'] ?? ''));
        $title = trim((string)($node['title'] ?? $node['name'] ?? ''));
        $isPage = !empty($node['pageDefined']) && !empty($node['published']);
        if ($isPage) {
            $pageCount++;
            if (trim((string)($node['content'] ?? '')) === '') $emptyPageCount++;
            if (preg_match('/^\s*[\[\(\{]?\s*(admin|archive|temp|todo|to do|private|draft)\b/i', $title)) {
                $adminLikePages[] = $title;
            }
        } else {
            $structuralCount++;
        }
        if (!empty($node['home']) && (string)($node['url'] ?? '') === '/') $homeIdForReachability = $nid;
    }
    foreach ($relations as $rel) {
        if (!is_array($rel)) continue;
        if ((string)($rel['type'] ?? '') !== 'child') continue;
        $from = trim((string)($rel['from'] ?? ''));
        $to = trim((string)($rel['to'] ?? ''));
        if ($from !== '' && $to !== '') {
            $outChild[$from][] = $to;
            $inChild[$to][] = $from;
        }
    }

    if ($mode === 'content-only') {
        $recommendations[] = [
            'level'=>'info',
            'title'=>'Automatic homepage',
            'text'=>$homeTitle !== ''
                ? 'TWF selected “' . $homeTitle . '” as the website homepage. If you want a different homepage, you can add publishing settings later.'
                : 'RP could not describe the automatic homepage choice.'
        ];

        if ($structuralCount > 0) {
            $recommendations[] = [
                'level'=>'info',
                'title'=>'Structural Thoughts',
                'text'=>$structuralCount . ' Thought' . ($structuralCount === 1 ? ' has' : 's have') . ' no published page and are being used as structure/navigation where useful.'
            ];
        }

        if ($emptyPageCount > 0) {
            $recommendations[] = [
                'level'=>'info',
                'title'=>'Very light pages',
                'text'=>$emptyPageCount . ' published page' . ($emptyPageCount === 1 ? ' has' : 's have') . ' an empty Note body. Review these only if they look too sparse in Preview.'
            ];
        }

        if ($adminLikePages) {
            $sample = implode(', ', array_slice($adminLikePages, 0, 3));
            $recommendations[] = [
                'level'=>'attention',
                'title'=>'Internal-looking content',
                'text'=>count($adminLikePages) . ' published page' . (count($adminLikePages) === 1 ? ' looks' : 's look') . ' like internal/admin material (' . $sample . '). In a content-only Brain, a Note normally becomes a public page. Review whether this belongs on the website.'
            ];
        }

        // Find published pages that cannot be reached from the homepage by child
        // relations. Jump links may still expose them; therefore this is advice,
        // not an error.
        if ($homeIdForReachability !== '') {
            $reachable = [$homeIdForReachability=>true];
            $queue = [$homeIdForReachability];
            while ($queue) {
                $cur = array_shift($queue);
                foreach (($outChild[$cur] ?? []) as $to) {
                    if (!isset($reachable[$to])) {
                        $reachable[$to]=true;
                        $queue[]=$to;
                    }
                }
            }
            $outside = [];
            foreach ($nodes as $node) {
                if (!is_array($node) || empty($node['pageDefined']) || empty($node['published'])) continue;
                $nid = trim((string)($node['id'] ?? ''));
                if ($nid !== '' && !isset($reachable[$nid])) $outside[] = (string)($node['title'] ?? $nid);
            }
            if ($outside) {
                $recommendations[] = [
                    'level'=>'info',
                    'title'=>'Non-tree connections',
                    'text'=>count($outside) . ' published page' . (count($outside) === 1 ? ' is' : 's are') . ' connected differently from the main homepage structure. RP can still make suitable pages reachable, but Preview is the best place to judge the resulting navigation.'
                ];
            }
        }
    } else {
        $recommendations[] = [
            'level'=>'ok',
            'title'=>'Explicit publishing control',
            'text'=>'Publishing settings are present, so choices such as publication and homepage selection can be controlled explicitly.'
        ];
    }

    $notes = [];
    $sourceReadOnly = ($syncReport['sourceReadOnly'] ?? null) === true;
    if ($sourceReadOnly) {
        $notes[] = ['level'=>'ok','text'=>'The source Brain was treated as read-only; RP changed only project-owned files.'];
    }
    if ($mode === 'content-only') {
        $notes[] = ['level'=>'ok','text'=>'No extra publishing settings were found. RP used the existing Brain content and structure and made sensible website choices automatically.'];
        if ($homeTitle !== '') {
            $notes[] = ['level'=>'ok','text'=>'Current website homepage: ' . $homeTitle . '.'];
        }
    } elseif ($mode === 'rp-aware') {
        $notes[] = ['level'=>'ok','text'=>'Extra publishing settings were found and used to control how the website is published.'];
    }
    if (count($removedIds) > 0) {
        $notes[] = ['level'=>'warn','text'=>count($removedIds) . ' previously known node' . (count($removedIds) === 1 ? '' : 's') . ' were not present in this source export.'];
    }
    if ($homeTitle === '') {
        $notes[] = ['level'=>'warn','text'=>'No canonical homepage could be identified in graph.json.'];
    }
    if ($mediaCount === 0) {
        $notes[] = ['level'=>'neutral','text'=>'No project-owned media files are currently present in the project media folder.'];
    }

    return [
        'projectId'=>$p['id'],
        'projectName'=>$p['name'],
        'mode'=>$modeLabel,
        'modeCode'=>$mode,
        'sourceReadOnly'=>$sourceReadOnly,
        'syncedAt'=>(string)($syncReport['syncedAt'] ?? ($syncState['finishedAt'] ?? '')),
        'sourcePath'=>(string)($syncReport['source'] ?? ($p['root'] . '/brain/export')),
        'nodes'=>(int)($summary['nodes'] ?? count($nodes)),
        'relations'=>(int)($summary['relations'] ?? count($relations)),
        'updated'=>(int)($summary['updated'] ?? 0),
        'added'=>(int)($summary['added'] ?? 0),
        'removed'=>(int)($summary['removed'] ?? count($removedIds)),
        'mediaFiles'=>$mediaCount,
        'homepage'=>[
            'id'=>$homeId,
            'title'=>$homeTitle,
            'url'=>$homeTitle !== '' ? '/' : ''
        ],
        'notes'=>$notes,
        'recommendations'=>$recommendations,
        'technicalOutput'=>(string)($syncState['output'] ?? '')
    ];
}

function import_report_markdown(array $r): string {
    $lines = [];
    $lines[] = '# TransLucid Web Factory — Import Report';
    $lines[] = '';
    $lines[] = '- Project: ' . ($r['projectName'] ?? '');
    $lines[] = '- Source: TheBrain';
    $lines[] = '- Mode: ' . ($r['mode'] ?? '');
    $lines[] = '- Source protected: ' . (!empty($r['sourceReadOnly']) ? 'Yes' : 'Unknown');
    $lines[] = '- Last synchronized: ' . ($r['syncedAt'] ?? '');
    $lines[] = '- Source path: ' . ($r['sourcePath'] ?? '');
    $lines[] = '';
    $lines[] = '## Imported graph';
    $lines[] = '';
    $lines[] = '- Nodes: ' . ($r['nodes'] ?? 0);
    $lines[] = '- Relations: ' . ($r['relations'] ?? 0);
    $lines[] = '- Updated: ' . ($r['updated'] ?? 0);
    $lines[] = '- Added: ' . ($r['added'] ?? 0);
    $lines[] = '- Removed: ' . ($r['removed'] ?? 0);
    $lines[] = '- Project media files: ' . ($r['mediaFiles'] ?? 0);
    $lines[] = '- Homepage: ' . (($r['homepage']['title'] ?? '') !== '' ? $r['homepage']['title'] . ' (/)' : 'Not identified');
    $lines[] = '';
    $lines[] = '## Recommendations';
    $lines[] = '';
    foreach (($r['recommendations'] ?? []) as $rec) {
        if (is_array($rec)) $lines[] = '- **' . (string)($rec['title'] ?? 'Recommendation') . ':** ' . (string)($rec['text'] ?? '');
    }
    $lines[] = '';
    $lines[] = '## Automatic choices & attention points';
    $lines[] = '';
    foreach (($r['notes'] ?? []) as $note) {
        if (is_array($note)) $lines[] = '- ' . (string)($note['text'] ?? '');
    }
    $lines[] = '';
    if (trim((string)($r['technicalOutput'] ?? '')) !== '') {
        $lines[] = '## Technical import output';
        $lines[] = '';
        $lines[] = '```text';
        $lines[] = trim((string)$r['technicalOutput']);
        $lines[] = '```';
        $lines[] = '';
    }
    return implode(PHP_EOL, $lines) . PHP_EOL;
}

function publish_state(array $p): array {
    $file = $p['root'] . '/storage/rp/publish-state.json';
    $data = read_json_file($file);
    if (!$data) return ['status'=>'idle','message'=>'No publish package created yet.','buildToken'=>'','packageRoot'=>'','zipPath'=>'','finishedAt'=>''];
    return [
        'status'=>(string)($data['status'] ?? 'idle'),
        'message'=>(string)($data['message'] ?? ''),
        'buildToken'=>(string)($data['buildToken'] ?? ''),
        'packageRoot'=>(string)($data['packageRoot'] ?? ''),
        'zipPath'=>(string)($data['zipPath'] ?? ''),
        'finishedAt'=>(string)($data['finishedAt'] ?? ''),
    ];
}

function write_publish_state(array $p, array $data): void {
    $dir = $p['root'] . '/storage/rp';
    if (!is_dir($dir)) mkdir($dir, 0777, true);
    $file = $dir . '/publish-state.json';
    $tmp = $file . '.tmp';
    file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE), LOCK_EX);
    @rename($tmp, $file);
}

function build_state(array $p): array {
    $stateFile = $p['root'] . '/storage/rp/build-state.txt';
    if (is_file($stateFile)) {
        $lines = file($stateFile, FILE_IGNORE_NEW_LINES) ?: [];
        $status = strtolower(trim((string)($lines[0] ?? 'none')));
        if ($status === 'building' && ($recovery=twf_build_lock(dirname($stateFile)))) {
            if(trim((string)@file_get_contents($stateFile))!=='building'){fclose($recovery);return build_state($p);}
            @unlink(dirname($stateFile).'/build-output.txt');
            $status = 'failed';
            file_put_contents($stateFile, "failed\r\n", LOCK_EX);
            file_put_contents(dirname($stateFile).'/build-error.txt', 'Previous build was interrupted. Check the website folder and build again.', LOCK_EX);
        }
        $token = '';
        foreach ($lines as $line) {
            if (strpos($line, 'buildToken=') === 0) $token = trim(substr($line, 11));
        }
        if ($status === 'success' && !twf_build_signature_current($lines, dirname(__DIR__), (string)$p['theme'])) $status = 'stale';
        $stamp = @filemtime($stateFile) ?: null;
        return ['status'=>$status,'stamp'=>$stamp,'token'=>$token];
    }
    $dist = $p['root'] . '/dist';
    if (is_dir($dist)) {
        return ['status'=>'existing','stamp'=>(@filemtime($dist) ?: null),'token'=>''];
    }
    return ['status'=>'none','stamp'=>null,'token'=>''];
}

function build_token(array $p): string {
    $bs = build_state($p);
    if ($bs['status'] !== 'success') return '';
    // v0.7c: every successful Build gets an explicit unique token.  This avoids
    // the old one-second file-mtime collision that could make a new build look
    // identical to the previous release.
    if (($bs['token'] ?? '') !== '') return (string)$bs['token'];
    return $bs['stamp'] ? (string)$bs['stamp'] : '';
}

function preview_state(array $p): array {
    $file = $p['root'] . '/storage/rp/preview-state.txt';
    if (!is_file($file)) return ['current'=>false,'previewedAt'=>null];

    $token = '';
    $when = null;
    foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (strpos($line, 'buildToken=') === 0) $token = trim(substr($line, 11));
        if (strpos($line, 'previewedAt=') === 0) $when = trim(substr($line, 12));
    }
    $currentToken = build_token($p);
    return [
        'current' => $currentToken !== '' && $token === $currentToken,
        'previewedAt' => $when
    ];
}

// A URL-only rebuild may inherit Preview only if the generated visual files
// are equivalent. Never inherit on a missing snapshot, unreadable file or
// unexpected output change. The technical production test is always renewed.
function twf_preview_visual_hash(array $p): string {
    try {
        $root = preview_public_root($p);
        $cfg = read_json_file($p['root'].'/project.json') ?: [];
        $base = rtrim((string)($cfg['base_url'] ?? ''), '/');
        $prefix = $base !== '' ? rtrim((string)(parse_url($base, PHP_URL_PATH) ?? ''), '/') : rtrim((string)($cfg['base_path'] ?? ''), '/');
        $absolute = $base !== '' ? $base : 'http://localhost';
        $normalizeUrl = static function(string $value) use ($absolute, $prefix): string {
            if ($value === $absolute || str_starts_with($value, $absolute.'/')) {
                return 'TWF-SITE-URL:'.(substr($value, strlen($absolute)) ?: '/');
            }
            if ($prefix !== '' && ($value === $prefix || str_starts_with($value, $prefix.'/'))) {
                return substr($value, strlen($prefix)) ?: '/';
            }
            return $value;
        };
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->isLink()) return '';
            $path = $file->getPathname();
            $rel = str_replace('\\', '/', substr($path, strlen($root)+1));
            // These are generated publication metadata, not rendered website files.
            if (in_array($rel, ['robots.txt','sitemap.xml','feed/index.xml','llms.txt','llms-full.txt','data/semantic.json','search-index.json'], true)
                || preg_match('~^api/(?:index\.json|(?:pages|data|health|graph)/(?:[^/]+/)?index\.json)$~D', $rel)) continue;
            if (preg_match('~\.html?$~iD', $rel)) {
                $html = file_get_contents($path);
                if ($html === false) return '';
                // Normalize URL attributes only, not visible text or arbitrary code.
                $html = preg_replace_callback('~<[a-zA-Z][^<>]*>~s', static function($tag) use ($normalizeUrl) {
                    return preg_replace_callback('~(\s(?:href|src|action|poster|content)\s*=\s*)(["\x27])(.*?)\2~is', static function($m) use ($normalizeUrl) {
                        return $m[1].$m[2].$normalizeUrl($m[3]).$m[2];
                    }, $tag[0]);
                }, $html);
                if ($html === null) return '';
                // JSON-LD contains canonical absolute URLs; keep all other values.
                $html = preg_replace_callback('~(<script\b[^>]*type=["\x27]application/ld\+json["\x27][^>]*>)(.*?)(</script\s*>)~is', static function($m) use ($normalizeUrl) {
                    $json = preg_replace_callback('~"(?:[^"\\\\]|\\\\.)*"~s', static function($v) use ($normalizeUrl) {
                        $decoded = json_decode($v[0], true);
                        if (!is_string($decoded)) return $v[0];
                        $normalized = $normalizeUrl($decoded);
                        return $normalized === $decoded ? $v[0] : json_encode($normalized, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
                    }, $m[2]);
                    return $m[1].$json.$m[3];
                }, $html);
                if ($html === null) return '';
                $hash = hash('sha256', $html);
            } else {
                $hash = hash_file('sha256', $path);
                if ($hash === false) return '';
            }
            $files[$rel] = $hash;
        }
        if (!isset($files['index.html'])) return '';
        ksort($files, SORT_STRING);
        return hash('sha256', serialize($files));
    } catch (Throwable $e) { return ''; }
}

function twf_saved_preview_hash(array $p): string {
    if (!preview_state($p)['current']) return '';
    foreach (@file($p['root'].'/storage/rp/preview-state.txt', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('~^visualHash=([a-f0-9]{64})$~D', $line, $m)) return $m[1];
    }
    return '';
}

function set_preview_state(array $p, string $token): void {
    if ($token === '') return;
    $dir = $p['root'] . '/storage/rp';
    if (!is_dir($dir)) mkdir($dir, 0777, true);
    $text = "buildToken={$token}\r\npreviewedAt=" . date(DATE_ATOM) . "\r\n";
    $visualHash = twf_preview_visual_hash($p);
    if ($visualHash !== '') $text .= "visualHash={$visualHash}\r\n";
    file_put_contents($dir . '/preview-state.txt', $text, LOCK_EX);
}

function port_open(int $port, float $timeout = 0.15): bool {
    $errno = 0; $errstr = '';
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, $timeout);
    if (!$fp) return false;
    fclose($fp);
    return true;
}


function launch_windows_cmd_background(string $launcher): void {
    if (PHP_OS_FAMILY !== 'Windows') {
        throw new RuntimeException('This local background launcher is currently available on Windows only.');
    }
    if (!is_file($launcher)) {
        throw new RuntimeException('Background launcher is missing: ' . $launcher);
    }

    // Start RP background helpers in a clean Windows process environment.
    // This is important when the GUI itself is served by Laragon/Apache:
    // a child process must not inherit Laragon's PHP configuration or DLL paths.
    $engineRoot = dirname(__DIR__);
    $env = getenv();

    $env['PATH'] = $engineRoot . '\runtime\php;C:\Windows\System32;C:\Windows';
    $env['PHPRC'] = '';
    $env['PHP_INI_SCAN_DIR'] = '';

    // These Laragon variables are not needed by RP workers and can leak
    // host-specific runtime configuration into child processes.
    foreach (array_keys($env) as $key) {
        if (stripos((string)$key, 'LARAGON') !== false) {
            unset($env[$key]);
        }
    }

    $descriptors = [
        0 => ['file', 'NUL', 'r'],
        1 => ['file', 'NUL', 'a'],
        2 => ['file', 'NUL', 'a'],
    ];

    // START detaches immediately; proc_open supplies the sanitized environment.
    $cmd = 'cmd.exe /d /c start "" /b cmd.exe /d /c "' . str_replace('"', '""', $launcher) . '"';
    $proc = @proc_open($cmd, $descriptors, $pipes, $engineRoot, $env);

    if (!is_resource($proc)) {
        throw new RuntimeException('Could not start background helper process.');
    }

    // Do not wait for the detached worker. Releasing the proc resource here is
    // safe because START has already spawned the real helper process.
    @proc_close($proc);
}


function preflight_state(array $p): array {
    $file = $p['root'] . '/storage/rp/preflight-state.json';
    if (!is_file($file)) {
        return ['status'=>'none','checkedAt'=>null,'output'=>''];
    }
    $data = read_json_file($file);
    if (!$data) {
        return ['status'=>'none','checkedAt'=>null,'output'=>''];
    }
    return [
        'status'=>(string)($data['status'] ?? 'none'),
        'checkedAt'=>$data['checkedAt'] ?? null,
        'output'=>(string)($data['output'] ?? '')
    ];
}

function save_preflight_state(array $p, string $status, string $output): void {
    $dir = $p['root'] . '/storage/rp';
    if (!is_dir($dir)) mkdir($dir, 0777, true);
    $data = [
        'status'=>$status,
        'checkedAt'=>date(DATE_ATOM),
        'output'=>$output
    ];
    file_put_contents(
        $dir . '/preflight-state.json',
        json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        LOCK_EX
    );
}

function format_preflight(array $pf): string {
    if ($pf['status'] === 'success') {
        $ts = strtotime((string)$pf['checkedAt']);
        return $ts ? 'Preflight passed - ' . date('d M H:i', $ts) : 'Preflight passed';
    }
    if ($pf['status'] === 'failed') {
        $ts = strtotime((string)$pf['checkedAt']);
        return $ts ? 'Preflight failed - ' . date('d M H:i', $ts) : 'Preflight failed';
    }
    return 'Preflight not run yet';
}

function format_build(array $bs): string {
    $stamp = $bs['stamp'] ? date('d M H:i', (int)$bs['stamp']) : '';
    switch ($bs['status']) {
        case 'success':  return 'Successful - ' . $stamp;
        case 'building': return 'Build in progress...';
        case 'cancelled': return 'Cancelled - ' . $stamp;
        case 'failed':   return 'Failed - ' . $stamp;
        case 'existing': return 'Existing build - ' . $stamp;
        case 'stale': return 'Build again required - ' . $stamp;
        case 'settings-changed': return 'Settings changed - Build required';
        case 'source-changed': return 'Content changed - Build required';
        default:         return 'No build yet';
    }
}


function preview_probe(int $port, string $projectId, float $timeout = 0.6): bool {
    $errno = 0; $errstr = '';
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, $timeout);
    if (!$fp) return false;

    stream_set_timeout($fp, 1);
    $req = "GET /__rp_preview_probe__ HTTP/1.1\r\n"
         . "Host: 127.0.0.1\r\n"
         . "Connection: close\r\n\r\n";
    fwrite($fp, $req);

    $response = '';
    while (!feof($fp)) {
        $chunk = fread($fp, 8192);
        if ($chunk === false) break;
        $response .= $chunk;
        if (strlen($response) > 65536) break;
    }
    fclose($fp);

    return strpos($response, '200 OK') !== false
        && strpos($response, '"rpPreview":true') !== false
        && strpos($response, '"projectId":"' . $projectId . '"') !== false;
}

function stop_listener_windows(int $port): void {
    $lines = [];
    $code = 0;
    @exec('netstat -ano -p tcp', $lines, $code);
    if ($code !== 0) return;

    $pids = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if (stripos($line, 'TCP') !== 0 || stripos($line, 'LISTENING') === false) continue;

        $parts = preg_split('/\s+/', $line);
        if (!$parts || count($parts) < 5) continue;

        $local = $parts[1];
        if (!preg_match('/:' . preg_quote((string)$port, '/') . '$/', $local)) continue;

        $pid = (int)$parts[count($parts) - 1];
        if ($pid > 0 && $pid !== getmypid()) $pids[$pid] = true;
    }

    foreach (array_keys($pids) as $pid) {
        @exec('taskkill /PID ' . (int)$pid . ' /F >NUL 2>&1');
    }

    $deadline = microtime(true) + 3.0;
    while (microtime(true) < $deadline) {
        if (!port_open($port)) return;
        usleep(120000);
    }
}

function make_preview_router(array $p): string {
    $stateDir = $p['root'] . '/storage/rp';
    if (!is_dir($stateDir)) mkdir($stateDir, 0777, true);

    $router = $stateDir . '/preview-router.php';
    $projectId = var_export($p['id'], true);
    $cfg=read_json_file($p['root'].'/project.json');
    $publicPrefix=var_export(rtrim((string)(parse_url((string)($cfg['base_url']??''),PHP_URL_PATH)??''),'/'),true);

    $code = <<<'PHP'
<?php
$projectId = __PROJECT_ID__;

$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (!is_string($uriPath)) $uriPath = '/';
$uriPath = rawurldecode($uriPath);

if ($uriPath === '/__rp_preview_probe__') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['rpPreview'=>true,'projectId'=>$projectId]);
    return true;
}

$publicPrefix=__PUBLIC_PREFIX__;
$prefixed=$publicPrefix!==''&&($uriPath===$publicPrefix||str_starts_with($uriPath,$publicPrefix.'/'));
if($prefixed)$uriPath=substr($uriPath,strlen($publicPrefix))?:'/';
$docroot = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), "/\\");
$rel = ltrim(str_replace('\\', '/', $uriPath), '/');

if (strpos($rel, '..') !== false) {
    http_response_code(400);
    echo 'Bad request';
    return true;
}

if ($rel === '') $rel = 'index.html';

$direct = $docroot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
if (is_file($direct)) {
    if(!$prefixed)return false;
    if(strtolower(pathinfo($direct,PATHINFO_EXTENSION))==='php'){http_response_code(404);return true;}
    $mime=['css'=>'text/css','js'=>'application/javascript','html'=>'text/html','json'=>'application/json','svg'=>'image/svg+xml','png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','webp'=>'image/webp','gif'=>'image/gif','ico'=>'image/x-icon','woff'=>'font/woff','woff2'=>'font/woff2','pdf'=>'application/pdf'];
    header('Content-Type: '.($mime[strtolower(pathinfo($direct,PATHINFO_EXTENSION))]??'application/octet-stream'));
    header('X-Content-Type-Options: nosniff');
    readfile($direct);return true;
}

if (is_dir($direct) && is_file($direct . DIRECTORY_SEPARATOR . 'index.html')) {
    readfile($direct . DIRECTORY_SEPARATOR . 'index.html');
    return true;
}

$html = $direct . '.html';
if (is_file($html)) {
    readfile($html);
    return true;
}

$index = $direct . DIRECTORY_SEPARATOR . 'index.html';
if (is_file($index)) {
    readfile($index);
    return true;
}

http_response_code(404);

// Preview must show the same generated 404 page as the published site.
// The router is only responsible for clean-URL resolution; it must not
// replace the theme-aware 404 produced by Publisher/ProductionBuilder.
$notFound = $docroot . DIRECTORY_SEPARATOR . '404.html';
if (is_file($notFound)) {
    header('Content-Type: text/html; charset=utf-8');
    readfile($notFound);
    return true;
}

// Defensive fallback for an incomplete/older build without 404.html.
header('Content-Type: text/plain; charset=utf-8');
echo "404 - Preview page not found";
return true;
PHP;

    $code = str_replace(['__PROJECT_ID__','__PUBLIC_PREFIX__'], [$projectId,$publicPrefix], $code);
    file_put_contents($router, $code, LOCK_EX);
    return $router;
}


function preview_public_root(array $p): string {
    // ProductionBuilder activates:
    //   dist/deploy/public
    // and writes the canonical location to storage/rp/static-build.json.
    $contractFile = $p['root'] . '/storage/rp/static-build.json';

    if (is_file($contractFile)) {
        $contract = read_json_file($contractFile);
        $candidate = trim((string)($contract['publicRoot'] ?? ''));
        if ($candidate !== '' && is_dir($candidate) && is_file($candidate . '/index.html')) {
            return $candidate;
        }
    }

    $fallback = $p['root'] . '/dist/deploy/public';
    if (is_dir($fallback) && is_file($fallback . '/index.html')) {
        return $fallback;
    }

    throw new RuntimeException(
        'Successful build output was found, but the static public homepage is missing. '
        . 'Expected dist/deploy/public/index.html. Run Build Again.'
    );
}

function start_preview_php(array $p): void {
    $public = preview_public_root($p);
    $port = (int)$p['port'];

    // Reuse a healthy RP preview for this exact project.
    if (preview_probe($port, $p['id'])) return;

    // 8787 etc. are RP preview ports. Remove a stale/old listener before starting.
    if (port_open($port)) {
        stop_listener_windows($port);
        if (port_open($port)) {
            throw new RuntimeException("Preview port {$port} is still occupied after trying to close the stale preview.");
        }
    }

    $router = make_preview_router($p);
    $stateDir = $p['root'] . '/storage/rp';
    $launcher = $stateDir . '/start-preview-php.cmd';
    $log = $stateDir . '/preview-php.log';

    // preview-php.log used to stay locked for the lifetime of Preview because
    // cmd.exe owned the >> redirection handle. That made normal project cleanup
    // and ZIP creation fail on Windows. Preview is intentionally quiet now;
    // remove any stale log left by older RP versions before launching.
    if (is_file($log)) @unlink($log);

    $q = function(string $v): string {
        return '"' . str_replace('"', '""', $v) . '"';
    };

    $cmd = "@echo off\r\n"
    . 'set "PATH=' . dirname(__DIR__) . '\runtime\php;C:\Windows\System32;C:\Windows"' . "\r\n"
    . "set \"PHPRC=\"\r\n"
    . "set \"PHP_INI_SCAN_DIR=\"\r\n"
         . 'start "" /b ' . $q(dirname(__DIR__).'/runtime/php/php.exe')
         . ' -S 127.0.0.1:' . $port
         . ' -t ' . $q($public)
         . ' ' . $q($router)
         . " >NUL 2>&1\r\n";

    file_put_contents($launcher, $cmd, LOCK_EX);

    // No PowerShell and no extra console window: start the PHP preview server in background.
    launch_windows_cmd_background($launcher);
}


function local_production_state(array $p): array {
    $file = $p['root'] . '/storage/rp/local-production-state.txt';
    if (!is_file($file)) return ['current'=>false,'validatedAt'=>null,'releaseId'=>'','inventorySha256'=>''];

    $token = '';
    $when = null;
    $releaseId = '';
    $inventory = '';

    foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (strpos($line, 'buildToken=') === 0) $token = trim(substr($line, 11));
        elseif (strpos($line, 'validatedAt=') === 0) $when = trim(substr($line, 12));
        elseif (strpos($line, 'releaseId=') === 0) $releaseId = trim(substr($line, 10));
        elseif (strpos($line, 'inventorySha256=') === 0) $inventory = trim(substr($line, 16));
    }

    $currentToken = build_token($p);
    return [
        'current'=>$currentToken !== '' && $token === $currentToken,
        'validatedAt'=>$when,
        'releaseId'=>$releaseId,
        'inventorySha256'=>$inventory
    ];
}


function local_production_job_state(array $p): array {
    $file = $p['root'] . '/storage/rp/local-production-job.json';
    $data = read_json_file($file);
    if (!$data || empty($data['buildToken']) || $data['buildToken'] !== build_token($p)) return ['status'=>'idle','message'=>'','buildToken'=>'','url'=>'','finishedAt'=>''];
    if ((string)($data['status'] ?? '') === 'running') {
        $started = strtotime((string)($data['startedAt'] ?? ''));
        if ($started !== false && (time() - $started) > 120) {
            $data['status'] = 'failed';
            $data['message'] = 'The previous Local Production Test stopped before it could finish. Run the test again.';
            $data['finishedAt'] = date(DATE_ATOM);
            write_local_production_job_state($p, $data);
        }
    }
    return [
        'status'=>(string)($data['status'] ?? 'idle'),
        'message'=>(string)($data['message'] ?? ''),
        'buildToken'=>(string)($data['buildToken'] ?? ''),
        'url'=>(string)($data['url'] ?? ''),
        'finishedAt'=>(string)($data['finishedAt'] ?? ''),
    ];
}

function write_local_production_job_state(array $p, array $data): void {
    $dir = $p['root'] . '/storage/rp';
    if (!is_dir($dir)) mkdir($dir, 0777, true);
    $file = $dir . '/local-production-job.json';
    $tmp = $file . '.tmp';
    file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE), LOCK_EX);
    @rename($tmp, $file);
}

function static_build_contract(array $p): array {
    $file = $p['root'] . '/storage/rp/static-build.json';
    if (!is_file($file)) return [];
    $data = read_json_file($file);
    return is_array($data) ? $data : [];
}

function staging_metadata(array $p): array {
    $file = $p['root'] . '/storage/deployment/staging/current.json';
    if (!is_file($file)) return [];
    $data = read_json_file($file);
    return is_array($data) ? $data : [];
}

function set_local_production_state(array $p, string $token): void {
    if ($token === '') return;

    // v0.7e: Local Production Test validates the verified staging release,
    // which is also the exact source used by DeploymentPackageBuilder.
    $staging = staging_metadata($p);
    $releaseId = trim((string)($staging['release_id'] ?? ''));
    $inventory = trim((string)($staging['inventory_sha256'] ?? ''));
    if ($releaseId === '' || $inventory === '') {
        throw new RuntimeException('Verified staging metadata is missing after Stage Deployment.');
    }

    $dir = $p['root'] . '/storage/rp';
    if (!is_dir($dir)) mkdir($dir, 0777, true);

    $text = "buildToken={$token}\r\n"
          . "validatedAt=" . date(DATE_ATOM) . "\r\n"
          . "releaseId={$releaseId}\r\n"
          . "inventorySha256={$inventory}\r\n";
    file_put_contents($dir . '/local-production-state.txt', $text, LOCK_EX);
}

function make_local_production_router(array $p): string {
    $stateDir = $p['root'] . '/storage/rp';
    if (!is_dir($stateDir)) mkdir($stateDir, 0777, true);

    $router = $stateDir . '/local-production-router.php';
    $projectId = var_export($p['id'], true);
    $cfg=read_json_file($p['root'].'/project.json');
    $publicPrefix=var_export(rtrim((string)(parse_url((string)($cfg['base_url']??''),PHP_URL_PATH)??''),'/'),true);

    $code = <<<'PHP'
<?php
$projectId = __PROJECT_ID__;
$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (!is_string($uriPath)) $uriPath = '/';
$uriPath = rawurldecode($uriPath);

if ($uriPath === '/__rp_local_production_probe__') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['rpLocalProduction'=>true,'projectId'=>$projectId]);
    return true;
}

$publicPrefix=__PUBLIC_PREFIX__;
$prefixed=$publicPrefix!==''&&($uriPath===$publicPrefix||str_starts_with($uriPath,$publicPrefix.'/'));
if($prefixed)$uriPath=substr($uriPath,strlen($publicPrefix))?:'/';
$docroot = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), "/\\");
$rel = ltrim(str_replace('\\', '/', $uriPath), '/');
if (strpos($rel, '..') !== false) {
    http_response_code(400);
    echo 'Bad request';
    return true;
}
if ($rel === '') $rel = 'index.html';

$direct = $docroot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
if (is_file($direct)) {
    if(!$prefixed)return false;
    if(strtolower(pathinfo($direct,PATHINFO_EXTENSION))==='php'){http_response_code(404);return true;}
    $mime=['css'=>'text/css','js'=>'application/javascript','html'=>'text/html','json'=>'application/json','svg'=>'image/svg+xml','png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','webp'=>'image/webp','gif'=>'image/gif','ico'=>'image/x-icon','woff'=>'font/woff','woff2'=>'font/woff2','pdf'=>'application/pdf'];
    header('Content-Type: '.($mime[strtolower(pathinfo($direct,PATHINFO_EXTENSION))]??'application/octet-stream'));
    header('X-Content-Type-Options: nosniff');
    readfile($direct);return true;
}
if (is_dir($direct) && is_file($direct . DIRECTORY_SEPARATOR . 'index.html')) {
    readfile($direct . DIRECTORY_SEPARATOR . 'index.html');
    return true;
}
$html = $direct . '.html';
if (is_file($html)) {
    readfile($html);
    return true;
}
$index = $direct . DIRECTORY_SEPARATOR . 'index.html';
if (is_file($index)) {
    readfile($index);
    return true;
}
http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo "404 - Local production page not found";
return true;
PHP;

    $code = str_replace(['__PROJECT_ID__','__PUBLIC_PREFIX__'], [$projectId,$publicPrefix], $code);
    file_put_contents($router, $code, LOCK_EX);
    return $router;
}

function local_production_probe(int $port, string $projectId, float $timeout = 0.6): bool {
    $errno = 0; $errstr = '';
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, $timeout);
    if (!$fp) return false;
    stream_set_timeout($fp, 1);
    fwrite($fp, "GET /__rp_local_production_probe__ HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
    $response = '';
    while (!feof($fp)) {
        $chunk = fread($fp, 8192);
        if ($chunk === false) break;
        $response .= $chunk;
        if (strlen($response) > 65536) break;
    }
    fclose($fp);

    return strpos($response, '200 OK') !== false
        && strpos($response, '"rpLocalProduction":true') !== false
        && strpos($response, '"projectId":"' . $projectId . '"') !== false;
}

function start_local_production_php(array $p): int {
    // v0.7e: test the verified staging release, not dist directly. Publish Package
    // consumes this same staging/current tree.
    $public = $p['root'] . '/storage/deployment/staging/current/public';
    if (!is_dir($public) || !is_file($public . '/index.html')) {
        throw new RuntimeException('Verified staging public output is missing. Run Local Production Test again.');
    }
    $port = (int)$p['port'] + 1;

    // Always restart so the server document root is guaranteed to be the newly
    // staged release rather than an older Local Production Test process.
    if (port_open($port)) {
        stop_listener_windows($port);
        if (port_open($port)) {
            throw new RuntimeException("Local production port {$port} is still occupied.");
        }
    }

    $router = make_local_production_router($p);
    $stateDir = $p['root'] . '/storage/rp';
    $launcher = $stateDir . '/start-local-production-php.cmd';
    $log = $stateDir . '/local-production-php.log';

    $q = function(string $v): string {
        return '"' . str_replace('"', '""', $v) . '"';
    };

    $cmd = "@echo off\r\n"
    . 'set "PATH=' . dirname(__DIR__) . '\runtime\php;C:\Windows\System32;C:\Windows"' . "\r\n"
    . "set \"PHPRC=\"\r\n"
    . "set \"PHP_INI_SCAN_DIR=\"\r\n"
         . 'start "" /b ' . $q(dirname(__DIR__).'/runtime/php/php.exe')
         . ' -S 127.0.0.1:' . $port
         . ' -t ' . $q($public)
         . ' ' . $q($router)
         . " >NUL 2>&1\r\n";

    file_put_contents($launcher, $cmd, LOCK_EX);
    launch_windows_cmd_background($launcher);
    return $port;
}


/* RP 0.9 Forms — local GUI bridge. Forms remain project-configured and private. */
function rp_forms_config_file(array $p): string {
    return $p['root'] . DIRECTORY_SEPARATOR . 'forms.php';
}

function rp_forms_load_config(array $p): array {
    $file = rp_forms_config_file($p);
    if (!is_file($file)) throw new RuntimeException('Forms are not configured for this project yet (forms.php is missing).');
    $cfg = require $file;
    if (!is_array($cfg)) throw new RuntimeException('The project forms.php is invalid.');
    return $cfg;
}

function rp_forms_core(string $engineRoot): string {
    // One canonical FormsCore for Preview, Build and the RP GUI.
    $file = $engineRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'forms' . DIRECTORY_SEPARATOR . 'FormsCore.php';
    if (!is_file($file)) throw new RuntimeException('RP FormsCore.php is missing.');
    return $file;
}

function rp_forms_safe_state(array $p, string $engineRoot): array {
    $file = rp_forms_config_file($p);
    if (!is_file($file)) {
        return [
            'configured'=>false,
            'message'=>'Forms are not configured for this project yet.',
            'forms'=>[],
            'mail'=>['transport'=>'none','host'=>'','port'=>587,'security'=>'starttls','username'=>'','passwordPresent'=>false,'fromName'=>'','from'=>'','recipient'=>'','subject'=>'','timeout'=>20],
            'counts'=>['all'=>0,'pending'=>0,'publish'=>0,'private'=>0],
        ];
    }

    $cfg = rp_forms_load_config($p);
    require_once rp_forms_core($engineRoot);
    $rows = BwpFormsCore::localAdminRecords($p['root']);
    $counts = ['all'=>count($rows),'pending'=>0,'publish'=>0,'private'=>0];
    foreach ($rows as $row) {
        $s = strtolower(trim((string)($row['status'] ?? 'pending')));
        if ($s === 'new') $s='pending';
        elseif ($s === 'approved') $s='publish';
        elseif ($s === 'rejected') $s='private';
        if (isset($counts[$s])) $counts[$s]++;
    }

    $mail = is_array($cfg['mail'] ?? null) ? $cfg['mail'] : [];
    return [
        'configured'=>true,
        'message'=>'Forms are configured for this project.',
        'forms'=>array_values(array_keys(is_array($cfg['forms'] ?? null) ? $cfg['forms'] : [])),
        'mail'=>[
            'transport'=>(string)($mail['transport'] ?? 'mail'),
            'host'=>(string)($mail['host'] ?? ''),
            'port'=>(int)($mail['port'] ?? 587),
            'security'=>(string)($mail['security'] ?? 'starttls'),
            'username'=>(string)($mail['username'] ?? ''),
            'passwordPresent'=>((string)($mail['password'] ?? '') !== ''),
            'fromName'=>(string)($mail['from_name'] ?? ''),
            'from'=>(string)($cfg['from'] ?? ''),
            'recipient'=>(string)($cfg['recipient'] ?? ''),
            'subject'=>(string)($cfg['subject'] ?? ''),
            'timeout'=>(int)($mail['timeout'] ?? 20),
        ],
        'counts'=>$counts,
    ];
}

function rp_forms_run_settings_helper(string $engineRoot, string $command, array $p, ?array $settings=null): array {
    $helper = $engineRoot . DIRECTORY_SEPARATOR . 'forms' . DIRECTORY_SEPARATOR . 'forms-smtp-settings.php';
    if (!is_file($helper)) throw new RuntimeException('RP Forms SMTP settings helper is missing.');
    $php = $engineRoot . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'php' . DIRECTORY_SEPARATOR . 'php.exe';
    if (!is_file($php)) $php = PHP_BINARY;

    $tmp = '';
    $parts = [escapeshellarg($php), escapeshellarg($helper), escapeshellarg($command), escapeshellarg($p['root'])];
    if ($settings !== null) {
        $stateDir = $p['root'] . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'rp';
        if (!is_dir($stateDir) && !mkdir($stateDir,0775,true) && !is_dir($stateDir)) throw new RuntimeException('Could not create RP state folder.');
        $tmp = $stateDir . DIRECTORY_SEPARATOR . '.forms-settings-' . bin2hex(random_bytes(5)) . '.json';
        if (file_put_contents($tmp, json_encode($settings, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE), LOCK_EX) === false) {
            throw new RuntimeException('Could not prepare Forms settings.');
        }
        $parts[] = escapeshellarg($tmp);
    }

    $descriptors=[1=>['pipe','w'],2=>['pipe','w']];
    $env=getenv();
    $env['PATH']=$engineRoot . '\runtime\php;C:\Windows\System32;C:\Windows';
    unset($env['PHPRC'],$env['PHP_INI_SCAN_DIR']);
    $proc=@proc_open(implode(' ', $parts),$descriptors,$pipes,$engineRoot,$env);
    if (!is_resource($proc)) {
        if ($tmp !== '') @unlink($tmp);
        throw new RuntimeException('Could not start Forms settings helper.');
    }
    $stdout=stream_get_contents($pipes[1]); $stderr=stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); $code=proc_close($proc);
    if ($tmp !== '') @unlink($tmp);
    $raw=trim((string)$stdout);
    $decoded=$raw !== '' ? json_decode($raw,true) : null;
    if ($code !== 0) throw new RuntimeException(trim((string)$stderr) ?: ($raw ?: 'Forms settings helper failed.'));
    return is_array($decoded) ? $decoded : ['ok'=>true,'message'=>$raw];
}


$action = (string)($_GET['action'] ?? 'state');


if ($action === 'open-demo-website') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) respond(['ok'=>false,'error'=>'Use a JSON POST request.'],405);
    $data = body_json();
    $demo = (string)($data['demo'] ?? '');
    $allowed = ['open-space','field-notes-magazine','wanderlust','studio-forma','field-guide','arqvista','the-quiet-observer','forma-and-field'];
    if (!in_array($demo,$allowed,true)) respond(['ok'=>false,'error'=>'Unknown demo.'],400);
    $seed = $engineRoot.'/project-templates/rc1-demo-seeds/'.$demo;
    $target = null;
    try {
        $cfg = json_decode((string)file_get_contents($seed.'/project.json'),true,512,JSON_THROW_ON_ERROR);
        if (($cfg['project_id'] ?? '') !== $demo || !is_file($seed.'/graph.json') || !is_file($seed.'/factory-pages.json')) throw new RuntimeException('Demo source is incomplete.');
        if (!is_dir($projectsRoot) && !mkdir($projectsRoot,0775,true) && !is_dir($projectsRoot)) throw new RuntimeException('Cannot create workspace.');
        // Exclusive directory creation prevents overwriting any existing project.
        for ($n=1;$n<=1000;$n++) {
            $id = $demo.($n===1?'':'-'.$n);
            $candidate = $projectsRoot.'/'.$id;
            if (@mkdir($candidate,0775)) { $target=$candidate; break; }
            if (!file_exists($candidate) && !is_link($candidate)) throw new RuntimeException('Cannot create demo project folder.');
        }
        if ($target===null) throw new RuntimeException('Too many demo copies.');
        $copy = static function(string $src,string $dst) use (&$copy): void {
            foreach (new FilesystemIterator($src,FilesystemIterator::SKIP_DOTS) as $entry) {
                $name=$entry->getFilename();
                if ($name==='project.json' && $entry->getPath() === $src) continue;
                if ($entry->isLink()) throw new RuntimeException('Linked demo files are not allowed.');
                $out=$dst.'/'.$name;
                if ($entry->isDir()) { if (!mkdir($out,0775)) throw new RuntimeException('Cannot create demo subfolder.'); $copy($entry->getPathname(),$out); }
                elseif (!$entry->isFile() || !copy($entry->getPathname(),$out)) throw new RuntimeException('Cannot copy demo file.');
            }
        };
        $copy($seed,$target);
        $cfg['project_id']=$id;
        if ($n>1) $cfg['name'].=' ('.$n.')';
        $cfg['created_at']=$cfg['updated_at']=gmdate('c');
        $cfg['base_url']=''; $cfg['base_path']=''; $cfg['publish_targets']=[];
        unset($cfg['hosting'],$cfg['ftp'],$cfg['sftp'],$cfg['deployment']);
        $cfg['publication_confirmation_required']=true;
        foreach (['content','storage','storage/rp','@materials'] as $dir) if (!is_dir($target.'/'.$dir) && !mkdir($target.'/'.$dir,0775,true)) throw new RuntimeException('Cannot initialize demo.');
        $raw=json_encode($cfg,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;
        if (file_put_contents($target.'/project.json.tmp',$raw,LOCK_EX)!==strlen($raw) || !rename($target.'/project.json.tmp',$target.'/project.json')) throw new RuntimeException('Cannot save demo settings.');
        $target=null; // Project committed; never remove it after this point.
        set_current_id($currentFile,$id);
        respond(['ok'=>true,'projectId'=>$id,'message'=>'Demo website created.']);
    } catch (Throwable $e) {
        if ($target!==null) { try { rp_remove_tree_permanently($target); } catch (Throwable $ignored) {} }
        respond(['ok'=>false,'error'=>$e->getMessage()],422);
    }
}

if ($action === 'theme-media-preview') {
    try {
        $themeId = trim((string)($_GET['theme'] ?? ''));
        $alias = trim((string)($_GET['alias'] ?? ''));
        $item = theme_media_preview_file($engineRoot, $themeId, $alias);
        $path = $item['path'];
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $types = [
            'jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png',
            'gif'=>'image/gif','webp'=>'image/webp','svg'=>'image/svg+xml'
        ];
        if (!isset($types[$ext])) throw new RuntimeException('Unsupported theme image type.');
        header('Content-Type: ' . $types[$ext]);
        header('Content-Length: ' . (string)filesize($path));
        header('Cache-Control: private, max-age=60');
        readfile($path);
        exit;
    } catch (Throwable $e) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Theme media image not found.';
        exit;
    }
}

if ($action === 'theme-media-library') {
    try {
        $themeId = trim((string)($_GET['theme'] ?? ''));
        respond(['ok'=>true,'library'=>theme_media_library_data($engineRoot, $themeId)]);
    } catch (Throwable $e) {
        respond(['ok'=>false,'error'=>$e->getMessage()], 404);
    }
}


if ($action === 'theme-contract') {
    $themeId = trim((string)($_GET['theme'] ?? ''));
    $inspection = ThemeContract::inspect($engineRoot, $themeId);
    $inspection['configuration'] = theme_capability_configuration($engineRoot, $themeId);
    $projectId = trim((string)($_GET['projectId'] ?? ''));
    $inspection['values'] = [];
    if ($projectId !== '') {
        $allProjects = get_projects($projectsRoot);
        $project = find_project($allProjects, $projectId);
        if ($project) $inspection['values'] = project_theme_capability_values($project, $themeId);
    }
    respond(['ok'=>true,'contract'=>$inspection]);
}

if ($action === 'themes') {
    $requiresShop = false;
    $currentTheme = '';
    $projectId = $_GET['projectId'] ?? '';
    if (is_string($projectId) && $projectId !== '') {
        $project = find_project(get_projects($projectsRoot), $projectId);
        if ($project) {
            $currentTheme = (string)$project['theme'];
            $requiresShop = tlf_project_requires_shop(read_json_file($project['root'].'/project.json') ?: [], read_json_file($project['root'].'/graph.json'));
        }
    }
    respond([
        'ok' => true,
        'projectRequirements' => ['shop'=>$requiresShop],
        'themes' => installed_project_themes($engineRoot, $currentTheme),
    ]);
}
$projects = get_projects($projectsRoot);



/**
 * IDs deleted from the canonical RP Forms inbox.
 *
 * Local Preview keeps its own immutable-ish submission log under dist/deploy.
 * A delete in RP Forms therefore needs a small canonical tombstone so a later
 * Preview -> GUI sync cannot resurrect the same registration.
 */
function rp_forms_deleted_ids_file(array $p): string {
    return rtrim((string)$p['root'], DIRECTORY_SEPARATOR)
        . DIRECTORY_SEPARATOR . 'private'
        . DIRECTORY_SEPARATOR . 'forms'
        . DIRECTORY_SEPARATOR . 'deleted-ids.ndjson';
}

function rp_forms_deleted_ids(array $p): array {
    $file = rp_forms_deleted_ids_file($p);
    if (!is_file($file)) return [];

    $ids = [];
    $fh = @fopen($file, 'rb');
    if ($fh === false) return [];
    try {
        while (($line = fgets($fh)) !== false) {
            $row = json_decode($line, true);
            if (!is_array($row)) continue;
            $id = trim((string)($row['registration_id'] ?? ''));
            if ($id !== '') $ids[$id] = true;
        }
    } finally {
        fclose($fh);
    }
    return $ids;
}

function rp_forms_remember_deleted_id(array $p, string $registrationId): void {
    $registrationId = trim($registrationId);
    if ($registrationId === '') return;

    $known = rp_forms_deleted_ids($p);
    if (isset($known[$registrationId])) return;

    $file = rp_forms_deleted_ids_file($p);
    $dir = dirname($file);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not create canonical Forms storage.');
    }

    $row = json_encode([
        'registration_id' => $registrationId,
        'deleted_at' => gmdate('c'),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($row === false || file_put_contents($file, $row . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
        throw new RuntimeException('Could not remember deleted Forms submission.');
    }
    @chmod($file, 0600);
}

/**
 * RP Forms local-production bridge.
 *
 * A submission sent through the built site on port 8787 is stored by the
 * packaged runtime under dist/deploy/private/forms. RP's Forms GUI manages the
 * canonical project store under project/private/forms. Import new runtime
 * submissions into that canonical store before the GUI reads or moderates them.
 *
 * Production deployments remain untouched: this bridge runs only inside the
 * local RP GUI API.
 */
function rp_forms_sync_local_runtime_submissions(array $p, string $engineRoot): array {
    $projectRoot=rtrim((string)$p['root'],DIRECTORY_SEPARATOR);
    $runtimeFile=$projectRoot.DIRECTORY_SEPARATOR.'dist'.DIRECTORY_SEPARATOR.'deploy'
        .DIRECTORY_SEPARATOR.'private'.DIRECTORY_SEPARATOR.'forms'.DIRECTORY_SEPARATOR.'submissions.ndjson';
    if(!is_file($runtimeFile)) return ['imported'=>0];

    $readNdjson=static function(string $file): array {
        if(!is_file($file)) return [];
        $rows=[];
        $fh=@fopen($file,'rb');
        if($fh===false) return [];
        try{
            while(($line=fgets($fh))!==false){
                $row=json_decode($line,true);
                if(is_array($row)) $rows[]=$row;
            }
        }finally{
            fclose($fh);
        }
        return $rows;
    };

    $runtimeRows=$readNdjson($runtimeFile);
    if(!$runtimeRows) return ['imported'=>0];

    $targetDir=$projectRoot.DIRECTORY_SEPARATOR.'private'.DIRECTORY_SEPARATOR.'forms';
    if(!is_dir($targetDir) && !@mkdir($targetDir,0700,true) && !is_dir($targetDir)){
        throw new RuntimeException('Could not create canonical Forms storage.');
    }
    $target=$targetDir.DIRECTORY_SEPARATOR.'submissions.ndjson';
    $projectRows=$readNdjson($target);

    $known=rp_forms_deleted_ids($p);
    foreach($projectRows as $row){
        $id=trim((string)($row['registration_id']??''));
        if($id!=='') $known[$id]=true;
    }

    $lines=[];
    foreach($runtimeRows as $row){
        if(!is_array($row)) continue;
        $id=trim((string)($row['registration_id']??''));
        if($id==='' || isset($known[$id])) continue;
        $json=json_encode($row,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
        if($json===false) continue;
        $lines[]=$json;
        $known[$id]=true;
    }
    if(!$lines) return ['imported'=>0];

    if(file_put_contents($target,implode(PHP_EOL,$lines).PHP_EOL,FILE_APPEND|LOCK_EX)===false){
        throw new RuntimeException('Could not import local Preview submissions into RP Forms.');
    }
    @chmod($target,0600);
    return ['imported'=>count($lines)];
}

if ($action === 'forms-state') {
    $id=trim((string)($_GET['projectId'] ?? current_id($currentFile)));
    $p=find_project($projects,$id);
    if(!$p) respond(['ok'=>false,'error'=>'Unknown project.'],404);
    try {
        rp_forms_sync_local_runtime_submissions($p,$engineRoot);
        respond(['ok'=>true,'forms'=>rp_forms_safe_state($p,$engineRoot)]);
    }
    catch(Throwable $e){ respond(['ok'=>false,'error'=>$e->getMessage()],400); }
}

if ($action === 'forms-smtp-save') {
    $data=body_json(); $id=trim((string)($data['projectId']??'')); $p=find_project($projects,$id);
    if(!$p) respond(['ok'=>false,'error'=>'Unknown project.'],404);
    if(!is_file(rp_forms_config_file($p))) respond(['ok'=>false,'error'=>'Forms are not configured for this project yet.'],400);
    $settings=is_array($data['settings']??null)?$data['settings']:[];
    try {
        rp_forms_run_settings_helper($engineRoot,'save',$p,$settings);
        respond(['ok'=>true,'message'=>'Forms email settings saved.','forms'=>rp_forms_safe_state($p,$engineRoot)]);
    } catch(Throwable $e){ respond(['ok'=>false,'error'=>$e->getMessage()],422); }
}

if ($action === 'forms-smtp-test') {
    $data=body_json(); $id=trim((string)($data['projectId']??'')); $p=find_project($projects,$id);
    if(!$p) respond(['ok'=>false,'error'=>'Unknown project.'],404);
    try {
        $result=rp_forms_run_settings_helper($engineRoot,'test',$p);
        respond(['ok'=>!empty($result['ok']),'result'=>$result], !empty($result['ok']) ? 200 : 422);
    } catch(Throwable $e){ respond(['ok'=>false,'error'=>$e->getMessage()],422); }
}

if ($action === 'forms-submissions') {
    $id=trim((string)($_GET['projectId'] ?? current_id($currentFile)));
    $p=find_project($projects,$id);
    if(!$p) respond(['ok'=>false,'error'=>'Unknown project.'],404);
    try {
        rp_forms_sync_local_runtime_submissions($p,$engineRoot);
        rp_forms_load_config($p);
        require_once rp_forms_core($engineRoot);
        $rows=BwpFormsCore::localAdminRecords($p['root']);
        usort($rows, static fn($a,$b)=>strcmp((string)($b['submitted_at']??''),(string)($a['submitted_at']??'')));
        respond(['ok'=>true,'submissions'=>$rows]);
    } catch(Throwable $e){ respond(['ok'=>false,'error'=>$e->getMessage()],400); }
}

if ($action === 'forms-moderate') {
    $data=body_json(); $id=trim((string)($data['projectId']??'')); $p=find_project($projects,$id);
    if(!$p) respond(['ok'=>false,'error'=>'Unknown project.'],404);
    $registrationId=trim((string)($data['registrationId']??''));
    $status=strtolower(trim((string)($data['status']??'')));
    try {
        rp_forms_sync_local_runtime_submissions($p,$engineRoot);
        rp_forms_load_config($p);
        require_once rp_forms_core($engineRoot);
        BwpFormsCore::localAdminModerate($p['root'],$registrationId,$status);
        if($status==='delete') rp_forms_remember_deleted_id($p,$registrationId);
        respond(['ok'=>true,'message'=>$status==='delete'?'Submission deleted.':'Submission set to '.$status.'.','forms'=>rp_forms_safe_state($p,$engineRoot)]);
    } catch(Throwable $e){ respond(['ok'=>false,'error'=>$e->getMessage()],422); }
}


if ($action === 'state') {
    $current = current_id($currentFile);
    $ids = array_column($projects, 'id');
    if (!in_array($current, $ids, true)) {
        $current = $projects[0]['id'] ?? '';
        if ($current !== '') set_current_id($currentFile, $current);
    }

    $selected = $current !== '' ? find_project($projects, $current) : null;
    $detail = null;
    if ($selected) {
        $bs = build_state($selected);
        $ps = preview_state($selected);
        $pf = preflight_state($selected);
        $lp = local_production_state($selected);
        $lpJob = local_production_job_state($selected);
        $pub = publish_state($selected);
        $src = source_state($selected);
        $detail = [
            'id'=>$selected['id'],
            'name'=>$selected['name'],
            'documentLanguages'=>(array)((read_json_file($selected['root'].'/project.json')['multilingual_documents']??[])),
            'publicUrl'=>(string)((read_json_file($selected['root'].'/project.json')['base_url']??'')),
            'siteTitle'=>(string)((read_json_file($selected['root'] . DIRECTORY_SEPARATOR . 'project.json')['site_title'] ?? '')),
            'siteSearch'=>(bool)(read_json_file($selected['root'].'/project.json')['site_search']??false),
            'aiCrawlPolicy'=>(string)((read_json_file($selected['root'].'/project.json')['ai_crawl_policy']??'open')),
            'websiteFolder'=>WebsiteWorkspace::folder($selected['root']),
            'localOnlyPaths'=>WebsiteWorkspace::localOnly($selected['root']),
            'authoredSource'=>(string)(read_json_file($selected['root'].'/project.json')['migration']['sourceRoot']??''),
            'wowOptions'=>array_replace(['simple_menu'=>strcasecmp($selected['id'],'WOW3')===0,'page_backgrounds'=>strcasecmp($selected['id'],'WOW3')===0,'immersive_home'=>strcasecmp($selected['id'],'WOW3')===0],(array)(read_json_file($selected['root'].'/project.json')['wow']??[])),
            'homepagePolicy'=>(string)(read_json_file($selected['root'].'/project.json')['homepage_policy']??'automatic'),
            'navigationLimit'=>(int)((read_json_file($selected['root'].'/project.json')['navigation']['visible_items']??0)),
            'multilingualEnabled'=>!empty(read_json_file($selected['root'].'/project.json')['multilingual']['enabled']),
            'websiteLanguage'=>(string)(read_json_file($selected['root'].'/project.json')['website_language']??(strcasecmp($selected['id'],'WOW3')===0?'nl':'en')),
            'authoredHtml'=>((read_json_file($selected['root'].'/project.json')['authored_content']['mode']??(strcasecmp($selected['id'],'WOW3')===0?'html':'automatic'))==='html'),
            'publicationConfirmationRequired'=>!empty(read_json_file($selected['root'].'/project.json')['publication_confirmation_required']),
            'siteSubtitle'=>(string)((read_json_file($selected['root'] . DIRECTORY_SEPARATOR . 'project.json')['site_subtitle'] ?? '')),
            'footerInfo'=>(function() use ($selected) {
                $pc=read_json_file($selected['root'].DIRECTORY_SEPARATOR.'project.json'); $f=is_array($pc['footer']??null)?$pc['footer']:[];
                return ['owner'=>(string)($f['owner']??''),'copyright'=>(string)($f['copyright']??''),'contactEmail'=>(string)($f['contact_email']??''),
                  'privacyUrl'=>(string)($f['privacy_url']??''),'cookieUrl'=>(string)($f['cookie_url']??''),'showHome'=>(bool)($f['show_home']??true),
                  'showContact'=>(bool)($f['show_contact']??false),'showPrivacy'=>(bool)($f['show_privacy']??false),
                  'showCookies'=>(bool)($f['show_cookies']??false),'showRss'=>(bool)($f['show_rss']??false)];
            })(),
            'source'=>$selected['source'],
            'projectFolder'=>$selected['root'],
            'theme'=>$selected['theme'],
            'type'=>$selected['type'],
            'port'=>$selected['port'],
            'sourceReady'=>$src['ready'],
            'sourceSyncStatus'=>$src['status'],
            'brainHasImported'=>$selected['source']==='TheBrain' && is_file($selected['root'].'/GRAPH-SYNC-REPORT.json'),
            'sourceMessage'=>$src['message'],
            'documentWarnings'=>$src['warnings']??[],
            'sourcePath'=>$src['path'],
            'contentConflict'=>$selected['source']==='TheBrain' ? rp_content_conflict_data($selected) : null,
            'sourceText'=>$selected['source'] === 'TheBrain'
                ? ($src['ready'] ? 'TheBrain export ready' : 'TheBrain export incomplete')
                : ($selected['source'] === 'Spreadsheet'
                    ? ($src['ready'] ? 'Spreadsheet imported' : 'Spreadsheet not ready')
                    : ($selected['source'] === 'RP JSON'
                        ? ($src['ready'] ? 'RP JSON validated and active' : 'RP JSON not ready')
                        : ($selected['source']==='Office document' ? ($src['ready']?'Document imported':'Document not ready') : 'Direct graph source'))),
            'buildStatus'=>$bs['status'],
            'savedPreviewAvailable'=>is_file($selected['root'].'/dist/deploy/public/index.html'),
            'buildText'=>format_build($bs),
            'buildStamp'=>$bs['stamp'],
            'buildToken'=>build_token($selected),
            'buildOutput'=>is_file($selected['root'].'/storage/rp/build-output.txt')
                ? trim((string)@file_get_contents($selected['root'].'/storage/rp/build-output.txt'))
                : (is_file($selected['root'].'/storage/rp/build-error.txt')
                    ? trim((string)@file_get_contents($selected['root'].'/storage/rp/build-error.txt'))
                    : ''),
            'releaseId'=>(string)($lp['releaseId'] ?? ''),
            'preflightStatus'=>$pf['status'],
            'preflightText'=>format_preflight($pf),
            'preflightOutput'=>$pf['output'],
            'previewCurrent'=>$ps['current'],
            'previewText'=>$ps['current'] ? 'Current build has been previewed' : 'Current build has not been previewed yet',
            'localProductionCurrent'=>$lp['current'],
            'localProductionRunStatus'=>$lpJob['status'],
            'localProductionRunMessage'=>$lpJob['message'],
            'localProductionUrl'=>$lpJob['url'],
            'localProductionText'=>$lpJob['status'] === 'running'
                ? 'Local Production Test is running…'
                : ($lp['current'] ? 'Current build passed Local Production Test' : 'Current build has not passed Local Production Test yet'),
            'localProductionPort'=>(int)$selected['port'] + 1,
            'publishReady'=>($bs['status'] === 'success' && $ps['current'] && $lp['current'] && $pub['status'] !== 'running'),
            'publishStatus'=>$pub['status'],
            'publishMessage'=>$pub['message'],
            'publishCurrent'=>($pub['status'] === 'success' && $pub['buildToken'] !== '' && $pub['buildToken'] === build_token($selected)),
            'publishPackageRoot'=>$pub['packageRoot'],
            'publishZipPath'=>$pub['zipPath'],
            'publishFinishedAt'=>$pub['finishedAt'],
        ];
    }

    respond([
        'ok'=>true,
        'backend'=>'php',
        'projects'=>$projects,
        'currentProjectId'=>$current,
        'selected'=>$detail,
    ]);
}

if ($action === 'select') {
    $data = body_json();
    $id = (string)($data['projectId'] ?? '');
    if (!find_project($projects, $id)) respond(['ok'=>false,'error'=>'Unknown project.'], 400);
    set_current_id($currentFile, $id);
    respond(['ok'=>true]);
}

if(in_array($action,['reset-project-preview','reset-project'],true)){
 $data=($_SERVER['REQUEST_METHOD']??'')==='POST'?body_json():$_GET;$p=find_project($projects,(string)($data['projectId']??''));if(!$p)respond(['ok'=>false,'error'=>'Unknown project.'],400);
 if($action==='reset-project-preview')respond(['ok'=>true]+tlf_reset_preview($p));
 $resetCfg=read_json_file($p['root'].'/project.json')?:[];if((string)($data['confirmName']??'')!==(string)($resetCfg['name']??$p['id']))respond(['ok'=>false,'error'=>'Type the project name exactly to confirm the reset.'],422);
 if(in_array(build_state($p)['status'],['building','running'],true)||(publish_state($p)['status']??'')==='running'||(local_production_job_state($p)['status']??'')==='running')respond(['ok'=>false,'error'=>'A build or publish operation is running. Wait until it finishes.'],409);
 if(PHP_OS_FAMILY==='Windows'&&preview_probe((int)$p['port'],$p['id'])){stop_listener_windows((int)$p['port']);if(port_open((int)$p['port']))respond(['ok'=>false,'error'=>'Close Preview before resetting the project.'],409);}
 if(($_SERVER['REQUEST_METHOD']??'')!=='POST')respond(['ok'=>false,'error'=>'Use POST.'],405);
 $root=realpath($p['root']);$allowed=realpath($projectsRoot);if(!$root||!$allowed||dirname($root)!==$allowed)respond(['ok'=>false,'error'=>'Project is outside the Factory folder.'],400);
 @mkdir($root.'/storage/rp',0775,true);$lock=fopen($root.'/storage/rp/document-import.lock','c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))respond(['ok'=>false,'error'=>'A project update is running. Try again shortly.'],409);
 try{$result=['ok'=>true]+tlf_reset_project($p,$data);}catch(Throwable $e){$result=['ok'=>false,'error'=>$e->getMessage()];}flock($lock,LOCK_UN);fclose($lock);respond($result,$result['ok']?200:422);
}

if ($action === 'delete-project') {
    $data = body_json();
    $id = trim((string)($data['projectId'] ?? ''));
    $p = find_project($projects, $id);
    if (!$p) respond(['ok'=>false,'error'=>'Unknown project.'], 400);

    $root = realpath($p['root']);
    $projectsReal = realpath($projectsRoot);
    if ($root === false || $projectsReal === false || dirname($root) !== $projectsReal) {
        respond(['ok'=>false,'error'=>'Refusing to delete a project outside the Factory projects folder.'], 400);
    }

    $configFile = $root . DIRECTORY_SEPARATOR . 'project.json';
    $pendingFile = $root . DIRECTORY_SEPARATOR . '.project-delete-pending.json';
    $cfg = read_json_file($configFile) ?: [];
    $cfg['_delete_pending'] = true;
    $cfg['_delete_requested_at'] = date(DATE_ATOM);
    $cfg['_delete_note'] = 'Factory-owned project folder scheduled for physical deletion. External source files are not targeted.';
    $json = json_encode($cfg, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE) . PHP_EOL;
    if (file_put_contents($pendingFile, $json, LOCK_EX) === false) {
        respond(['ok'=>false,'error'=>'Could not mark the project for deletion.'], 500);
    }
    if (!@unlink($configFile)) {
        @unlink($pendingFile);
        respond(['ok'=>false,'error'=>'Could not detach the project from the Factory. A file may be locked.'], 500);
    }

    if (current_id($currentFile) === $id) {
        $remaining = get_projects($projectsRoot);
        set_current_id($currentFile, (string)($remaining[0]['id'] ?? ''));
    }

    // IMPORTANT: do not start a child process here. On Windows/Laragon the
    // process launch itself can keep this HTTP request open. Return immediately;
    // the browser starts cleanup as a separate, non-blocking request.
    respond([
        'ok'=>true,
        'message'=>'Project removed from TransLucid Web Factory. Disk cleanup has started.',
        'deletedProject'=>$id,
        'cleanupProjectId'=>$id
    ]);
}

if ($action === 'cleanup-project') {
    $data = body_json();
    $id = trim((string)($data['projectId'] ?? ''));
    if ($id === '' || basename($id) !== $id || $id === '.' || $id === '..') {
        respond(['ok'=>false,'error'=>'Invalid project id.'], 400);
    }
    $projectsReal = realpath($projectsRoot);
    if ($projectsReal === false) respond(['ok'=>false,'error'=>'Projects folder is unavailable.'], 500);
    $target = $projectsReal . DIRECTORY_SEPARATOR . $id;
    $targetReal = realpath($target);
    if ($targetReal === false) respond(['ok'=>true,'message'=>'Project files are already gone.']);
    if (dirname($targetReal) !== $projectsReal) respond(['ok'=>false,'error'=>'Unsafe cleanup target.'], 400);
    if (!is_file($targetReal . DIRECTORY_SEPARATOR . '.project-delete-pending.json')) {
        respond(['ok'=>false,'error'=>'Project is not marked for deletion.'], 400);
    }

    // Physical cleanup happens in this SECOND request. The UI deliberately does
    // not await it, so a Windows file lock can never freeze the Delete button.
    for ($attempt = 1; $attempt <= 15; $attempt++) {
        try { rp_remove_tree_permanently($targetReal); } catch (Throwable $e) { /* retry below */ }
        clearstatcache(true, $targetReal);
        if (!file_exists($targetReal)) respond(['ok'=>true,'message'=>'Project files deleted.']);
        usleep(500000);
    }
    respond(['ok'=>false,'error'=>'Project was removed from the Factory, but some files are still locked. Close previews or programs using the project folder and try cleanup again.'], 409);
}

if ($action === 'duplicate-project') {
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||!str_starts_with($_SERVER['CONTENT_TYPE']??'','application/json'))respond(['ok'=>false,'error'=>'Use a JSON POST request.'],405);
    $data=body_json();
    require_once $engineRoot.'/app/core/ProjectDuplicator.php';
    try { $result=ProjectDuplicator::duplicate($engineRoot,(string)($data['projectId']??''),(string)($data['newId']??''),(string)($data['name']??''));respond(['ok'=>true]+$result); }
    catch(Throwable $e){respond(['ok'=>false,'error'=>$e->getMessage()],422);}
}

if ($action === 'update-project-settings') {
    $data = body_json();
    $id = trim((string)($data['projectId'] ?? ''));
    $p = find_project($projects, $id);
    if (!$p) respond(['ok'=>false,'error'=>'Unknown project.'], 400);

    $name = trim((string)($data['name'] ?? ''));
    $theme = trim((string)($data['theme'] ?? ''));
    $siteTitle = trim((string)($data['siteTitle'] ?? ''));
    $siteSubtitle = trim((string)($data['siteSubtitle'] ?? ''));
    $aiCrawlPolicy=(string)($data['aiCrawlPolicy']??'open');
    if(!in_array($aiCrawlPolicy,['open','balanced','protected'],true)) respond(['ok'=>false,'error'=>'Invalid AI crawling policy.'],400);
    $footerIn=is_array($data['footerInfo']??null)?$data['footerInfo']:[];
    $footer=['owner'=>trim((string)($footerIn['owner']??'')),'copyright'=>trim((string)($footerIn['copyright']??'')),
      'contact_email'=>trim((string)($footerIn['contactEmail']??'')),'privacy_url'=>trim((string)($footerIn['privacyUrl']??'')),
      'cookie_url'=>trim((string)($footerIn['cookieUrl']??'')),'show_home'=>(bool)($footerIn['showHome']??true),
      'show_contact'=>(bool)($footerIn['showContact']??false),'show_privacy'=>(bool)($footerIn['showPrivacy']??false),
      'show_cookies'=>(bool)($footerIn['showCookies']??false),'show_rss'=>(bool)($footerIn['showRss']??false)];
    if ($name === '') respond(['ok'=>false,'error'=>'Project name is required.'], 400);
    if (mb_strlen($name) > 160) respond(['ok'=>false,'error'=>'Project name is too long.'], 400);
    if (mb_strlen($siteTitle) > 160) respond(['ok'=>false,'error'=>'Site title is too long.'], 400);
    if (mb_strlen($siteSubtitle) > 240) respond(['ok'=>false,'error'=>'Site subtitle is too long.'], 400);
    if(mb_strlen($footer['owner'])>160||mb_strlen($footer['copyright'])>20) respond(['ok'=>false,'error'=>'Footer information is too long.'],400);
    if($footer['contact_email']!==''&&!filter_var($footer['contact_email'],FILTER_VALIDATE_EMAIL)) respond(['ok'=>false,'error'=>'Contact email is not valid.'],400);
    if(mb_strlen($footer['privacy_url'])>500||mb_strlen($footer['cookie_url'])>500) respond(['ok'=>false,'error'=>'Privacy or cookie URL is too long.'],400);

    $availableThemes = installed_project_themes($engineRoot);
    $availableThemeIds = array_column($availableThemes, 'id');
    // Existing project-specific themes may not appear in the New Project theme list.
    if ($theme !== $p['theme'] && !in_array($theme, $availableThemeIds, true)) {
        respond(['ok'=>false,'error'=>'The selected theme is not available.'], 400);
    }
    if ($theme === '') respond(['ok'=>false,'error'=>'Theme is required.'], 400);

    $configFile = $p['root'] . DIRECTORY_SEPARATOR . 'project.json';
    $cfg = read_json_file($configFile);
    if (!$cfg) respond(['ok'=>false,'error'=>'project.json could not be read.'], 500);
    $siteSearch=($data['siteSearch']??($cfg['site_search']??false))===true;

    if (tlf_project_requires_shop($cfg, read_json_file($p['root'].'/graph.json'))
        && !tlf_theme_shop_status($engineRoot, $theme)
        && ($data['missingShopAcknowledged'] ?? false) !== true) {
        respond(['ok'=>false,'error'=>'This project is a webshop. The selected theme does not provide shop functions. Confirm the warning in Project Settings before saving.','code'=>'THEME_MISSING_SHOP'], 409);
    }

    $limit=$data['navigationLimit']??($cfg['navigation']['visible_items']??0);
    if(filter_var($limit,FILTER_VALIDATE_INT)===false || (int)$limit<0 || (int)$limit>10000) respond(['ok'=>false,'error'=>'Menu limit must be 0 (unlimited) or a positive number up to 10000.'],400);
    $websiteLanguage=(string)($data['websiteLanguage']??$cfg['website_language']??'en');
    if(!in_array($websiteLanguage,['en','nl'],true))respond(['ok'=>false,'error'=>'Choose English or Dutch.'],400);
    $multilingualEnabled=array_key_exists('multilingualEnabled',$data)?($data['multilingualEnabled']===true):!empty($cfg['multilingual']['enabled']);
    $newAuthoredMode=array_key_exists('authoredHtml',$data)?(!empty($data['authoredHtml'])?'html':'automatic'):($cfg['authored_content']['mode']??'automatic');
    $authoredSource=trim((string)($data['authoredSource']??$cfg['migration']['sourceRoot']??''));
    try { $localOnlyPaths=WebsiteWorkspace::validateLocalOnly($data['localOnlyPaths']??WebsiteWorkspace::localOnly($p['root'])); }
    catch(Throwable $e){respond(['ok'=>false,'error'=>$e->getMessage()],400);}
    $websiteFolder=str_replace('\\','/',rtrim(trim((string)($data['websiteFolder']??WebsiteWorkspace::folder($p['root']))),"\\/"));
    try { WebsiteWorkspace::validateFolder($p['root'],$websiteFolder); WebsiteWorkspace::canChangeFolder($p['root'],$websiteFolder); }
    catch(Throwable $e) { respond(['ok'=>false,'error'=>$e->getMessage()],400); }
    if($websiteFolder!==WebsiteWorkspace::folder($p['root']) && is_dir(WebsiteWorkspace::folder($p['root'])))rp_preserve_website_changes($p);

    if($newAuthoredMode==='html'){
        if($authoredSource===''||!is_dir($authoredSource)||!preg_match('~^(?:[A-Za-z]:[/\\\\]|/)~',$authoredSource))respond(['ok'=>false,'error'=>'Choose an existing absolute HTML source folder.'],400);
        $normal=str_replace('\\','/',realpath($authoredSource)?:$authoredSource);
        $projectNormal=str_replace('\\','/',realpath($p['root'])?:$p['root']);
        if(preg_match('~^'.preg_quote($projectNormal,'~').'/(?:dist|build|\.dist-[^/]*)(?:/|$)~i',$normal))respond(['ok'=>false,'error'=>'Use an authored source folder, not generated build output.'],400);
    }
    $wowOptions=is_array($data['wowOptions']??null)?$data['wowOptions']:(array)($cfg['wow']??[]);
    $wowOptions=array_intersect_key($wowOptions,array_flip(['simple_menu','page_backgrounds','immersive_home']));
    foreach($wowOptions as &$option)$option=(bool)$option;unset($option);
    $extraChanged=$multilingualEnabled!==!empty($cfg['multilingual']['enabled']) || $localOnlyPaths!==WebsiteWorkspace::localOnly($p['root']) || $websiteFolder!==WebsiteWorkspace::folder($p['root']) || $authoredSource!==($cfg['migration']['sourceRoot']??'') || $wowOptions!==($cfg['wow']??[]) || (int)($cfg['navigation']['visible_items']??0)!==(int)$limit || ($cfg['website_language']??'en')!==$websiteLanguage || ($cfg['authored_content']['mode']??'automatic')!==$newAuthoredMode;
    if(!empty($data['confirmPublicationDestination'])){
        $destination=trim((string)($data['publicationDestination']??''));
        if(!filter_var($destination,FILTER_VALIDATE_URL)||!in_array(parse_url($destination,PHP_URL_SCHEME),['https','http'],true))respond(['ok'=>false,'error'=>'Enter the new website URL before confirming publication.'],400);
        if(!empty($cfg['duplicate_of'])){
            $original=read_json_file($projectsRoot.'/'.$cfg['duplicate_of'].'/project.json');
            if(rtrim($destination,'/')===rtrim((string)($original['base_url']??''),'/'))respond(['ok'=>false,'error'=>'Choose a different website URL for the copy.'],400);
        }
        $cfg['base_url']=$destination;
        $cfg['publication_confirmation_required']=false;
        $extraChanged=true;
    }
    $changed = $extraChanged || (($cfg['name'] ?? '') !== $name)
        || (($cfg['theme'] ?? 'default') !== $theme)
        || (($cfg['site_title'] ?? '') !== $siteTitle)
        || (($cfg['site_subtitle'] ?? '') !== $siteSubtitle)
        || ((bool)($cfg['site_search']??false) !== $siteSearch)
        || (($cfg['ai_crawl_policy'] ?? 'open') !== $aiCrawlPolicy)
        || (($cfg['footer'] ?? []) !== $footer);

    $submittedCapabilities = $data['themeCapabilities'] ?? [];
    if (!is_array($submittedCapabilities)) $submittedCapabilities = [];
    $definitions = theme_capability_configuration($engineRoot, $theme);
    $validatedCapabilities = [];
    foreach ($definitions as $key => $def) {
        $previous = $cfg['theme_settings']['_capabilities'][$theme][$key] ?? $cfg['theme_settings'][$theme][$key] ?? $def['default'];
        $raw = $submittedCapabilities[$key] ?? $previous;
        if (in_array($theme, ['modern-business','paper','shop'], true) && $def['type'] !== 'select') {
            if (!is_scalar($raw)) respond(['ok'=>false,'error'=>'Invalid theme setting: '.$key],400);
            $value = trim((string)$raw);
            if ($def['type'] === 'color' && !preg_match('/^#[0-9a-fA-F]{3,8}$/D', $value)) respond(['ok'=>false,'error'=>'Invalid colour: '.$key],400);
            if ($def['type'] === 'number' && (!is_numeric($value) || (float)$value < $def['min'] || (float)$value > $def['max'])) respond(['ok'=>false,'error'=>'Invalid width: '.$key],400);
            $validatedCapabilities[$key] = $value;
            continue;
        }
        $value = (string)$raw;
        if (!array_key_exists($value, $def['options'])) {
            respond(['ok'=>false,'error'=>'Invalid value for theme capability: ' . $key], 400);
        }
        $validatedCapabilities[$key] = $value;
    }
    $oldCapabilities = $cfg['theme_settings']['_capabilities'][$theme] ?? [];
    if (!is_array($oldCapabilities)) $oldCapabilities = [];
    if ($oldCapabilities !== $validatedCapabilities) $changed = true;

    $homePolicy=(string)($data['homepagePolicy']??$cfg['homepage_policy']??'automatic');
    if(!in_array($homePolicy,['automatic','preserve'],true))respond(['ok'=>false,'error'=>'Invalid homepage policy.'],400);
    if(($cfg['homepage_policy']??'automatic')!==$homePolicy)$changed=true;
    $cfg['homepage_policy']=$homePolicy;
    $cfg['wow']=$wowOptions;
    $cfg['website_folder']=$websiteFolder;
    $cfg['local_only_paths']=$localOnlyPaths;
    if($authoredSource!==''){$cfg['migration']['sourceRoot']=$authoredSource;$cfg['migration']['sourceReadOnly']=true;}
    $cfg['navigation']['visible_items']=(int)$limit;
    $cfg['website_language']=$websiteLanguage;
    $cfg['multilingual']['enabled']=$multilingualEnabled;
    $cfg['authored_content']['mode']=$newAuthoredMode;
    $cfg['name'] = $name;
    $cfg['site_title'] = $siteTitle;
    $cfg['site_subtitle'] = $siteSubtitle;
    $cfg['ai_crawl_policy'] = $aiCrawlPolicy;
    $cfg['site_search'] = $siteSearch;
    $cfg['footer'] = $footer;
    $cfg['theme'] = $theme;
    if (!isset($cfg['theme_settings']) || !is_array($cfg['theme_settings'])) $cfg['theme_settings'] = [];
    if (!isset($cfg['theme_settings']['_capabilities']) || !is_array($cfg['theme_settings']['_capabilities'])) $cfg['theme_settings']['_capabilities'] = [];
    $cfg['theme_settings']['_capabilities'][$theme] = $validatedCapabilities;
    $cfg['updated_at'] = gmdate('c');

    $json = json_encode($cfg, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE) . PHP_EOL;
    if (file_put_contents($configFile, $json, LOCK_EX) === false) {
        respond(['ok'=>false,'error'=>'Could not save project settings.'], 500);
    }

    if ($changed) {
        $stateDir = $p['root'] . '/storage/rp';
        if (!is_dir($stateDir)) @mkdir($stateDir, 0775, true);
        @unlink($stateDir . '/preflight-state.json');
        @unlink($stateDir . '/preview-state.txt');
        @unlink($stateDir . '/local-production-state.txt');
        rp_preserve_website_changes($p);
    @unlink($stateDir . '/publish-state.json');
        file_put_contents($stateDir . '/build-state.txt', 'settings-changed' . PHP_EOL, LOCK_EX);
    }

    respond(['ok'=>true,'message'=>$changed ? 'Project settings saved. Run Preflight and Build to publish the changes.' : 'Project settings saved.']);
}


function run_cli_php(string $script, string $projectId): array {
    $engineRoot = dirname(__DIR__);
    if (!is_file($script)) {
        return ['ok'=>false,'exitCode'=>127,'output'=>"Helper is missing: {$script}"];
    }

    $cmd = escapeshellarg($engineRoot.'/runtime/php/php.exe') . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($projectId);
    $descriptors = [
        1 => ['pipe','w'],
        2 => ['redirect',1],
    ];

    $env = getenv();
$env['PATH'] = $engineRoot . '\runtime\php;C:\Windows\System32;C:\Windows';
unset($env['PHPRC'], $env['PHP_INI_SCAN_DIR']);

$proc = @proc_open($cmd, $descriptors, $pipes, dirname($script), $env);
    if (!is_resource($proc)) {
        return ['ok'=>false,'exitCode'=>126,'output'=>'Could not start RP helper process.'];
    }

    $stdout = stream_get_contents($pipes[1]);
    $stderr = '';
    fclose($pipes[1]);
    $code = proc_close($proc);

    $out = trim((string)$stdout . (($stderr !== '') ? "\n" . $stderr : ''));
    return ['ok'=>($code === 0),'exitCode'=>$code,'output'=>$out];
}

if ($action === 'prepare-thebrain-export') {
    $data=body_json(); $id=(string)($data['projectId']??''); $p=find_project($projects,$id);
    if(!$p) respond(['ok'=>false,'error'=>'Unknown project.'],400);
    if($p['source']!=='TheBrain') respond(['ok'=>false,'error'=>'This project does not use TheBrain as its source.'],400);

    $src=source_state($p);
    if($src['status']==='running') respond(['ok'=>false,'error'=>'Website content is being updated. Wait until it has finished.'],409);

    $export=$p['root'].'/brain/export';
    $brainDir=dirname($export);
    $stateDir=$p['root'].'/storage/rp';
    $previous=$stateDir.'/thebrain-export-previous';

    if(!is_dir($brainDir) && !@mkdir($brainDir,0777,true) && !is_dir($brainDir)) {
        respond(['ok'=>false,'error'=>'Could not create the project Brain folder.'],500);
    }
    if(!is_dir($stateDir) && !@mkdir($stateDir,0777,true) && !is_dir($stateDir)) {
        respond(['ok'=>false,'error'=>'Could not create the TLF project state folder.'],500);
    }

    if(file_exists($previous) || is_link($previous)) {
        if($src['status']!=='success') {
            respond([
                'ok'=>false,
                'error'=>'RP is still keeping the previous TheBrain export safe because the replacement has not been validated yet. Finish “Update website content” first.'
            ],409);
        }
        try {
            rp_remove_tree_permanently($previous);
        } catch(Throwable $e) {
            respond(['ok'=>false,'error'=>$e->getMessage()],500);
        }
    }

    if(is_dir($export) && rp_directory_has_entries($export)) {
        if(!@rename($export,$previous)) {
            respond([
                'ok'=>false,
                'error'=>'RP could not safely set aside the current TheBrain export. Close programs that may be using that folder and try again.'
            ],500);
        }
    } elseif(is_dir($export)) {
        @rmdir($export);
    }

    if(!is_dir($export) && !@mkdir($export,0777,true) && !is_dir($export)) {
        if(is_dir($previous) && !is_dir($export)) @rename($previous,$export);
        respond(['ok'=>false,'error'=>'RP could not create a fresh empty TheBrain export folder.'],500);
    }

    write_source_state($p,[
        'status'=>'awaiting-export',
        'message'=>'Export folder is ready. Export your Brain from TheBrain into this folder.',
        'preparedAt'=>date(DATE_ATOM)
    ]);

    if (open_local_path($export)) {
        respond([
            'ok'=>true,
            'message'=>'TheBrain export folder is ready and has been opened. Your previous export is being kept safe until the new one is validated.'
        ]);
    }

    respond([
        'ok'=>true,
        'message'=>'TheBrain export folder is ready. Your previous export is being kept safe until the new one is validated.'
    ]);
}
if ($action === 'content-conflict-resolve') {
    $data=body_json();$id=trim((string)($data['projectId']??''));$nodeId=trim((string)($data['nodeId']??''));$choice=trim((string)($data['choice']??''));
    $p=find_project($projects,$id);
    if(!$p) respond(['ok'=>false,'error'=>'Unknown project.'],404);
    if($p['source']!=='TheBrain') respond(['ok'=>false,'error'=>'Content conflict resolution is only available for TheBrain projects.'],400);
    if(!in_array($choice,['editable','source'],true)) respond(['ok'=>false,'error'=>'Choose Keep existing HTML or Use text from source.'],400);
    $report=read_json_file($p['root'].'/CONTENT-SYNC-CONFLICTS.json') ?: [];$conflicts=is_array($report['conflicts']??null)?$report['conflicts']:[];$conflict=null;
    foreach($conflicts as $c) if(is_array($c)&&(string)($c['id']??'')===$nodeId){$conflict=$c;break;}
    if(!$conflict) respond(['ok'=>false,'error'=>'This content conflict is no longer available. Run Update website content again.'],409);
    if(!array_key_exists('sourceContent',$conflict)||!array_key_exists('editableContent',$conflict)||empty($conflict['sourceHash'])) {
        respond(['ok'=>false,'error'=>'Conflict details were created by an older sync. Click Update website content once more, then resolve the conflict.'],409);
    }
    $url=(string)($conflict['url']??'');$editableFile=rp_editable_file_for_url($p,$url);
    if($editableFile===null) respond(['ok'=>false,'error'=>'Editable page source could not be found; nothing was changed.'],409);
    $html=(string)@file_get_contents($editableFile);
    if(!preg_match('~<!--\\s*RP:CONTENT-START\\s*-->(.*?)<!--\\s*RP:CONTENT-END\\s*-->~is',$html,$mm)) respond(['ok'=>false,'error'=>'Editable page has no RP content markers; nothing was changed.'],409);
    $currentEditable=trim((string)$mm[1]);
    $state=read_json_file($p['root'].'/storage/rp/content-sync-state.json') ?: ['schemaVersion'=>'2.0','pages'=>[]];
    if((string)($state['schemaVersion']??'')!=='2.0') respond(['ok'=>false,'error'=>'Content sync baseline is not Phase 2.3. Run Update website content to establish a safe baseline.'],409);
    if(!is_array($state['pages']??null)) $state['pages']=[];
    $sourceHash=(string)$conflict['sourceHash'];
    if($choice==='source'){
        // Explicit authorization: replace ONLY the RP marker-owned region.
        // Before changing user-owned HTML, preserve the complete page in RP storage.
        $backupStamp=date('Ymd-His');
        $safeNode=preg_replace('~[^a-zA-Z0-9._-]+~','-', $nodeId) ?: 'page';
        $backupDir=$p['root'].'/storage/rp/content-conflict-backups/'.$backupStamp.'-'.$safeNode;
        if(!is_dir($backupDir)&&!@mkdir($backupDir,0777,true)&&!is_dir($backupDir)) respond(['ok'=>false,'error'=>'RP could not create a safety backup. Existing HTML was not changed.'],500);
        $backupFile=$backupDir.'/index.html';
        if(!@copy($editableFile,$backupFile)) respond(['ok'=>false,'error'=>'RP could not create a safety backup. Existing HTML was not changed.'],500);
        @file_put_contents($backupDir.'/backup.json',json_encode([
            'schemaVersion'=>'1.0','createdAt'=>date(DATE_ATOM),'projectId'=>$id,'nodeId'=>$nodeId,
            'url'=>$url,'originalFile'=>$editableFile,'reason'=>'Before Use text from source conflict resolution'
        ],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n",LOCK_EX);
        rp_replace_marker_content($editableFile,(string)$conflict['sourceContent']);
        $currentEditable=trim((string)$conflict['sourceContent']);
        $override=false;$decision='source-resolved';$message='Text from source selected. The previous HTML was backed up; only the RP content section was replaced.';
    }else{
        $override=true;$decision='editable-resolved';$message='Existing HTML selected. The existing HTML was left unchanged.';
    }
    $state['pages'][$nodeId]=[
        'url'=>$url,'sourceHash'=>$sourceHash,'sourceKind'=>'thebrain-notes-body',
        'editableHash'=>rp_content_hash($currentEditable),'editableOverride'=>$override,'decision'=>$decision
    ];
    rp_save_content_sync_state($p['root'],$state);
    @unlink($p['root'].'/CONTENT-SYNC-CONFLICTS.json');

    // Complete the Update automatically after the explicit choice. The same
    // background worker and canonical sync helper are used as the normal button.
    $src=source_state($p);
    if(!$src['ready']) respond(['ok'=>false,'error'=>$message.' The choice was saved, but the TheBrain export is no longer complete.'],409);
    if(PHP_OS_FAMILY!=='Windows') respond(['ok'=>false,'error'=>$message.' The choice was saved. Run Update website content to complete synchronization.'],409);
    $helper=$engineRoot.'/bin/sync-canonical-brain.php';$worker=__DIR__.'/source-sync-worker.php';
    if(!is_file($helper)||!is_file($worker)) respond(['ok'=>false,'error'=>$message.' The choice was saved, but the sync worker is unavailable.'],500);
    $stateDir=$p['root'].'/storage/rp';if(!is_dir($stateDir))mkdir($stateDir,0777,true);
    write_source_state($p,['status'=>'running','message'=>'Applying content conflict choice…','startedAt'=>date(DATE_ATOM)]);
    $launcher=$stateDir.'/start-source-sync-worker.cmd';$log=$stateDir.'/source-sync-worker.log';$q=fn(string $v):string=>'"'.str_replace('"','""',$v).'"';
    $cmd="@echo off\r\n".$q(dirname(__DIR__).'/runtime/php/php.exe').' '.$q($worker).' --engine-root '.$q($engineRoot).' --project-id '.$q($id).' --export '.$q($src['path']).' >> '.$q($log)." 2>&1\r\n";
    file_put_contents($launcher,$cmd,LOCK_EX);launch_windows_cmd_background($launcher);
    respond(['ok'=>true,'message'=>$message.' Updating website content…']);
}

if ($action === 'source-sync') {
    $data=body_json(); $id=(string)($data['projectId']??''); $p=find_project($projects,$id);
    if(!$p) respond(['ok'=>false,'error'=>'Unknown project.'],400);
    if($p['source']!=='TheBrain') respond(['ok'=>false,'error'=>'This project does not use TheBrain as its source.'],400);
    $src=source_state($p);
    if(!$src['ready']) respond(['ok'=>false,'error'=>'TheBrain export is incomplete. Put thoughts.json and links.json in the project brain/export folder first.'],400);
    if($src['status']==='running') respond(['ok'=>false,'error'=>'Source synchronization is already running.'],409);
    if(PHP_OS_FAMILY!=='Windows') respond(['ok'=>false,'error'=>'Background source synchronization is currently a Windows local adapter.'],400);
    $helper=$engineRoot.'/bin/sync-canonical-brain.php'; $worker=__DIR__.'/source-sync-worker.php';
    if(!is_file($helper)) respond(['ok'=>false,'error'=>'Canonical TheBrain sync helper is missing.'],400);
    if(!is_file($worker)) respond(['ok'=>false,'error'=>'Source sync worker is missing.'],400);
    $stateDir=$p['root'].'/storage/rp'; if(!is_dir($stateDir)) mkdir($stateDir,0777,true);
    write_source_state($p,['status'=>'running','message'=>'Updating website content…','startedAt'=>date(DATE_ATOM)]);
    $launcher=$stateDir.'/start-source-sync-worker.cmd'; $log=$stateDir.'/source-sync-worker.log';
    $q=fn(string $v):string=>'"'.str_replace('"','""',$v).'"';
    $cmd="@echo off\r\n".$q(dirname(__DIR__).'/runtime/php/php.exe').' '.$q($worker).' --engine-root '.$q($engineRoot).' --project-id '.$q($id).' --export '.$q($src['path']).' >> '.$q($log)." 2>&1\r\n";
    file_put_contents($launcher,$cmd,LOCK_EX); launch_windows_cmd_background($launcher);
    respond(['ok'=>true,'message'=>'Website content update started.']);
}

if ($action === 'open-source-folder') {
    $data=body_json(); $id=(string)($data['projectId']??''); $p=find_project($projects,$id);
    if(!$p) respond(['ok'=>false,'error'=>'Unknown project.'],400);
    if($p['source']==='TheBrain') {
        $dir=$p['root'].'/brain/export';
        if(!is_dir($dir)) @mkdir($dir,0777,true);
    } elseif($p['source']==='Spreadsheet' || $p['source']==='RP JSON' || $p['source']==='Office document' || in_array($p['source'],['Markdown','OPML'],true)) {
        $dir=$p['root'].'/source';
        if(!is_dir($dir)) @mkdir($dir,0777,true);
    } else {
        $dir=$p['root'];
    }
    if (open_local_path($dir)) {
        respond(['ok'=>true]);
    }
    respond(['ok'=>false,'error'=>'The source folder could not be opened.'],400);
}


if ($action === 'import-report') {
    $data = body_json();
    $id = (string)($data['projectId'] ?? '');
    $p = find_project($projects, $id);
    if (!$p) respond(['ok'=>false,'error'=>'Unknown project.'], 400);

    try {
        respond(['ok'=>true,'report'=>import_report_data($p)]);
    } catch (Throwable $e) {
        respond(['ok'=>false,'error'=>$e->getMessage()], 400);
    }
}

if ($action === 'import-report-download') {
    $id = trim((string)($_GET['projectId'] ?? ''));
    $p = find_project($projects, $id);
    if (!$p) respond(['ok'=>false,'error'=>'Unknown project.'], 400);

    try {
        $report = import_report_data($p);
        $markdown = import_report_markdown($report);
        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '-', $id) ?: 'project';
        header('Content-Type: text/markdown; charset=utf-8');
        header('Content-Disposition: attachment; filename="RP-Import-Report-' . $safe . '.md"');
        header('Content-Length: ' . strlen($markdown));
        echo $markdown;
        exit;
    } catch (Throwable $e) {
        respond(['ok'=>false,'error'=>$e->getMessage()], 400);
    }
}



if(in_array($action,['pages-list','pages-create','pages-update','pages-delete','pages-translation'],true)) {
 $p=find_project($projects,(string)($_POST['projectId']??$_GET['projectId']??''));if(!$p)respond(['ok'=>false,'error'=>'Select a project.'],400);
 if($action==='pages-list')respond(['ok'=>true]+tlf_pages_options($p));
 if(($_SERVER['REQUEST_METHOD']??'')!=='POST')respond(['ok'=>false,'error'=>'Use POST.'],405);
 @mkdir($p['root'].'/storage/rp',0775,true);$lock=fopen($p['root'].'/storage/rp/document-import.lock','c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))respond(['ok'=>false,'error'=>'A project update is running.'],409);
 try{$out=['ok'=>true]+tlf_pages_mutate($p,$action,$_POST);}catch(Throwable $e){$out=['ok'=>false,'error'=>$e->getMessage()];}flock($lock,LOCK_UN);fclose($lock);respond($out,$out['ok']?200:422);
}

if(in_array($action,['media-list','media-sync','media-import','media-update','media-delete','media-preview'],true)) {
 $p=find_project($projects,(string)($_POST['projectId']??$_GET['projectId']??''));if(!$p)respond(['ok'=>false,'error'=>'Select a project.'],400);
 if($action==='media-list')respond(['ok'=>true]+tlf_media_options($p));
 if($action==='media-preview'){try{$f=tlf_media_path($p,(string)($_GET['image']??''));}catch(Throwable $e){respond(['ok'=>false],404);}header('Content-Type: '.(['png'=>'image/png','jpg'=>'image/jpeg','gif'=>'image/gif','webp'=>'image/webp'][pathinfo($f,PATHINFO_EXTENSION)]));header('X-Content-Type-Options: nosniff');header('Cache-Control: no-store');readfile($f);exit;}
 if(($_SERVER['REQUEST_METHOD']??'')!=='POST')respond(['ok'=>false,'error'=>'Use POST.'],405);
 @mkdir($p['root'].'/storage/rp',0775,true);$lock=fopen($p['root'].'/storage/rp/document-import.lock','c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))respond(['ok'=>false,'error'=>'A project update is running.'],409);
 try{$out=['ok'=>true]+tlf_media_mutate($p,$action,$_POST);}catch(Throwable $e){$out=['ok'=>false,'error'=>$e->getMessage()];}flock($lock,LOCK_UN);fclose($lock);respond($out,$out['ok']?200:422);
}

if(in_array($action,['gallery-options','gallery-save','gallery-preview','gallery-upload-chunk','gallery-new-page'],true)) {
 $p=find_project($projects,(string)($_POST['projectId']??$_GET['projectId']??''));if(!$p)respond(['ok'=>false,'error'=>'Select a project.'],400);
 if($action==='gallery-options')respond(['ok'=>true]+tlf_gallery_options($p));
 if($action==='gallery-preview'){
  $id=(string)($_GET['image']??'');if(!preg_match('/^[a-f0-9]{64}\.(png|jpg|gif|webp)$/',$id))respond(['ok'=>false],404);
  $f=$p['root'].'/images/gallery/'.$id;if(!is_file($f))respond(['ok'=>false],404);
  header('Content-Type: '.(['png'=>'image/png','jpg'=>'image/jpeg','gif'=>'image/gif','webp'=>'image/webp'][pathinfo($f,PATHINFO_EXTENSION)]));header('X-Content-Type-Options: nosniff');header('Cache-Control: no-store');readfile($f);exit;
 }
 if(($_SERVER['REQUEST_METHOD']??'')!=='POST')respond(['ok'=>false,'error'=>'Use POST.'],405);
 if($action==='gallery-upload-chunk'){try{respond(['ok'=>true]+tlf_gallery_chunk($p,$_POST,$_FILES['chunk']??[]));}catch(Throwable $e){respond(['ok'=>false,'error'=>$e->getMessage()],422);}}
 @mkdir($p['root'].'/storage/rp',0775,true);$lock=fopen($p['root'].'/storage/rp/document-import.lock','c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))respond(['ok'=>false,'error'=>'A project update is running. Try again shortly.'],409);
 try{$out=['ok'=>true]+($action==='gallery-new-page'?tlf_gallery_new_page($p,$_POST):tlf_gallery_save($p,$_POST,$_FILES['photos']??[]));}catch(Throwable $e){$out=['ok'=>false,'error'=>$e->getMessage()];}flock($lock,LOCK_UN);fclose($lock);respond($out,$out['ok']?200:422);
}

if(in_array($action,['favicon-options','favicon-preview','favicon-save'],true)){
    $p=find_project($projects,(string)($_POST['projectId']??$_GET['projectId']??''));
    if(!$p)respond(['ok'=>false,'error'=>'Select a project.'],400);
    if($action==='favicon-options')respond(['ok'=>true]+tlf_favicon_options($p));
    if($action==='favicon-preview'){
        $files=ProjectFavicon::files($engineRoot,$p['root']);$file=$files['png']??'';
        if(!$file||!is_file($file))respond(['ok'=>false,'error'=>'Favicon not found.'],404);
        header('Content-Type: image/png');header('X-Content-Type-Options: nosniff');readfile($file);exit;
    }
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')respond(['ok'=>false,'error'=>'Use POST.'],405);
    @mkdir($p['root'].'/storage/rp',0775,true);$lock=fopen($p['root'].'/storage/rp/document-import.lock','c');
    if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))respond(['ok'=>false,'error'=>'A project update is running. Try again shortly.'],409);
    try{$out=['ok'=>true]+tlf_favicon_save($p,$_POST,$_FILES['icon']??[]);}catch(Throwable $e){$out=['ok'=>false,'error'=>$e->getMessage()];}
    flock($lock,LOCK_UN);fclose($lock);respond($out,$out['ok']?200:422);
}

if ($action === 'document-image-options' || $action === 'document-image-preview' || $action === 'document-main-image') {
    $id=(string)($_POST['projectId']??$_GET['projectId']??'');$p=find_project($projects,$id);
    if(!$p)respond(['ok'=>false,'error'=>'Select a project.'],400);
    if($action==='document-image-options')respond(['ok'=>true]+tlf_document_hero_options($p));
    if($action==='document-image-preview') {
        $file='';
        if(($_GET['cover']??'')==='1'){
            $cfg=read_json_file($p['root'].'/project.json')?:[];$rel=(string)($cfg['document_hero']['path']??'');
            if(preg_match('~^images/document-cover/main\.(png|jpg|gif|webp)$~',$rel))$file=$p['root'].'/'.$rel;
        } else {
            $name=(string)($_GET['image']??'');if(preg_match('/^[a-f0-9]{64}\.(png|jpg|gif|webp)$/',$name))$file=$p['root'].'/images/document/'.$name;
        }
        if($file==='' || !is_file($file))respond(['ok'=>false,'error'=>'Image not found.'],404);
        $mime=['png'=>'image/png','jpg'=>'image/jpeg','gif'=>'image/gif','webp'=>'image/webp'][pathinfo($file,PATHINFO_EXTENSION)];
        header('Content-Type: '.$mime);header('X-Content-Type-Options: nosniff');header('Cache-Control: no-store');readfile($file);exit;
    }
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')respond(['ok'=>false,'error'=>'Use POST to save an image.'],405);
    $dir=$p['root'].'/storage/rp';if(!is_dir($dir))@mkdir($dir,0775,true);
    $lock=fopen($dir.'/document-import.lock','c');
    if(!$lock || !flock($lock,LOCK_EX|LOCK_NB))respond(['ok'=>false,'error'=>'A document update is running. Try again when it finishes.'],409);
    try{$result=tlf_document_hero_save($p,$_POST,$_FILES['imageFile']??[]);$response=['ok'=>true]+$result;}
    catch(Throwable $e){$response=['ok'=>false,'error'=>$e->getMessage()];}
    flock($lock,LOCK_UN);fclose($lock);respond($response,$response['ok']?200:422);
}


if($action==='text-source-import'){
    $p=find_project($projects,trim((string)($_POST['projectId']??'')));
    if(!$p || !in_array($p['source'],['Markdown','OPML'],true))respond(['ok'=>false,'error'=>'Select a Markdown or OPML project.'],400);
    $lockDir=$p['root'].'/storage/rp';@mkdir($lockDir,0775,true);$lock=fopen($lockDir.'/document-import.lock','c');
    if(!$lock || !flock($lock,LOCK_EX|LOCK_NB))respond(['ok'=>false,'error'=>'A project update is running. Try again shortly.'],409);
    $stage=$p['root'].'/source/.text-'.bin2hex(random_bytes(8));
    try{
        $uploads=$_FILES['textSource']??[];
        if((int)($_POST['textSourceCount']??0)!==count($uploads['name']??[]))throw new RuntimeException('Not all source files arrived. Use a ZIP or increase PHP max_file_uploads.');
        $result=tlf_text_upload(strtolower($p['source']),$uploads,$stage,$p['name']);rp_validate_canonical_graph($result['graph']);
        tlf_text_commit($result,$stage,$p['root']);rp_invalidate_after_source_change($p);
        $response=['ok'=>true,'message'=>$result['state']['message'],'warnings'=>$result['warnings'],'summary'=>$result['summary']];
    }catch(Throwable $e){$response=['ok'=>false,'error'=>'Source import stopped: '.$e->getMessage()];}
    if(is_dir($stage)){try{rp_remove_tree_permanently($stage);}catch(Throwable $cleanup){}}
    flock($lock,LOCK_UN);fclose($lock);respond($response,$response['ok']?200:422);
}

if ($action === 'document-import') {
    $id=trim((string)($_POST['projectId']??''));
    $p=find_project($projects,$id);
    if (!$p || $p['source']!=='Office document') respond(['ok'=>false,'error'=>'Select a document source project first.'],400);
    $docConfig=read_json_file($p['root'].'/project.json')?:[];
    if(!empty($docConfig['multilingual_documents'])){try{respond(['ok'=>true]+tlf_multilingual_import($p,$_POST,$_FILES['document']??[]));}catch(Throwable $e){respond(['ok'=>false,'error'=>$e->getMessage()],422);}}
    $lockDir=$p['root'].'/storage/rp';
    if (!is_dir($lockDir)) @mkdir($lockDir,0775,true);
    $lock=fopen($lockDir.'/document-import.lock','c');
    if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) respond(['ok'=>false,'error'=>'Another document import is running.'],409);
    $stage=$p['root'].'/source/.document-'.bin2hex(random_bytes(8));
    try {
        $result=tlf_document_upload($_FILES['document']??[], $stage, $p['name']);
        $state=$result['state'];
        rp_validate_canonical_graph($result['graph']);
        $managed=$p['root'].'/source/document.'.$state['extension'];
        $state['path']='source/document.'.$state['extension'];
        $backup=$lockDir.'/document-backups/'.date('Ymd-His').'-'.bin2hex(random_bytes(3));
        if (!mkdir($backup,0775,true)) throw new RuntimeException('Could not create document backup.');
        $old=read_json_file($lockDir.'/document-source.json')?:[];
        $old['path']=office_source_path($p['root'],(string)($old['path']??''));
        $targets=[$p['root'].'/graph.json',$lockDir.'/document-source.json',$p['root'].'/project.json',$managed];
        if (!empty($old['path']) && is_file($old['path'])) {
            if (!copy($old['path'],$backup.'/previous-source.'.pathinfo($old['path'],PATHINFO_EXTENSION))) throw new RuntimeException('Could not back up previous document.');
        }
        $previous=[];
        foreach ($targets as $i=>$target) {
            $previous[$target]=is_file($target)?$backup.'/restore-'.$i:null;
            if ($previous[$target]!==null && !copy($target,$previous[$target])) throw new RuntimeException('Could not back up active project files.');
        }
        $imageTarget=$p['root'].'/images/document';$oldImagesMoved=false;$newImagesInstalled=false;
        if(!is_dir($p['root'].'/images') && !mkdir($p['root'].'/images',0775,true))throw new RuntimeException('Could not create image storage.');
        // Stage every replacement before touching active files. Roll back any partial commit.
        try {
            tlf_document_write_json($stage.'/graph.json',$result['graph']);
            tlf_document_write_json($stage.'/state.json',$state);
            $cfg=read_json_file($p['root'].'/project.json');
            if (!$cfg) throw new RuntimeException('The project configuration is invalid.');
            $cfg['content_mode']='graph'; $cfg['graph_file']='graph.json';
            tlf_document_write_json($stage.'/project.json',$cfg);
            if(is_dir($imageTarget)){if(!rename($imageTarget,$backup.'/images-document'))throw new RuntimeException('Could not back up document images.');$oldImagesMoved=true;}
            if(!rename($stage.'/media',$imageTarget))throw new RuntimeException('Could not activate document images.');
            $newImagesInstalled=true;
            $replacements=[$managed=>$result['state']['path'],$p['root'].'/graph.json'=>$stage.'/graph.json',
                $lockDir.'/document-source.json'=>$stage.'/state.json',$p['root'].'/project.json'=>$stage.'/project.json'];
            foreach($replacements as $target=>$replacement) {
                if (is_file($target) && !unlink($target)) throw new RuntimeException('Could not replace an active project file.');
                if (!rename($replacement,$target)) throw new RuntimeException('Could not activate document import.');
            }
        } catch (Throwable $e) {
            $restoreErrors=[];
            if($newImagesInstalled){try{rp_remove_tree_permanently($imageTarget);}catch(Throwable $restore){$restoreErrors[]='images';}}
            if($oldImagesMoved && !rename($backup.'/images-document',$imageTarget))$restoreErrors[]='previous images';
            foreach($previous as $target=>$restore) {
                if($restore!==null){if(!copy($restore,$target))$restoreErrors[]=basename($target);}
                elseif(is_file($target) && !unlink($target))$restoreErrors[]=basename($target);
            }
            if($restoreErrors)throw new RuntimeException('Automatic restore needs attention ('.implode(', ',$restoreErrors).'). Recovery files: '.$backup,0,$e);
            throw $e;
        }
        rp_invalidate_after_source_change($p);
        $response=['ok'=>true,'message'=>$state['message'],'warnings'=>$state['warnings'],'summary'=>$state['summary']];
    } catch (Throwable $e) { $response=['ok'=>false,'error'=>'Document import stopped: '.$e->getMessage()]; }
    if (is_dir($stage)) { try { rp_remove_tree_permanently($stage); } catch (Throwable $e) {} }
    flock($lock,LOCK_UN); fclose($lock);
    respond($response,$response['ok']?200:422);
}

if ($action === 'rpjson-import') {
    $id = trim((string)($_POST['projectId'] ?? ''));
    $p = find_project($projects, $id);
    if (!$p) respond(['ok'=>false,'error'=>'Unknown project.'], 400);
    if ($p['source'] !== 'RP JSON') respond(['ok'=>false,'error'=>'This project does not use RP JSON as its source.'], 400);
    if (!isset($_FILES['rpjson']) || !is_array($_FILES['rpjson'])) {
        respond(['ok'=>false,'error'=>'Choose a canonical RP JSON file first.'], 400);
    }

    try {
        $result = rp_activate_json_source_upload($p, $_FILES['rpjson']);
        respond([
            'ok'=>true,
            'message'=>$result['message'],
            'summary'=>$result['summary'],
            'warnings'=>$result['warnings'],
        ]);
    } catch (Throwable $e) {
        @unlink($p['root'] . '/graph.json.rpjson-new');
        respond(['ok'=>false,'error'=>'RP JSON import stopped: ' . $e->getMessage()], 422);
    }
}

if ($action === 'spreadsheet-import') {
    $id = trim((string)($_POST['projectId'] ?? ''));
    $p = find_project($projects, $id);
    if (!$p) respond(['ok'=>false,'error'=>'Unknown project.'], 400);
    if ($p['source'] !== 'Spreadsheet') respond(['ok'=>false,'error'=>'This project does not use Spreadsheet as its source.'], 400);
    if (!isset($_FILES['spreadsheet']) || !is_array($_FILES['spreadsheet'])) respond(['ok'=>false,'error'=>'Choose an Excel (.xlsx), Calc (.ods) or CSV (.csv) spreadsheet first.'], 400);
    $upload = $_FILES['spreadsheet'];
    if ((int)($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) respond(['ok'=>false,'error'=>'Spreadsheet upload failed.'], 400);
    $originalName = basename((string)($upload['name'] ?? 'source.xlsx'));
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    if (!in_array($ext, ['xlsx','csv','ods'], true)) respond(['ok'=>false,'error'=>'Choose an Excel (.xlsx), Calc (.ods) or CSV (.csv) spreadsheet.'], 400);

    $sourceDir = $p['root'] . '/source';
    $stateDir = $p['root'] . '/storage/rp';
    $backupDir = $p['root'] . '/storage/rp/spreadsheet-backups/' . date('Ymd-His').'-'.bin2hex(random_bytes(4));
    foreach ([$sourceDir,$stateDir] as $dir) if (!is_dir($dir) && !mkdir($dir,0775,true) && !is_dir($dir)) respond(['ok'=>false,'error'=>'Could not create Spreadsheet Source storage.'],500);

    $importLock=fopen($stateDir.'/document-import.lock','c');
    if(!$importLock||!flock($importLock,LOCK_EX|LOCK_NB))respond(['ok'=>false,'error'=>'A project import is running. Try again shortly.'],409);
    $saved=[];$mediaMoved=false;$mediaInstalled=false;
    $incoming = $sourceDir . '/.incoming-' . bin2hex(random_bytes(4)) . '.' . $ext;
    $tmpName = (string)($upload['tmp_name'] ?? '');
    if ($tmpName === '' || !is_uploaded_file($tmpName) || !move_uploaded_file($tmpName, $incoming)) respond(['ok'=>false,'error'=>'Could not store the uploaded spreadsheet.'],500);

    $mediaUploads = [];
    try {
        $mediaUploads = rp_spreadsheet_uploaded_media();
    } catch (Throwable $e) {
        @unlink($incoming);
        respond(['ok'=>false,'error'=>'Spreadsheet media import stopped: '.$e->getMessage()], 422);
    }
    $mediaRoot = $p['root'] . '/images/spreadsheet';
    $mediaStage = $p['root'] . '/images/.spreadsheet-incoming-' . bin2hex(random_bytes(4));
    $replaceMedia = count($mediaUploads) > 0;

    $previousErrorHandler = set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) return false;
        throw new ErrorException($message, 0, $severity, $file, $line);
    });

    try {
        $availableImages = $replaceMedia
            ? rp_stage_spreadsheet_media($mediaUploads, $mediaStage)
            : rp_spreadsheet_media_files($mediaRoot);
        $result = rp_spreadsheet_to_graph($incoming, $p['name'], $availableImages);
        $result['graph']['source']['file'] = $originalName;
        $saved=tlf_spreadsheet_snapshot($p['root'],$sourceDir.'/'.$originalName,$backupDir.'/transaction');
        $graphJson = json_encode($result['graph'], JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR) . PHP_EOL;
        $graphTmp = $p['root'] . '/graph.json.spreadsheet-new';
        if (file_put_contents($graphTmp, $graphJson, LOCK_EX) === false) throw new RuntimeException('Could not write the imported graph.');
        json_decode((string)file_get_contents($graphTmp), true, 512, JSON_THROW_ON_ERROR);

        $currentState = read_json_file($stateDir . '/spreadsheet-source.json') ?: [];
        $oldSource = trim((string)($currentState['path'] ?? ''));
        if ((is_file($p['root'].'/graph.json') || ($oldSource !== '' && is_file($oldSource)))) {
            if (!is_dir($backupDir) && !mkdir($backupDir,0775,true) && !is_dir($backupDir)) throw new RuntimeException('Could not create spreadsheet backup folder.');
            if (is_file($p['root'].'/graph.json')) copy($p['root'].'/graph.json', $backupDir.'/graph.json');
            if ($oldSource !== '' && is_file($oldSource)) copy($oldSource, $backupDir.'/'.basename($oldSource));
        }

        $managed = $sourceDir . '/' . $originalName;
        foreach (glob($sourceDir . '/*') ?: [] as $existing) {
            if (!is_file($existing) || $existing === $incoming || $existing === $managed) continue;
            $e = strtolower(pathinfo($existing, PATHINFO_EXTENSION));
            if (!in_array($e, ['xlsx','csv','ods'], true)) continue;
            if (!is_dir($backupDir) && !mkdir($backupDir,0775,true) && !is_dir($backupDir)) throw new RuntimeException('Could not create spreadsheet backup folder.');
            if(!rename($existing, $backupDir.'/'.basename($existing)))throw new RuntimeException('Could not back up the previous spreadsheet source.');
        }
        if (is_file($managed)) {
            if (!is_dir($backupDir) && !mkdir($backupDir,0775,true) && !is_dir($backupDir)) throw new RuntimeException('Could not create spreadsheet backup folder.');
            if(!rename($managed, $backupDir.'/'.basename($managed)))throw new RuntimeException('Could not back up the current spreadsheet source.');
        }
        if ($replaceMedia) {
            if (is_dir($mediaRoot)) {
                if (!is_dir($backupDir) && !mkdir($backupDir,0775,true) && !is_dir($backupDir)) throw new RuntimeException('Could not create spreadsheet backup folder.');
                $mediaBackup = $backupDir . '/images-spreadsheet';
                if (!rename($mediaRoot, $mediaBackup)) throw new RuntimeException('Could not back up the previous Spreadsheet media folder.');
                $mediaMoved=true;
            }
            $mediaParent = dirname($mediaRoot);
            if (!is_dir($mediaParent) && !mkdir($mediaParent,0775,true) && !is_dir($mediaParent)) throw new RuntimeException('Could not create project images folder.');
            if (!rename($mediaStage, $mediaRoot)) throw new RuntimeException('Could not activate Spreadsheet media.');
            $mediaInstalled=true;
        }
        // Windows can keep an uploaded XLSX temporarily locked after it has been
        // inspected as a ZIP archive. A same-directory rename can then fail with
        // "Access denied (code: 5)" even though the file is readable.
        // Activate the validated source by copying it to its managed name first.
        // The hidden incoming file is removed immediately when possible, and again
        // at request shutdown after any reader handles have been released.
        if (!@copy($incoming, $managed)) {
            throw new RuntimeException('Could not activate the new spreadsheet source.');
        }
        clearstatcache(true, $incoming);
        clearstatcache(true, $managed);
        $incomingSize = @filesize($incoming);
        $managedSize = @filesize($managed);
        if ($incomingSize === false || $managedSize === false || $incomingSize !== $managedSize || hash_file('sha256',$incoming)!==hash_file('sha256',$managed)) {
            @unlink($managed);
            throw new RuntimeException('The new spreadsheet source could not be verified after copying.');
        }
        if (!@unlink($incoming)) {
            register_shutdown_function(static function() use ($incoming): void {
                @unlink($incoming);
            });
        }

        if (!rename($graphTmp, $p['root'].'/graph.json')) throw new RuntimeException('Could not activate imported graph.json.');

        $summary = $result['summary'];
        $message = 'Spreadsheet imported: ' . $summary['pages'] . ' pages, ' . $summary['relations'] . ' relations.';
        $state = [
            'status'=>'success','message'=>$message,'finishedAt'=>date(DATE_ATOM),
            'path'=>$managed,'sourceName'=>$originalName,'summary'=>$summary,'warnings'=>$result['warnings']
        ];
        if(file_put_contents($stateDir.'/spreadsheet-source.json', json_encode($state,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE).PHP_EOL, LOCK_EX)===false)throw new RuntimeException('Could not save spreadsheet import state.');
        file_put_contents($stateDir.'/build-state.txt','source-changed'.PHP_EOL,LOCK_EX);
        @unlink($stateDir.'/preflight-state.json'); @unlink($stateDir.'/preview-state.txt'); @unlink($stateDir.'/local-production-state.txt'); rp_preserve_website_changes($p); @unlink($stateDir.'/publish-state.json');
        if ($previousErrorHandler !== null) {
            restore_error_handler();
            $previousErrorHandler = null;
        } else {
            restore_error_handler();
        }
        respond(['ok'=>true,'message'=>$message,'summary'=>$summary,'warnings'=>$result['warnings']]);
    } catch (Throwable $e) {
        restore_error_handler();
        $restoreErrors=tlf_spreadsheet_restore($saved);
        if($mediaInstalled&&is_dir($mediaRoot)){try{rp_remove_tree_permanently($mediaRoot);}catch(Throwable){$restoreErrors[]='new media';}}
        if($mediaMoved&&!@rename($mediaBackup,$mediaRoot))$restoreErrors[]='previous media';
        @unlink($incoming);
        @unlink($p['root'].'/graph.json.spreadsheet-new');
        if (is_dir($mediaStage)) { try { rp_remove_tree_permanently($mediaStage); } catch (Throwable $cleanupError) {} }
        respond(['ok'=>false,'error'=>'Spreadsheet import stopped: '.$e->getMessage().($restoreErrors?' Recovery needs attention: '.implode(', ',$restoreErrors).'. Backup: '.$backupDir:'')], 422);
    }
}

if ($action === 'preflight') {
    $data = body_json();
    $id = (string)($data['projectId'] ?? '');
    $p = find_project($projects, $id);
    if (!$p) respond(['ok'=>false,'error'=>'Unknown project.'], 400);

    $result = run_cli_php($engineRoot . '/bin/project-preflight.php', $id);
    save_preflight_state($p, $result['ok'] ? 'success' : 'failed', $result['output']);

    if (!$result['ok']) {
        respond([
            'ok'=>false,
            'error'=>'Preflight failed.',
            'exitCode'=>$result['exitCode'],
            'output'=>$result['output']
        ], 400);
    }

    respond([
        'ok'=>true,
        'message'=>'Preflight completed successfully.',
        'output'=>$result['output']
    ]);
}

if ($action === 'save-public-url') {
    $data = body_json();
    $p = find_project($projects, (string)($data['projectId'] ?? ''));
    if (!$p) respond(['ok'=>false,'error'=>'Unknown project.'],400);
    if (build_state($p)['status'] === 'building') respond(['ok'=>false,'error'=>'A build is running.'],409);
        $url = trim((string)($data['publicUrl'] ?? ''));
        $parts = parse_url($url);
        if (strlen($url) > 2048 || !filter_var($url, FILTER_VALIDATE_URL) || !is_array($parts)
            || strtolower((string)($parts['scheme'] ?? '')) !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            respond(['ok'=>false,'error'=>'Enter the public HTTPS address of this website, without a login, query or fragment.'],400);
        }
        $file = $p['root'].'/project.json';
        $cfg = read_json_file($file);
        if (!$cfg) respond(['ok'=>false,'error'=>'Project settings could not be read.'],500);
    $url = rtrim($url, '/');
    if ($url !== rtrim((string)($cfg['base_url'] ?? ''), '/')) {
        $cfg['base_url'] = $url;
        $cfg['updated_at'] = gmdate('c');
        // Invalidate before committing a new address, so an old package cannot be published.
        rp_invalidate_after_source_change($p);
        $tmp = $file.'.url-'.bin2hex(random_bytes(8)).'.tmp';
        try {
            $json = json_encode($cfg, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;
            if (file_put_contents($tmp, $json, LOCK_EX) !== strlen($json) || !rename($tmp, $file)) {
                throw new RuntimeException('The website address could not be saved. Existing settings retained.');
            }
        } finally {
            if (is_file($tmp)) @unlink($tmp);
        }
    }
    respond(['ok'=>true,'publicUrl'=>$url,'message'=>'Website address saved. Build and preview before publishing.']);
}

if(in_array($action,['build-start','build-progress','build-cancel'],true)){
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||!str_starts_with($_SERVER['CONTENT_TYPE']??'','application/json'))respond(['ok'=>false,'error'=>'JSON POST required.'],405);
    $request=body_json();
    $project=find_project($projects,(string)($request['projectId']??''));
    if(!$project)respond(['ok'=>false,'error'=>'Unknown website.'],400);
    $dir=$project['root'].'/storage/rp';
    if(!is_dir($dir)&&!@mkdir($dir,0777,true))respond(['ok'=>false,'error'=>'Cannot create build storage.'],500);
    $ticket=$dir.'/build-ticket.json';
    if($action==='build-start'){
        $gate=twf_build_lock($dir);
        if(!$gate)respond(['ok'=>false,'error'=>'Website is already building or storage is unavailable.'],409);
        $old=qa_read($ticket);
        if(($old['until']??0)>time())respond(['ok'=>false,'error'=>'A build is starting.'],409);
        $job=bin2hex(random_bytes(16));
        $payload=base64_encode(json_encode(['projectId'=>$project['id'],'job'=>$job],JSON_THROW_ON_ERROR));
        $launcher=$dir.'/start-build.cmd';
        $exe=str_replace('%','%%',$engineRoot.'/runtime/php/php.exe');
        $worker=str_replace('%','%%',__DIR__.'/build-worker.php');
        $cmd="@echo off\r\nsetlocal DisableDelayedExpansion\r\n\"$exe\" \"$worker\" $payload\r\n";
        if(file_put_contents($launcher,$cmd,LOCK_EX)!==strlen($cmd))respond(['ok'=>false,'error'=>'Cannot prepare build.'],500);
        qa_write($ticket,['job'=>$job,'until'=>time()+25]);
        @unlink($dir.'/build-qa.cancel');
        @unlink($dir.'/build-qa.result');
        qa_write($dir.'/build-qa.status',['phase'=>'Starting build']);
        try{launch_windows_cmd_background($launcher);}
        catch(Throwable $e){@unlink($ticket);throw $e;}
        fclose($gate);
        respond(['ok'=>true,'job'=>$job]);
    }
    $t=qa_read($ticket);
    if(empty($t['job'])||($request['job']??'')!==$t['job'])respond(['ok'=>false,'error'=>'Build session changed. Check the latest build.'],409);
    $base=$dir.'/build-qa';
    $result=qa_read($base.'.result');
    if($result)respond(['ok'=>true,'result'=>$result]);
    if(($t['until']??0)<=time()&&!twf_build_is_active($dir)){
        $result=qa_read($base.'.result');
        if($result)respond(['ok'=>true,'result'=>$result]);
        respond(['ok'=>false,'error'=>'Build worker stopped or could not start. Check the installation and retry.'],500);
    }
    if($action==='build-cancel')qa_write($base.'.cancel',['job'=>$t['job']]);
    respond(['ok'=>true,'phase'=>qa_read($base.'.status')['phase']??'Preparing']);
}
if ($action === 'build') {
    $data = body_json();
    $id = (string)($data['projectId'] ?? '');
    $p = find_project($projects, $id);
    if (!$p) respond(['ok'=>false,'error'=>'Unknown project.'], 400);

    $stateDir=$p['root'].'/storage/rp';
    if(!is_dir($stateDir))@mkdir($stateDir,0777,true);
    $workerMode=isset($GLOBALS['qaInput']);
    for($attempt=0;$attempt<($workerMode?60:1);$attempt++){
        $buildLock=twf_build_lock($stateDir);
        if($buildLock)break;
        usleep(50000);
    }
    if(!$buildLock)respond(['ok'=>false,'error'=>'Build is busy or storage is unavailable.'],409);
    if($workerMode){
        $ticket=$stateDir.'/build-ticket.json';
        $t=qa_read($ticket);
        if(($t['job']??'')!==$data['job']||($t['until']??0)<time())exit;
        qa_write($ticket,['job'=>$data['job'],'until'=>0]);
        $GLOBALS['qaJob']=$stateDir.'/build-qa';
        register_shutdown_function(static function()use($buildLock){
            qa_write($GLOBALS['qaJob'].'.result',$GLOBALS['qaReply']??['ok'=>false,'error'=>'Build interrupted unexpectedly. Check storage and try again.']);
        });
    }
    qa_phase('Checking website folder');
    $folder=WebsiteWorkspace::folder($p['root']);
    try{WebsiteWorkspace::validateFolder($p['root'],$folder);}
    catch(Throwable $e){respond(['ok'=>false,'error'=>'Website folder unavailable: '.$folder.'. Restore it or open Settings → Navigation and content → Website folder.','folder'=>$folder],400);}
    qa_phase('Preserving website changes');
    rp_preserve_website_changes($p);
    qa_phase('Preparing preview and website settings');
    $previousPreviewHash = '';
    $previousPreviewToken = '';
    if (array_key_exists('publicUrl', $data)) {
        $url = trim((string)$data['publicUrl']);
        $parts = parse_url($url);
        if (strlen($url) > 2048 || !filter_var($url, FILTER_VALIDATE_URL) || !is_array($parts)
            || strtolower((string)($parts['scheme'] ?? '')) !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            respond(['ok'=>false,'error'=>'Enter the public HTTPS address of this website, without a login, query or fragment.'],400);
        }
        $file = $p['root'].'/project.json';
        $cfg = read_json_file($file);
        if (!$cfg) respond(['ok'=>false,'error'=>'Project settings could not be read.'],500);
        $previousPreviewHash = twf_saved_preview_hash($p);
        $previousPreviewToken = build_token($p);
        if ($previousPreviewHash !== '' && !hash_equals($previousPreviewHash, twf_preview_visual_hash($p))) $previousPreviewHash = '';
        $cfg['base_url'] = rtrim($url, '/');
        $cfg['updated_at'] = gmdate('c');
        if (file_put_contents($file, json_encode($cfg, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE).PHP_EOL, LOCK_EX) === false) {
            respond(['ok'=>false,'error'=>'The website address could not be saved.'],500);
        }
    }

    // A running Preview can keep Windows handles inside the active dist tree.
    // Stop RP's listener before Build replaces that tree. Preview will be
    // restarted explicitly when the user presses Preview after the build.
    if (PHP_OS_FAMILY === 'Windows' && preview_probe((int)$p['port'], $p['id'])) {
        stop_listener_windows((int)$p['port']);
        if (port_open((int)$p['port'])) {
            respond(['ok'=>false,'error'=>'Could not stop the running Preview before Build.'], 409);
        }
    }

    $stateDir = $p['root'] . '/storage/rp';
    if (!is_dir($stateDir)) mkdir($stateDir, 0777, true);
    $stateFile = $stateDir . '/build-state.txt';
    // A new build owns a new report; do not show output from an older build.
    @unlink($stateDir . '/build-output.txt');
    file_put_contents($stateFile, "building\r\n", LOCK_EX);
    register_shutdown_function(static function () use ($stateFile, $stateDir, $buildLock): void {
        if (trim((string)@file_get_contents($stateFile)) === "building") {
            @file_put_contents($stateFile, "failed\r\n", LOCK_EX);
            @file_put_contents($stateDir."/build-error.txt", "Build interrupted or failed unexpectedly. Please build again.", LOCK_EX);
        }
        fclose($buildLock);
    });

    // A new Build is a new release candidate. Never allow validation or a
    // publish result from the previous build to remain current while building.
    @unlink($stateDir . '/preview-state.txt');
    @unlink($stateDir . '/local-production-state.txt');
    @unlink($stateDir . '/publish-state.json');

    qa_phase('Generating website files');
    $result=qa_generate($engineRoot,$id,$stateDir);
    if($result['ok'])qa_phase('Checking the result');
    if(!$result['ok'] && !$result['output'])$result['output']='Generator stopped with exit code '.$result['exitCode'];
    // Keep the last build's console report for Technical details (success or failure).
    // Limit persisted text to 256 KiB so a misbehaving build cannot fill the disk.
    $buildReport = substr((string)($result['output'] ?? ''), -262144);
    file_put_contents($stateDir . '/build-output.txt', $buildReport, LOCK_EX);
    if ($result['ok']) {
        try { $newBuildToken = date('Ymd-His') . '-' . bin2hex(random_bytes(6)); }
        catch (Throwable $e) { $newBuildToken = date('Ymd-His') . '-' . uniqid(); }
        file_put_contents($stateFile, "success\r\nbuildToken={$newBuildToken}\r\ngeneratorSignature=".twf_generator_signature($engineRoot,(string)$p['theme'])."\r\n", LOCK_EX);
        twf_inspector_record_build($p,$newBuildToken);
    } else {
        file_put_contents($stateFile, !empty($result['cancelled']) ? "cancelled\r\n" : "failed\r\n", LOCK_EX);
        file_put_contents($stateDir . '/build-error.txt', (string)$result['output'], LOCK_EX);
    }

    $previewRetained = false;
    if ($result['ok']) {
        @unlink($stateDir . '/build-error.txt');
        if ($previousPreviewHash !== '' && hash_equals($previousPreviewHash, twf_preview_visual_hash($p))) {
            set_preview_state($p, $newBuildToken);
            $previewRetained = preview_state($p)['current'];
        }
    }

    if (!$result['ok']) {
        respond([
            'ok'=>false,
            'cancelled'=>!empty($result['cancelled']),
            'error'=>!empty($result['cancelled'])?'Build cancelled. Build again before publishing.':'Build failed. '.substr($result['output'],0,280),
            'exitCode'=>$result['exitCode'],
            'output'=>$result['output']
        ], 400);
    }

    respond([
        'ok'=>true,
        'message'=>'Build completed successfully.',
        'previewRetained'=>$previewRetained,
        'previousBuildToken'=>$previousPreviewToken,
        'buildToken'=>$newBuildToken,
        'output'=>$result['output']
    ]);
}


if ($action === 'local-production') {
    $data = body_json();
    $id = (string)($data['projectId'] ?? '');
    $p = find_project($projects, $id);
    if (!$p) respond(['ok'=>false,'error'=>'Unknown project.'], 400);

    $bs = build_state($p);
    $ps = preview_state($p);
    if (isset($data['buildToken']) && (string)$data['buildToken'] !== build_token($p)) {
        respond(['ok'=>false,'error'=>'The build has changed. Review the current website before testing.'],409);
    }
    if ($bs['status'] !== 'success') {
        respond(['ok'=>false,'error'=>'A successful current build is required before Local Production Test.'], 400);
    }
    if (!$ps['current']) {
        respond(['ok'=>false,'error'=>'Preview the current successful build before Local Production Test.'], 400);
    }
    if (PHP_OS_FAMILY !== 'Windows') {
        respond(['ok'=>false,'error'=>'Local Production Test launching is currently a Windows local adapter.'], 400);
    }

    // RP 0.9: Local Production no longer uses a nested background worker.
    // Ordinary Preview already proves that api.php can reliably launch a PHP
    // server in the background. Staging/validation happens here, and the
    // 8788 server is started directly with that same proven launcher.
    require_once $engineRoot . '/app/core/DeploymentBoundary.php';
    require_once $engineRoot . '/app/core/StagingDeployment.php';

    $stateDir = $p['root'] . '/storage/rp';
    if (!is_dir($stateDir)) mkdir($stateDir, 0777, true);
    @unlink($stateDir . '/local-production-state.txt');

    $token = build_token($p);
    write_local_production_job_state($p, [
        'status'=>'running',
        'message'=>'Preparing and testing the deployment candidate…',
        'buildToken'=>$token,
        'url'=>'',
        'startedAt'=>date(DATE_ATOM),
        'finishedAt'=>''
    ]);

    try {
        $projectCfg = read_json_file($p['root'] . '/project.json') ?: [];
        $forms = is_array($projectCfg['forms'] ?? null) ? $projectCfg['forms'] : [];
        $formsEnabled = !empty($forms['enabled'])
            && strtolower(trim((string)($forms['provider'] ?? ''))) === 'php';

        $source = $p['root'] . '/dist/deploy';
        if (!is_dir($source)) {
            throw new RuntimeException('No production deployment exists. Run Build first.');
        }

        $boundaryErrors = DeploymentBoundary::validate($source, $formsEnabled);
        if ($boundaryErrors) {
            throw new RuntimeException(
                "Source deployment failed boundary validation:\n- "
                . implode("\n- ", $boundaryErrors)
            );
        }

        StagingDeployment::stage($p['root'], $formsEnabled);

        $port = start_local_production_php($p);

        $deadline = microtime(true) + 10.0;
        $ok = false;
        while (microtime(true) < $deadline) {
            if (local_production_probe($port, $p['id'])) {
                $ok = true;
                break;
            }
            usleep(200000);
        }
        if (!$ok) {
            throw new RuntimeException('Local Production Test server did not return a valid RP response in time.');
        }

        set_local_production_state($p, $token);
        $url = "http://127.0.0.1:{$port}/";

        write_local_production_job_state($p, [
            'status'=>'success',
            'message'=>'Local Production Test passed.',
            'buildToken'=>$token,
            'url'=>$url,
            'startedAt'=>date(DATE_ATOM),
            'finishedAt'=>date(DATE_ATOM)
        ]);

        respond([
            'ok'=>true,
            'message'=>'Local Production Test passed.',
            'url'=>$url
        ]);
    } catch (Throwable $e) {
        write_local_production_job_state($p, [
            'status'=>'failed',
            'message'=>$e->getMessage(),
            'buildToken'=>$token,
            'url'=>'',
            'startedAt'=>date(DATE_ATOM),
            'finishedAt'=>date(DATE_ATOM)
        ]);
        respond(['ok'=>false,'error'=>$e->getMessage()], 500);
    }
}

if (in_array($action,['website-changes','resolve-website-conflict'],true)) {
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||!str_starts_with($_SERVER['CONTENT_TYPE']??'','application/json'))respond(['ok'=>false,'error'=>'Use JSON POST.'],405);
    $data=body_json();$id=(string)($data['projectId']??'');
    $p=find_project($projects,$id);
    if(!$p)respond(['ok'=>false,'error'=>'Unknown project.'],400);
    require_once $engineRoot.'/app/core/WebsiteWorkspace.php';
    try {
        WebsiteWorkspace::capture($p['root']);
        if($action==='resolve-website-conflict')WebsiteWorkspace::resolve($p['root'],(string)($data['path']??''),(string)($data['choice']??''));
        respond(['ok'=>true,'workspace'=>WebsiteWorkspace::status($p['root'])]);
    } catch(Throwable $e) { respond(['ok'=>false,'error'=>$e->getMessage()],400); }
}

if ($action === 'publish-package') {
    $data = body_json();
    $id = (string)($data['projectId'] ?? '');
    $p = find_project($projects, $id);
    if (!$p) respond(['ok'=>false,'error'=>'Unknown project.'], 400);

    require_once $engineRoot.'/app/core/WebsiteWorkspace.php';
    try {
        if(WebsiteWorkspace::capture($p['root']))respond(['ok'=>false,'error'=>'Website changes are preserved. Run Build, Preview and Local Production Test before creating a new package.'],400);
    } catch(Throwable $e) { respond(['ok'=>false,'error'=>$e->getMessage()],400); }

    $bs = build_state($p);
    $ps = preview_state($p);
    $lp = local_production_state($p);
    $pub = publish_state($p);

    if ($bs['status'] !== 'success') respond(['ok'=>false,'error'=>'A successful current build is required before creating a publish package.'], 400);
    if (!$ps['current']) respond(['ok'=>false,'error'=>'Preview the current successful build before creating a publish package.'], 400);
    if (!$lp['current']) respond(['ok'=>false,'error'=>'Run Local Production Test on the current build before creating a publish package.'], 400);
    if ($pub['status'] === 'running') respond(['ok'=>false,'error'=>'Publish package creation is already running.'], 409);
    if (PHP_OS_FAMILY !== 'Windows') respond(['ok'=>false,'error'=>'Publish package launching is currently a Windows local adapter.'], 400);

    $builder = $engineRoot . '/bin/build-deployment-package.php';
    $zipper = $engineRoot . '/bin/create-deployment-package-zip.ps1';
    $worker = __DIR__ . '/publish-worker.php';
    if (!is_file($builder)) respond(['ok'=>false,'error'=>'Deployment package builder is missing.'], 400);
    if (!is_file($zipper)) respond(['ok'=>false,'error'=>'Deployment package ZIP helper is missing.'], 400);
    if (!is_file($worker)) respond(['ok'=>false,'error'=>'Publish worker is missing.'], 400);

    $stateDir = $p['root'] . '/storage/rp';
    if (!is_dir($stateDir)) mkdir($stateDir, 0777, true);
    $launcher = $stateDir . '/start-publish-worker.cmd';
    $log = $stateDir . '/publish-worker.log';
    $token = build_token($p);

    write_publish_state($p, [
        'status'=>'running', 'message'=>'Creating publish package…', 'buildToken'=>$token,
        'startedAt'=>date(DATE_ATOM), 'packageRoot'=>'', 'zipPath'=>''
    ]);

    $q = fn(string $v): string => '"' . str_replace('"', '""', $v) . '"';
    $cmd = "@echo off\r\n"
    . 'set "PATH=' . dirname(__DIR__) . '\runtime\php;C:\Windows\System32;C:\Windows"' . "\r\n"
    . "set \"PHPRC=\"\r\n"
    . "set \"PHP_INI_SCAN_DIR=\"\r\n"
         . $q(dirname(__DIR__).'/runtime/php/php.exe') . ' ' . $q($worker)
         . ' --engine-root ' . $q($engineRoot)
         . ' --project-id ' . $q($id)
         . ' --build-token ' . $q($token)
         . ' >> ' . $q($log) . " 2>&1\r\n";
    file_put_contents($launcher, $cmd, LOCK_EX);

    // Critical safety boundary: launch a separate CLI worker and return immediately.
    // The GUI web server on 8892 never waits for package building or ZIP verification.
    launch_windows_cmd_background($launcher);

    respond(['ok'=>true,'message'=>'Publish package creation started in the background.']);
}


if ($action === 'theme-preview') {
    $data = body_json();
    $id = (string)($data['projectId'] ?? '');
    $sourceProject = find_project($projects, $id);
    if (!$sourceProject) respond(['ok'=>false,'error'=>'Unknown project.'], 400);

    $sourceCfg = read_json_file($sourceProject['root'] . DIRECTORY_SEPARATOR . 'project.json') ?: [];
    $requestedTheme = trim((string)($data['theme'] ?? ''));
    $themeId = $requestedTheme !== '' ? $requestedTheme : trim((string)($sourceCfg['theme'] ?? $sourceProject['theme'] ?? 'default'));
    if ($themeId === '') $themeId = 'default';
    $themeDir = $engineRoot . DIRECTORY_SEPARATOR . 'themes' . DIRECTORY_SEPARATOR . basename($themeId);
    if (!is_dir($themeDir)) respond(['ok'=>false,'error'=>'Unknown theme: '.$themeId], 400);

    // Theme Preview is a disposable clone of the CURRENT project. This lets users
    // preview an unsaved theme choice without changing project.json, graph.json,
    // source content, or the project's normal build output.
    $previewId = 'TLFThemePreview';
    $previewRoot = $projectsRoot . DIRECTORY_SEPARATOR . $previewId;

    $removeTree = static function (string $dir) use (&$removeTree): void {
        if (!is_dir($dir)) return;
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') continue;
            $path = $dir . DIRECTORY_SEPARATOR . $name;
            if (is_dir($path) && !is_link($path)) $removeTree($path); else @unlink($path);
        }
        @rmdir($dir);
    };
    $copyTree = static function (string $from, string $to) use (&$copyTree): void {
        if (!is_dir($to) && !mkdir($to, 0777, true) && !is_dir($to)) throw new RuntimeException('Could not create theme preview folder.');
        foreach (scandir($from) ?: [] as $name) {
            if ($name === '.' || $name === '..') continue;
            // Generated/runtime state is rebuilt for the disposable preview.
            if (in_array($name, ['public','build','dist','storage','@materials'], true)) continue;
            $src = $from . DIRECTORY_SEPARATOR . $name;
            $dst = $to . DIRECTORY_SEPARATOR . $name;
            if (is_dir($src) && !is_link($src)) $copyTree($src, $dst);
            elseif (!copy($src, $dst)) throw new RuntimeException('Could not copy theme preview file: '.$name);
        }
    };

    if (PHP_OS_FAMILY === 'Windows') stop_listener_windows(8797);
    $removeTree($previewRoot);
    try { $copyTree($sourceProject['root'], $previewRoot); }
    catch (Throwable $e) { $removeTree($previewRoot); respond(['ok'=>false,'error'=>'Could not prepare project theme preview: '.$e->getMessage()], 500); }

    $previewCfgFile = $previewRoot . DIRECTORY_SEPARATOR . 'project.json';
    $previewCfg = read_json_file($previewCfgFile) ?: $sourceCfg;
    $previewCfg['project_id'] = $previewId;
    $previewCfg['name'] = (string)($sourceCfg['name'] ?? $sourceProject['name'] ?? $id) . ' — Theme Preview';
    $previewCfg['theme'] = $themeId;
    // Theme settings are namespaced; retain previously saved target-theme choices.
    $previewCfg['theme_settings'] = is_array($sourceCfg['theme_settings'] ?? null) ? $sourceCfg['theme_settings'] : [];
    $previewCfg['preview'] = is_array($previewCfg['preview'] ?? null) ? $previewCfg['preview'] : [];
    $previewCfg['preview']['port'] = 8797;
    $encoded = json_encode($previewCfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($encoded === false || file_put_contents($previewCfgFile, $encoded . PHP_EOL, LOCK_EX) === false) {
        $removeTree($previewRoot);
        respond(['ok'=>false,'error'=>'Could not prepare project theme preview configuration.'], 500);
    }

    // Do not reload the temporary preview through get_projects(): that function
    // intentionally hides TLFThemePreview from the normal Factory project list.
    // Construct the runtime descriptor directly from the disposable project.
    $preview = [
        'id' => $previewId,
        'name' => (string)($previewCfg['name'] ?? $previewId),
        'theme' => (string)($previewCfg['theme'] ?? $themeId),
        'type' => (string)($previewCfg['project_type'] ?? 'legacy'),
        'source' => project_source($previewCfg, $previewRoot),
        'port' => 8797,
        'root' => $previewRoot,
    ];

    $stateDir = $preview['root'] . '/storage/rp';
    if (!is_dir($stateDir)) mkdir($stateDir, 0777, true);
    $themeBuildLock = twf_build_lock($stateDir);
    if (!$themeBuildLock) respond(['ok'=>false,'error'=>'Theme preview build already active.'],409);
    register_shutdown_function(static function () use ($themeBuildLock): void { fclose($themeBuildLock); });
    file_put_contents($stateDir . '/build-state.txt', "building\r\n", LOCK_EX);
    @unlink($stateDir . '/preview-state.txt');

    $result = run_cli_php($engineRoot . '/bin/publish-project.php', $previewId);
    if (!$result['ok']) {
        file_put_contents($stateDir . '/build-state.txt', "failed\r\n", LOCK_EX);
        file_put_contents($stateDir . '/build-error.txt', (string)$result['output'], LOCK_EX);
        respond(['ok'=>false,'error'=>'Theme preview build failed.','output'=>$result['output']], 400);
    }

    try { $token = date('Ymd-His') . '-' . bin2hex(random_bytes(6)); }
    catch (Throwable $e) { $token = date('Ymd-His') . '-' . uniqid(); }
    file_put_contents($stateDir . '/build-state.txt', "success\r\nbuildToken={$token}\r\ngeneratorSignature=".twf_generator_signature($engineRoot,(string)$preview['theme'])."\r\n", LOCK_EX);
    @unlink($stateDir . '/build-error.txt');

    if (PHP_OS_FAMILY !== 'Windows') respond(['ok'=>false,'error'=>'Theme Preview launching is currently a Windows adapter.'], 400);

    try {
        start_preview_php($preview);
        $deadline = microtime(true) + 8.0;
        while (microtime(true) < $deadline) {
            if (preview_probe((int)$preview['port'], $preview['id'])) {
                set_preview_state($preview, build_token($preview));
                respond([
                    'ok'=>true,
                    'message'=>'Theme preview opened for ' . $themeId . ' using the current project. Project content and saved theme were not changed.',
                    'url'=>"http://127.0.0.1:{$preview['port']}/",
                    'theme'=>$themeId,
                    'previewProject'=>$previewId,
                    'sourceProject'=>$id
                ]);
            }
            usleep(200000);
        }
        respond(['ok'=>false,'error'=>'The theme preview server did not become ready in time.'], 400);
    } catch (Throwable $e) {
        respond(['ok'=>false,'error'=>'Could not start theme preview: '.$e->getMessage()], 400);
    }
}

if ($action === 'inspector-preview') {
    $p = find_project($projects, (string)($_GET['projectId'] ?? ''));
    if (!$p || current_id($currentFile)!==$p['id']) respond(['ok'=>true,'url'=>null]);
    $bs=build_state($p);
    $meta=twf_inspector_metadata($p,$bs);
    if (!$meta['available'] || $bs['status']==='building') respond(['ok'=>true,'url'=>null]+$meta);
    $port = (int)$p['port'];
    try {
        preview_public_root($p);
        // The selected project owns the ordinary shared preview port. Only replace
        // a listener positively identified as another Factory project, never a foreign process.
        if (!preview_probe($port,$p['id'],0.2) && PHP_OS_FAMILY === 'Windows') {
            if(port_open($port)){
                foreach($projects as $other){
                    if($other['id']!==$p['id'] && preview_probe($port,$other['id'],0.2)){
                        if(current_id($currentFile)===$p['id'])stop_listener_windows($port);
                        break;
                    }
                }
            }
            if(!port_open($port)&&current_id($currentFile)===$p['id']){
                start_preview_php($p);
                for($i=0;$i<30;$i++){
                    if(preview_probe($port,$p['id'],0.2))break;
                    usleep(100000);
                }
            }
        }
        respond(['ok'=>true,'url'=>preview_probe($port,$p['id'],0.2)?"http://127.0.0.1:{$port}/":null]+$meta);
    } catch (Throwable $e) { respond(['ok'=>true,'url'=>null]+$meta); }
}

if ($action === 'preview') {
    $data = body_json();
    $id = (string)($data['projectId'] ?? '');
    $p = find_project($projects, $id);
    if (!$p) respond(['ok'=>false,'error'=>'Unknown project.'], 400);

    $bs = build_state($p);
    if ($bs['status'] === 'building') respond(['ok'=>false,'error'=>'A build is still running.'], 400);
    if ($bs['status'] !== 'success') {
        respond(['ok'=>false,'error'=>'There is no current successful build to preview. Run Build first.'], 400);
    }

    if (PHP_OS_FAMILY !== 'Windows') {
        respond(['ok'=>false,'error'=>'Local preview launching is currently a Windows adapter. The PHP backend itself is platform-neutral.'], 400);
    }

    try {
        start_preview_php($p);

        $deadline = microtime(true) + 8.0;
        while (microtime(true) < $deadline) {
            if (preview_probe((int)$p['port'], $p['id'])) {
                set_preview_state($p, build_token($p));
                respond([
                    'ok'=>true,
                    'message'=>'Preview ready — HTTP check passed.',
                    'url'=>"http://127.0.0.1:{$p['port']}/"
                ]);
            }
            usleep(200000);
        }

        $log = $p['root'] . '/storage/rp/preview-php.log';
        $tail = '';
        if (is_file($log)) {
            $contents = file_get_contents($log);
            if (is_string($contents)) $tail = trim(substr($contents, -3000));
        }

        respond([
            'ok'=>false,
            'error'=>'The PHP preview server did not return a valid RP preview page in time.',
            'details'=>$tail
        ], 400);
    } catch (Exception $e) {
        respond(['ok'=>false,'error'=>$e->getMessage()], 400);
    }
}


function open_local_path(string $path): bool {
    if ($path === '') return false;
    if (PHP_OS_FAMILY === 'Windows') {
        $winPath = str_replace('/', '\\', $path);
        if (is_dir($path)) {
            // Use START /MAX so Explorer is brought up visibly instead of only
            // flashing in the Windows taskbar when launched from Apache/PHP.
            @pclose(@popen(
                'cmd.exe /d /c start "" /max explorer.exe "' . str_replace('"', '""', $winPath) . '"',
                'r'
            ));
        } else {
            @pclose(@popen('cmd.exe /d /c start "" "' . str_replace('"', '""', $winPath) . '"', 'r'));
        }
        return true;
    }
    if (PHP_OS_FAMILY === 'Darwin') {
        @exec('open ' . escapeshellarg($path) . ' >/dev/null 2>&1 &');
        return true;
    }
    @exec('xdg-open ' . escapeshellarg($path) . ' >/dev/null 2>&1 &');
    return true;
}

if ($action === 'open-publish-folder') {
    $data = body_json();
    $id = (string)($data['projectId'] ?? '');
    $p = find_project($projects, $id);
    if (!$p) respond(['ok'=>false,'error'=>'Unknown project.'], 400);
    $pub = publish_state($p);
    $folder = (string)($pub['packageRoot'] ?? '');
    if ($folder === '' || !is_dir($folder)) respond(['ok'=>false,'error'=>'Publish package folder was not found.'], 404);
    open_local_path($folder);
    respond(['ok'=>true]);
}

if ($action === 'open-publish-instructions') {
    $data = body_json();
    $id = (string)($data['projectId'] ?? '');
    $p = find_project($projects, $id);
    if (!$p) respond(['ok'=>false,'error'=>'Unknown project.'], 400);
    $pub = publish_state($p);
    $folder = (string)($pub['packageRoot'] ?? '');
    $readme = $folder !== '' ? $folder . DIRECTORY_SEPARATOR . 'README-FIRST.txt' : '';
    if ($readme === '' || !is_file($readme)) respond(['ok'=>false,'error'=>'README-FIRST.txt was not found in the publish package.'], 404);
    open_local_path($readme);
    respond(['ok'=>true]);
}

if ($action === 'open-materials-folder') {
    $data = body_json();
    $p = find_project($projects, (string)($data['projectId'] ?? ''));
    if (!$p) respond(['ok'=>false,'error'=>'Unknown project.'], 400);
    try {
        MaterialsArchive::ensure($p['root']);
        $folder = $p['root'].'/@materials';
        if (!is_dir($folder) || is_link($folder)) throw new RuntimeException('Materials archive is unavailable.');
        open_local_path($folder);
        respond(['ok'=>true]);
    } catch (RuntimeException $e) { respond(['ok'=>false,'error'=>$e->getMessage()], 400); }
}

if ($action === 'open-project-folder') {
    $data = body_json();
    $id = (string)($data['projectId'] ?? '');
    $p = find_project($projects, $id);
    if (!$p) respond(['ok'=>false,'error'=>'Unknown project.'], 400);

    if (PHP_OS_FAMILY !== 'Windows') {
        respond(['ok'=>false,'error'=>'Open project folder is a local Windows convenience and will not be part of hosted RP.'], 400);
    }
    $projectPath = str_replace('/', '\\', $p['root']);
    $cmd = 'explorer.exe "' . str_replace('"', '""', $projectPath) . '"';
    @pclose(@popen($cmd, 'r'));
    respond(['ok'=>true]);
}




if ($action === 'migrator-analyse') {
    $data = body_json();
    $path = trim((string)($data['path'] ?? ''));
    if ($path === '') respond(['ok'=>false,'error'=>'Choose a website folder first.'], 400);

    $real = realpath($path);
    if ($real === false || !is_dir($real)) respond(['ok'=>false,'error'=>'That website folder does not exist or cannot be read.'], 404);

    $counts = ['html'=>0,'css'=>0,'media'=>0,'other'=>0];
    $total = 0;
    $hasIndex = false;
    $hasRobots = false;
    $hasSitemap = false;
    $hasFonts = false;
    $hasJs = false;
    $hasPhp = false;

    try {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($iterator as $file) {
            if (!$file->isFile()) continue;
            $total++;
            if ($total > 50000) respond(['ok'=>false,'error'=>'This folder contains more than 50,000 files. Analyse a smaller website copy first.'], 413);

            $name = strtolower($file->getFilename());
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            $relative = strtolower(str_replace('\\','/',substr($file->getPathname(), strlen($real) + 1)));

            if (in_array($ext, ['html','htm'], true)) $counts['html']++;
            elseif ($ext === 'css') $counts['css']++;
            elseif (in_array($ext, ['jpg','jpeg','png','gif','webp','svg','avif','mp4','webm','mp3','ogg','wav','pdf'], true)) $counts['media']++;
            else $counts['other']++;

            if ($relative === 'index.html' || $relative === 'index.htm' || $relative === 'index.php') $hasIndex = true;
            if ($relative === 'robots.txt') $hasRobots = true;
            if ($relative === 'sitemap.xml' || str_ends_with($relative, '/sitemap.xml')) $hasSitemap = true;
            if (in_array($ext, ['woff','woff2','ttf','otf'], true)) $hasFonts = true;
            if ($ext === 'js') $hasJs = true;
            if ($ext === 'php') $hasPhp = true;
        }
    } catch (Throwable $e) {
        respond(['ok'=>false,'error'=>'The website folder could not be fully inspected: '.$e->getMessage()], 500);
    }

    $findings = [];
    $findings[] = 'Found ' . $counts['html'] . ' HTML page' . ($counts['html'] === 1 ? '' : 's') . '.';
    if ($counts['css'] > 0) $findings[] = 'Found ' . $counts['css'] . ' stylesheet' . ($counts['css'] === 1 ? '' : 's') . '; theme preservation can inspect these later.';
    if ($counts['media'] > 0) $findings[] = 'Found ' . $counts['media'] . ' media file' . ($counts['media'] === 1 ? '' : 's') . '.';
    if ($hasIndex) $findings[] = 'Found a root homepage/index file.';
    else $findings[] = 'No root index.html, index.htm or index.php was found.';
    if ($hasRobots) $findings[] = 'Found robots.txt.';
    if ($hasSitemap) $findings[] = 'Found sitemap.xml.';
    if ($hasFonts) $findings[] = 'Found local font files.';
    if ($hasJs) $findings[] = 'JavaScript is present; interactive behaviour will need migration review.';
    if ($hasPhp) $findings[] = 'PHP files are present; server-side behaviour cannot be copied blindly into a static RP site.';

    respond([
        'ok'=>true,
        'path'=>$real,
        'totalFiles'=>$total,
        'counts'=>$counts,
        'findings'=>$findings
    ]);
}



if ($action === 'metadata-seo-contract') {
    $id = trim((string)($_GET['projectId'] ?? current_id($currentFile)));
    $p = find_project($projects, $id);
    if (!$p) respond(['ok'=>false,'error'=>'Unknown project.'], 404);
    $inspection = MetadataSeoContract::inspectProject($p['root']);
    respond(['ok'=>true,'contract'=>$inspection]);
}

if ($action === 'navigation-contract') {
    $id = trim((string)($_GET['projectId'] ?? current_id($currentFile)));
    $p = find_project($projects, $id);
    if (!$p) respond(['ok'=>false,'error'=>'Unknown project.'], 404);
    $inspection = NavigationContract::inspectProject($p['root']);
    respond(['ok'=>true,'contract'=>$inspection]);
}

if ($action === 'graph-inspector') {
    $projects = get_projects($projectsRoot);
    $id = current_id($currentFile);
    $p = find_project($projects, $id);
    if (!$p) respond(['ok'=>false,'error'=>'No current project selected.'], 404);

    $graphFile = $p['root'] . DIRECTORY_SEPARATOR . 'graph.json';
    if (!is_file($graphFile)) respond(['ok'=>false,'error'=>'This project has no graph.json yet.'], 404);

    $raw = @file_get_contents($graphFile);
    if ($raw === false) respond(['ok'=>false,'error'=>'graph.json could not be read.'], 500);
    $graph = json_decode($raw, true);
    if (!is_array($graph)) respond(['ok'=>false,'error'=>'graph.json is not valid JSON.'], 422);

    $nodesRaw = $graph['nodes'] ?? [];
    $relationsRaw = $graph['relations'] ?? ($graph['links'] ?? []);
    if (!is_array($nodesRaw)) $nodesRaw = [];
    if (!is_array($relationsRaw)) $relationsRaw = [];

    $nodes = [];
    $ids = [];
    $warnings = [];

    foreach ($nodesRaw as $key => $node) {
        if (!is_array($node)) continue;
        $nodeId = trim((string)($node['id'] ?? (is_string($key) ? $key : '')));
        $title = trim((string)($node['title'] ?? $node['name'] ?? $node['label'] ?? ''));
        $status = trim((string)($node['status'] ?? ''));
        $type = trim((string)($node['type'] ?? $node['kind'] ?? ''));

        if ($nodeId === '') {
            $warnings[] = 'A node has no ID' . ($title !== '' ? ': ' . $title : '.') ;
        } elseif (isset($ids[$nodeId])) {
            $warnings[] = 'Duplicate node ID: ' . $nodeId;
        } else {
            $ids[$nodeId] = true;
        }
        if ($title === '') {
            $warnings[] = 'Node ' . ($nodeId !== '' ? $nodeId : '(without ID)') . ' has no title.';
        }

        $nodes[] = ['id'=>$nodeId,'title'=>$title,'status'=>$status,'type'=>$type];
    }

    $broken = 0;
    foreach ($relationsRaw as $rel) {
        if (!is_array($rel)) continue;
        $from = trim((string)($rel['from'] ?? $rel['source'] ?? $rel['parent'] ?? $rel['source_id'] ?? ''));
        $to = trim((string)($rel['to'] ?? $rel['target'] ?? $rel['child'] ?? $rel['target_id'] ?? ''));
        if ($from !== '' && !isset($ids[$from])) $broken++;
        if ($to !== '' && !isset($ids[$to])) $broken++;
    }
    if ($broken > 0) {
        $warnings[] = $broken . ' relation endpoint' . ($broken === 1 ? '' : 's') . ' refer to a node ID that is not present.';
    }

    usort($nodes, function($a,$b) {
        return strcasecmp($a['title'] !== '' ? $a['title'] : $a['id'], $b['title'] !== '' ? $b['title'] : $b['id']);
    });

    respond([
        'ok'=>true,
        'projectId'=>$p['id'],
        'projectName'=>$p['name'],
        'graphPath'=>'graph.json',
        'nodeCount'=>count($nodes),
        'relationCount'=>count($relationsRaw),
        'nodes'=>$nodes,
        'warnings'=>array_values(array_unique($warnings))
    ]);
}

if ($action === 'create-project') {
    $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    $data = str_contains($contentType, 'multipart/form-data') ? $_POST : body_json();
    $name = trim((string)($data['name'] ?? ''));
    $type = trim((string)($data['type'] ?? 'default'));
    $source = trim((string)($data['source'] ?? 'native'));
    $theme = trim((string)($data['theme'] ?? 'default'));
    $standard=($data['preset']??'')==='standard';
    if($standard){$name='My website';$type='empty';$source='blank';$theme='default';}

    if ($name === '') respond(['ok'=>false,'error'=>'Project name is required.'], 400);

    // Project IDs are internal LF identifiers. Generate them from the human name,
    // keep them stable afterwards, and make collisions deterministic.
    $idBase = strtolower($name);
    if (function_exists('iconv')) {
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $idBase);
        if (is_string($ascii) && $ascii !== '') $idBase = $ascii;
    }
    $idBase = preg_replace('/[^a-z0-9]+/', '-', $idBase) ?? '';
    $idBase = trim($idBase, '-');
    if ($idBase === '') $idBase = 'project';

    $root = dirname(__DIR__);
    $projectsRoot = $root . DIRECTORY_SEPARATOR . 'projects';
    $id = $idBase;
    $suffix = 2;
    while (file_exists($projectsRoot . DIRECTORY_SEPARATOR . $id)) {
        $id = $idBase . '-' . $suffix;
        $suffix++;
    }
    if($standard&&$suffix>2)$name.=' '.($suffix-1);
    if (!in_array($type, ['default','business','blog','empty'], true)) respond(['ok'=>false,'error'=>'Unknown project type.'], 400);
    if (!in_array($source, ['native','blank','rpjson','thebrain','spreadsheet','document','markdown','opml'], true)) respond(['ok'=>false,'error'=>'Unknown content source.'], 400);

    $availableThemes = installed_project_themes($root);
    $availableThemeIds = array_column($availableThemes, 'id');
    if (!in_array($theme, $availableThemeIds, true)) {
        respond(['ok'=>false,'error'=>'The selected theme is not available for new projects.'], 400);
    }
    $projectDir = $projectsRoot . DIRECTORY_SEPARATOR . $id;

    $dirs = [$projectDir, $projectDir.'/@materials', $projectDir.'/content', $projectDir.'/storage', $projectDir.'/storage/rp'];
    if ($source === 'thebrain') $dirs[] = $projectDir.'/brain/export';
    if ($source === 'spreadsheet') { $dirs[] = $projectDir.'/source'; $dirs[] = $projectDir.'/images'; }
    if (in_array($source,['rpjson','document','markdown','opml'],true)) $dirs[] = $projectDir.'/source';
    foreach ($dirs as $dir) {
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) respond(['ok'=>false,'error'=>'Could not create the project folder.'], 500);
    }

    $spreadsheetState = null;
    $rpJsonState = null;
    $documentState = null;
    $textState = null;
    try {
        if(in_array($source,['markdown','opml'],true)){
            $uploads=$_FILES['textSource']??[];
            if((int)($data['textSourceCount']??0)!==count($uploads['name']??[]))throw new RuntimeException('Not all source files arrived. Use a ZIP or increase PHP max_file_uploads.');
            $stage=$projectDir.'/source/.text-new';$import=tlf_text_upload($source,$uploads,$stage,$name);$graph=$import['graph'];rp_validate_canonical_graph($graph);
            if(!rename($stage.'/files',$projectDir.'/source/text-source'))throw new RuntimeException('Could not activate source.');
            if(!is_dir($projectDir.'/images') && !mkdir($projectDir.'/images',0775,true))throw new RuntimeException('Could not create image storage.');
            if(!rename($stage.'/images',$projectDir.'/images/source-import'))throw new RuntimeException('Could not activate images.');
            rp_remove_tree_permanently($stage);$textState=$import['state'];$textState['path']='source/text-source';
        } elseif ($source === 'document') {
            $import=tlf_document_upload($_FILES['document']??[], $projectDir.'/source', $name);
            $graph=$import['graph'];
            rp_validate_canonical_graph($graph);
            tlf_document_activate_media($import,$projectDir);
            rp_remove_tree_permanently($projectDir.'/source/media');
            $documentState=$import['state'];
        } elseif ($source === 'rpjson') {
            if (!isset($_FILES['rpjson']) || !is_array($_FILES['rpjson'])) throw new RuntimeException('Choose a canonical RP JSON Source (.json).');
            $upload = $_FILES['rpjson'];
            if ((int)($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new RuntimeException('RP JSON upload failed.');
            $originalName = basename((string)($upload['name'] ?? 'source.json'));
            if (strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) !== 'json') throw new RuntimeException('RP JSON Source requires a .json file.');
            $tmpName = (string)($upload['tmp_name'] ?? '');
            if ($tmpName === '' || !is_uploaded_file($tmpName)) throw new RuntimeException('The uploaded RP JSON file is invalid.');
            $raw = @file_get_contents($tmpName);
            if ($raw === false || trim($raw) === '') throw new RuntimeException('The RP JSON file is empty or could not be read.');
            try { $graph = json_decode($raw, true, 512, JSON_THROW_ON_ERROR); }
            catch (Throwable $e) { throw new RuntimeException('The file is not valid JSON: ' . $e->getMessage()); }
            if (!is_array($graph)) throw new RuntimeException('Canonical RP JSON must contain a JSON object at the top level.');
            $summary = rp_validate_canonical_graph($graph);

            $managed = $projectDir . '/source/' . $originalName;
            if (!move_uploaded_file($tmpName, $managed)) throw new RuntimeException('Could not store the RP JSON source in the project.');
            $rpJsonState = [
                'status'=>'success',
                'message'=>'RP JSON validated: '.$summary['nodes'].' nodes, '.$summary['relations'].' relations.',
                'finishedAt'=>date(DATE_ATOM),
                'path'=>$managed,
                'sourceName'=>$originalName,
                'summary'=>['nodes'=>$summary['nodes'],'relations'=>$summary['relations']],
                'warnings'=>$summary['warnings'],
            ];
        } elseif ($source === 'spreadsheet') {
            if (!isset($_FILES['spreadsheet']) || !is_array($_FILES['spreadsheet'])) throw new RuntimeException('Choose a spreadsheet (.xlsx, .ods or .csv).');
            $upload = $_FILES['spreadsheet'];
            if ((int)($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new RuntimeException('Spreadsheet upload failed.');
            $originalName = basename((string)($upload['name'] ?? 'source.xlsx'));
            $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
            if (!in_array($ext, ['xlsx','csv','ods'], true)) throw new RuntimeException('Choose an Excel (.xlsx), Calc (.ods) or CSV (.csv) spreadsheet.');
            $managed = $projectDir . '/source/' . $originalName;
            $tmpName = (string)($upload['tmp_name'] ?? '');
            if ($tmpName === '' || !is_uploaded_file($tmpName) || !move_uploaded_file($tmpName, $managed)) throw new RuntimeException('Could not store the spreadsheet in the project.');

            $mediaUploads = rp_spreadsheet_uploaded_media();
            $mediaRoot = $projectDir . '/images/spreadsheet';
            $availableImages = [];
            if ($mediaUploads) {
                $availableImages = rp_stage_spreadsheet_media($mediaUploads, $mediaRoot);
            } else {
                $availableImages = rp_spreadsheet_media_files($mediaRoot);
            }

            $import = rp_spreadsheet_to_graph($managed, $name, $availableImages);
            $graph = $import['graph'];
            $spreadsheetState = [
                'status'=>'success',
                'message'=>'Spreadsheet imported: '.$import['summary']['pages'].' pages, '.$import['summary']['relations'].' relations.',
                'finishedAt'=>date(DATE_ATOM),
                'path'=>$managed,
                'sourceName'=>$originalName,
                'summary'=>$import['summary'],
                'warnings'=>$import['warnings'],
            ];
        } elseif ($source === 'blank') {
            $type='empty';
            $graph=['nodes'=>[[
                'id'=>'home','title'=>$name,'pageDefined'=>true,'published'=>true,'home'=>true,
                'content'=>'','contentFormat'=>'html','status'=>'published','type'=>'page','url'=>'/'
            ]],'relations'=>[]];
        } elseif ($type === 'empty') {
            $graph = ['nodes'=>[], 'relations'=>[]];
        } else {
            // A normal starter project should be valid enough to pass the graph/homepage
            // preflight immediately. Content can be replaced or expanded later by the source workflow.
            $graph = [
                'nodes'=>[[
                    'id'=>'home','title'=>$name,'pageDefined'=>true,'published'=>true,'home'=>true,
                    'content'=>"# " . $name . "\n\nWelcome to your new TransLucid Web Factory website.",
                    'contentFormat'=>'markdown','status'=>'published','type'=>'page','url'=>'/'
                ]],
                'relations'=>[]
            ];
        }
        if($standard||($source==='native'&&$type==='default')){
            $graph['nodes'][0]['title']='Welcome';$graph['nodes'][0]['content']='<p>Welcome to your new website.</p>';$graph['nodes'][0]['contentFormat']='html';$graph['nodes'][0]['content_format']='html';
            $graph['nodes'][0]['factory_parent']='@home';$graph['nodes'][0]['order']=0;$graph['nodes'][0]['navigation']='yes';$graph['nodes'][0]['factory_text']='Welcome to your new website.';
            $starter=['nodes'=>[$graph['nodes'][0]]];
            foreach(['about'=>'About','contact'=>'Contact'] as $slug=>$title){$text=$slug==='about'?'Tell your visitors about yourself or your organisation.':'Add your contact information here.';$starter['nodes'][]=['id'=>'factory-page-'.$slug,'title'=>$title,'url'=>'/'.$slug,'pageDefined'=>true,'published'=>true,'home'=>false,'status'=>'published','content'=>'<p>'.$text.'</p>','content_format'=>'html','contentFormat'=>'html','type'=>'page','factory_parent'=>'@home','order'=>$slug==='about'?10:20,'navigation'=>'yes','factory_text'=>$text];}
            tlf_document_write_json($projectDir.'/factory-pages.json',$starter);$graph=FactoryPages::merge($graph,$projectDir);
        }
        if (file_put_contents($projectDir.'/graph.json', json_encode($graph, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL) === false)
            throw new RuntimeException('Could not create graph.json.');
        if($textState!==null)tlf_document_write_json($projectDir.'/storage/rp/text-source.json',$textState);
        if ($documentState !== null) {
            tlf_document_write_json($projectDir.'/storage/rp/document-source.json',$documentState);
        }
        if ($spreadsheetState !== null) {
            if (file_put_contents($projectDir.'/storage/rp/spreadsheet-source.json', json_encode($spreadsheetState, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE).PHP_EOL, LOCK_EX) === false)
                throw new RuntimeException('Could not save Spreadsheet Source state.');
        }
        if ($rpJsonState !== null) {
            if (file_put_contents($projectDir.'/storage/rp/rpjson-source.json', json_encode($rpJsonState, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE).PHP_EOL, LOCK_EX) === false)
                throw new RuntimeException('Could not save RP JSON Source state.');
        }
    } catch (Throwable $e) {
        try { rp_remove_tree_permanently($projectDir); } catch (Throwable $cleanupError) {}
        respond(['ok'=>false,'error'=>'Project creation stopped: '.$e->getMessage()], 422);
    }

    $config = [
        'project_id'=>$id,
        'name'=>$name,
        'site_title'=>$name,
        'project_type'=>$type,
        'content_source'=>$source,
        'theme'=>$theme,
        'preview'=>['port'=>8787],
        'created_at'=>gmdate('c')
    ];
    if($standard){$config['site_title']=$name;$config['document_hero']=['mode'=>'fallback','scope'=>'home','alt'=>''];}
    if (in_array($source,['native','document','blank','markdown','opml'],true)) { $config['content_mode']='graph'; $config['graph_file']='graph.json'; }
    if (file_put_contents($projectDir.'/project.json', json_encode($config, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE).PHP_EOL) === false)
        respond(['ok'=>false,'error'=>'Could not create project.json.'], 500);

    // Make the new project the current project only after all required files exist.
    set_current_id($currentFile, $id);

    if($textState!==null){$createdMessage=$textState['message'];}
    elseif ($source === 'document' && $documentState !== null) {
        $createdMessage=$documentState['message'];
    } elseif ($source === 'spreadsheet' && $spreadsheetState !== null) {
        $createdMessage = 'Project "'.$name.'" created and spreadsheet imported.';
    } elseif ($source === 'rpjson' && $rpJsonState !== null) {
        $createdMessage = 'Project "'.$name.'" created and RP JSON validated.';
    } else {
        $createdMessage = 'Project "'.$name.'" created.';
    }
    respond(['ok'=>true,'message'=>$createdMessage,'projectId'=>$id,'spreadsheet'=>$spreadsheetState,'rpjson'=>$rpJsonState,'document'=>$documentState]);
}

respond(['ok'=>false,'error'=>'Unknown API action.'], 404);




