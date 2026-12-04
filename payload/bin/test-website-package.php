<?php
declare(strict_types=1);
require_once __DIR__.'/../app/core/WebsiteWorkspace.php';
require_once __DIR__.'/../app/core/DeploymentBoundary.php';
require_once __DIR__.'/../app/core/StagingDeployment.php';
require_once __DIR__.'/../app/core/DeploymentPackageBuilder.php';
function wp_put(string $p,string $body):void{if(!is_dir(dirname($p)))mkdir(dirname($p),0775,true);file_put_contents($p,$body);}
function wp_remove(string $p):void{if(is_file($p)||is_link($p)){unlink($p);return;}if(!is_dir($p))return;foreach(new DirectoryIterator($p)as$f)if(!$f->isDot())wp_remove($f->getPathname());rmdir($p);}
function wp_ok(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
$root=sys_get_temp_dir().'/tlf-package-test-'.bin2hex(random_bytes(5));
try{
 $project=$root.'/project';$local=$root.'/website';mkdir($local,0775,true);
 wp_put($project.'/project.json',json_encode(['website_folder'=>$local,'base_url'=>'https://example.org']));
 $base=['index.html'=>'<!doctype html><link rel="canonical" href="https://example.org/">','sitemap.xml'=>'https://example.org/','robots.txt'=>'Sitemap: https://example.org/sitemap.xml','documents/a.pdf'=>'original','any/path.txt'=>'original'];
 foreach($base as$path=>$body)wp_put($local.'/'.$path,$body);
 WebsiteWorkspace::capture($project);
 for($cycle=0;$cycle<3;$cycle++){
  if($cycle===1){wp_put($local.'/documents/a.pdf','replacement');wp_put($local.'/custom/folder/new.dat','added');unlink($local.'/any/path.txt');}
  WebsiteWorkspace::capture($project);wp_remove($project.'/dist');
  mkdir($project.'/dist/deploy/private',0775,true);
  foreach($base as$path=>$body)wp_put($project.'/dist/deploy/public/'.$path,$body);
  $generated=WebsiteWorkspace::merge($project,$project.'/dist/deploy/public');WebsiteWorkspace::commit($project,$generated);
  StagingDeployment::stage($project,false);
  $result=DeploymentPackageBuilder::build($project,'test',false,'https://example.org');
  wp_put($project.'/storage/rp/publish-state.json',json_encode(['packageRoot'=>$result['path']]));
  if($cycle>0){
    $public=$result['path'].'/UPLOAD-PUBLIC-CONTENTS';
    wp_ok(file_get_contents($public.'/documents/a.pdf')==='replacement','Package reverted replacement');
    wp_ok(is_file($public.'/custom/folder/new.dat'),'Package dropped arbitrary file');
    wp_ok(!file_exists($public.'/any/path.txt'),'Package resurrected deletion');
    foreach(file($result['path'].'/SHA256SUMS.txt',FILE_IGNORE_NEW_LINES) as$line)if(preg_match('/^([a-f0-9]{64})\s+(.+)$/',$line,$m))wp_ok(hash_file('sha256',$result['path'].'/'.$m[2])===$m[1],'Package checksum mismatch');
  }
  // Make each staged release unique without sleeping across timestamp boundaries.
  $base['release.txt']='cycle-'.($cycle+1);
 }
 wp_put($local.'/new.txt','new change');
 try{DeploymentPackageBuilder::build($project,'test',false,'https://example.org');throw new LogicException('Package accepted unbuilt website changes');}catch(RuntimeException $expected){wp_ok(str_contains($expected->getMessage(),'new Build'),'Unexpected package failure');}
 echo "PASS: real staging and package builders, three cycles, recursive additions/replacements/deletions, all package SHA256 checksums, blocking unbuilt changes.\n";
}finally{wp_remove($root);}
