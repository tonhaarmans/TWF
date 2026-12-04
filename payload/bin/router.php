<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$decoded = rawurldecode($path);

// Let PHP's development server serve real public files directly.
// Never expose Publisher's internal directories through the preview server.
$blockedPrefixes = ['/app/', '/bin/', '/brain/', '/data/', '/runtime/', '/storage/'];
foreach ($blockedPrefixes as $prefix) {
    if (str_starts_with($decoded, $prefix)) {
        http_response_code(404);
        exit;
    }
}

$file = realpath($root . DIRECTORY_SEPARATOR . ltrim(str_replace('/', DIRECTORY_SEPARATOR, $decoded), DIRECTORY_SEPARATOR));
if ($decoded !== '/' && $file !== false && str_starts_with($file, realpath($root)) && is_file($file)) {
    return false;
}

require $root . '/index.php';
