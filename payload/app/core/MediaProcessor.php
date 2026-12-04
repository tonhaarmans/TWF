<?php
declare(strict_types=1);

/**
 * Builds the public, RP-managed media tree from the approved Brain snapshot.
 *
 * Source: brain/raw/{Thought-ID}/...
 * Target: media/images/{page-path}/...
 *
 * Only RP-managed /media/images is rebuilt here. Existing site-owned /images
 * and other root-relative paths are never touched.
 */
final class MediaProcessor
{
    private string $rawRoot;
    private string $mediaRoot;

    public function __construct(private string $projectRoot)
    {
        $root = rtrim($projectRoot, DIRECTORY_SEPARATOR);
        $this->rawRoot = $root . '/brain/raw';
        $this->mediaRoot = $root . '/media';
    }

    public function build(BrainRepository $repo): array
    {
        $imagesRoot = $this->mediaRoot . '/images';
        $audioRoot = $this->mediaRoot . '/audio';
        $videoRoot = $this->mediaRoot . '/video';
        $this->replaceDirectory($imagesRoot);
        $this->replaceDirectory($audioRoot);
        $this->replaceDirectory($videoRoot);

        $copied = 0; $audioCopied = 0; $videoCopied = 0;
        foreach ($repo->allPages() as $page) {
            $thoughtId = (string)($page['id'] ?? '');
            if ($thoughtId === '') continue;
            $source = $this->rawRoot . '/' . $thoughtId;
            if (!is_dir($source)) continue;

            $target = $imagesRoot . '/' . $repo->mediaPagePath($page);
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($it as $item) {
                if (!$item->isFile()) continue;
                $relative = str_replace('\\', '/', $it->getSubPathName());
                if (strcasecmp($relative, 'Notes.md') === 0) continue;
                $ext = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
                if ($this->isImage($relative)) { $typeRoot = $imagesRoot; $counter = 'image'; }
                elseif (in_array($ext, ['mp3','m4a','ogg','wav'], true)) { $typeRoot = $audioRoot; $counter = 'audio'; }
                elseif (in_array($ext, ['mp4','webm'], true)) { $typeRoot = $videoRoot; $counter = 'video'; }
                else continue;

                $typeTarget = $typeRoot . '/' . $repo->mediaPagePath($page);
                $destination = $typeTarget . '/' . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                $this->ensureDirectory(dirname($destination));
                if (!@copy($item->getPathname(), $destination)) {
                    throw new RuntimeException('Could not publish media file: ' . $relative);
                }
                if ($counter === 'image') $copied++; elseif ($counter === 'audio') $audioCopied++; else $videoCopied++;
            }
        }

        return ['images' => $copied, 'audio' => $audioCopied, 'video' => $videoCopied];
    }

    private function isImage(string $path): bool
    {
        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['png','jpg','jpeg','gif','webp','svg','avif'], true);
    }

    private function replaceDirectory(string $path): void
    {
        if (is_dir($path)) $this->removeTree($path);
        $this->ensureDirectory($path);
    }

    private function ensureDirectory(string $path): void
    {
        if (!is_dir($path) && !@mkdir($path, 0775, true) && !is_dir($path)) {
            throw new RuntimeException('Could not create media directory: ' . $path);
        }
    }

    private function removeTree(string $path): void
    {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($path);
    }
}
