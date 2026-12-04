<?php
declare(strict_types=1);
$root = dirname(__DIR__);
require_once $root . '/app/core/ThemeRegistry.php';
require_once $root . '/app/core/ThemeResolver.php';
$registry = new ThemeRegistry($root);
foreach ($registry->discover() as $id => $m) {
    if (($m['valid'] ?? false) === true) {
        try {
            $resolver = new ThemeResolver($root, $id);
            $chain = implode(' -> ', $resolver->inheritanceChain());
            echo "OK   {$id} | {$m['name']} | {$m['version']} | engine {$m['engine']} | {$chain}\n";
        } catch (Throwable $e) {
            echo "FAIL {$id} | " . $e->getMessage() . "\n";
        }
    } else echo "FAIL {$id} | " . ($m['error'] ?? 'invalid theme') . "\n";
}
