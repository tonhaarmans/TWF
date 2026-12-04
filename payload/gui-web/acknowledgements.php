<?php
declare(strict_types=1);
$file=dirname(__DIR__).'/ACKNOWLEDGEMENTS.txt';
header('Content-Type: text/plain; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
if(!is_file($file)){http_response_code(404);echo 'Acknowledgements not found.';exit;}
readfile($file);
