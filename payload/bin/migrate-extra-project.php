<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}

$engine = dirname(__DIR__);
require_once $engine . '/app/core/ProjectConfig.php';

$projectId = 'Extra';
$projectRoot = $engine . '/projects/' . $projectId;
$legacyConfigFile = $engine . '/app/config/site.php';

function copyTreeSafe(string $src, string $dst): void {
    if (!is_dir($src)) return;
    if (!is_dir($dst) && !@mkdir($dst, 0775, true) && !is_dir($dst)) {
        throw new RuntimeException("Could not create directory: {$dst}");
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $item) {
        $target = $dst . DIRECTORY_SEPARATOR . $it->getSubPathName();
        if ($item->isDir()) {
            if (!is_dir($target) && !@mkdir($target, 0775, true) && !is_dir($target)) {
                throw new RuntimeException("Could not create directory: {$target}");
            }
        } else {
            $parent = dirname($target);
            if (!is_dir($parent) && !@mkdir($parent, 0775, true) && !is_dir($parent)) {
                throw new RuntimeException("Could not create directory: {$parent}");
            }
            if (!@copy($item->getPathname(), $target)) {
                throw new RuntimeException("Could not copy file: " . $item->getPathname());
            }
        }
    }
}

function dirHasFiles(string $dir): bool {
    if (!is_dir($dir)) return false;
    foreach (new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    ) as $item) {
        if ($item->isFile()) return true;
    }
    return false;
}

try {
    echo "WOW BrainWebPublisher - Migrate Legacy Extra\n";
    echo "===========================================\n\n";

    if (is_dir($projectRoot)) {
        throw new RuntimeException("projects/Extra already exists. Migration stopped to avoid overwriting it.");
    }

    // Require evidence that this really is the legacy Extra/BWP installation.
    $signals = [
        $engine . '/brain',
        $engine . '/site-assets',
        $engine . '/images',
        $legacyConfigFile,
    ];
    $present = array_filter($signals, fn(string $p): bool => file_exists($p));
    if (!$present) {
        throw new RuntimeException("No legacy Extra project data was found in this BWP root.");
    }

    // Read legacy site config when available; otherwise use conservative defaults.
    $legacy = [];
    if (is_file($legacyConfigFile)) {
        $loaded = require $legacyConfigFile;
        if (is_array($loaded)) $legacy = $loaded;
    }

    $name = trim((string)($legacy['name'] ?? 'Extra'));
    if ($name === '') $name = 'Extra';
    $theme = trim((string)($legacy['publishing']['theme'] ?? 'paper'));
    if ($theme === '') $theme = 'paper';
    $baseUrl = trim((string)($legacy['base_url'] ?? ''));
    $basePath = trim((string)($legacy['base_path'] ?? ''));
    $contentMode = trim((string)($legacy['content_mode'] ?? ($legacy['publishing']['content_mode'] ?? 'note')));
    if ($contentMode === '') $contentMode = 'note';

    // Create project using canonical starter, then replace config with migrated values.
    $project = ProjectConfig::create($engine, $projectId, $name, $theme, $baseUrl);
    $cfg = $project['config'];
    $cfg['base_path'] = $basePath;
    $cfg['content_mode'] = $contentMode;
    $cfg['social_default_image'] = (string)($legacy['social_default_image'] ?? ($cfg['social_default_image'] ?? '/media/site/social-default.jpg'));
    $cfg['theme_settings'] = is_array($legacy['theme_settings'] ?? null) ? $legacy['theme_settings'] : [];
    $cfg['page_defaults'] = is_array($legacy['page_defaults'] ?? null) ? $legacy['page_defaults'] : ['type'=>'page'];
    $cfg['migrated_from'] = [
        'legacy_layout' => true,
        'migrated_at' => date(DATE_ATOM),
    ];
    ProjectConfig::save($engine, $projectId, $cfg);

    // Copy only project-owned data. Do not copy BWP core, bin, themes or runtime.
    $map = [
        'brain'       => 'brain',
        'site-assets' => 'site-assets',
        'images'      => 'images',
        'media'       => 'media',
        'data'        => 'data',
        'storage'     => 'storage',
    ];

    $copied = [];
    foreach ($map as $srcRel => $dstRel) {
        $src = $engine . '/' . $srcRel;
        $dst = $projectRoot . '/' . $dstRel;
        if (is_dir($src)) {
            copyTreeSafe($src, $dst);
            $copied[] = $srcRel;
        }
    }

    // Optional project-owned root files sometimes used by legacy Extra.
    foreach (['robots.txt', '.htaccess', 'favicon.ico'] as $fileName) {
        $src = $engine . '/' . $fileName;
        if (is_file($src)) {
            @copy($src, $projectRoot . '/' . $fileName);
            $copied[] = $fileName;
        }
    }

    // Critical validation: approved snapshot should remain usable if it existed before.
    $legacyRaw = $engine . '/brain/raw';
    $projectRaw = $projectRoot . '/brain/raw';
    if (dirHasFiles($legacyRaw) && !dirHasFiles($projectRaw)) {
        throw new RuntimeException("Migration validation failed: legacy brain/raw had files but projects/Extra/brain/raw does not.");
    }

    $report = [
        'project_id' => $projectId,
        'project_name' => $name,
        'theme' => $theme,
        'copied' => $copied,
        'legacy_source_preserved' => true,
        'completed_at' => date(DATE_ATOM),
    ];
    @file_put_contents(
        $projectRoot . '/data/migration-report.json',
        json_encode($report, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE) . PHP_EOL,
        LOCK_EX
    );

    echo "Migration completed successfully.\n\n";
    echo "Created: projects/Extra/\n";
    echo "Theme: {$theme}\n";
    echo "Copied project data: " . ($copied ? implode(', ', $copied) : 'none') . "\n\n";
    echo "IMPORTANT: the original legacy Extra data was NOT deleted or moved.\n";
    echo "This gives you a rollback copy until the new project preview is confirmed.\n\n";
    echo "Next test:\n";
    echo "  Preview Project.cmd\n";
    echo "  choose: Extra\n\n";
    exit(0);

} catch (Throwable $e) {
    fwrite(STDERR, "\nMIGRATION STOPPED\n" . $e->getMessage() . "\n");
    fwrite(STDERR, "The legacy Extra source was not intentionally modified.\n");
    exit(1);
}
