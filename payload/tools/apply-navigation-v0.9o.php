<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$file = $root . '/app/core/BrainRepository.php';

if (!is_file($file)) {
    fwrite(STDERR, "BrainRepository.php not found: {$file}\n");
    exit(2);
}

$src = (string)file_get_contents($file);

if (!str_contains($src, 'isContentOnlyTheBrainGraph')) {
    fwrite(STDERR, "Expected v0.9n content-only navigation baseline is not present.\n");
    exit(3);
}

$startNeedle = "    public function navigationTree(int \$maxDepth = 12): array\n    {";
$endNeedle   = "\n    private function navigationTreeChildren(";

$start = strpos($src, $startNeedle);
if ($start === false) {
    fwrite(STDERR, "navigationTree() start not found.\n");
    exit(4);
}
$end = strpos($src, $endNeedle, $start);
if ($end === false) {
    fwrite(STDERR, "navigationTree() end not found.\n");
    exit(5);
}

$newMethod = <<<'PHP'
    public function navigationTree(int $maxDepth = 12): array
    {
        $rootId = $this->rootThoughtId();
        if (!$rootId || $maxDepth < 1) return [];

        $nodes = $this->navigationTreeChildren($rootId, 0, $maxDepth, []);
        $home = $this->navigationHomeNode();

        if ($home) {
            $homeId = (string)$home['id'];
            $promoted = [];

            foreach ($nodes as $node) {
                if ((string)($node['id'] ?? '') !== $homeId) {
                    $promoted[] = $node;
                    continue;
                }

                foreach (($node['children'] ?? []) as $child) {
                    $promoted[] = $child;
                }
            }

            $nodes = $promoted;
        }

        // RP v0.9o — content-only TheBrain reachability projection.
        //
        // Selecting a sensible homepage can move the public site root away from
        // TheBrain's original/root structure. A published page can then still
        // have parents in the source graph while being unreachable from the
        // public navigation tree. That is not a true orphan.
        //
        // For ordinary/content-only Brains, preserve two deliberate signals:
        //   1. a genuinely parentless published page;
        //   2. a published page connected directly to the selected homepage by
        //      a TheBrain Jump relation.
        //
        // Only pages not already reachable are promoted to top level.
        if ($this->isContentOnlyTheBrainGraph()) {
            $represented = [];
            $collect = static function (array $items) use (&$collect, &$represented): void {
                foreach ($items as $item) {
                    $id = (string)($item['id'] ?? '');
                    if ($id !== '') $represented[$id] = true;
                    $children = $item['children'] ?? [];
                    if (is_array($children) && $children) $collect($children);
                }
            };
            $collect($nodes);

            $homeId = $home ? (string)($home['id'] ?? '') : (string)$rootId;
            $homeJumpIds = $homeId !== '' ? array_fill_keys($this->jumpIdsOf($homeId), true) : [];

            foreach ($this->pages as $id => $page) {
                $id = (string)$id;
                if ($id === '' || $id === $homeId || isset($represented[$id])) continue;
                if (!$this->navigationVisible($page)) continue;

                $parents = $this->parentIdsOf($id);
                $isTrueOrphan = count($parents) === 0;
                $isDirectHomeJump = isset($homeJumpIds[$id]);

                if (!$isTrueOrphan && !$isDirectHomeJump) continue;

                $nodes[] = [
                    'id' => $id,
                    'title' => (string)($page['title'] ?? $this->thoughts[$id]['Name'] ?? ''),
                    'url' => (string)($page['url'] ?? ''),
                    'published' => true,
                    'structural' => false,
                    'children' => [],
                    'promoted' => $isDirectHomeJump ? 'home-jump' : 'orphan',
                ];
                $represented[$id] = true;
            }

            usort($nodes, function (array $a, array $b): int {
                $ap = $this->pages[$a['id']] ?? null;
                $bp = $this->pages[$b['id']] ?? null;
                $ao = $ap['meta']['order'] ?? null;
                $bo = $bp['meta']['order'] ?? null;
                if ($ao !== null && $bo !== null && (float)$ao !== (float)$bo) return (float)$ao <=> (float)$bo;
                if ($ao !== null && $bo === null) return -1;
                if ($ao === null && $bo !== null) return 1;
                return strnatcasecmp((string)($a['title'] ?? ''), (string)($b['title'] ?? ''));
            });
        }

        return $nodes;
    }
PHP;

$backupDir = $root . '/backups/rp-v0.9o-' . date('Ymd-His');
if (!is_dir($backupDir) && !mkdir($backupDir, 0777, true) && !is_dir($backupDir)) {
    fwrite(STDERR, "Could not create backup directory.\n");
    exit(6);
}
$backup = $backupDir . '/BrainRepository.php';
if (!copy($file, $backup)) {
    fwrite(STDERR, "Could not create backup.\n");
    exit(7);
}

$patched = substr($src, 0, $start) . $newMethod . substr($src, $end);
if (file_put_contents($file, $patched) === false) {
    copy($backup, $file);
    fwrite(STDERR, "Could not write patched BrainRepository.php.\n");
    exit(8);
}

$cmd = '"' . PHP_BINARY . '" -l "' . $file . '"';
exec($cmd . ' 2>&1', $lint, $code);
if ($code !== 0) {
    copy($backup, $file);
    fwrite(STDERR, "PHP syntax check failed; original restored.\n");
    fwrite(STDERR, implode("\n", $lint) . "\n");
    exit(9);
}

echo "RP v0.9o navigation reachability fix installed.\n";
echo "Backup: {$backup}\n";
echo "PHP syntax: OK\n";
