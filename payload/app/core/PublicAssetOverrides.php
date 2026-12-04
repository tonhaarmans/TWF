<?php
declare(strict_types=1);

/** Durable edits to public asset folders, separate from disposable build output. */
final class PublicAssetOverrides
{
    private const ROOTS = ['documents', 'documenten', 'images', 'media', 'site-assets', 'assets'];

    private static function allowed(string $path): bool
    {
        if (str_contains($path, '\\') || str_contains($path, "\0")) return false;
        $parts = explode('/', $path);
        if (array_intersect($parts, ['', '.', '..'])) return false;
        return count($parts) > 1 && in_array($parts[0], self::ROOTS, true);
    }

    private static function directory(string $project): string
    {
        return $project . '/storage/public-asset-overrides';
    }

    private static function read(string $file): array
    {
        if (!is_file($file)) return [];
        $data = json_decode((string)file_get_contents($file), true);
        if (!is_array($data)) throw new RuntimeException('Invalid public asset preservation record: ' . $file);
        return $data;
    }

    private static function write(string $file, array $data): void
    {
        if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0775, true) && !is_dir(dirname($file))) {
            throw new RuntimeException('Cannot create public asset preservation folder.');
        }
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (file_put_contents($tmp, $json, LOCK_EX) === false || !rename($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException('Cannot save public asset preservation record.');
        }
    }

    public static function inventory(string $public): array
    {
        $out = [];
        foreach (self::ROOTS as $folder) {
            $root = $public . '/' . $folder;
            if (is_link($root)) throw new RuntimeException('Cannot preserve symbolic asset folder: ' . $root);
            if (!is_dir($root)) continue;
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if ($file->isLink()) throw new RuntimeException('Cannot preserve symbolic asset file: ' . $file->getPathname());
                if (!$file->isFile()) continue;
                $rel = $folder . '/' . str_replace('\\', '/', $it->getSubPathName());
                if (!self::allowed($rel)) throw new RuntimeException('Invalid public asset path.');
                $hash = hash_file('sha256', $file->getPathname());
                if ($hash === false) throw new RuntimeException('Cannot hash public asset: ' . $rel);
                $out[$rel] = $hash;
            }
        }
        ksort($out);
        return $out;
    }

    /** Capture edits before a build or before Package clears publish-state. */
    public static function capture(string $project): bool
    {
        $dir = self::directory($project);
        $state = self::read($dir . '/state.json');
        $sources = [];
        $dist = $project . '/dist/deploy';
        $baseline = self::read(dirname($dist) . '/public-assets-baseline.json');
        if (isset($baseline['files']) && is_array($baseline['files']) && is_dir($dist . '/public')) {
            $sources[$dist . '/public'] = $baseline['files'];
        }
        $publish = self::read($project . '/storage/rp/publish-state.json');
        $package = (string)($publish['packageRoot'] ?? '');
        $packages = realpath($project . '/storage/deployment/packages');
        $real = $package !== '' ? realpath($package) : false;
        if ($real && $packages && str_starts_with(str_replace('\\', '/', $real), str_replace('\\', '/', $packages) . '/')) {
            $checksums = $real . '/SHA256SUMS.txt';
            if (is_file($checksums) && is_dir($real . '/UPLOAD-PUBLIC-CONTENTS')) {
                $expected = [];
                foreach (file($checksums, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                    if (preg_match('~^([a-f0-9]{64})\s+\*?UPLOAD-PUBLIC-CONTENTS/(.+)$~', $line, $m) && self::allowed($m[2])) {
                        $expected[$m[2]] = $m[1];
                    }
                }
                $sources[$real . '/UPLOAD-PUBLIC-CONTENTS'] = $expected;
            }
        }
        foreach ($sources as $public => $expected) {
            $current = self::inventory($public);
            $key = hash('sha256', $public);
            $before = $state['observed'][$key]['files'] ?? $expected;
            foreach (array_unique(array_merge(array_keys($before), array_keys($current))) as $rel) {
                if (!self::allowed($rel) || ($before[$rel] ?? null) === ($current[$rel] ?? null)) continue;
                if (isset($current[$rel])) {
                    $blob = $dir . '/blobs/' . $current[$rel];
                    if (!is_dir(dirname($blob)) && !mkdir(dirname($blob), 0775, true) && !is_dir(dirname($blob))) {
                        throw new RuntimeException('Cannot create preserved asset storage.');
                    }
                    if (!is_file($blob) && !copy($public . '/' . $rel, $blob)) throw new RuntimeException('Cannot preserve asset: ' . $rel);
                    if (!hash_equals($current[$rel], (string)hash_file('sha256', $blob))) throw new RuntimeException('Preserved asset verification failed: ' . $rel);
                    $state['overrides'][$rel] = ['sha256' => $current[$rel], 'mtime' => filemtime($public . '/' . $rel)];
                } else {
                    $state['overrides'][$rel] = null;
                }
                $state['pending'] = true;
            }
            $state['observed'][$key] = ['files' => $current];
        }
        self::write($dir . '/state.json', $state);
        return !empty($state['pending']);
    }

    public static function apply(string $project, string $public): void
    {
        $dir = self::directory($project);
        $state = self::read($dir . '/state.json');
        // Delete first, allowing a former folder to become a file and vice versa.
        foreach (($state['overrides'] ?? []) as $rel => $entry) {
            if (!self::allowed($rel)) throw new RuntimeException('Invalid preserved asset path.');
            if ($entry === null && is_file($public . '/' . $rel) && !unlink($public . '/' . $rel)) throw new RuntimeException('Cannot apply asset deletion: ' . $rel);
        }
        foreach (($state['overrides'] ?? []) as $rel => $entry) {
            if ($entry === null) continue;
            $hash = (string)($entry['sha256'] ?? '');
            if (!preg_match('/^[a-f0-9]{64}$/', $hash)) throw new RuntimeException('Invalid preserved asset hash.');
            $source = $dir . '/blobs/' . $hash;
            if (!is_file($source) || !hash_equals($hash, (string)hash_file('sha256', $source))) throw new RuntimeException('Preserved asset is missing or damaged: ' . $rel);
            $target = $public . '/' . $rel;
            if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0775, true) && !is_dir(dirname($target))) throw new RuntimeException('Cannot create asset folder: ' . $rel);
            if (!copy($source, $target)) throw new RuntimeException('Cannot restore preserved asset: ' . $rel);
            if (!empty($entry['mtime'])) touch($target, (int)$entry['mtime']);
        }
    }

    public static function baseline(string $deploy): void
    {
        self::write(dirname($deploy) . '/public-assets-baseline.json', ['files' => self::inventory($deploy . '/public')]);
    }

    public static function activated(string $project): void
    {
        $dir = self::directory($project);
        $state = self::read($dir . '/state.json');
        $state['pending'] = false;
        $public = $project . '/dist/deploy/public';
        $state['observed'][hash('sha256', $public)] = ['files' => self::inventory($public)];
        self::write($dir . '/state.json', $state);
    }
}
