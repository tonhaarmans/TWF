<?php
declare(strict_types=1);
// Exercise actual review/release algorithms against an isolated in-memory server.
require __DIR__.'/../payload/gui-web/transfer-lib.php';
require __DIR__.'/../payload/gui-web/recovery-lib.php';
function ff_remote_parent(string $p): string {$p=rtrim($p,'/');$i=strrpos($p,'/');return $i===false||$i===0?'/':substr($p,0,$i);}
final class TlfRemoteFiles {
 public static array $reads=[];
 public static array $times=['/site/index.html'=>100,'/site/keep.html'=>100];
 public static array $files=['/site/index.html'=>'old','/site/keep.html'=>'same'];
 function __construct(...$args){}
 function listing($p){$rows=[];foreach(self::$files as $name=>$data){if(ff_remote_parent($name)===$p)$rows[]=['name'=>basename($name),'type'=>'file','size'=>strlen($data),'mtime'=>self::$times[$name]??0];}if($p==='/')$rows[]=['name'=>'site','type'=>'dir'];return $rows;}
 function get($p,$local){self::$reads[$p]=(self::$reads[$p]??0)+1;file_put_contents($local,self::$files[$p]);}
 function put($local,$p,$progress){self::$files[$p]=file_get_contents($local);$progress(strlen(self::$files[$p]));}
 function remove($p,&$count){unset(self::$files[$p]);$count++;}
 function disconnect(){}
}
function check($ok,$msg){if(!$ok)throw new RuntimeException($msg);}
function cleanup($p){if(is_dir($p)){foreach(scandir($p) as $n)if($n!=='.'&&$n!=='..')cleanup($p.'/'.$n);rmdir($p);}else unlink($p);}
$root=sys_get_temp_dir().'/twf-roundtrip-'.bin2hex(random_bytes(6));mkdir($root);
try{
 $s=['host'=>'example.test','publicPath'=>'/site','privatePath'=>'','deploymentRoot'=>''];
 $package=$root.'/package';$public=$package.'/UPLOAD-PUBLIC-CONTENTS';mkdir($public,0700,true);
 $sum=[];foreach(['index.html'=>'new','keep.html'=>'same','added.html'=>'added'] as $name=>$data){file_put_contents($public.'/'.$name,$data);$sum[]=hash('sha256',$data).'  UPLOAD-PUBLIC-CONTENTS/'.$name;}
 file_put_contents($package.'/SHA256SUMS.txt',implode("\n",$sum)."\n");
 $job=['settings'=>$s,'password'=>'test','package'=>$package];$save=function(){};$state=['done'=>0,'bytesDone'=>0];
 $reviewDir=$root.'/jobs/'.str_repeat('a',24);mkdir($reviewDir,0700,true);
 $review=rp_review($job,$reviewDir,$state,$save);check($review['counts']===['add'=>1,'replace'=>1,'unchanged'=>1],'review counts');
 check(TlfRemoteFiles::$files['/site/index.html']==='old','review must not upload');
 $job['releaseId']=$review['id'];$dir=$root.'/jobs/'.str_repeat('b',24);mkdir($dir);
 // A changed target must be rejected before *any* upload, even if its size
 // and modification time are unchanged. Metadata is never proof for writes.
 TlfRemoteFiles::$files['/site/index.html']='bad';
 $state=['done'=>0,'bytesDone'=>0];
 try{rp_release($job,$dir,$state,$save);throw new LogicException('Expected remote drift refusal');}
 catch(RuntimeException $e){check(str_contains($e->getMessage(),'Remote file changed since review'),'drift refusal');}
 check(!isset(TlfRemoteFiles::$files['/site/added.html']),'no partial upload on drift');
 TlfRemoteFiles::$files['/site/index.html']='old';
 // Changed metadata for an unchanged item must trigger a full content check.
 TlfRemoteFiles::$times['/site/keep.html']=101;
 TlfRemoteFiles::$files['/site/keep.html']='diff';
 $state=['done'=>0,'bytesDone'=>0];
 try{rp_release($job,$dir,$state,$save);throw new LogicException('Expected unchanged drift refusal');}
 catch(RuntimeException $e){check(str_contains($e->getMessage(),'Remote file changed since review'),'unchanged drift refusal');}
 check(!isset(TlfRemoteFiles::$files['/site/added.html']),'no upload on unchanged drift');
 TlfRemoteFiles::$times['/site/keep.html']=100;
 TlfRemoteFiles::$files['/site/keep.html']='same';
 TlfRemoteFiles::$reads=[];
 $state=['done'=>0,'bytesDone'=>0];rp_release($job,$dir,$state,$save);
 check(!isset(TlfRemoteFiles::$reads['/site/keep.html']),'unchanged file downloaded again');
 check(($state['metadataOnly']??0)===1,'metadata-only count');
 check((TlfRemoteFiles::$reads['/site/index.html']??0)===3,'changed file preflight, just-in-time and post-upload hashes');
 check(TlfRemoteFiles::$files['/site/index.html']==='new'&&isset(TlfRemoteFiles::$files['/site/added.html']),'upload verified');
 check(count(rp_history($root))===1,'recovery available');
 $next=$root.'/jobs/'.str_repeat('c',24);mkdir($next);$state=['done'=>0,'bytesDone'=>0];
 $second=rp_review($job,$next,$state,$save);check($second['counts']===['add'=>0,'replace'=>0,'unchanged'=>3],'repeat review');
 $state=['done'=>0,'bytesDone'=>0];rp_release($job,$dir,$state,$save,true);
 check(TlfRemoteFiles::$files===['/site/index.html'=>'old','/site/keep.html'=>'same'],'restore verified');
 echo "PASS: review, upload, repeat review, restore\n";
}finally{cleanup($root);}
