<?php
declare(strict_types=1);

/**
 * BWP 8C.14.6b — Safe local staging deployment.
 *
 * A completed production deploy is copied into a LOCAL-ONLY staging area,
 * byte-verified, checked against DeploymentBoundary again and only then
 * activated as the current staging release. Production/live is never touched.
 */
final class StagingDeployment
{
    public const SCHEMA = '1.0';

    /** @return array<string,mixed> */
    public static function stage(string $projectRoot, bool $formsEnabled): array
    {
        $projectRoot = rtrim($projectRoot, "\\/");
        $source = $projectRoot . DIRECTORY_SEPARATOR . 'dist' . DIRECTORY_SEPARATOR . 'deploy';
        if (!is_dir($source)) {
            throw new RuntimeException('No production deployment exists. Run Publish Project first.');
        }

        // Local Build/Preview may work without a public URL, but staging is the
        // production boundary: never stage SEO output with localhost canonicals.
        $baseUrl = self::requirePublicBaseUrl($projectRoot);
        self::verifyBuiltSeoBaseUrl($source . DIRECTORY_SEPARATOR . 'public', $baseUrl);

        $sourceErrors = DeploymentBoundary::validate($source, $formsEnabled);
        if ($sourceErrors) {
            throw new RuntimeException("Source deployment failed boundary validation:\n- " . implode("\n- ", $sourceErrors));
        }

        $root = $projectRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'deployment' . DIRECTORY_SEPARATOR . 'staging';
        self::mkdir($root);
        $lock = @fopen($root . DIRECTORY_SEPARATOR . 'stage.lock', 'c');
        if ($lock === false) throw new RuntimeException('Could not open staging lock.');
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            throw new RuntimeException('Another staging operation is running. Try again after it finishes.');
        }
        try {

            $stamp = gmdate('Ymd-His');
            try {
                $random = bin2hex(random_bytes(4));
            } catch (Throwable) {
                $random = substr(hash('sha256', uniqid('', true)), 0, 8);
            }
            $candidate = $root . DIRECTORY_SEPARATOR . '.candidate-' . $stamp . '-' . $random;
            $current = $root . DIRECTORY_SEPARATOR . 'current';
            $previous = $root . DIRECTORY_SEPARATOR . '.previous-' . $stamp . '-' . $random;
            $metaFile = $root . DIRECTORY_SEPARATOR . 'current.json';

            self::mkdir($candidate);
            try {
                self::copyTree($source, $candidate);

                $sourceInventory = self::inventory($source);
                $candidateInventory = self::inventory($candidate);
                if ($sourceInventory !== $candidateInventory) {
                    throw new RuntimeException('Staging copy verification failed: source and candidate inventories differ.');
                }

                $candidateErrors = DeploymentBoundary::validate($candidate, $formsEnabled);
                if ($candidateErrors) {
                    throw new RuntimeException("Staged candidate failed boundary validation:\n- " . implode("\n- ", $candidateErrors));
                }

                $releaseHash = self::inventoryHash($candidateInventory);
                $releaseId = $stamp . '-' . substr($releaseHash, 0, 12);
                $fileCount = count($candidateInventory);
                $bytes = array_sum(array_column($candidateInventory, 'bytes'));

                // Safe local activation: old current becomes previous first. If
                // candidate activation fails, restore it immediately.
                $hadCurrent = is_dir($current);
                if ($hadCurrent && !self::renameWithRetry($current, $previous)) {
                    throw new RuntimeException('Could not move current staging release to previous after controlled retries.');
                }
                if (!self::renameWithRetry($candidate, $current)) {
                    if ($hadCurrent && is_dir($previous) && !is_dir($current)) self::renameWithRetry($previous, $current);
                    throw new RuntimeException('Could not activate verified staging candidate after controlled retries; previous staging release was restored where possible.');
                }

                $activatedInventory = self::inventory($current);
                if ($activatedInventory !== $sourceInventory) {
                    // Never leave an unverified staging current active.
                    $bad = $root . DIRECTORY_SEPARATOR . '.rejected-' . $stamp . '-' . $random;
                    @rename($current, $bad);
                    if ($hadCurrent && is_dir($previous)) @rename($previous, $current);
                    throw new RuntimeException('Post-activation verification failed; staging was rolled back.');
                }

                $meta = [
                    'bwp_staging_schema' => self::SCHEMA,
                    'release_id' => $releaseId,
                    'staged_at' => gmdate(DATE_ATOM),
                    'source' => 'dist/deploy',
                    'staging' => 'storage/deployment/staging/current',
                    'live_touched' => false,
                    'verified' => true,
                    'boundary_validated' => true,
                    'files' => $fileCount,
                    'bytes' => $bytes,
                    'inventory_sha256' => $releaseHash,
                ];
                try {
                    self::writeJsonAtomic($metaFile, $meta);
                } catch (Throwable $metadataError) {
                    // Metadata and bytes must describe the same release. Restore the
                    // last current rather than leaving a new release with stale metadata.
                    $rejected = $root . DIRECTORY_SEPARATOR . '.rejected-' . $stamp . '-' . $random;
                    if (self::renameWithRetry($current, $rejected) && $hadCurrent) {
                        self::renameWithRetry($previous, $current);
                    }
                    throw $metadataError;
                }

                // Housekeeping is never a prerequisite for activating a verified
                // release. Keep the immediate predecessor for rollback; retry older
                // leftovers on later successful runs.
                $warnings = self::removeStaleCandidates($root, $previous);

                return $meta + [
                    'path' => $current,
                    'has_previous' => is_dir($previous),
                    'previous_path' => $hadCurrent ? $previous : null,
                    'cleanup_warnings' => $warnings,
                ];
            } catch (Throwable $e) {
                if (is_dir($candidate)) self::cleanupTree($candidate, $root);
                throw $e;
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }


    private static function requirePublicBaseUrl(string $projectRoot): string
    {
        $file = $projectRoot . DIRECTORY_SEPARATOR . 'project.json';
        if (!is_file($file)) throw new RuntimeException('project.json is missing; cannot validate the public base_url.');
        $raw = file_get_contents($file);
        $cfg = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($cfg)) throw new RuntimeException('project.json is invalid; cannot validate the public base_url.');
        $baseUrl = rtrim(trim((string)($cfg['base_url'] ?? '')), '/');
        if ($baseUrl === '') {
            throw new RuntimeException('Production staging blocked: base_url is empty. Set the final public HTTPS URL, then run Build again. Local Preview can still be used without base_url.');
        }
        if (!preg_match('~^https://[^/]+(?:/.*)?$~i', $baseUrl)) {
            throw new RuntimeException('Production staging blocked: base_url must be the final public HTTPS URL. Set it, then run Build again.');
        }
        return $baseUrl;
    }

