<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/core/SourceLanguageMetadata.php';

function rp_xml_text(string $value): string {
    return html_entity_decode($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

function rp_xlsx_entry(string $file, string $entry): string {
    if (class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($file) !== true) throw new RuntimeException('The Excel workbook could not be opened.');
        $raw = $zip->getFromName($entry);
        $zip->close();
        if ($raw === false) throw new RuntimeException('The Excel workbook is missing ' . $entry . '.');
        return (string)$raw;
    }

    // Portable fallback supported by RP's PHP runtime even when ext-zip is not enabled.
    try {
        $phar = new PharData($file);
        if (!isset($phar[$entry])) throw new RuntimeException('missing entry');
        $raw = $phar[$entry]->getContent();
        if ($raw === false) throw new RuntimeException('could not read entry');
        return (string)$raw;
    } catch (Throwable $e) {
        throw new RuntimeException('The Excel workbook could not be opened. RP needs ZIP/Phar support in PHP.', 0, $e);
    }
}

function rp_xlsx_optional_entry(string $file, string $entry): string {
    try { return rp_xlsx_entry($file, $entry); } catch (Throwable $e) { return ''; }
}

function rp_xlsx_attr(string $attrs, string $name): string {
    if (preg_match('/(?:^|\s)' . preg_quote($name, '/') . '="([^"]*)"/i', $attrs, $m)) return rp_xml_text($m[1]);
    return '';
}

function rp_xlsx_shared_strings(string $file): array {
    $xml = rp_xlsx_optional_entry($file, 'xl/sharedStrings.xml');
    if ($xml === '') return [];
    $strings = [];
    if (preg_match_all('~<(?:\w+:)?si\b[^>]*>(.*?)</(?:\w+:)?si>~si', $xml, $items)) {
        foreach ($items[1] as $item) {
            $text = '';
            if (preg_match_all('~<(?:\w+:)?t\b[^>]*>(.*?)</(?:\w+:)?t>~si', $item, $parts)) {
                foreach ($parts[1] as $part) $text .= rp_xml_text($part);
            }
            $strings[] = $text;
        }
    }
    return $strings;
}

function rp_xlsx_sheet_map(string $file): array {
    $workbook = rp_xlsx_entry($file, 'xl/workbook.xml');
    $rels = rp_xlsx_entry($file, 'xl/_rels/workbook.xml.rels');
    $targets = [];
    if (preg_match_all('~<(?:\w+:)?Relationship\b([^>]*)/?>~si', $rels, $matches)) {
        foreach ($matches[1] as $attrs) {
            $id = rp_xlsx_attr($attrs, 'Id');
            $target = rp_xlsx_attr($attrs, 'Target');
            if ($id !== '' && $target !== '') {
                $target = ltrim(str_replace('\\', '/', $target), '/');
                if (!str_starts_with($target, 'xl/')) $target = 'xl/' . $target;
                $targets[$id] = $target;
            }
        }
    }

    $out = [];
    if (preg_match_all('~<(?:\w+:)?sheet\b([^>]*)/?>~si', $workbook, $matches)) {
        foreach ($matches[1] as $attrs) {
            $name = rp_xlsx_attr($attrs, 'name');
            $rid = rp_xlsx_attr($attrs, 'r:id');
            if ($name !== '' && $rid !== '' && isset($targets[$rid])) $out[$name] = $targets[$rid];
        }
    }
    if (!$out) throw new RuntimeException('No worksheets were found in the Excel workbook.');
    return $out;
}

function rp_excel_col_index(string $letters): int {
    $n = 0;
    foreach (str_split(strtoupper($letters)) as $ch) $n = $n * 26 + (ord($ch) - 64);
    return max(0, $n - 1);
}

function rp_xlsx_sheet_rows(string $file, string $entry, array $shared): array {
    $xml = rp_xlsx_entry($file, $entry);
    $rows = [];
    if (!preg_match_all('~<(?:\w+:)?row\b[^>]*>(.*?)</(?:\w+:)?row>~si', $xml, $rowMatches)) return [];

    foreach ($rowMatches[1] as $rowXml) {
        $row = [];
        if (preg_match_all('~<(?:\w+:)?c\b([^>]*?)(?:/>|>(.*?)</(?:\w+:)?c>)~si', $rowXml, $cellMatches, PREG_SET_ORDER)) {
            foreach ($cellMatches as $cell) {
                $attrs = $cell[1] ?? '';
                $inside = $cell[2] ?? '';
                $ref = rp_xlsx_attr($attrs, 'r');
                if ($ref === '' || !preg_match('/^([A-Z]+)\d+$/i', $ref, $cm)) continue;
                $col = rp_excel_col_index($cm[1]);
                $type = strtolower(rp_xlsx_attr($attrs, 't'));
                $value = '';
                if ($type === 'inlinestr') {
                    if (preg_match_all('~<(?:\w+:)?t\b[^>]*>(.*?)</(?:\w+:)?t>~si', $inside, $tm)) {
                        foreach ($tm[1] as $part) $value .= rp_xml_text($part);
                    }
                } elseif (preg_match('~<(?:\w+:)?v\b[^>]*>(.*?)</(?:\w+:)?v>~si', $inside, $vm)) {
                    $raw = rp_xml_text($vm[1]);
                    if ($type === 's') {
                        $idx = (int)$raw;
                        $value = (string)($shared[$idx] ?? '');
                    } else {
                        $value = $raw;
                    }
                }
                $row[$col] = $value;
            }
        }
        if ($row) {
            $max = max(array_keys($row));
            $dense = [];
            for ($i=0; $i <= $max; $i++) $dense[] = (string)($row[$i] ?? '');
            $rows[] = $dense;
        }
    }
    return $rows;
}

function rp_csv_rows(string $file): array {
    $fh = fopen($file, 'rb');
    if (!$fh) throw new RuntimeException('The CSV file could not be opened.');
    $first = fgets($fh);
    if ($first === false) { fclose($fh); return []; }
    $candidates = [','=>substr_count($first, ','), ';'=>substr_count($first, ';'), "\t"=>substr_count($first, "\t")];
    arsort($candidates);
    $delimiter = (string)array_key_first($candidates);
    rewind($fh);
    $rows = [];
    while (($row = fgetcsv($fh, 0, $delimiter, '"', '\\')) !== false) {
        $rows[] = array_map(static fn($v): string => trim((string)$v), $row);
    }
    fclose($fh);
    return $rows;
}

function rp_table_from_rows(array $rows): array {
    if (!$rows) return [];
    $headers = array_map(static fn($v): string => strtolower(trim((string)$v)), array_shift($rows));
    $out = [];
    foreach ($rows as $row) {
        $item = [];
        $has = false;
        foreach ($headers as $i => $header) {
            if ($header === '') continue;
            $value = trim((string)($row[$i] ?? ''));
            if ($value !== '') $has = true;
            $item[$header] = $value;
        }
        if ($has) $out[] = $item;
    }
    return $out;
}

// Use the same bounded, non-network XML reader as the ODT importer.
function rp_ods_tables(string $file): array {
    require_once __DIR__.'/document-lib.php';
    $doc = tlf_document_xml(tlf_document_entry($file, 'content.xml'));
    $xp = new DOMXPath($doc);
    $office = 'urn:oasis:names:tc:opendocument:xmlns:office:1.0';
    $table = 'urn:oasis:names:tc:opendocument:xmlns:table:1.0';
    $text = 'urn:oasis:names:tc:opendocument:xmlns:text:1.0';
    $xp->registerNamespace('o', $office); $xp->registerNamespace('t', $table); $xp->registerNamespace('x', $text);
    $out = []; $total = 0;
    foreach ($xp->query('/o:document-content/o:body/o:spreadsheet/t:table') as $sheet) {
        $name = $sheet->getAttributeNS($table, 'name');
        if (!in_array(strtolower($name), ['pages','relations'], true)) continue;
        $rows = [];
        foreach ($xp->query('./t:table-row | ./t:table-header-rows/t:table-row | ./t:table-rows/t:table-row | ./t:table-row-group//t:table-row', $sheet) as $r) {
            $row = []; $col = 0;
            foreach ($xp->query('./t:table-cell | ./t:covered-table-cell', $r) as $cell) {
                $repeat = max(1, (int)$cell->getAttributeNS($table, 'number-columns-repeated'));
                $parts = [];
                foreach ($xp->query('./x:p', $cell) as $para) {
                    $value = '';
                    $read = static function(DOMNode $node) use (&$read, $text): string {
                        if ($node instanceof DOMText) return $node->nodeValue;
                        if ($node instanceof DOMElement && $node->namespaceURI === $text) {
                            if ($node->localName === 's') return str_repeat(' ', min(10000,max(1,(int)$node->getAttributeNS($text,'c'))));
                            if ($node->localName === 'tab') return "\t";
                            if ($node->localName === 'line-break') return "\n";
                        }
                        $v = ''; foreach ($node->childNodes as $child) $v .= $read($child); return $v;
                    };
                    $parts[] = $read($para);
                }
                $value = implode("\n", $parts);
                if ($value === '') foreach (['string-value','boolean-value','value','date-value','time-value'] as $attr) {
                    if ($cell->hasAttributeNS($office,$attr)) { $value = $cell->getAttributeNS($office,$attr); break; }
                }
                if ($value !== '') {
                    if ($col + $repeat > 512) throw new RuntimeException('ODS contains too many populated columns.');
                    for ($j=0; $j<$repeat; $j++) $row[$col+$j]=$value;
                }
                $col += $repeat;
            }
            if (!$row) continue; // Ignore repeated blank trailing rows and columns.
            $dense = array_fill(0,max(array_keys($row))+1,'');
            foreach ($row as $k=>$v) $dense[$k]=$v;
            $repeat=max(1,(int)$r->getAttributeNS($table,'number-rows-repeated'));
            $total += $repeat * count($dense);
            if ($total > 200000 || count($rows)+$repeat > 10000) throw new RuntimeException('ODS exceeds the supported spreadsheet size.');
            for ($j=0;$j<$repeat;$j++) $rows[]=$dense;
        }
        $out[$name]=rp_table_from_rows($rows);
    }
    return $out;
}

function rp_spreadsheet_tables(string $file): array {
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    if ($ext === 'csv') return ['Pages'=>rp_table_from_rows(rp_csv_rows($file)), 'Relations'=>[]];
    if ($ext === 'ods') return rp_ods_tables($file);
    if ($ext !== 'xlsx') throw new RuntimeException('Choose an Excel (.xlsx), Calc (.ods) or CSV (.csv) spreadsheet.');

    $shared = rp_xlsx_shared_strings($file);
    $map = rp_xlsx_sheet_map($file);
    $tables = [];
    foreach ($map as $name => $entry) {
        $tables[$name] = rp_table_from_rows(rp_xlsx_sheet_rows($file, $entry, $shared));
    }
    return $tables;
}

function rp_boolish(mixed $value, bool $default=false): bool {
    $s = strtolower(trim((string)$value));
    if ($s === '') return $default;
    if (in_array($s, ['yes','true','1','on','y'], true)) return true;
    if (in_array($s, ['no','false','0','off','n'], true)) return false;
    return $default;
}

function rp_listish(mixed $value): array {
    $s = trim((string)$value);
    if ($s === '') return [];
    $parts = preg_split('/\s*[;,|]\s*/', $s) ?: [];
    return array_values(array_unique(array_values(array_filter(array_map('trim', $parts), static fn($v): bool => $v !== ''))));
}

function rp_slugish(string $value, string $fallback='page'): string {
    $s = function_exists('iconv') ? (string)@iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value) : $value;
    $s = strtolower($s);
    $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? '';
    $s = trim($s, '-');
    return $s !== '' ? $s : $fallback;
}

