<?php
declare(strict_types=1);

/**
 * Rhizome Publisher Navigation Contract — RP 0.9 / contract 0.1
 *
 * Core owns publication, visibility, structure and ordering.
 * Themes own presentation.
 */
final class NavigationContract
{
    public const CONTRACT_VERSION = '0.1';

    public static function inspectProject(string $projectRoot): array
    {
        $graphFile = rtrim($projectRoot, "/\\") . DIRECTORY_SEPARATOR . 'graph.json';
        if (!is_file($graphFile)) {
            return self::result([], ['graph.json is missing.'], []);
        }

        $raw = @file_get_contents($graphFile);
        if ($raw === false) {
            return self::result([], ['graph.json could not be read.'], []);
        }

        try {
            $graph = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            return self::result([], ['graph.json is not valid JSON.'], []);
        }

        if (!is_array($graph)) {
            return self::result([], ['graph.json must contain a JSON object.'], []);
        }

        $nodes = $graph['nodes'] ?? null;
        $relations = $graph['relations'] ?? null;
        if (!is_array($nodes) || !is_array($relations)) {
            return self::result([], ['graph.json requires nodes and relations arrays.'], []);
        }

        $errors = [];
        $warnings = [];
        $ids = [];
        $nodeById = [];
        $hiddenNav = 0;
        $editorialExcluded = 0;
        $structural = 0;
        $ordered = 0;

        foreach ($nodes as $i => $node) {
            if (!is_array($node)) continue;
            $id = trim((string)($node['id'] ?? ''));
            if ($id === '') continue;
            $ids[$id] = true;
            $nodeById[$id] = $node;

            $status = strtolower(trim((string)($node['status'] ?? ($node['meta']['status'] ?? ''))));
            if (in_array($status, ['draft','private','unpublished'], true)) $editorialExcluded++;

            $nav = strtolower(trim((string)($node['navigation'] ?? ($node['meta']['navigation'] ?? 'yes'))));
            if (in_array($nav, ['no','false','0','off','hidden'], true)) $hiddenNav++;

            $pageDefined = !empty($node['pageDefined']) || array_key_exists('url', $node) || !empty($node['home']);
            if (!$pageDefined) $structural++;

            $order = $node['order'] ?? ($node['meta']['order'] ?? ($node['sort'] ?? ($node['meta']['sort'] ?? null)));
            if ($order !== null && $order !== '') {
                if (!is_numeric($order)) {
                    $warnings[] = 'Node "' . $id . '" has a non-numeric order/sort value.';
                } else {
                    $ordered++;
                }
            }
        }

        $children = [];
        $childCount = 0;
        $jumpCount = 0;

        foreach ($relations as $i => $rel) {
            if (!is_array($rel)) continue;
            $from = trim((string)($rel['from'] ?? ''));
            $to = trim((string)($rel['to'] ?? ''));
            $type = strtolower(trim((string)($rel['type'] ?? '')));

            if ($from === '' || $to === '') {
                $errors[] = 'Relation ' . ($i + 1) . ' requires from and to.';
                continue;
            }
            if (!isset($ids[$from]) || !isset($ids[$to])) {
                $errors[] = 'Relation ' . ($i + 1) . ' points to a missing node.';
                continue;
            }

            if ($type === 'child') {
                $childCount++;
                $children[$from][] = $to;
            } elseif ($type === 'jump') {
                $jumpCount++;
            } else {
                $errors[] = 'Relation ' . ($i + 1) . ' uses unsupported type "' . ($type ?: '(empty)') . '".';
            }
        }

        // Child relations form the structural navigation graph and must not cycle.
        $visiting = [];
        $visited = [];
        $cycleFound = false;
        $walk = function(string $id) use (&$walk, &$children, &$visiting, &$visited, &$cycleFound): void {
            if ($cycleFound || isset($visited[$id])) return;
            if (isset($visiting[$id])) {
                $cycleFound = true;
                return;
            }
            $visiting[$id] = true;
            foreach (($children[$id] ?? []) as $to) $walk($to);
            unset($visiting[$id]);
            $visited[$id] = true;
        };
        foreach (array_keys($ids) as $id) $walk($id);
        if ($cycleFound) $errors[] = 'Child relations contain a cycle. Structural navigation must be acyclic.';

        // Duplicate explicit order within one sibling group is legal but ambiguous.
        foreach ($children as $parent => $childIds) {
            $seenOrders = [];
            foreach ($childIds as $childId) {
                $node = $nodeById[$childId] ?? [];
                $order = $node['order'] ?? ($node['meta']['order'] ?? ($node['sort'] ?? ($node['meta']['sort'] ?? null)));
                if ($order === null || $order === '' || !is_numeric($order)) continue;
                $key = (string)(float)$order;
                if (isset($seenOrders[$key])) {
                    $warnings[] = 'Sibling pages below "' . $parent . '" share order ' . $order . '; canonical relation order will break the tie.';
                    break;
                }
                $seenOrders[$key] = true;
            }
        }

        $summary = [
            'nodes'=>count($nodeById),
            'childRelations'=>$childCount,
            'jumpRelations'=>$jumpCount,
            'navigationHidden'=>$hiddenNav,
            'editorialExcluded'=>$editorialExcluded,
            'structuralNodes'=>$structural,
            'explicitlyOrdered'=>$ordered,
            'orderingPolicy'=>'explicit order/sort → canonical relation order → title only where a caller explicitly requests title sorting',
            'visibilityPolicy'=>'navigation:no hides only the entry; draft/private/unpublished hides the branch',
        ];

        return self::result($summary, $errors, array_values(array_unique($warnings)));
    }

    private static function result(array $summary, array $errors, array $warnings): array
    {
        return [
            'contractVersion'=>self::CONTRACT_VERSION,
            'valid'=>count($errors) === 0,
            'errors'=>array_values(array_unique($errors)),
            'warnings'=>array_values(array_unique($warnings)),
            'summary'=>$summary,
        ];
    }
}
