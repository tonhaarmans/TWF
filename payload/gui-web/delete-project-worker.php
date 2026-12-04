<?php
declare(strict_types=1);

// Background cleanup for Factory-owned project folders.
// Safety: only deletes a direct child of the configured projects root and only
// when the API has already replaced project.json with .project-delete-pending.json.
$target = $argv[1] ?? '';
$projectsRoot = $argv[2] ?? '';
$targetReal = realpath($target);
$rootReal = realpath($projectsRoot);
if ($targetReal === false || $rootReal === false || dirname($targetReal) !== $rootReal) exit(2);
if (!is_file($targetReal . DIRECTORY_SEPARATOR . '.project-delete-pending.json')) exit(3);

function remove_tree(string $path): bool {
    if (is_link($path) || is_file($path)) return @unlink($path);
    if (!is_dir($path)) return true;
    $ok = true;
    foreach (scandir($path) ?: [] as $name) {
        if ($name === '.' || $name === '..') continue;
        if (!remove_tree($path . DIRECTORY_SEPARATOR . $name)) $ok = false;
    }
    return @rmdir($path) && $ok;
}

// Windows may briefly retain handles from preview/build activity. Retry instead
// of blocking the browser request.
for ($attempt = 1; $attempt <= 30; $attempt++) {
    clearstatcache(true, $targetReal);
    if (!file_exists($targetReal)) exit(0);
    remove_tree($targetReal);
    clearstatcache(true, $targetReal);
    if (!file_exists($targetReal)) exit(0);
    sleep(2);
}
fwrite(STDERR, date(DATE_ATOM) . " cleanup incomplete: " . $targetReal . PHP_EOL);
exit(4);
