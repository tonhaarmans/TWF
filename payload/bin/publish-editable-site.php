<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli') exit(2);

$engine=dirname(__DIR__);
require_once $engine.'/app/core/EditableSitePublisher.php';

$id=trim((string)($argv[1]??''));
if($id===''){
    fwrite(STDERR,"Project id is required.\n");
    exit(2);
}

try{
    echo "WOW BrainWebPublisher - Publish Editable Site\n";
    echo "===========================================\n\n";
    echo "Project: {$id}\n\n";

    $publisher=new EditableSitePublisher($engine,$id);
    $result=$publisher->publish();

    echo "EDITABLE SITE PUBLISHED\n";
    echo "-----------------------\n";
    echo "Site folder: ".$result['site']."\n";
    echo "Theme snapshot: ".$result['theme']."\n";
    echo "Ownership manifest: ".$result['manifest']."\n";
    echo "Generated base pages: ".$result['generated_pages']."\n\n";

    echo "Created: ".count($result['created'])."\n";
    foreach($result['created'] as $item) echo " + {$item}\n";

    echo "\nPreserved: ".count($result['preserved'])."\n";
    foreach($result['preserved'] as $item) echo " = {$item}\n";

    echo "\nUser-owned files were not overwritten.\n";
    exit(0);
}catch(Throwable $e){
    fwrite(STDERR,"\nEDITABLE PUBLISH STOPPED\n".$e->getMessage()."\nNothing user-owned was deliberately overwritten.\n");
    exit(1);
}
