<?php
declare(strict_types=1);

/**
 * BWP 8C.14.6c — Safe local activation and rollback model.
 *
 * This is deliberately LOCAL ONLY. A verified staging release is copied into
 * a local activation candidate, checked again, then switched using current /
 * previous directories. If activation fails after current was moved aside,
 * the previous current is restored immediately.
 */
final class SafeActivation
{
    public const SCHEMA = '1.0';

    /** @return array<string,mixed> */
    public static function activate(string $projectRoot, bool $formsEnabled, bool $simulateFailure = false): array
    {
        $projectRoot = rtrim($projectRoot, "\\/");
        $source = $projectRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'deployment' . DIRECTORY_SEPARATOR . 'staging' . DIRECTORY_SEPARATOR . 'current';
        if (!is_dir($source)) {
            throw new RuntimeException('No verified current staging release exists. Run Stage Deployment first.');
        }

        $sourceErrors = DeploymentBoundary::validate($source, $formsEnabled);
        if ($sourceErrors) {
            throw new RuntimeException("Current staging release failed boundary validation:\n- " . implode("\n- ", $sourceErrors));
        }

        $sourceInventory = StagingDeployment::inventory($source);
        $sourceHash = self::inventoryHash($sourceInventory);

        $root = $projectRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'deployment' . DIRECTORY_SEPARATOR . 'activation';
        self::mkdir($root);
        self::removeStale($root);

        $stamp = gmdate('Ymd-His');
        $random = self::randomId();
        $candidate = $root . DIRECTORY_SEPARATOR . '.candidate-' . $stamp . '-' . $random;
        $current = $root . DIRECTORY_SEPARATOR . 'current';
        $previous = $root . DIRECTORY_SEPARATOR . 'previous';
        $metaFile = $root . DIRECTORY_SEPARATOR . 'current.json';
        $previousMeta = $root . DIRECTORY_SEPARATOR . 'previous.json';

        self::mkdir($candidate);
        $oldCurrentMoved = false;
        try {
            self::copyTree($source, $candidate);
            $candidateInventory = StagingDeployment::inventory($candidate);
            if ($candidateInventory !== $sourceInventory) {
                throw new RuntimeException('Activation candidate verification failed: staging and candidate inventories differ.');
            }

            $candidateErrors = DeploymentBoundary::validate($candidate, $formsEnabled);
            if ($candidateErrors) {
                throw new RuntimeException("Activation candidate failed boundary validation:\n- " . implode("\n- ", $candidateErrors));
            }

            if (is_dir($previous)) self::deleteTree($previous);
            if (is_file($previousMeta)) @unlink($previousMeta);

            $hadCurrent = is_dir($current);
            if ($hadCurrent) {
                if (!@rename($current, $previous)) {
                    throw new RuntimeException('Could not move active local release to previous. Activation did not start.');
                }
                $oldCurrentMoved = true;
                if (is_file($metaFile)) {
                    if (!@rename($metaFile, $previousMeta)) {
                        @rename($previous, $current);
                        $oldCurrentMoved = false;
                        throw new RuntimeException('Could not preserve active release metadata. Previous current was restored.');
                    }
                }
            }

            // Test hook used only by the dedicated fail-safe test command.
            if ($simulateFailure) {
                throw new RuntimeException('SIMULATED activation failure after previous current was secured.');
            }

            if (!@rename($candidate, $current)) {
                throw new RuntimeException('Could not switch verified candidate to current.');
            }

            $activatedInventory = StagingDeployment::inventory($current);
            if ($activatedInventory !== $sourceInventory) {
                $bad = $root . DIRECTORY_SEPARATOR . '.rejected-' . $stamp . '-' . $random;
                @rename($current, $bad);
                throw new RuntimeException('Post-switch verification failed.');
            }

            $releaseId = $stamp . '-' . substr($sourceHash, 0, 12);
            $meta = [
                'bwp_activation_schema' => self::SCHEMA,
                'release_id' => $releaseId,
                'activated_at' => gmdate(DATE_ATOM),
                'source' => 'storage/deployment/staging/current',
                'current' => 'storage/deployment/activation/current',
                'remote_live_touched' => false,
                'verified' => true,
                'boundary_validated' => true,
                'files' => count($sourceInventory),
                'bytes' => array_sum(array_column($sourceInventory, 'bytes')),
                'inventory_sha256' => $sourceHash,
            ];
            self::writeJsonAtomic($metaFile, $meta);

            return $meta + ['has_previous' => is_dir($previous), 'path' => $current];
        } catch (Throwable $e) {
            if (is_dir($candidate)) self::deleteTree($candidate);

            // Fail safe: if current was moved aside, restore it. Never leave a
            // failed switch with the formerly working current missing.
            if ($oldCurrentMoved && !is_dir($current) && is_dir($previous)) {
                if (!@rename($previous, $current)) {
                    throw new RuntimeException($e->getMessage() . ' ALSO FAILED TO RESTORE PREVIOUS CURRENT. Manual recovery required from: ' . $previous, 0, $e);
                }
                if (is_file($previousMeta) && !is_file($metaFile)) @rename($previousMeta, $metaFile);
            }
            throw $e;
        }
    }

