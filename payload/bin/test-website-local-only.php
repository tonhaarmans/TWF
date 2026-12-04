<?php
declare(strict_types=1);
require_once __DIR__.'/../app/core/WebsiteWorkspace.php';
require_once __DIR__.'/../app/core/DeploymentBoundary.php';
require_once __DIR__.'/../app/core/StagingDeployment.php';
require_once __DIR__.'/../app/core/DeploymentPackageBuilder.php';
function lo_put(string $p,string $v):void{if(!is_dir(dirname($p)))mkdir(dirname($p),0775,true);file_put_contents($p,$v);}
function lo_ok(bool $v,string $m):void{if(!$v)throw new RuntimeException($m);}
function lo_rm(string $p):void{if(is_file($p)||is_link($p)){unlink($p);return;}if(!is_dir($p))return;foreach(new DirectoryIterator($p)as$f)if(!$f->isDot())lo_rm($f->getPathname());rmdir($p);}
$root=str_replace('\\','/',sys_get_temp_dir()).'/tlf-local-only-'.bin2hex(random_bytes(5));
try{
 foreach(['alpha','another-project']as$name){
  $p=$root.'/'.$name;$local=$root.'/'.$name.'-site';$public=$p.'/dist/deploy/public';
  $cfg=['website_folder'=>$local,'base_url'=>'https://example.org'];lo_put($p.'/project.json',json_encode($cfg));
  lo_put($local.'/index.html','<!doctype html><link rel="canonical" href="https://example.org/">');
  lo_put($local.'/@notes/index.php','<?php echo "PRIVATE TEST SENTINEL";');
  lo_put($local.'/@notes/pages/private.md','PRIVATE TEST SENTINEL');
  lo_put($local.'/@notes/.htaccess','private rules');lo_put($local.'/nested/@drafts/secret.md','PRIVATE TEST SENTINEL');lo_put($local.'/@public-file.txt','ordinary public file');lo_put($local.'/notes-extra/public.txt','allowed');
  // Previously tracked private files must be retired from pending edits too.
  WebsiteWorkspace::capture($p);
  $cfg['local_only_paths']=['private-extra'];lo_put($p.'/project.json',json_encode($cfg));WebsiteWorkspace::capture($p);
  $status=WebsiteWorkspace::status($p);foreach((array)$status['changes']as$rel=>$e)lo_ok(!str_starts_with($rel,'@notes/'),'Excluded old edit remains');
  for($cycle=0;$cycle<2;$cycle++){
   lo_put($public.'/index.html','<!doctype html><link rel="canonical" href="https://example.org/">');
   lo_put($public.'/sitemap.xml','https://example.org/');lo_put($public.'/robots.txt','Sitemap: https://example.org/sitemap.xml');
   lo_put($public.'/@NOTES/leftover.php','<?php echo "PRIVATE TEST SENTINEL";');
   lo_put($public.'/release.txt','cycle-'.$cycle);if(!is_dir($p.'/dist/deploy/private'))mkdir($p.'/dist/deploy/private',0775,true);
   $g=WebsiteWorkspace::merge($p,$public,['index.html','sitemap.xml','robots.txt']);WebsiteWorkspace::commit($p,$g);
   lo_ok(!file_exists($public.'/@notes')&&!file_exists($public.'/@NOTES'),'Private subtree in build');
   lo_ok(is_file($public.'/notes-extra/public.txt'),'Similar public path excluded');lo_ok(!is_dir($public.'/nested/@drafts'),'Nested @ folder leaked');lo_ok(is_file($public.'/@public-file.txt'),'Standalone @ file incorrectly excluded');
   StagingDeployment::stage($p,false);$package=DeploymentPackageBuilder::build($p,$name,false,'https://example.org');
   $all=WebsiteWorkspace::inventory($package['path']);foreach($all as$rel=>$hash)lo_ok(!str_contains(file_get_contents($package['path'].'/'.$rel),'PRIVATE TEST SENTINEL'),'Private bytes in package');
   lo_ok(file_get_contents($local.'/@notes/pages/private.md')==='PRIVATE TEST SENTINEL','Local notes modified');
   lo_put($local.'/@notes/pages/new.md','PRIVATE TEST SENTINEL');lo_ok(!WebsiteWorkspace::capture($p),'Private edit dirtied website');
  }
  // Fail closed if a stale static private file is injected into staged output.
  lo_put($p.'/storage/deployment/staging/current/public/@notes/leak.md','PRIVATE TEST SENTINEL');
  try{DeploymentPackageBuilder::build($p,$name,false,'https://example.org');throw new LogicException('Stale private staging accepted');}catch(RuntimeException $e){lo_ok(str_contains($e->getMessage(),'Local-only'),'Wrong rejection');}
 }
 foreach(['../secrets','/absolute','C:/secret','a/../b','*','a//b']as$bad){try{WebsiteWorkspace::validateLocalOnly([$bad]);throw new LogicException('Invalid path accepted');}catch(RuntimeException $expected){}}
 lo_ok(WebsiteWorkspace::validateLocalOnly("@notes\r\nprivate/folder\n")==['@notes','private/folder'],'Multiline paths not accepted');
 echo "PASS: two projects; local PHP/Markdown unchanged; excluded files never tracked or packaged; prior tracked edits retired; case-safe subtree exclusion; similar public names preserved; repeated real staging/packages; stale staging blocked; invalid paths rejected.\n";
}finally{lo_rm($root);}
