<?php
// A journaled installer may be replacing program files. Never serve a mixed release.
if ((is_file(dirname(__DIR__) . "/.tlf-maintenance") || is_file(dirname(__DIR__) . "/.twf-maintenance"))) { http_response_code(503); header("Content-Type: text/plain"); echo "TLF installation or recovery in progress. Close TLF and finish recovery."; return true; }
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
if ($path === '/__tlf_health__') { header('Content-Type: text/plain'); echo 'TLF GUI'; return true; }
if (str_contains($path, '..') || str_contains($path, '\\') || preg_match('~(?:^|/)\.|\.(?:bak|zip|log)$~i', $path)) { http_response_code(404); return true; }
// Only explicitly allowed application endpoints may execute PHP through this local interface.
if (preg_match('~\.php(?:/|$)~i', $path) && !in_array($path, ['/api.php','/guide.php','/transfer-api.php','/acknowledgements.php','/theme-gallery/image.php'], true)) { http_response_code(404); return true; }
return false;
