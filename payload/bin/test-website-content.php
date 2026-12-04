<?php
declare(strict_types=1);
require_once __DIR__.'/../app/core/WebsiteWorkspace.php';
function wc_put(string $p,string $s):void{if(!is_dir(dirname($p)))mkdir(dirname($p),0775,true);file_put_contents($p,$s);}
function wc_ok(bool $v,string $why):void{if(!$v)throw new RuntimeException($why);}
function wc_rm(string $p):void{if(is_file($p)){unlink($p);return;}if(!is_dir($p))return;foreach(new DirectoryIterator($p)as$f)if(!$f->isDot())wc_rm($f->getPathname());rmdir($p);}
function wc_html(string $body,string $nav='old'):string{return '<html><head><title>'.$nav.'</title></head><body><nav>'.$nav.'</nav><!-- RP:CONTENT-START -->'.$body.'<!-- RP:CONTENT-END --><footer>'.$nav.'</footer></body></html>';}
$root=str_replace('\\','/',sys_get_temp_dir()).'/tlf-content-'.bin2hex(random_bytes(5));
try{
 $p=$root.'/project';$local=$root.'/site';$out=$root.'/candidate';$rel='contents/studies/index.html';$base=wc_html('<p>original</p>');
 wc_put($p.'/project.json',json_encode(['website_folder'=>$local]));wc_put($local.'/'.$rel,$base);wc_put($out.'/'.$rel,$base);
 WebsiteWorkspace::capture($p);$g=WebsiteWorkspace::merge($p,$out,[$rel]);WebsiteWorkspace::commit($p,$g);
 $body='<style>.mine{color:red}</style><p>Edited in Sublime</p>';wc_put($local.'/'.$rel,wc_html($body));WebsiteWorkspace::capture($p);
 foreach(['Reviews','More menu entries']as$nav){
  wc_put($out.'/'.$rel,wc_html('<p>original</p>',$nav));$g=WebsiteWorkspace::merge($p,$out,[$rel]);WebsiteWorkspace::commit($p,$g);
  wc_ok(file_get_contents($out.'/'.$rel)===wc_html($body,$nav),'Local content or generated shell lost');
  wc_ok(file_get_contents($local.'/'.$rel)===wc_html($body),'Source website overwritten');
  wc_ok(!WebsiteWorkspace::capture($p),'Unchanged source recaptured');
 }
 // Continue editing the same Sublime file after generated menus changed.
 $body.='<p>Another local edit</p>';wc_put($local.'/'.$rel,wc_html($body));WebsiteWorkspace::capture($p);
 wc_put($out.'/'.$rel,wc_html('<p>original</p>','Fresh menu'));$g=WebsiteWorkspace::merge($p,$out,[$rel]);WebsiteWorkspace::commit($p,$g);
 wc_ok(file_get_contents($out.'/'.$rel)===wc_html($body,'Fresh menu'),'Further Sublime edit caused stale-shell conflict');
 // A real content conflict cannot activate a candidate silently.
 wc_put($out.'/'.$rel,wc_html('<p>Brain edit</p>','Latest'));
 try{WebsiteWorkspace::merge($p,$out,[$rel]);throw new LogicException('Concurrent content edits not detected');}catch(RuntimeException $e){wc_ok(str_contains($e->getMessage(),'conflict'),'Unexpected error');}
 wc_ok(WebsiteWorkspace::status($p)['conflicts']->{$rel}['scope']==='content','Content conflict scope missing');
 WebsiteWorkspace::resolve($p,$rel,'local');$g=WebsiteWorkspace::merge($p,$out,[$rel]);WebsiteWorkspace::commit($p,$g);
 wc_ok(file_get_contents($out.'/'.$rel)===wc_html($body,'Latest'),'Keep local content froze generated menu');
 // Choosing generated content also remains stable across repeated captures.
 wc_put($out.'/'.$rel,wc_html('<p>Brain next</p>','Next menu'));
 try{WebsiteWorkspace::merge($p,$out,[$rel]);}catch(RuntimeException $expected){}
 WebsiteWorkspace::resolve($p,$rel,'generated');$g=WebsiteWorkspace::merge($p,$out,[$rel]);WebsiteWorkspace::commit($p,$g);
 wc_ok(file_get_contents($out.'/'.$rel)===wc_html('<p>Brain next</p>','Next menu'),'Generated choice failed');
 wc_ok(!WebsiteWorkspace::capture($p),'Rejected source version recaptured');
 // Missing or duplicate markers must never trigger a guessed content merge.
 wc_put($local.'/'.$rel,wc_html('<p>new edit</p>').'<extra>custom</extra>');WebsiteWorkspace::capture($p);
 wc_put($out.'/'.$rel,'<html>missing markers</html>');
 try{WebsiteWorkspace::merge($p,$out,[$rel]);throw new LogicException('Malformed marker merge accepted');}catch(RuntimeException $expected){}
 // Marker whitespace alone must not block new shell.
 $p2=$root.'/second';wc_put($local.'/'.$rel,wc_html($body));wc_put($p2.'/project.json',json_encode(['website_folder'=>$local]));
 $old=wc_html("\n".$body."\n");$a=hash('sha256',$old);$u=hash('sha256',wc_html($body));
 wc_put($p2.'/storage/website-workspace/blobs/'.$a,$old);wc_put($p2.'/storage/website-workspace/blobs/'.$u,wc_html($body));
 wc_put($p2.'/storage/website-workspace/state.json',json_encode(['folder'=>$local,'observed'=>[$rel=>$u],'edits'=>[$rel=>['base'=>$a,'local'=>$u]],'owned'=>[$rel=>true]]));
 wc_put($out.'/'.$rel,wc_html($body,'Reviews'));$g=WebsiteWorkspace::merge($p2,$out,[$rel]);WebsiteWorkspace::commit($p2,$g);wc_ok(file_get_contents($out.'/'.$rel)===wc_html($body,'Reviews'),'Whitespace conflict');
 // Deleted nested document must not leave its directory in packages.
 wc_put($local.'/documents/inprogress/old.pdf','old');WebsiteWorkspace::capture($p2);wc_put($out.'/documents/inprogress/old.pdf','old');
 $g=WebsiteWorkspace::merge($p2,$out,[$rel]);WebsiteWorkspace::commit($p2,$g);unlink($local.'/documents/inprogress/old.pdf');rmdir($local.'/documents/inprogress');WebsiteWorkspace::capture($p2);
 $g=WebsiteWorkspace::merge($p2,$out,[$rel]);WebsiteWorkspace::commit($p2,$g);wc_ok(!is_dir($out.'/documents/inprogress'),'Empty deleted folder remained');
 echo "PASS: Sublime content and CSS retained; generated navigation, title and footer refreshed over repeated builds; source untouched; real content conflicts detected; choosing local content keeps fresh shell; whitespace ignored; deleted empty folders removed.\n";
}finally{wc_rm($root);}
