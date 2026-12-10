<?php
declare(strict_types=1);
// Real transport test: only a temporary loopback SSH server, never a production host.
require __DIR__.'/../payload/gui-web/transfer-lib.php';
require __DIR__.'/../payload/gui-web/files-lib.php';
require __DIR__.'/../payload/gui-web/recovery-lib.php';
function check($ok,$msg){if(!$ok)throw new RuntimeException($msg);}
$root=getenv('TWF_TEST_ROOT');check($root&&is_dir($root),'Missing test fixture');
$remote=$root.'/remote';$package=$root.'/package';$public=$package.'/UPLOAD-PUBLIC-CONTENTS';
mkdir($public.'/nested',0700,true);
$sum=[];foreach(['index.html'=>'new','keep.html'=>'same','nested/added.html'=>'added'] as $name=>$data){file_put_contents($public.'/'.$name,$data);$sum[]=hash('sha256',$data).'  UPLOAD-PUBLIC-CONTENTS/'.$name;}
file_put_contents($package.'/SHA256SUMS.txt',implode("\n",$sum)."\n");
$s=tf_settings(['protocol'=>'sftp','host'=>'127.0.0.1','port'=>22222,'username'=>getenv('USER'),'publicPath'=>$remote,'keyPath'=>$root.'/client','fingerprint'=>tf_fingerprint(trim(file_get_contents($root.'/host.pub')))]);
$job=['settings'=>$s,'password'=>'','package'=>$package];$save=function(){};$state=['done'=>0,'bytesDone'=>0];
$reviewDir=$root.'/jobs/'.str_repeat('a',24);mkdir($reviewDir,0700,true);
$review=rp_review($job,$reviewDir,$state,$save);check($review['counts']===['add'=>1,'replace'=>1,'unchanged'=>1],'review counts');
check(file_get_contents($remote.'/index.html')==='old','review must not upload');
$job['releaseId']=$review['id'];$dir=$root.'/jobs/'.str_repeat('b',24);mkdir($dir);
$state=['done'=>0,'bytesDone'=>0];rp_release($job,$dir,$state,$save);
check(file_get_contents($remote.'/index.html')==='new'&&file_get_contents($remote.'/nested/added.html')==='added','upload verified');
$next=$root.'/jobs/'.str_repeat('c',24);mkdir($next);$state=['done'=>0,'bytesDone'=>0];
$second=rp_review($job,$next,$state,$save);check($second['counts']===['add'=>0,'replace'=>0,'unchanged'=>3],'repeat review');
$state=['done'=>0,'bytesDone'=>0];rp_release($job,$dir,$state,$save,true);
check(file_get_contents($remote.'/index.html')==='old'&&!is_dir($remote.'/nested')&&file_get_contents($remote.'/keep.html')==='same','restore verified');
echo "PASS: real loopback SFTP review, upload, repeat review, restore\n";
