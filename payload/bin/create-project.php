<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli') exit(2);
$engine=dirname(__DIR__);
require_once $engine.'/app/core/ProjectConfig.php';
require_once $engine.'/app/core/ProjectLaunchers.php';
require_once $engine.'/app/core/ThemeRegistry.php';

echo "WOW BrainWebPublisher - Create Project\n";
echo "===================================\n\n";
$id=trim((string)($argv[1]??''));
$name=trim((string)($argv[2]??''));
if($id===''){ echo "Project id (e.g. BBB or my-site): "; $id=trim((string)fgets(STDIN)); }
if($name===''){ echo "Site name: "; $name=trim((string)fgets(STDIN)); }

try{
    $registry=new ThemeRegistry($engine);
    $themes=array_filter($registry->discover(),fn($m)=>($m['valid']??false)===true);
    $defaultTheme=isset($themes['default'])?'default':(array_key_first($themes)??'default');

    echo "\nStarter type:\n";
    echo "  [1] Default Website\n";
    echo "  [2] Business Website\n";
    echo "  [3] Blog\n";
    echo "  [4] Empty Project\n";
    echo "\nChoose [1]: ";
    $starterChoice=trim((string)fgets(STDIN));
    $starterType=match($starterChoice){'2'=>'business','3'=>'blog','4'=>'empty',default=>'default'};

    echo "\nProject workflow:\n";
    echo "  [1] Brain-driven  - content is generated from TheBrain; direct deployment workflow.\n";
    echo "  [2] Editable Site - creates a local PHP site layer for editing before deployment.\n";
    echo "\nChoose [1]: ";
    $choice=trim((string)fgets(STDIN));
    $workflow=($choice==='2')?'editable-site':'brain-driven';

    $p=ProjectConfig::create($engine,$id,$name,$defaultTheme,'',$workflow,$starterType);
    bwpWriteProjectLaunchers($engine,$id);
    echo "\nProject created successfully.\n";
    echo "  ID: {$id}\n";
    echo "  Name: {$name}\n";
    echo "  Starter: ".ProjectConfig::starterTypes()[$starterType]."\n";
    echo "  Theme: {$defaultTheme}\n";
    echo "  Workflow: {$workflow}\n";
    echo "  Folder: ".$p['root']."\n";
    echo "\nExport this site's TheBrain Brain into:\n";
    echo "  ".$p['root']."\\brain\\export\\\n";
    echo "\nThat export folder is intentionally empty after project creation.\n";
    exit(0);
}catch(Throwable $e){fwrite(STDERR,"\nERROR: ".$e->getMessage()."\n");exit(1);}
