<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli') exit(2);

$engine=dirname(__DIR__);
require_once $engine.'/app/core/EditableProductionBuilder.php';

$id=trim((string)($argv[1]??''));
if($id===''){
    fwrite(STDERR,"Project id is required.\n");
    exit(2);
}

try{
    echo "WOW BrainWebPublisher - Safe Local Publish\n";
    echo "========================================\n\n";
    echo "Project: {$id}\n\n";

    $builder=new EditableProductionBuilder($engine,$id);
    $result=$builder->build();

    echo "LOCAL PRODUCTION BUILD: PASS\n";
    echo "----------------------------\n";
    echo "Deployment folder: ".$result['deploy']."\n";
    echo "Public folder:     ".$result['public']."\n";
    echo "Generated pages:   ".$result['pages']."\n";
    echo "Files validated:   ".$result['files']."\n";
    echo "HTML files:        ".$result['html']."\n";
    echo "Internal refs:     ".$result['links']." checked\n";

    if(!empty($result['warnings'])){
        echo "\nWARNINGS\n";
        foreach($result['warnings'] as $w) echo " ! {$w}\n";
    }

    if(!empty($result['backup'])){
        echo "\nPrevious dist preserved at:\n ".$result['backup']."\n";
    }

    echo "\nNothing has been uploaded.\n";
    echo "This is local deployment output only.\n";
    exit(0);
}catch(Throwable $e){
    fwrite(STDERR,"\nLOCAL PRODUCTION BUILD STOPPED\n".$e->getMessage()."\n\nThe previous working dist was not replaced by an incomplete build.\nNothing was uploaded.\n");
    exit(1);
}
