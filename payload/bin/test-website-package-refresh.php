<?php
declare(strict_types=1);
require_once __DIR__.'/../app/core/WebsiteWorkspace.php';
function putr(string $p,string $t):void{if(!is_dir(dirname($p)))mkdir(dirname($p),0775,true);file_put_contents($p,$t);}
function htmlr(string $nav,string $body='My authored text'):string{return '<html><nav>'.$nav.'</nav><!-- RP:CONTENT-START --><style>.mine{color:red}</style><p>'.$body.'</p><!-- RP:CONTENT-END --></html>';}
function okr(bool $v,string $m):void{if(!$v)throw new RuntimeException($m);echo 'PASS '.$m."\n";}
function rmr(string $p):void{if(is_file($p)||is_link($p)){unlink($p);return;}if(!is_dir($p))return;foreach(new DirectoryIterator($p)as$f)if(!$f->isDot())rmr($f->getPathname());rmdir($p);}
$root=sys_get_temp_dir().'/tlf-package-refresh-'.bin2hex(random_bytes(5));
try{
 $p=$root.'/project';$site=$root.'/site';$out=$root.'/candidate';$page='contents/grondslagen/index.html';
 putr($p.'/project.json',json_encode(['website_folder'=>$site]));
 putr($site.'/'.$page,htmlr('old'));putr($site.'/documents-sitemap.xml','old sitemap');
 WebsiteWorkspace::capture($p);putr($out.'/'.$page,htmlr('old'));putr($out.'/documents-sitemap.xml','old sitemap');
 $g=WebsiteWorkspace::merge($p,$out,[$page,'documents-sitemap.xml']);WebsiteWorkspace::commit($p,$g);
 // A source-only navigation update is packaged while the editor folder stays old.
 putr($out.'/'.$page,htmlr('child one'));putr($out.'/documents-sitemap.xml','new sitemap');
 $g=WebsiteWorkspace::merge($p,$out,[$page,'documents-sitemap.xml']);WebsiteWorkspace::commit($p,$g);
 $pkg=$p.'/storage/deployment/packages/release';$sums='';
 foreach([$page,'documents-sitemap.xml']as$rel){$text=file_get_contents($out.'/'.$rel);putr($pkg.'/UPLOAD-PUBLIC-CONTENTS/'.$rel,$text);$sums.=hash('sha256',$text).'  UPLOAD-PUBLIC-CONTENTS/'.$rel."\n";putr($site.'/'.$rel,$text);}
 putr($pkg.'/SHA256SUMS.txt',$sums);WebsiteWorkspace::recordPackage($p,$pkg);
 $unobservedState=file_get_contents($p.'/storage/website-workspace/state.json');
 okr(!WebsiteWorkspace::capture($p),'unpacking own package is not a user edit');
 putr($out.'/'.$page,htmlr('child one and two'));putr($out.'/documents-sitemap.xml','third sitemap');
 $g=WebsiteWorkspace::merge($p,$out,[$page,'documents-sitemap.xml']);WebsiteWorkspace::commit($p,$g);
 okr(file_get_contents($out.'/'.$page)===htmlr('child one and two'),'adding another child updates shell and keeps authored text');
 okr(file_get_contents($out.'/documents-sitemap.xml')==='third sitemap','document sitemap follows generation without false conflict');
 putr($site.'/'.$page,htmlr('child one','Further Sublime edit'));WebsiteWorkspace::capture($p);
 putr($out.'/'.$page,htmlr('child three'));$g=WebsiteWorkspace::merge($p,$out,[$page,'documents-sitemap.xml']);WebsiteWorkspace::commit($p,$g);
 okr(file_get_contents($out.'/'.$page)===htmlr('child three','Further Sublime edit'),'editing after package adoption preserves new body and new shell');
 // Unpacking and editing can happen before TLF ever sees the package bytes.
 putr($p.'/storage/website-workspace/state.json',$unobservedState);
 putr($site.'/'.$page,htmlr('child one','Edited immediately after unpacking'));
 WebsiteWorkspace::capture($p);putr($out.'/'.$page,htmlr('fourth menu'));
 $g=WebsiteWorkspace::merge($p,$out,[$page,'documents-sitemap.xml']);WebsiteWorkspace::commit($p,$g);
 okr(file_get_contents($out.'/'.$page)===htmlr('fourth menu','Edited immediately after unpacking'),'unpack then edit before capture does not cause a shell conflict');
}finally{rmr($root);}
