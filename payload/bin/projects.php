<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli') exit(2);
$engine=dirname(__DIR__);
require_once $engine.'/app/core/ProjectConfig.php';
$projects=ProjectConfig::discover($engine);
if(!$projects){echo "No projects created yet.\n";exit(0);}
echo "Projects\n========\n";
foreach($projects as $id=>$p){
 if($p['valid']) echo "{$id} | {$p['name']} | theme: {$p['theme']}".($p['base_url']!==''?" | {$p['base_url']}":'')."\n";
 else echo "{$id} | INVALID | {$p['error']}\n";
}