    /** @return array<string,mixed> */
    public static function rollback(string $projectRoot, bool $formsEnabled): array
    {
        $projectRoot = rtrim($projectRoot, "\\/");
        $root = $projectRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'deployment' . DIRECTORY_SEPARATOR . 'activation';
        $current = $root . DIRECTORY_SEPARATOR . 'current';
        $previous = $root . DIRECTORY_SEPARATOR . 'previous';
        $metaFile = $root . DIRECTORY_SEPARATOR . 'current.json';
        $previousMeta = $root . DIRECTORY_SEPARATOR . 'previous.json';

        if (!is_dir($current)) throw new RuntimeException('No active local release exists.');
        if (!is_dir($previous)) throw new RuntimeException('No previous local release exists; rollback is not available yet.');

        foreach ([$current => 'current', $previous => 'previous'] as $dir => $label) {
            $errors = DeploymentBoundary::validate($dir, $formsEnabled);
            if ($errors) throw new RuntimeException(ucfirst($label) . " release failed boundary validation:\n- " . implode("\n- ", $errors));
        }

        $previousInventory = StagingDeployment::inventory($previous);
        $previousHash = self::inventoryHash($previousInventory);
        $stamp = gmdate('Ymd-His');
        $swap = $root . DIRECTORY_SEPARATOR . '.rollback-old-current-' . $stamp . '-' . self::randomId();

        if (!@rename($current, $swap)) throw new RuntimeException('Could not secure current release for rollback. Nothing changed.');
        if (!@rename($previous, $current)) {
            @rename($swap, $current);
            throw new RuntimeException('Could not activate previous release; original current was restored.');
        }
        if (!@rename($swap, $previous)) {
            // Current is now the requested previous release and is intact; keep
            // old current in recovery location rather than deleting anything.
            throw new RuntimeException('Rollback activated previous release, but old current could not be stored as previous. Recovery copy remains at: ' . $swap);
        }

        $tmpMeta = $root . DIRECTORY_SEPARATOR . '.meta-swap-' . $stamp . '.json';
        if (is_file($metaFile) && is_file($previousMeta)) {
            if (@rename($metaFile, $tmpMeta)) {
                if (@rename($previousMeta, $metaFile)) @rename($tmpMeta, $previousMeta);
                else @rename($tmpMeta, $metaFile);
            }
        }

        $activeInventory = StagingDeployment::inventory($current);
        if ($activeInventory !== $previousInventory) {
            throw new RuntimeException('Rollback post-switch verification failed. Manual inspection required; no data was deleted.');
        }

        return [
            'rolled_back_at' => gmdate(DATE_ATOM),
            'remote_live_touched' => false,
            'verified' => true,
            'files' => count($activeInventory),
            'bytes' => array_sum(array_column($activeInventory, 'bytes')),
            'inventory_sha256' => $previousHash,
            'path' => $current,
        ];
    }

    /** @param array<string,array{sha256:string,bytes:int}> $inventory */
    private static function inventoryHash(array $inventory): string
    {
        $json = json_encode($inventory, JSON_UNESCAPED_SLASHES);
        if ($json === false) throw new RuntimeException('Could not encode activation inventory.');
        return hash('sha256', $json);
    }

    private static function randomId(): string
    {
        try { return bin2hex(random_bytes(4)); }
        catch (Throwable) { return substr(hash('sha256', uniqid('', true)), 0, 8); }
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
            if ($item->isDir()) self::mkdir($dst);
            elseif ($item->isFile()) {
                self::mkdir(dirname($dst));
                if (!@copy($item->getPathname(), $dst)) throw new RuntimeException('Could not copy activation file: ' . str_replace('\\', '/', $rel));
            }
        }
    }

    private static function writeJsonAtomic(string $file, array $data): void
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) throw new RuntimeException('Could not encode activation metadata.');
        $tmp = $file . '.tmp';
        if (@file_put_contents($tmp, $json . PHP_EOL, LOCK_EX) === false) throw new RuntimeException('Could not write activation metadata.');
        if (is_file($file) && !@unlink($file)) { @unlink($tmp); throw new RuntimeException('Could not replace activation metadata.'); }
        if (!@rename($tmp, $file)) { @unlink($tmp); throw new RuntimeException('Could not activate metadata.'); }
    }

    private static function removeStale(string $root): void
    {
        foreach (scandir($root) ?: [] as $name) {
            if (!str_starts_with($name, '.candidate-') && !str_starts_with($name, '.rejected-')) continue;
            $path = $root . DIRECTORY_SEPARATOR . $name;
            if (is_dir($path)) self::deleteTree($path);
        }
    }

    private static function deleteTree(string $root): void
    {
        if (!is_dir($root)) return;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $item) {
            if ($item->isDir()) {
                if (!@rmdir($item->getPathname())) throw new RuntimeException('Could not remove directory: ' . $item->getPathname());
            } else {
                if (!@unlink($item->getPathname())) throw new RuntimeException('Could not remove file: ' . $item->getPathname());
            }
        }
        if (!@rmdir($root)) throw new RuntimeException('Could not remove directory: ' . $root);
    }

    private static function mkdir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) throw new RuntimeException('Could not create directory: ' . $dir);
    }
}
