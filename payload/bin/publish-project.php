<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli') exit(2);
ob_start();
$engine=dirname(__DIR__);
require_once $engine.'/app/core/ProductionBuilder.php';
$id=trim((string)($argv[1]??''));
if($id===''){fwrite(STDERR,"Project id required.\n");exit(2);}
try{
 $prepare=$engine.'/bin/prepare-project-source.php';
 if(!is_file($prepare)) throw new RuntimeException('Source preparation helper is missing.');
 $cmd=escapeshellarg(PHP_BINARY).' '.escapeshellarg($prepare).' '.escapeshellarg($id);
 passthru($cmd,$prepareCode);
 if($prepareCode!==0) throw new RuntimeException('Source preparation failed; production build was not started.');

 $assetResolver=$engine.'/bin/resolve-project-assets.php';
 if(is_file($assetResolver)){
  $assetCmd=escapeshellarg(PHP_BINARY).' '.escapeshellarg($assetResolver).' '.escapeshellarg($id);
  passthru($assetCmd,$assetCode);
  if($assetCode!==0) throw new RuntimeException('Asset preflight failed; production build was not started. See ASSET-AUDIT-REPORT.json.');
 }

 echo "TransLucid Web Factory - Production Build\n";
 echo "========================================\n\n";
 echo "Project: {$id}\n\n";
 $b=new ProductionBuilder($engine,$id);
 $r=$b->build();
 echo "PRODUCTION BUILD COMPLETED\n--------------------------\n";
 echo "Pages: ".$r['pages']."\n";
 echo "Forms runtime: ".($r['forms']?'yes':'no')."\n";
 echo "Deploy folder: ".$r['deploy']."\n";
 echo "Static public folder: ".$r['public']."\n";
 echo "Static build contract: ".$r['contract']."\n";
 if($r['warnings']){echo "\nWARNINGS\n";foreach($r['warnings'] as $w)echo " - {$w}\n";}
 echo "\nPrevious dist was untouched until the new build passed validation.\n";
 ob_end_flush();
}catch(Throwable $e){
 if(ob_get_level()>0) ob_end_flush();
 fwrite(STDERR,"\nPRODUCTION BUILD STOPPED\n".$e->getMessage()."\nNo incomplete build was activated as dist.\n");exit(1);
}
