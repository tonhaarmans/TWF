<?php
declare(strict_types=1);

/** Detect whether a TheBrain export is RP-aware or ordinary content-only. */
final class BrainModeDetector
{
    private const RP_KEYS = [
        'language','translation_key','translation-key','language-home','home','title','url','page','status','published','type','summary','description','tags',
        'navigation','redirect-from','feed','feed-date','published-date','updated','image','page-css','page-js'
    ];

    public static function detect(string $rawRoot): array
    {
        $notes = 0;
        $metadataNotes = 0;
        $contentNotes = 0;
        $metadataKeys = [];

        foreach (glob(rtrim($rawRoot, '/\\') . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . 'Notes.md') ?: [] as $file) {
            $notes++;
            [$meta, $body] = self::readNote($file);
            if (trim($body) !== '') $contentNotes++;
            $rp = array_intersect(array_keys($meta), self::RP_KEYS);
            if ($rp !== []) {
                $metadataNotes++;
                foreach ($rp as $key) $metadataKeys[$key] = true;
            }
        }

        return [
            'mode' => $metadataNotes > 0 ? 'rp-aware' : 'content-only',
            'notes' => $notes,
            'contentNotes' => $contentNotes,
            'metadataNotes' => $metadataNotes,
            'metadataKeys' => array_keys($metadataKeys),
        ];
    }

    public static function readNote(string $file): array
    {
        if (!is_file($file)) return [[], ''];
        $text = (string)file_get_contents($file);
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
        $text = preg_replace('~<br\s*/?>~i', "\n", $text) ?? $text;
        $meta = [];
        $body = $text;

        $parse = static function(string $block) use (&$meta): void {
            foreach (preg_split('/\R/', $block) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || strcasecmp($line, 'META') === 0) continue;
                if (!preg_match('/^([A-Za-z0-9_-]+)\s*:\s*(.*)$/', $line, $m)) continue;
                $key = strtolower(trim($m[1]));
                $value = trim($m[2]);
                if (strlen($value) >= 2 && (($value[0] === '"' && substr($value, -1) === '"') || ($value[0] === "'" && substr($value, -1) === "'"))) {
                    $value = substr($value, 1, -1);
                }
                if ($key === 'published' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                    $meta['published-date'] = $value;
                    continue;
                }
                $meta[$key] = $value;
            }
        };

        // Standard RP front matter.
        if (preg_match('/\A---\s*\R(.*?)\R---\s*\R?(.*)\z/s', $text, $m)) {
            $parse($m[1]);
            $body = $m[2];
        }
        // Compatibility with existing two-block Notes used by older RP/BWP projects.
        elseif (preg_match('/\A\s*(.*?)\R---\s*\R\s*META\s*\R(.*?)\R---\s*\R?(.*)\z/is', $text, $m)) {
            $parse($m[1]);
            $parse($m[2]);
            $body = $m[3];
        }

        return [$meta, rtrim($body)];
    }

    public static function slug(string $title, string $fallback = 'page'): string
    {
        $s = trim($title);
        if ($s === '') return $fallback;
        if (function_exists('iconv')) {
            $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
            if (is_string($ascii) && $ascii !== '') $s = $ascii;
        }
        $s = strtolower($s);
        $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? '';
        $s = trim($s, '-');
        return $s !== '' ? $s : $fallback;
    }

    public static function yes(mixed $value): bool
    {
        return in_array(strtolower(trim((string)$value)), ['yes','true','1','on'], true);
    }
}
