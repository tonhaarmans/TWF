<?php
declare(strict_types=1);
// Exercise actual review/release algorithms against an isolated in-memory server.
require __DIR__.'/../payload/gui-web/transfer-lib.php';
require __DIR__.'/../payload/gui-web/recovery-lib.php';
function ff_remote_parent(string $p): string {$p=rtrim($p,'/');$i=strrpos($p,'/');return $i===false||$i===0?'/':substr($p,0,$i);}
final class TlfRemoteFiles {
 public static array $files=['/site/index.html'=>'old','/site/keep.html'=>'same'];
 function __construct(...$args){}
 function listing($p){$rows=[];foreach(self::$files as $name=>$data){if(ff_remote_parent($name)===$p)$rows[]=['name'=>basename($name),'type'=>'file','size'=>strlen($data)];}if($p==='/')$rows[]=['name'=>'site','type'=>'dir'];return $rows;}
 function get($p,$local){file_put_contents($local,self::$files[$p]);}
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
 $state=['done'=>0,'bytesDone'=>0];rp_release($job,$dir,$state,$save);
 check(TlfRemoteFiles::$files['/site/index.html']==='new'&&isset(TlfRemoteFiles::$files['/site/added.html']),'upload verified');
 check(count(rp_history($root))===1,'recovery available');
 $next=$root.'/jobs/'.str_repeat('c',24);mkdir($next);$state=['done'=>0,'bytesDone'=>0];
 $second=rp_review($job,$next,$state,$save);check($second['counts']===['add'=>0,'replace'=>0,'unchanged'=>3],'repeat review');
 $state=['done'=>0,'bytesDone'=>0];rp_release($job,$dir,$state,$save,true);
 check(TlfRemoteFiles::$files===['/site/index.html'=>'old','/site/keep.html'=>'same'],'restore verified');
 echo "PASS: review, upload, repeat review, restore\n";
}finally{cleanup($root);}
