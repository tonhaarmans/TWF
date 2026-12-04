<?php
declare(strict_types=1);

/** Theme-owned gallery metadata. PHP manifest wins; JSON sidecar is optional. */
function tlf_gallery_metadata(string $themeDir, array $manifest): array {
    if (array_key_exists('gallery', $manifest)) {
        return is_array($manifest['gallery']) ? $manifest['gallery'] : [];
    }
    $file = $themeDir . '/gallery.json';
    if (!is_file($file) || filesize($file) > 16384) return [];
    $real = realpath($file);
    if ($real === false || !str_starts_with($real, $themeDir . DIRECTORY_SEPARATOR)) return [];
    $data = json_decode((string)file_get_contents($real), true);
    return is_array($data) ? $data : [];
}

/** Resolve only an actual PNG/JPEG/WebP contained within the installed theme. */
function tlf_gallery_image(string $engineRoot, string $folder, array $manifest): ?array {
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $folder)) return null;
    $root = realpath($engineRoot . '/themes');
    $dir = realpath($engineRoot . '/themes/' . $folder);
    if ($root === false || $dir === false || dirname($dir) !== $root) return null;
    $meta = tlf_gallery_metadata($dir, $manifest);
    $relative = $meta['thumbnail'] ?? null;
    if (!is_string($relative) || $relative === '' || strlen($relative) > 512) return null;
    if (preg_match('/[\\\\:\x00-\x1f\x7f?#%]/', $relative) || str_starts_with($relative, '/')) return null;
    foreach (explode('/', $relative) as $segment) {
        if ($segment === '' || $segment === '.' || $segment === '..') return null;
    }
    $file = realpath($dir . '/' . $relative);
    if ($file === false || !str_starts_with($file, $dir . DIRECTORY_SEPARATOR) || !is_file($file)) return null;
    $size = filesize($file);
    if ($size === false || $size < 1 || $size > 8 * 1024 * 1024) return null;
    $image = @getimagesize($file);
    if (!is_array($image) || !in_array($image[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)) return null;
    $hash = hash_file('sha256', $file);
    if (!is_string($hash)) return null;
    return ['file'=>$file, 'mime'=>$image['mime'], 'width'=>$image[0], 'height'=>$image[1], 'size'=>$size,
        'hash'=>$hash, 'alt'=>is_string($meta['alt'] ?? null) ? mb_substr($meta['alt'], 0, 240) : ''];
}

function tlf_gallery_public(string $engineRoot, string $folder, array $manifest): array {
    $image = tlf_gallery_image($engineRoot, $folder, $manifest);
    if ($image === null) return ['thumbnail'=>null, 'thumbnailStatus'=>'unavailable'];
    return ['thumbnail'=>[
        'url'=>'/theme-gallery/image.php?theme=' . rawurlencode($folder) . '&v=' . substr($image['hash'], 0, 16),
        'alt'=>$image['alt'], 'width'=>$image['width'], 'height'=>$image['height'],
    ], 'thumbnailStatus'=>'ready'];
}
