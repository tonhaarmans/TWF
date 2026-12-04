<?php
declare(strict_types=1);

/** Prune only known generated backups after successful activation. */
final class BuildRetention
{
    public static function prune(string $root, int $keep = 2): array
    {
        $root = realpath($root);
        if ($root === false) return [];
        $backups = [];
        foreach (new DirectoryIterator($root) as $entry) {
            $name = $entry->getFilename();
            if ($entry->isLink() || !$entry->isDir()) continue;
            if (!preg_match('/^\.dist-previous(?:-\d{8}-\d{6}-[a-f0-9]+)?$/D', $name)) continue;
            // A recognisable completed deployment is required before deleting anything.
            if (!is_file($entry->getPathname().'/deploy/public/index.html')) continue;
            $metadata=json_decode((string)@file_get_contents($entry->getPathname().'/.tlf-build-backup.json'),true);
            $backups[] = ['path'=>$entry->getPathname(), 'time'=>(float)($metadata['createdAt']??$entry->getMTime()), 'name'=>$name];
        }
        usort($backups, static fn($a,$b) => ($b['time'] <=> $a['time']) ?: strcmp($b['name'],$a['name']));
        $warnings=[];
        foreach (array_slice($backups, max(0,$keep)) as $entry) {
            try { self::remove($entry['path']); }
            catch (Throwable $e) { $warnings[]='Could not prune build backup: '.$entry['name']; }
        }
        return $warnings;
    }

    public static function stamp(?string $backup): void
    {
        if($backup!==null && is_dir($backup))file_put_contents($backup.'/.tlf-build-backup.json',json_encode(['createdAt'=>microtime(true)]),LOCK_EX);
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            if (!unlink($path)) throw new RuntimeException('Could not remove file.');
            return;
        }
        foreach (new FilesystemIterator($path,FilesystemIterator::SKIP_DOTS) as $entry) self::remove($entry->getPathname());
        if (!rmdir($path)) throw new RuntimeException('Could not remove directory.');
    }
}
