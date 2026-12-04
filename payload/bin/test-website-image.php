<?php
declare(strict_types=1);
require_once __DIR__.'/../app/core/BrainRepository.php';
function wi_put(string $p,string $body):void{if(!is_dir(dirname($p)))mkdir(dirname($p),0775,true);file_put_contents($p,$body);}
function wi_remove(string $p):void{if(is_file($p)){unlink($p);return;}if(!is_dir($p))return;foreach(new DirectoryIterator($p)as$f)if(!$f->isDot())wi_remove($f->getPathname());rmdir($p);}
$root=sys_get_temp_dir().'/tlf-image-test-'.bin2hex(random_bytes(4));
try{
 $project=$root.'/project';$website=$root.'/website';
 wi_put($project.'/project.json',json_encode(['website_folder'=>$website]));
 wi_put($website.'/images/page-studies.webp','new');wi_put($project.'/images/page-default.webp','old');
 wi_put($project.'/storage/rp/asset-map.json',json_encode(['mappings'=>['image'=>['test'=>['page-studies.webp'=>'images/page-default.webp']]]]));
 $ref=new ReflectionClass(BrainRepository::class);$brain=$ref->newInstanceWithoutConstructor();
 $ref->getProperty('projectRoot')->setValue($brain,$project);$ref->getProperty('canonicalGraphMode')->setValue($brain,true);
 if($brain->mediaUrl(['id'=>'test'],'page-studies.webp')!=='/images/page-studies.webp')throw new RuntimeException('Stale mapping overrode exact current image.');
 if($brain->mediaUrl(['id'=>'test'],'page-studies.webp','/subsite')!=='/subsite/images/page-studies.webp')throw new RuntimeException('Base path lost.');
 echo "PASS: current external metadata image beats stale default-image mapping; subdirectory site prefix retained.\n";
}finally{wi_remove($root);}