function rp_normalise_url(string $url): string {
    $url = trim($url);
    if ($url === '' || $url === '/') return '/';
    if (preg_match('~^[a-z][a-z0-9+.-]*://~i', $url)) throw new RuntimeException('Spreadsheet page URLs must be internal paths, not full external URLs: ' . $url);
    $url = '/' . trim($url, '/') . '/';
    return preg_replace('~/+~', '/', $url) ?? $url;
}

function rp_spreadsheet_to_graph(string $file, string $projectName='', array $availableImages=[]): array {
    $tables = rp_spreadsheet_tables($file);
    $pages = [];
    foreach ($tables as $name => $rows) if (strcasecmp($name, 'Pages') === 0) $pages = $rows;
    if (!$pages) throw new RuntimeException('Spreadsheet Source needs a non-empty worksheet named Pages.');
    $relationRows = [];
    foreach ($tables as $name => $rows) if (strcasecmp($name, 'Relations') === 0) $relationRows = $rows;

    $nodes = [];
    $ids = [];
    $usedUrls = [];
    $warnings = [];
    $homeIds = [];
    $rowParents = [];
    $rowJumps = [];

    foreach ($pages as $index => $row) {
        $title = trim((string)($row['title'] ?? ''));
        $content = (string)($row['content'] ?? '');
        if ($title === '') throw new RuntimeException('Pages row ' . ($index + 2) . ' has no title.');

        $id = trim((string)($row['id'] ?? ''));
        if ($id === '') $id = rp_slugish($title, 'page-' . ($index + 1));
        if (isset($ids[$id])) throw new RuntimeException('Duplicate page ID in spreadsheet: ' . $id);
        $ids[$id] = true;

        $status = strtolower(trim((string)($row['status'] ?? 'published')));
        if ($status === '') $status = 'published';
        $published = !in_array($status, ['draft','private','unpublished'], true);
        $home = rp_boolish($row['home'] ?? '', false);
        if ($home) $homeIds[] = $id;

        $rawUrl = trim((string)($row['url'] ?? ''));
        if ($home) $url = '/';
        elseif ($rawUrl !== '') $url = rp_normalise_url($rawUrl);
        else $url = '/' . rp_slugish($title, $id) . '/';
        if (isset($usedUrls[$url])) throw new RuntimeException('Duplicate page URL in spreadsheet: ' . $url);
        $usedUrls[$url] = $id;

        $tags = rp_listish($row['tags'] ?? '');
        $navigation = rp_boolish($row['navigation'] ?? 'yes', true);
        $sort = trim((string)($row['sort'] ?? ''));
        $summary = trim((string)($row['summary'] ?? ''));
        $image = trim((string)($row['image'] ?? ''));
        $canonicalImage = '';
        if ($image !== '') {
            $image = str_replace('\\', '/', $image);

            // Theme Media Library aliases are canonical references, not local
            // Spreadsheet files. Their existence is validated later by RP's
            // asset resolver against the active theme's media-library.json.
            if (str_starts_with($image, '@')) {
                if (!preg_match('~^@[A-Za-z0-9._-]+/[A-Za-z0-9._-]+$~', $image)) {
                    throw new RuntimeException(
                        'Pages row ' . ($index + 2) . ' has an invalid theme image alias: ' . $image .
                        '. Use @theme/alias, for example @atlas/welcome.'
                    );
                }
                $canonicalImage = strtolower($image);
            } elseif (preg_match('~^(?:https?:)?//~i', $image)) {
                $canonicalImage = $image;
            } else {
                $image = ltrim($image, '/');
                if ($image === '' || str_contains($image, '..')) {
                    throw new RuntimeException('Pages row ' . ($index + 2) . ' has an unsafe image path: ' . $image);
                }
                $imageExt = strtolower(pathinfo($image, PATHINFO_EXTENSION));
                if (!in_array($imageExt, ['png','jpg','jpeg','gif','webp','svg','avif'], true)) {
                    throw new RuntimeException('Pages row ' . ($index + 2) . ' uses an unsupported image type: ' . $image);
                }
                $imageKey = strtolower($image);
                if (!isset($availableImages[$imageKey])) {
                    $warnings[] = 'Image not found for "'.$title.'": '.$image.'. Page imported without this image. You can supply the media folder and import again.';
                } else {
                    $canonicalImage = 'spreadsheet/' . $image;
                }
            }
        }

        $meta = [
            'status'=>$status,
            'navigation'=>$navigation ? 'yes' : 'no',
        ];
        if ($sort !== '' && is_numeric($sort)) $meta['order'] = (float)$sort;
        if ($summary !== '') $meta['summary'] = $summary;
        if ($tags) $meta['tags'] = $tags;

        $node = [
            'id'=>$id,
            'title'=>$title,
            'pageDefined'=>true,
            'published'=>$published,
            'home'=>$home,
            'content'=>$content,
            'contentFormat'=>'markdown',
            'status'=>$status,
            'type'=>'page',
            'url'=>$url,
            'meta'=>$meta,
        ];
        $node=tlf_source_language_metadata($node,['language'=>$row['language']??'', 'translation_key'=>$row['translation_key']??$row['translation-key']??'']);
        if ($summary !== '') $node['summary'] = $summary;
        if ($tags) $node['tags'] = $tags;
        if ($canonicalImage !== '') {
            $node['image'] = $canonicalImage;
            $node['image_alt'] = trim((string)($row['image_alt'] ?? '')) !== ''
                ? trim((string)$row['image_alt'])
                : $title;
            $imageCaption = trim((string)($row['image_caption'] ?? ''));
            if ($imageCaption !== '') $node['image_caption'] = $imageCaption;
        }
        if ($sort !== '' && is_numeric($sort)) $node['sort'] = (float)$sort;

        $nodes[] = $node;
        $rowParents[$id] = trim((string)($row['parent'] ?? ''));
        $rowJumps[$id] = rp_listish($row['jumps'] ?? '');
    }

    if (count($homeIds) > 1) throw new RuntimeException('Spreadsheet Source contains more than one home: yes page.');
    if (!$homeIds) {
        $candidate = null;
        foreach ($nodes as $i => $node) if (($node['url'] ?? '') === '/') { $candidate = $i; break; }
        if ($candidate === null) {
            foreach ($nodes as $i => $node) if (!empty($node['published']) && ($rowParents[$node['id']] ?? '') === '') { $candidate = $i; break; }
        }
        if ($candidate === null) throw new RuntimeException('No suitable published homepage could be determined from the spreadsheet.');
        $nodes[$candidate]['home'] = true;
        $nodes[$candidate]['url'] = '/';
        $nodes[$candidate]['meta']['home'] = 'true';
        $homeIds[] = (string)$nodes[$candidate]['id'];
        $warnings[] = 'No home: yes was supplied; TWF selected "' . $nodes[$candidate]['title'] . '" as the homepage.';
    }

    // Spreadsheet contract: a blank parent means a top-level section under the homepage.
    // RP's renderer/navigation model is graph-based, so top-level pages must still be
    // structurally connected to the home node. This also drives homepage section cards.
    $homeId = (string)$homeIds[0];
    foreach ($rowParents as $id => $parent) {
        if ($id === $homeId) continue;
        if (trim((string)$parent) === '') $rowParents[$id] = $homeId;
    }

    $relations = [];
    $seen = [];
    $addRelation = static function(string $from, string $to, string $type, string $label='') use (&$relations, &$seen, $ids): void {
        $from = trim($from); $to = trim($to); $type = strtolower(trim($type));
        if ($from === '' || $to === '') return;
        if (!isset($ids[$from]) || !isset($ids[$to])) throw new RuntimeException('Relation refers to unknown page ID: ' . $from . ' → ' . $to);
        if ($type === 'parent' || $type === 'hierarchy') $type = 'child';
        if ($type === 'related') $type = 'jump';
        if (!in_array($type, ['child','jump'], true)) throw new RuntimeException('Unsupported relation type "' . $type . '". Use child or jump.');
        $key = $type . '|' . $from . '|' . $to;
        if (isset($seen[$key])) return;
        $seen[$key] = true;
        $rel = ['from'=>$from,'to'=>$to,'type'=>$type];
        if ($label !== '') $rel['label'] = $label;
        $relations[] = $rel;
    };

    foreach ($rowParents as $id => $parent) if ($parent !== '') $addRelation($parent, $id, 'child');
    foreach ($rowJumps as $id => $targets) foreach ($targets as $target) $addRelation($id, $target, 'jump');

    foreach ($relationRows as $i => $row) {
        $from = trim((string)($row['from'] ?? ''));
        $to = trim((string)($row['to'] ?? ''));
        $type = trim((string)($row['type'] ?? 'jump'));
        $label = trim((string)($row['label'] ?? ''));
        if ($from === '' && $to === '' && $type === '') continue;
        $addRelation($from, $to, $type === '' ? 'jump' : $type, $label);
    }

    // A draft/private parent hides its complete child branch, matching canonical TLF publication policy.
    $excluded = [];
    foreach ($nodes as $node) if (in_array(strtolower((string)$node['status']), ['draft','private','unpublished'], true)) $excluded[(string)$node['id']] = true;
    $changed = true;
    while ($changed) {
        $changed = false;
        foreach ($relations as $rel) {
            if (($rel['type'] ?? '') !== 'child') continue;
            $from = (string)$rel['from']; $to = (string)$rel['to'];
            if (isset($excluded[$from]) && !isset($excluded[$to])) { $excluded[$to] = true; $changed = true; }
        }
    }
    foreach ($nodes as &$node) if (isset($excluded[(string)$node['id']])) $node['published'] = false;
    unset($node);

    $graph = [
        'schemaVersion'=>'1.0',
        'nodes'=>$nodes,
        'relations'=>$relations,
        'source'=>['type'=>'spreadsheet','file'=>basename($file)],
    ];

    return [
        'graph'=>$graph,
        'summary'=>[
            'pages'=>count($nodes),
            'published'=>count(array_filter($nodes, static fn(array $n): bool => !empty($n['published']))),
            'drafts'=>count(array_filter($nodes, static fn(array $n): bool => empty($n['published']))),
            'relations'=>count($relations),
            'homepage'=>$homeIds[0] ?? '',
        ],
        'warnings'=>$warnings,
    ];
}
