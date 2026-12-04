<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli') exit(2);
$engine=dirname(__DIR__);
require_once $engine.'/app/core/ProjectConfig.php';
$projects=ProjectConfig::discover($engine);
$currentFile=$engine.'/.bwp-current-project';
$current=is_file($currentFile)?trim((string)file_get_contents($currentFile)):'';
echo "WOW BrainWebPublisher - Project Manager\n";
echo "====================================\n\n";
if(!$projects){echo "No projects created yet.\n";exit(0);}
foreach($projects as $id=>$p){
    $mark=($id===$current)?'*':' ';
    if(!($p['valid']??false)){echo "{$mark} {$id} | INVALID | {$p['error']}\n";continue;}
    $type=(string)($p['project_type']??'legacy');
    echo "{$mark} {$id} | {$p['name']} | {$type} | {$p['theme']}\n";
}
echo "\n* = current project\n";
