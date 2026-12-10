<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
require __DIR__.'/transfer-lib.php';require __DIR__.'/files-lib.php';require __DIR__.'/recovery-lib.php';
$dir=$argv[1]??'';if($dir===''||!is_dir($dir))exit(2);
$lock=fopen($dir.'/worker.lock','c');if(!flock($lock,LOCK_EX|LOCK_NB))exit(2);
$job=tf_read($dir.'/job.json');@unlink($dir.'/job.json');
$state=['jobId'=>basename($dir),'releaseId'=>$job['releaseId']??'','refreshPath'=>$job['refreshPath']??'','status'=>'running','operation'=>$job['operation']??'','package'=>$job['package']??'','message'=>'Connecting…','done'=>0,'total'=>0,'bytesDone'=>0,'bytesTotal'=>0,'file'=>'','startedAt'=>date(DATE_ATOM)];
$save=function()use(&$state,$dir){$state['updatedAt']=time();tf_write($dir.'/state.json',$state);};
try {
 $save();tf_cancel($dir);$s=tf_settings($job['settings']??[]);$job['settings']=$s;$password=(string)($job['password']??'');$operation=$job['operation'];$client=null;
 $hostLockDir=dirname($dir,3).'/host-locks';if(!is_dir($hostLockDir))mkdir($hostLockDir,0700,true);$hostLock=fopen($hostLockDir.'/'.hash('sha256',json_encode([$s['protocol'],strtolower($s['host']),$s['port'],$s['username']])).'.lock','c');if(!$hostLock||!flock($hostLock,LOCK_EX|LOCK_NB))throw new RuntimeException('Another TLF operation is using this hosting account. Wait for it to finish and retry.');
 if($operation==='files'){$state['fileOp']=$job['command']['op']??'';$state['result']=ff_remote_action($job['command']??[],$s,$password,$dir,$state,$save);$state['message']='File operation completed.';}
 elseif(in_array($operation,['review','upload','restore'],true)){
  if($operation==='review'){$state['review']=rp_review($job,$dir,$state,$save);$state['message']='Review ready. No remote files changed. Backups of files to replace are saved locally.';}else rp_release($job,$dir,$state,$save,$operation==='restore');
 }else {if($s['protocol']==='sftp')$client=tf_sftp($s,$password);foreach(array_filter([$s['publicPath'],$s['privatePath']]) as $path){tf_cancel($dir);if($client){if(!$client->is_dir($path))throw new RuntimeException('Remote folder does not exist: '.$path);}else tf_curl($s,$password,rtrim($path,'/').'/', $dir);}$state['message']='Connection and remote folders verified.';}
 if(in_array($operation,['upload','restore'],true)&&!empty($job['refreshPath'])){
  $completedMessage=$state['message'];$state['phase']='refresh';$state['message']='Refreshing server folder…';$save();
  try{$folder=tf_path($job['refreshPath']);$viewer=new TlfRemoteFiles($s,$password,$dir);try{$state['folderResult']=['side'=>'remote','path'=>$folder,'parent'=>ff_remote_parent($folder),'rows'=>$viewer->listing($folder)];}finally{$viewer->disconnect();}}
  catch(Throwable $e){$state['folderRefreshError']='Publish finished, but the folder could not be refreshed. Click Connect / Refresh.';}
  $state['message']=$completedMessage;
 }
 $state['status']='success';if(in_array($operation,['upload','restore'],true))$state['phase']='complete';if($operation==='test')tf_write(dirname($dir,2).'/verified-settings.json',['hash'=>hash('sha256',json_encode($s))]);$state['finishedAt']=date(DATE_ATOM);$save();
}catch(TfHostKeyException $e){$state['status']=$e->expected===''?'awaiting-trust':'host-key-changed';$state['message']=$e->getMessage();$state['server']=['host'=>$e->host,'port'=>$e->port,'fingerprint'=>$e->fingerprint,'expected'=>$e->expected];$state['challengeId']=bin2hex(random_bytes(16));$state['finishedAt']=date(DATE_ATOM);$save();
}catch(Throwable $e){$state['status']=is_file($dir.'/cancel')?'cancelled':'failed';$msg=$e->getMessage();$pw=(string)($job['password']??'');if($pw!=='')$msg=str_replace($pw,'[redacted]',$msg);$state['message']=$msg;$state['finishedAt']=date(DATE_ATOM);$save();$exitCode=1;}
finally{if(isset($client)&&$client){try{$client->disconnect();}catch(Throwable $ignored){}}if(isset($hostLock)&&is_resource($hostLock)){flock($hostLock,LOCK_UN);fclose($hostLock);}if(($state['status']??'')!=='awaiting-trust')@unlink($dir.'/command.json');@unlink($dir.'/runtime-path.php');flock($lock,LOCK_UN);fclose($lock);}

exit($exitCode??0);
