<?php
declare(strict_types=1);
require_once __DIR__.'/../app/core/WebsiteWorkspace.php';
function rpPut($p,$s){if(!is_dir(dirname($p)))mkdir(dirname($p),0775,true);file_put_contents($p,$s);}
function rpAssert($v,$s){if(!$v)throw new RuntimeException($s);}
function rpRemove($p){if(is_file($p)){unlink($p);return;}if(!is_dir($p))return;foreach(new DirectoryIterator($p)as$f)if(!$f->isDot())rpRemove($f->getPathname());rmdir($p);}
$root=sys_get_temp_dir().'/tlf-retired-'.bin2hex(random_bytes(5));
try{
 $p=$root.'/project';$site=$root.'/site';$out=$root.'/out';$old='contents/old/index.html';$new='contents/new/index.html';
 rpPut($p.'/project.json',json_encode(['website_folder'=>$site]));rpPut($site.'/'.$old,'old page');rpPut($out.'/'.$old,'old page');
 foreach(['_bwp/assets/css/reading-help.css','_bwp/assets/navigation-collapse.css','_bwp/assets/js/reading-help.js','_bwp/assets/navigation-collapse.js','_bwp/assets/gallery.js','_bwp/assets/tables.js','themes/wow3/assets/page.css','theme-media/hero.webp']as $asset)rpPut($out.'/'.$asset,'runtime');
 WebsiteWorkspace::capture($p);$g=WebsiteWorkspace::merge($p,$out,[$old]);WebsiteWorkspace::commit($p,$g);
 for($i=0;$i<3;$i++){
  rpRemove($out);rpPut($out.'/'.$new,'new page');
  foreach(['_bwp/assets/css/reading-help.css','_bwp/assets/navigation-collapse.css','_bwp/assets/js/reading-help.js','_bwp/assets/navigation-collapse.js','_bwp/assets/gallery.js','_bwp/assets/tables.js','themes/wow3/assets/page.css','theme-media/hero.webp']as $asset)rpPut($out.'/'.$asset,'runtime');
  // Simulate the asset-copy layer copying stale source output into staging.
  rpPut($out.'/'.$old,'old page');rpPut($site.'/custom/help.html','custom page');
  WebsiteWorkspace::capture($p);$g=WebsiteWorkspace::merge($p,$out,[$new]);WebsiteWorkspace::commit($p,$g);
  foreach(['_bwp/assets/css/reading-help.css','_bwp/assets/navigation-collapse.css','_bwp/assets/js/reading-help.js','_bwp/assets/navigation-collapse.js','_bwp/assets/gallery.js','_bwp/assets/tables.js','themes/wow3/assets/page.css','theme-media/hero.webp']as $asset)rpAssert(is_file($out.'/'.$asset),'Runtime asset removed: '.$asset);
  rpAssert(!is_file($out.'/'.$old),'Retired generated page resurrected');
  rpAssert(is_file($site.'/'.$old),'Original source file was deleted');
  rpAssert(file_get_contents($out.'/custom/help.html')==='custom page','Custom HTML lost');
 }
 rpPut($site.'/'.$old,'valuable unpublished edit');WebsiteWorkspace::capture($p);rpRemove($out);rpPut($out.'/'.$new,'new page');rpPut($out.'/'.$old,'valuable unpublished edit');
 try{WebsiteWorkspace::merge($p,$out,[$new]);throw new LogicException('Modified retired page discarded');}
 catch(RuntimeException $e){rpAssert(str_contains($e->getMessage(),'conflict'),'Unexpected failure');}
 rpAssert(file_get_contents($site.'/'.$old)==='valuable unpublished edit','Local edit damaged');
 echo "PASS: retired output stays retired across three builds; copied stale output removed; custom HTML retained; modified retired page protected by conflict.\n";
}finally{rpRemove($root);}
