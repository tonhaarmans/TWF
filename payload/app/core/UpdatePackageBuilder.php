<?php
declare(strict_types=1);

final class UpdatePackageBuilder
{
    public static function build(string $projectRoot, ?string $baselineReleaseId = null, ?string $targetKey = null): array
    {
        $deployment = $projectRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'deployment';
        $currentJson = $deployment . DIRECTORY_SEPARATOR . 'staging' . DIRECTORY_SEPARATOR . 'current.json';
        if (!is_file($currentJson)) {
            throw new RuntimeException('No current staging release is registered.');
        }

        $current = json_decode((string)file_get_contents($currentJson), true, 512, JSON_THROW_ON_ERROR);
        $releaseId = (string)($current['release_id'] ?? '');
        if ($releaseId === '') {
            throw new RuntimeException('Current staging release id is missing.');
        }

        if ($baselineReleaseId === null || $baselineReleaseId === '') {
            if ($targetKey) {
                $targetFile = $deployment . DIRECTORY_SEPARATOR . 'target-baselines' . DIRECTORY_SEPARATOR . $targetKey . '.json';
                if (!is_file($targetFile)) {
                    throw new RuntimeException("No deployed baseline is registered for target '{$targetKey}'.");
                }
                $targetState = json_decode(self::readJsonNoBom($targetFile), true, 512, JSON_THROW_ON_ERROR);
                $baselineReleaseId = (string)($targetState['baseline_release_id'] ?? '');
            } else {
                $legacy = $deployment . DIRECTORY_SEPARATOR . 'update-baseline.json';
                if (!is_file($legacy)) {
                    throw new RuntimeException('No deployed update baseline is registered.');
                }
                $state = json_decode(self::readJsonNoBom($legacy), true, 512, JSON_THROW_ON_ERROR);
                $baselineReleaseId = (string)($state['release_id'] ?? '');
            }
        }

        if ($baselineReleaseId === '') {
            throw new RuntimeException('Baseline release id is missing.');
        }
        if ($baselineReleaseId === $releaseId) {
            throw new RuntimeException('Baseline and current release are the same; there is no update to build.');
        }

        $baselineDir = $deployment . DIRECTORY_SEPARATOR . 'packages' . DIRECTORY_SEPARATOR . $baselineReleaseId;
        $baselineSums = $baselineDir . DIRECTORY_SEPARATOR . 'SHA256SUMS.txt';
        if (!is_file($baselineSums)) {
            throw new RuntimeException("Baseline package not found: {$baselineReleaseId}");
        }

        $currentPublic = $deployment . DIRECTORY_SEPARATOR . 'staging' . DIRECTORY_SEPARATOR . 'current' . DIRECTORY_SEPARATOR . 'public';
        if (!is_dir($currentPublic)) {
            throw new RuntimeException('Current staging public directory is missing.');
        }

        $old = self::readSums($baselineSums);
        $new = self::inventory($currentPublic);

        $added = [];
        $changed = [];
        $deleted = [];
        $unchanged = [];

        foreach ($new as $path => $hash) {
            if (!array_key_exists($path, $old)) {
                $added[$path] = $hash;
            } elseif ($old[$path] !== $hash) {
                $changed[$path] = $hash;
            } else {
                $unchanged[$path] = $hash;
            }
        }
        foreach ($old as $path => $hash) {
            if (!array_key_exists($path, $new)) {
                $deleted[$path] = $hash;
            }
        }

        $outRoot = $deployment . DIRECTORY_SEPARATOR . 'update-packages' . DIRECTORY_SEPARATOR . $releaseId;
        if (is_dir($outRoot)) {
            self::rrmdir($outRoot);
        }
        @mkdir($outRoot, 0777, true);

        $changedRoot = $outRoot . DIRECTORY_SEPARATOR . 'UPLOAD-CHANGED-PUBLIC-CONTENTS';
        @mkdir($changedRoot, 0777, true);

        foreach (array_keys($added + $changed) as $rel) {
            $src = $currentPublic . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            $dst = $changedRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            @mkdir(dirname($dst), 0777, true);
            if (!copy($src, $dst)) {
                throw new RuntimeException("Could not copy changed file: {$rel}");
            }
        }

        $deleteList = array_keys($deleted);
        sort($deleteList, SORT_STRING);
        file_put_contents(
            $outRoot . DIRECTORY_SEPARATOR . 'DELETE-RP-OWNED.txt',
            $deleteList ? implode(PHP_EOL, $deleteList) . PHP_EOL : ''
        );

        $manifest = [
            'rp_update_package_schema' => '1.1',
            'project_id' => basename($projectRoot),
            'target_key' => $targetKey,
            'baseline_release_id' => $baselineReleaseId,
            'release_id' => $releaseId,
            'created_at' => date(DATE_ATOM),
            'counts' => [
                'added' => count($added),
                'changed' => count($changed),
                'deleted' => count($deleted),
                'unchanged' => count($unchanged),
            ],
            'added' => array_keys($added),
            'changed' => array_keys($changed),
            'deleted' => $deleteList,
        ];
        file_put_contents(
            $outRoot . DIRECTORY_SEPARATOR . 'update-manifest.json',
            json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );

        $readme = "RP Incremental Update Package\r\n"
            . "Project: " . basename($projectRoot) . "\r\n"
            . "Target: " . ($targetKey ?: 'explicit baseline') . "\r\n"
            . "Baseline: {$baselineReleaseId}\r\n"
            . "Release: {$releaseId}\r\n\r\n"
            . "Only apply this package to a target verified to be on the stated baseline.\r\n"
            . "Copy contents of UPLOAD-CHANGED-PUBLIC-CONTENTS over the target.\r\n"
            . "Delete only the paths listed in DELETE-RP-OWNED.txt.\r\n"
            . "Do not delete or replace unmanaged server files.\r\n";
        file_put_contents($outRoot . DIRECTORY_SEPARATOR . 'README-FIRST.txt', $readme);

        return [
            'ok' => true,
            'baseline_release_id' => $baselineReleaseId,
            'release_id' => $releaseId,
            'target_key' => $targetKey,
            'folder' => $outRoot,
            'counts' => $manifest['counts'],
        ];
    }

    private static function readJsonNoBom(string $path): string
    {
        $s = (string)file_get_contents($path);
        if (strncmp($s, "\xEF\xBB\xBF", 3) === 0) {
            $s = substr($s, 3);
        }
        return $s;
    }

    private static function readSums(string $path): array
    {
        $out = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (!preg_match('/^([a-f0-9]{64})\s+\*?(.+)$/i', trim($line), $m)) {
                continue;
            }
            $rel = str_replace('\\', '/', trim($m[2]));

            // Full publish package checksums are package-relative.
            // Incremental update comparison must use paths relative to the public webroot.
            foreach (['UPLOAD-PUBLIC-CONTENTS/', 'UPLOAD-CHANGED-PUBLIC-CONTENTS/'] as $prefix) {
                if (str_starts_with($rel, $prefix)) {
                    $rel = substr($rel, strlen($prefix));
                    break;
                }
            }

            $rel = ltrim($rel, './');
            $out[$rel] = strtolower($m[1]);
        }
        return $out;
    }

    private static function inventory(string $root): array
    {
        $out = [];
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $file) {
            if (!$file->isFile()) continue;
            $full = $file->getPathname();
            $rel = substr($full, strlen($root) + 1);
            $rel = str_replace('\\', '/', $rel);
            $out[$rel] = hash_file('sha256', $full);
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    private static function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) return;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}
