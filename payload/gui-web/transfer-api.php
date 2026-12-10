<?php
declare(strict_types=1);
header('Content-Type: application/json');header('Cache-Control: no-store');ini_set('display_errors','0');
function tf_reply(array $v,int $code=200): never {http_response_code($code);echo json_encode($v,JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);exit;}
try {
 require __DIR__.'/build-freshness.php';require __DIR__.'/transfer-lib.php';require __DIR__.'/files-lib.php';require __DIR__.'/recovery-lib.php';require dirname(__DIR__).'/app/core/TlfPaths.php';
 if(!in_array($_SERVER['REMOTE_ADDR']??'', ['127.0.0.1','::1'],true))tf_reply(['ok'=>false,'error'=>'File transfer is available only from the local TLF app.'],403);
 $httpHost=parse_url('http://'.($_SERVER['HTTP_HOST']??''),PHP_URL_HOST);if(!in_array($httpHost,['localhost','127.0.0.1','[::1]'],true))tf_reply(['ok'=>false,'error'=>'Invalid local host.'],403);
 $origin=$_SERVER['HTTP_ORIGIN']??'';if($origin!==''&&parse_url($origin,PHP_URL_HOST).(parse_url($origin,PHP_URL_PORT)?':'.parse_url($origin,PHP_URL_PORT):'')!==($_SERVER['HTTP_HOST']??''))tf_reply(['ok'=>false,'error'=>'Invalid request origin.'],403);
 $post=($_SERVER['REQUEST_METHOD']??'')==='POST';if($post&&!str_starts_with($_SERVER['CONTENT_TYPE']??'','application/json'))tf_reply(['ok'=>false,'error'=>'JSON required.'],415);
 $d=$post?json_decode((string)file_get_contents('php://input'),true):$_GET;if(!is_array($d))throw new RuntimeException('Invalid request.');
 $id=(string)($d['projectId']??'');if($id===''||basename($id)!==$id||str_contains($id,'\\')||$id==='.'||$id==='..')throw new RuntimeException('Invalid project.');
 $engine=dirname(__DIR__);$root=TlfPaths::projectsRoot($engine).'/'.$id;if(!is_file($root.'/project.json'))throw new RuntimeException('Project not found.');
 $dir=$engine.'/storage/transfer/'.hash('sha256',$root);if(!is_dir($dir))mkdir($dir,0700,true);
 $lock=fopen($dir.'/request.lock','c');flock($lock,LOCK_EX);
 $active=tf_read($dir.'/active.json');$jobdir=$dir.'/jobs/'.($active['id']??'none');$state=tf_read($jobdir.'/state.json');
 if(($state['status']??'')==='running'&&time()-(int)($state['updatedAt']??0)>60){$wl=@fopen($jobdir.'/worker.lock','c');if($wl&&flock($wl,LOCK_EX|LOCK_NB)){@unlink($jobdir.'/job.json');$state['status']='failed';$state['message']='Transfer worker stopped unexpectedly. Test the connection and retry.';tf_write($jobdir.'/state.json',$state);flock($wl,LOCK_UN);}@fclose($wl);}
 $settings=tf_read($dir.'/settings.json');$action=(string)($d['action']??'status');
 $projectConfig=tf_read($root.'/project.json');if(!empty($projectConfig['publication_confirmation_required'])&&!in_array($action,['status','cancel','local-files'],true))throw new RuntimeException('Confirm a new publication destination for this copied project in Project Settings first.');
 if($action==='status'){
  $package=rp_current_package(tf_read($root.'/storage/rp/publish-state.json'),@file($root.'/storage/rp/build-state.txt',FILE_IGNORE_NEW_LINES)?:[],$root,$engine,(string)($projectConfig['theme']??'default'),false);
  $manifest=tf_read($dir.'/releases/'.(tf_read($dir.'/review.json')['id']??'none').'/manifest.json');
  $review=rp_current_review($manifest,$settings,$package)?rp_summary($manifest):null;
  // Old workers did not record the package in their state. Only associate a
  // completed legacy upload with its own recovery manifest, never the latest review.
  if(empty($state['package'])&&($state['operation']??'')==='upload'&&!empty($state['releaseId'])){
   $previous=tf_read($dir.'/releases/'.rp_id($state['releaseId']).'/manifest.json');$state['package']=$previous['package']??'';
  }
  $state=rp_current_transfer($state,$package);
  tf_reply(['ok'=>true,'settings'=>$settings,'transfer'=>$state?:new stdClass(),'recoveries'=>rp_history($dir),'review'=>$review]);
 }
 if(!$post)tf_reply(['ok'=>false,'error'=>'POST required.'],405);
 if(in_array($action,['session-store','session-read'],true)){
  if($origin!=='http://'.($_SERVER['HTTP_HOST']??'')||($_SERVER['HTTP_SEC_FETCH_SITE']??'same-origin')!=='same-origin')tf_reply(['ok'=>false,'error'=>'Same-origin request required.'],403);
  try {
  $rawKey=(string)getenv('TWF_QA_SESSION_KEY');$key=preg_match('/^[a-f0-9]{64}$/D',$rawKey)?hex2bin($rawKey):false;
  if($key===false||strlen($key)!==32||!function_exists('openssl_encrypt'))tf_reply(['ok'=>true]);
  $input=$d['settings']??[];unset($input['fingerprint']);$ss=tf_settings($input);
  $trusted=tf_trusted_host($engine,$ss);$ss['fingerprint']=(string)($trusted['fingerprint']??'');
  $identity=hash('sha256',json_encode(array_intersect_key($ss,array_flip(['protocol','host','port','username','keyPath']))));
  $hash=hash('sha256',json_encode($ss));
  $file=$dir.'/session-credential.json';
  $aad=$root.'|'.$identity;
  if($action==='session-store'){
   if(($state['operation']??'')!=='test'||($state['status']??'')!=='success'||($state['jobId']??'')!==($d['jobId']??'')||!hash_equals((string)(tf_read($dir.'/verified-settings.json')['hash']??''),$hash))tf_reply(['ok'=>true]);
   $iv=random_bytes(12);$tag='';$cipher=openssl_encrypt(json_encode(['password'=>(string)($d['password']??''),'hash'=>$hash]),'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,$aad);
   if($cipher!==false)tf_write($file,['iv'=>base64_encode($iv),'tag'=>base64_encode($tag),'cipher'=>base64_encode($cipher)]);
   tf_reply(['ok'=>true]);
  }
  $cached=tf_read($file);
  if(!$cached)tf_reply(['ok'=>true]);
  $plain=openssl_decrypt(base64_decode($cached['cipher']??''),'aes-256-gcm',$key,OPENSSL_RAW_DATA,base64_decode($cached['iv']??''),base64_decode($cached['tag']??''),$aad);
  $value=$plain===false?[]:json_decode($plain,true);
  tf_reply(['ok'=>true,'password'=>$value['password']??'','verified'=>isset($value['hash'])&&hash_equals($value['hash'],$hash)&&hash_equals((string)(tf_read($dir.'/verified-settings.json')['hash']??''),$hash)]);
  }catch(Throwable $e){tf_reply(['ok'=>true]);}
 }
 if($action==='cancel'){if(($state['status']??'')==='running')file_put_contents($jobdir.'/cancel','1');elseif(($state['status']??'')==='awaiting-trust'){$state['status']='cancelled';$state['message']='Server was not trusted. No password or files were sent.';unset($state['challengeId']);@unlink($jobdir.'/command.json');tf_write($jobdir.'/state.json',$state);}tf_reply(['ok'=>true]);}
 if($action==='local-files'){ $command=$d['command']??[];if(!is_array($command))throw new RuntimeException('Invalid file command.');tf_reply(['ok'=>true,'result'=>ff_local_action($command,$root,$engine)]);}
 if(($state['status']??'')==='running')tf_reply(['ok'=>false,'error'=>'A transfer is already running for this project.'],409);
 $input=$d['settings']??[];unset($input['fingerprint']);$s=tf_settings($input);
 $trusted=tf_trusted_host($engine,$s);$s['fingerprint']=(string)($trusted['fingerprint']??'');
 if($action==='trust'){
  if(($state['status']??'')!=='awaiting-trust'||!hash_equals((string)($state['challengeId']??''),(string)($d['challengeId']??'')))throw new RuntimeException('This server confirmation has expired. Test the connection again.');
  $server=$state['server']??[];if($s['protocol']!=='sftp'||strtolower($server['host']??'')!==strtolower($s['host'])||(int)($server['port']??0)!==$s['port'])throw new RuntimeException('Hosting details changed. Test the connection again before trusting the server.');
  tf_store_trust($engine,$s,(string)$server['fingerprint']);$s['fingerprint']=(string)$server['fingerprint'];$state['status']='trusted';unset($state['challengeId']);tf_write($jobdir.'/state.json',$state);$action=(string)($state['operation']??'test');if($action==='files'){$d['command']=tf_read($jobdir.'/command.json');@unlink($jobdir.'/command.json');}if(in_array($action,['upload','restore'],true)){$d['releaseId']=$state['releaseId']??'';$d['refreshPath']=$state['refreshPath']??'';}
 }

 if($action==='save'){if(!hash_equals((string)(tf_read($dir.'/verified-settings.json')['hash']??''),hash('sha256',json_encode($s))))throw new RuntimeException('Test these hosting settings successfully before saving.');if(!$settings||rp_target($settings)!==rp_target($s))@unlink($dir.'/review.json');tf_write($dir.'/settings.json',$s);tf_reply(['ok'=>true,'message'=>'Hosting settings saved. Passwords are not stored with these settings.']);}
 if(!in_array($action,['test','upload','files','review','restore'],true))throw new RuntimeException('Unknown transfer action.');
 $command=$action==='files'?($d['command']??[]):[];if(!is_array($command)||($action==='files'&&!in_array($command['op']??'', ['list','mkdir','rename','delete','read','write','upload','download'],true)))throw new RuntimeException('Invalid file command.');
 $releaseId=in_array($action,['upload','restore'],true)?rp_id((string)($d['releaseId']??'')):'';
 $package='';if(in_array($action,['upload','review'],true)){
  $pub=tf_read($root.'/storage/rp/publish-state.json');$lines=@file($root.'/storage/rp/build-state.txt',FILE_IGNORE_NEW_LINES)?:[];$token='';foreach($lines as $l)if(str_starts_with($l,'buildToken='))$token=trim(substr($l,11));if($token==='')$token=(string)@filemtime($root.'/storage/rp/build-state.txt');
  if(!twf_build_signature_current($lines,$engine,(string)($projectConfig['theme']??'default')))throw new RuntimeException('Build again before reviewing or uploading this website.');
  if(($lines[0]??'')!=='success'||($pub['status']??'')!=='success'||($pub['buildToken']??'')!==$token)throw new RuntimeException('Create a Publish Package for the current successful build first.');
  $package=realpath((string)($pub['packageRoot']??''))?:'';$allowed=realpath($root.'/storage/deployment/packages');if(!$allowed||!str_starts_with($package,$allowed.DIRECTORY_SEPARATOR))throw new RuntimeException('Publish package is outside this project.');
  $items=tf_plan($package,$s);foreach($items as $i)if($i['relative']==='public/_bwp/forms/runtime-path.php'&&$s['deploymentRoot']==='')throw new RuntimeException('This package needs the absolute server filesystem deployment root for forms.');
 }
 $password=(string)($d['password']??'');if($password===''&&$s['keyPath']==='')throw new RuntimeException('Enter your password for this session, or choose an SSH key file.');
 if($action==='test')@unlink($dir.'/verified-settings.json');$jobid=bin2hex(random_bytes(12));$jobdir=$dir.'/jobs/'.$jobid;mkdir($jobdir,0700,true);
 tf_write($jobdir.'/job.json',['settings'=>$s,'password'=>$password,'operation'=>$action,'package'=>$package,'command'=>$command,'releaseId'=>$releaseId,'refreshPath'=>!empty($d['refreshPath'])?tf_path((string)$d['refreshPath']):'']);
 if($action==='files')tf_write($jobdir.'/command.json',$command);
 tf_write($jobdir.'/state.json',['jobId'=>$jobid,'releaseId'=>$releaseId,'status'=>'running','operation'=>$action,'package'=>$package,'message'=>'Starting connection…','updatedAt'=>time(),'done'=>0,'total'=>0,'bytesDone'=>0,'bytesTotal'=>0]);tf_write($dir.'/active.json',['id'=>$jobid]);
 $php=PHP_OS_FAMILY==='Windows'?$engine.'/runtime/php/php.exe':PHP_BINARY;$worker=__DIR__.'/transfer-worker.php';
 if(PHP_OS_FAMILY==='Windows'){
  $q=fn($v)=>'"'.str_replace(['%','"'],['%%','""'],$v).'"';$launcher=$jobdir.'/start.cmd';
  file_put_contents($launcher,"@echo off\r\nset \"PHPRC=\"\r\nset \"PHP_INI_SCAN_DIR=\"\r\n".$q($php).' '.$q($worker).' '.$q($jobdir)." >NUL 2>&1\r\n");
  $env=getenv();$env['PATH']=$engine.'\\runtime\\php;'.getenv('SystemRoot').'\\System32;'.getenv('SystemRoot');$env['PHPRC']='';$env['PHP_INI_SCAN_DIR']='';
  $cmd='cmd.exe /d /c start "" /b cmd.exe /d /c "'.str_replace('"','""',$launcher).'"';$p=proc_open($cmd,[0=>['file','NUL','r'],1=>['file','NUL','a'],2=>['file','NUL','a']],$pipes,$engine,$env);if(!is_resource($p))throw new RuntimeException('Could not start transfer worker.');proc_close($p);
 }else {exec(escapeshellarg($php).' '.escapeshellarg($worker).' '.escapeshellarg($jobdir).' >/dev/null 2>&1 &');}
 tf_reply(['ok'=>true,'message'=>$action==='test'?'Connection test started.':($action==='review'?'Checking changes and saving backups…':($action==='restore'?'Restore started.':'Transfer started.'))]);
}catch(Throwable $e){if(isset($jobdir)&&is_file($jobdir.'/job.json')){@unlink($jobdir.'/job.json');tf_write($jobdir.'/state.json',['status'=>'failed','message'=>'Could not start transfer worker.','updatedAt'=>time()]);}tf_reply(['ok'=>false,'error'=>$e->getMessage()],400);}
