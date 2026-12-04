<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);

$engine = dirname(__DIR__);
require_once $engine . '/app/core/ProjectConfig.php';

try {
    $projects = ProjectConfig::discover($engine);
    $valid = array_filter($projects, static fn(array $p): bool => !empty($p['valid']));

    if (!$valid) {
        echo "No valid BWP projects found.\n";
        exit(0);
    }

    echo "BWP Clear Brain Exports\n=======================\n\n";
    echo "The following project inboxes will be emptied:\n";
    foreach ($valid as $id => $project) {
        echo "  {$id} -> projects/{$id}/brain/export\n";
    }

    echo "\nONLY brain/export is affected.\n";
    echo "brain/raw, build, project.json, storage and backups are NOT touched.\n\n";
    echo "Clear Brain exports for all projects? (y/n): ";
    $answer = trim((string)fgets(STDIN));

    if (strtolower($answer) !== 'y') {
        echo "Cancelled. Nothing changed.\n";
        exit(0);
    }

    $removeTree = static function(string $dir) use (&$removeTree): void {
        if (!is_dir($dir)) return;
        foreach (new FilesystemIterator($dir, FilesystemIterator::SKIP_DOTS) as $item) {
            if ($item->isDir() && !$item->isLink()) {
                $removeTree($item->getPathname());
            } elseif (!@unlink($item->getPathname())) {
                throw new RuntimeException('Could not delete: ' . $item->getPathname());
            }
        }
        if (!@rmdir($dir)) throw new RuntimeException('Could not delete folder: ' . $dir);
    };

    foreach ($valid as $id => $project) {
        $export = rtrim(ProjectConfig::root($engine, (string)$id), DIRECTORY_SEPARATOR) . '/brain/export';

        if (!is_dir($export)) {
            if (!mkdir($export, 0775, true) && !is_dir($export)) {
                throw new RuntimeException("Could not create projects/{$id}/brain/export.");
            }
            echo "{$id}: already empty\n";
            continue;
        }

        $hasItems = false;
        foreach (new FilesystemIterator($export, FilesystemIterator::SKIP_DOTS) as $_) {
            $hasItems = true;
            break;
        }

        if (!$hasItems) {
            echo "{$id}: already empty\n";
            continue;
        }

        foreach (new FilesystemIterator($export, FilesystemIterator::SKIP_DOTS) as $item) {
            if ($item->isDir() && !$item->isLink()) {
                $removeTree($item->getPathname());
            } elseif (!@unlink($item->getPathname())) {
                throw new RuntimeException('Could not delete: ' . $item->getPathname());
            }
        }

        echo "{$id}: cleared\n";
    }

    echo "\nAll Brain export inboxes are clean.\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, "CLEAR EXPORTS STOPPED\n" . $e->getMessage() . "\n");
    exit(1);
}
