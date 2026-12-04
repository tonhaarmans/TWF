<?php
declare(strict_types=1);
ini_set('display_errors', '0');
header('X-Content-Type-Options: nosniff');
require_once __DIR__ . '/registry.php';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD'); http_response_code(405); exit;
}
$folder = $_GET['theme'] ?? null;
if (!is_string($folder) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $folder)) {
    http_response_code(404); exit;
}
$engineRoot = dirname(__DIR__, 2);
$themes = realpath($engineRoot . '/themes');
$dir = realpath($engineRoot . '/themes/' . $folder);
if ($themes === false || $dir === false || dirname($dir) !== $themes || !is_file($dir . '/theme.php')) {
    http_response_code(404); exit;
}
try {
    $manifest = require $dir . '/theme.php';
    $image = is_array($manifest) ? tlf_gallery_image($engineRoot, $folder, $manifest) : null;
} catch (Throwable $e) { $image = null; }
if ($image === null) { http_response_code(404); exit; }
$etag = '"' . $image['hash'] . '"';
header('Content-Type: ' . $image['mime']);
header('Cache-Control: private, max-age=0, must-revalidate');
header('ETag: ' . $etag);
if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) { http_response_code(304); exit; }
header('Content-Length: ' . $image['size']);
if ($method !== 'HEAD') readfile($image['file']);
