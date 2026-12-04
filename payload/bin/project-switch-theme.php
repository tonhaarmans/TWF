<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli') exit(2);
$engine=dirname(__DIR__);
require_once $engine.'/app/core/ProjectConfig.php';
require_once $engine.'/app/core/ThemeRegistry.php';
$id=trim((string)($argv[1]??''));
$theme=trim((string)($argv[2]??''));
if($id===''||$theme===''){fwrite(STDERR,"Usage: project-switch-theme.php PROJECT THEME\n");exit(2);}
try{
 $p=ProjectConfig::load($engine,$id);
 $registry=new ThemeRegistry($engine);
 $m=$registry->validate($theme);
 $cfg=$p['config']; $old=(string)($cfg['theme']??'default'); $cfg['theme']=$theme;
 ProjectConfig::save($engine,$id,$cfg);
 echo "Project '{$id}' theme changed: {$old} -> {$theme} (".$m['name'].")\n";
 exit(0);
}catch(Throwable $e){fwrite(STDERR,"ERROR: ".$e->getMessage()."\n");exit(1);}
