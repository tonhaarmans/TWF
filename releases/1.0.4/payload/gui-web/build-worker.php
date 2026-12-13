<?php
if(PHP_SAPI!=='cli')exit;
$input=json_decode(base64_decode($argv[1]??''),true);
if(!is_array($input))exit;
$GLOBALS['qaInput']=$input;
$_GET['action']='build';
$_SERVER['REQUEST_METHOD']='POST';
$_SERVER['CONTENT_TYPE']='application/json';
require __DIR__.'/api.php';
