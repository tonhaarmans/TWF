<?php
declare(strict_types=1);

/**
 * Compiles TheBrain links into a small navigation index.
 * The generated graph is disposable: brain/raw remains the approved source.
 */
require_once __DIR__.'/TheBrainPublication.php';
final class BrainGraph
{
    public static function build(string $rawRoot): array
    {
        $thoughts = self::readNdjson($rawRoot . '/thoughts.json');
        $links = TheBrainPublication::orderedLinks(self::readNdjson($rawRoot . '/links.json'));

        $thoughtIds = [];
        foreach ($thoughts as $thought) {
            $id=(string)($thought['Id'] ?? '');
            if ($id !== '') $thoughtIds[$id]=true;
        }

        $parents=[]; $children=[]; $jumps=[]; $siblings=[]; $hierarchyChildren=[];
        foreach ($links as $link) {
            $relation=(int)($link['Relation'] ?? 0);
            $a=(string)($link['ThoughtIdA'] ?? '');
            $b=(string)($link['ThoughtIdB'] ?? '');
            if ($a==='' || $b==='' || !isset($thoughtIds[$a],$thoughtIds[$b])) continue;

            if ($relation===1) {
                self::add($children,$a,$b); self::add($parents,$b,$a);
                $hierarchyChildren[$b]=true;
            } elseif ($relation===2) {
                self::add($children,$b,$a); self::add($parents,$a,$b);
                $hierarchyChildren[$a]=true;
            } elseif ($relation===3) {
                self::add($jumps,$a,$b); self::add($jumps,$b,$a);
            } elseif ($relation===4) {
                self::add($siblings,$a,$b); self::add($siblings,$b,$a);
            }

            // Preserve the root heuristic used by the Publisher for TheBrain hierarchy links.
            if (($link['Meaning'] ?? null) === 1 && $b !== '') $hierarchyChildren[$b]=true;
        }

        // TheBrain can place the actual site root underneath synthetic thoughts
        // such as "Pinned" (Kind != 1). A normal thought whose only parents are
        // synthetic is still a valid Publisher root.
        $normalThoughts=[];
        foreach ($thoughts as $thought) {
            $id=(string)($thought['Id'] ?? '');
            if ($id!=='' && (int)($thought['Kind'] ?? 0)===1) $normalThoughts[$id]=true;
        }
        $root=null;
        foreach ($thoughts as $thought) {
            $id=(string)($thought['Id'] ?? '');
            if ($id==='' || (int)($thought['Kind'] ?? 0)!==1) continue;
            $normalParents=array_values(array_filter($parents[$id] ?? [], static fn(string $pid): bool => isset($normalThoughts[$pid])));
            if (!$normalParents) { $root=$id; break; }
        }

        foreach ([$parents,$children,$jumps,$siblings] as &$map) {
            foreach ($map as &$ids) { $ids=array_values(array_unique($ids)); sort($ids,SORT_STRING); }
            ksort($map,SORT_STRING);
        }

        return [
            'schemaVersion'=>'1.0.0',
            'generatedAt'=>date(DATE_ATOM),
            'rootThoughtId'=>$root,
            'counts'=>['thoughts'=>count($thoughtIds),'links'=>count($links)],
            'relations'=>[
                'parents'=>$parents,
                'children'=>$children,
                'jumps'=>$jumps,
                'siblings'=>$siblings,
            ],
        ];
    }

    public static function write(string $rawRoot, string $graphRoot): array
    {
        $graph=self::build($rawRoot);
        if (!is_dir($graphRoot) && !mkdir($graphRoot,0775,true) && !is_dir($graphRoot)) {
            throw new RuntimeException('Could not create brain/graph.');
        }
        $json=json_encode($graph,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);
        if ($json===false) throw new RuntimeException('Could not encode Brain graph.');
        $tmp=$graphRoot.'/graph.json.tmp';
        $target=$graphRoot.'/graph.json';
        if (file_put_contents($tmp,$json.PHP_EOL,LOCK_EX)===false || !@rename($tmp,$target)) {
            @unlink($tmp); throw new RuntimeException('Could not write brain/graph/graph.json.');
        }
        return $graph;
    }

    public static function load(string $graphFile): ?array
    {
        if (!is_file($graphFile)) return null;
        $data=json_decode((string)file_get_contents($graphFile),true);
        return is_array($data) && ($data['schemaVersion'] ?? null)==='1.0.0' ? $data : null;
    }

    private static function add(array &$map,string $from,string $to): void
    {
        $map[$from][]=$to;
    }

    private static function readNdjson(string $file): array
    {
        $rows=[];
        foreach (file($file,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line=preg_replace('/^\xEF\xBB\xBF/','',$line) ?? $line;
            $row=json_decode($line,true);
            if (is_array($row)) $rows[]=$row;
        }
        return $rows;
    }
}
