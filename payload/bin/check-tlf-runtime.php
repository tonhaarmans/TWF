<?php
$missing=[];
foreach (['openssl','zip','mbstring','fileinfo','dom'] as $ext) if (!extension_loaded($ext)) $missing[]=$ext;
if ($missing) { fwrite(STDERR, 'Missing runtime extensions: '.implode(', ', $missing).PHP_EOL); exit(3); }
echo 'TLF runtime ready'.PHP_EOL;