    private static function verifyBuiltSeoBaseUrl(string $publicRoot, string $baseUrl): void
    {
        $checks = [
            'index.html' => $baseUrl,
            'sitemap.xml' => $baseUrl,
            'robots.txt' => $baseUrl . '/sitemap.xml',
        ];
        foreach ($checks as $rel => $needle) {
            $file = $publicRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            if (!is_file($file)) throw new RuntimeException('Production staging blocked: missing generated SEO file ' . $rel . '. Run Build again.');
            $text = (string)file_get_contents($file);
            if (!str_contains($text, $needle)) {
                throw new RuntimeException('Production staging blocked: ' . $rel . ' was not built with the configured base_url (' . $baseUrl . '). Run Build again before staging.');
            }
            if (preg_match('~https?://(?:localhost|127\.0\.0\.1|\[?::1\]?)(?::\d+)?(?:/|["\'<>\s])~i', $text)) {
                throw new RuntimeException('Production staging blocked: ' . $rel . ' still contains a localhost URL. Set/confirm base_url and run Build again.');
            }
        }
    }

    /** @return array<string,array{sha256:string,bytes:int}> */
    public static function inventory(string $root): array
    {
        $root = rtrim($root, "\\/");
        if (!is_dir($root)) throw new RuntimeException('Inventory root does not exist: ' . $root);
        $out = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (!$file->isFile()) continue;
            $path = $file->getPathname();
            $rel = str_replace('\\', '/', substr($path, strlen($root) + 1));
            $hash = hash_file('sha256', $path);
            if ($hash === false) throw new RuntimeException('Could not hash staged file: ' . $rel);
            $size = $file->getSize();
            $out[$rel] = ['sha256' => $hash, 'bytes' => $size];
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    /** @param array<string,array{sha256:string,bytes:int}> $inventory */
    private static function inventoryHash(array $inventory): string
    {
        $json = json_encode($inventory, JSON_UNESCAPED_SLASHES);
        if ($json === false) throw new RuntimeException('Could not encode staging inventory.');
        return hash('sha256', $json);
    }

    private static function copyTree(string $source, string $target): void
    {
        $source = rtrim($source, "\\/");
        self::mkdir($target);
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $item) {
            $rel = substr($item->getPathname(), strlen($source) + 1);
            $dst = $target . DIRECTORY_SEPARATOR . $rel;
            if ($item->isDir()) {
                self::mkdir($dst);
            } elseif ($item->isFile()) {
                self::mkdir(dirname($dst));
                if (!@copy($item->getPathname(), $dst)) {
                    throw new RuntimeException('Could not copy deployment file to staging: ' . str_replace('\\', '/', $rel));
                }
            }
        }
    }

