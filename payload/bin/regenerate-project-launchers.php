<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(2);
$engine = dirname(__DIR__);

require_once $engine . '/app/core/ProjectConfig.php';
require_once $engine . '/app/core/ProjectLaunchers.php';

$projects = ProjectConfig::discover($engine);
$count = 0;

foreach ($projects as $id => $p) {
    if (empty($p['valid'])) continue;
    bwpWriteProjectLaunchers($engine, $id);
    echo "Created Update/Preview shortcuts for {$id}\n";
    $count++;
}

echo "\n{$count} project(s) updated.\n";