    private static function writeJsonAtomic(string $file, array $data): void
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) throw new RuntimeException('Could not encode staging metadata.');
        $tmp = $file . '.tmp';
        if (@file_put_contents($tmp, $json . PHP_EOL, LOCK_EX) === false) {
            throw new RuntimeException('Could not write staging metadata.');
        }
        if (!self::renameWithRetry($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException('Could not activate staging metadata.');
        }
    }

    /** @return list<string> */
    private static function removeStaleCandidates(string $root, string $keep): array
    {
        $warnings = [];
        foreach (scandir($root) ?: [] as $name) {
            if ($name !== 'previous' && !str_starts_with($name, '.previous-')
                && !str_starts_with($name, '.candidate-') && !str_starts_with($name, '.rejected-')) continue;
            $path = $root . DIRECTORY_SEPARATOR . $name;
            if ($path === $keep || !is_dir($path) || is_link($path)) continue;
            $warning = self::cleanupTree($path, $root);
            if ($warning !== null) $warnings[] = $warning;
        }
        return $warnings;
    }

    private static function cleanupTree(string $path, string $root): ?string
    {
        try {
            self::deleteTree($path);
            return null;
        } catch (Throwable $e) {
            $warning = 'Deferred staging cleanup: ' . $e->getMessage();
            // Logging failure must not turn housekeeping into a build failure.
            @file_put_contents($root . DIRECTORY_SEPARATOR . 'cleanup.log',
                gmdate(DATE_ATOM) . ' ' . $warning . PHP_EOL, FILE_APPEND | LOCK_EX);
            return $warning;
        }
    }

    private static function deleteTree(string $root): void
    {
        if (!is_dir($root)) return;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            if ($item->isDir()) {
                if (!@rmdir($item->getPathname())) throw new RuntimeException('Could not remove staging directory: ' . $item->getPathname());
            } else {
                if (!@unlink($item->getPathname())) throw new RuntimeException('Could not remove staging file: ' . $item->getPathname() . ' (' . (error_get_last()['message'] ?? 'unknown filesystem error') . ')');
            }
        }
        if (!@rmdir($root)) throw new RuntimeException('Could not remove staging directory: ' . $root);
    }

    /** Windows can briefly hold a just-scanned directory. Retry the atomic local
     * rename a few times; never copy-over or weaken rollback semantics. */
    private static function renameWithRetry(string $from, string $to, int $attempts = 5): bool
    {
        for ($i = 0; $i < $attempts; $i++) {
            clearstatcache(true, $from);
            clearstatcache(true, $to);
            if (@rename($from, $to)) return true;
            if ($i + 1 < $attempts) usleep(200000);
        }
        return false;
    }

    private static function mkdir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not create staging directory: ' . $dir);
        }
    }
}
