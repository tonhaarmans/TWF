<?php
declare(strict_types=1);
function tf_read(string $f): array { $v=json_decode((string)@file_get_contents($f),true);return is_array($v)?$v:[]; }
function tf_write(string $f,array $v): void {
 $dir=dirname($f);
 if(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir))throw new RuntimeException('Could not create transfer state folder.');
 $json=json_encode($v,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
 $tmp=$f.'.tmp-'.bin2hex(random_bytes(12));
 $written=@file_put_contents($tmp,$json,LOCK_EX);
 if($written!==strlen($json))throw new RuntimeException('Could not write complete transfer state. Existing state retained.');
 @chmod($tmp,0600);
 // Windows readers or antivirus may temporarily prevent replacement. Never unlink the committed state.
 for($attempt=0;$attempt<12;$attempt++){
  if(@rename($tmp,$f)){@chmod($f,0600);return;}
  if($attempt<11)usleep(min(500000,50000*(1+$attempt)));
 }
 // Retain the candidate for diagnosis; never publish further after an uncommitted state.
 throw new RuntimeException('Could not replace transfer state after retries. Existing state and temporary candidate retained.');
}
function tf_path(string $s): string { $s=rtrim(trim($s),'/');if($s==='')return '/';if($s[0]!=='/'||preg_match('~[\\\\\r\n\x00]|(?:^|/)\.\.?(/|$)~',$s))throw new RuntimeException('Remote folders must be absolute paths without dot segments.');return $s; }
function tf_settings(array $d): array {
 $proto=(string)($d['protocol']??'ftps');if(!in_array($proto,['ftps','ftps-implicit','sftp'],true))throw new RuntimeException('Choose FTPS or SFTP.');
 $host=trim((string)($d['host']??''));if(!preg_match('/^[a-zA-Z0-9.-]+$/D',$host)||str_contains($host,'..'))throw new RuntimeException('Enter a hostname or IPv4 address without a URL or folder.');
 $port=filter_var($d['port']??0,FILTER_VALIDATE_INT);if(!$port||$port<1||$port>65535)throw new RuntimeException('Port must be between 1 and 65535.');
 $user=(string)($d['username']??'');if(trim($user)===''||preg_match('/[\r\n\x00]/',$user))throw new RuntimeException('Enter a valid username.');
 if(trim((string)($d['publicPath']??''))==='')throw new RuntimeException('Enter the public web folder.');$pub=tf_path((string)($d['publicPath']??''));$private=trim((string)($d['privatePath']??''));$private=$private!==''?tf_path($private):'';
 if($private!==''&&($pub==='/'||$private===$pub||str_starts_with($private,$pub.'/')))throw new RuntimeException('The private folder must be outside the public folder.');
 $deploy=trim((string)($d['deploymentRoot']??''));if($deploy!==''&&($deploy[0]!=='/'||preg_match('/[\r\n\x00]/',$deploy)))throw new RuntimeException('Deployment root must be an absolute server filesystem path.');
 $fp=trim((string)($d['fingerprint']??''));if($fp!==''&&!preg_match('/^SHA256:[A-Za-z0-9+\/]{43}$/D',$fp))throw new RuntimeException('Use an SSH fingerprint in SHA256:… format.');
 return ['protocol'=>$proto,'host'=>$host,'port'=>$port,'username'=>$user,'publicPath'=>$pub,'privatePath'=>$private,'deploymentRoot'=>trim((string)($d['deploymentRoot']??'')),'fingerprint'=>$fp,'keyPath'=>trim((string)($d['keyPath']??''))];
}
function tf_cancel(string $dir): void { if(is_file($dir.'/cancel'))throw new RuntimeException('Transfer cancelled. Files already uploaded remain on the server.'); }
function tf_autoload(): void {
 spl_autoload_register(function($c){$maps=['phpseclib3\\'=>__DIR__.'/transfer-vendor/phpseclib/phpseclib/','ParagonIE\\ConstantTime\\'=>__DIR__.'/transfer-vendor/constant_time_encoding/src/'];foreach($maps as $p=>$dir)if(str_starts_with($c,$p)){$f=$dir.str_replace('\\','/',substr($c,strlen($p))).'.php';if(is_file($f))require $f;}});
 $boot=__DIR__.'/transfer-vendor/phpseclib/phpseclib/bootstrap.php';if(is_file($boot))require_once $boot;
}
function tf_fingerprint(string $key): string { $parts=explode(' ',$key);if(count($parts)<2)throw new RuntimeException('Invalid SSH host key.');return 'SHA256:'.rtrim(base64_encode(hash('sha256',base64_decode($parts[1],true),true)),'='); }
final class TfHostKeyException extends RuntimeException {
 public function __construct(public string $host,public int $port,public string $fingerprint,public string $expected='') {
  parent::__construct($expected===''?'This is your first connection to this server. Confirm that you trust it to continue.':'The server identity has changed. Connection blocked; no password or files were sent. Contact your hosting provider before reconnecting.');
 }
}
function tf_host_id(array $s): string {return hash('sha256',strtolower($s['host']).':'.$s['port']);}
function tf_trusted_host(string $engine,array $s): array {return tf_read($engine.'/storage/transfer/hosts/'.tf_host_id($s).'.json');}
function tf_store_trust(string $engine,array $s,string $fingerprint): void {
 $dir=$engine.'/storage/transfer/hosts';if(!is_dir($dir))mkdir($dir,0700,true);
 $f=$dir.'/'.tf_host_id($s).'.json';$lock=fopen($f.'.lock','c');flock($lock,LOCK_EX);
 try {$old=tf_read($f);if(!empty($old['fingerprint'])&&!hash_equals($old['fingerprint'],$fingerprint))throw new RuntimeException('This server already has a different trusted identity. Connection blocked.');tf_write($f,['host'=>strtolower($s['host']),'port'=>$s['port'],'fingerprint'=>$fingerprint,'trustedAt'=>date(DATE_ATOM)]);}finally{flock($lock,LOCK_UN);fclose($lock);}
}
function tf_sftp(array $s,string $password): object {
 tf_autoload();$c=new \phpseclib3\Net\SFTP($s['host'],$s['port'],20);$key=$c->getServerPublicHostKey();if(!$key)throw new RuntimeException('The SSH server did not provide a host key.');$fp=tf_fingerprint($key);
 if($s['fingerprint']===''||!hash_equals($s['fingerprint'],$fp)){$c->disconnect();throw new TfHostKeyException($s['host'],(int)$s['port'],$fp,$s['fingerprint']);}
 $auth=$password;if($s['keyPath']!==''){$text=@file_get_contents($s['keyPath']);if($text===false)throw new RuntimeException('Cannot read the SSH private key file.');$auth=\phpseclib3\Crypt\PublicKeyLoader::load($text,$password!==''?$password:false);}
 if(!$c->login($s['username'],$auth))throw new RuntimeException('SFTP login failed. Check the username and password or SSH key.');return $c;
}
function tf_curl(array $s,string $password,string $path,string $dir,?string $file=null,array $quotes=[],?callable $progress=null,array $extra=[]): string {
 $exe=PHP_OS_FAMILY==='Windows'?getenv('SystemRoot').'\\System32\\curl.exe':'curl';
 $url=($s['protocol']==='ftps-implicit'?'ftps':'ftp').'://'.$s['host'].':'.$s['port'].'/'.implode('/',array_map('rawurlencode',explode('/', $path)));
 $escape=fn($v)=>str_replace(['\\','"',"\n","\r"],['\\\\','\\"','\\n','\\r'],$v);
 $config='user = "'.$escape($s['username'].':'.$password).'"'."\n";
 $cmd=[$exe,'--config','-','--show-error','--ssl-reqd','--connect-timeout','20','--max-time',(string)($extra['maxTime']??1800),'--url',$url];
 if($file===null){$cmd[]='--silent';if(!isset($extra['download'])&&!isset($extra['request']))$cmd[]='--list-only';}else{$cmd[]='--progress-bar';array_push($cmd,'--ftp-create-dirs','--upload-file',$file);foreach($quotes as $q)array_push($cmd,'--quote',$q);}
 if(isset($extra['request']))array_push($cmd,'--request',(string)$extra['request']);if(isset($extra['download']))array_push($cmd,'--output',(string)$extra['download']);if(isset($extra['maxBytes']))array_push($cmd,'--max-filesize',(string)$extra['maxBytes']);foreach($extra['commands']??[] as $q)array_push($cmd,'--quote',$q);
 $p=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,null,['bypass_shell'=>true]);if(!is_resource($p))throw new RuntimeException('Could not start the FTPS client.');
 fwrite($pipes[0],$config);fclose($pipes[0]);stream_set_blocking($pipes[1],false);stream_set_blocking($pipes[2],false);$out='';$err='';$exit=-1;
 try {do {$out.=stream_get_contents($pipes[1]);$err.=stream_get_contents($pipes[2]);if($progress&&$file!==null&&preg_match_all('/(\d+(?:\.\d+)?)%/',$err,$matches)){$progress((int)(filesize($file)*(float)end($matches[1])/100));$err=substr($err,-8192);}elseif($progress&&isset($extra['download'])){clearstatcache(true,$extra['download']);$n=@filesize($extra['download']);if($n!==false)$progress($n);}tf_cancel($dir);$st=proc_get_status($p);if(!$st['running']){$exit=$st['exitcode'];break;}usleep(100000);}while(true);$out.=stream_get_contents($pipes[1]);$err.=stream_get_contents($pipes[2]);}
 catch(Throwable $e){proc_terminate($p);throw $e;}finally{fclose($pipes[1]);fclose($pipes[2]);$close=proc_close($p);if($exit<0)$exit=$close;}
 if($exit!==0){$err=$password!==''?str_replace($password,'[redacted]',$err):$err;throw new RuntimeException('FTPS failed ('.$exit.'): '.trim($err));}return $out;
}
function tf_plan(string $package,array $s): array {
 $items=[];$pub=$package.'/UPLOAD-PUBLIC-CONTENTS';$priv=$package.'/UPLOAD-PRIVATE-OUTSIDE-WEBROOT';if(!is_dir($pub))throw new RuntimeException('Public upload files are missing.');
 foreach([[$priv,$s['privatePath'],'private'],[$pub,$s['publicPath'],'public']] as [$src,$dest,$kind]) {
 if(!is_dir($src))continue;
 foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src,FilesystemIterator::SKIP_DOTS)) as $f){if($f->isLink())throw new RuntimeException('Upload packages may not contain symbolic links.');if(!$f->isFile())continue;if($dest==='')throw new RuntimeException('This package contains private files. Set a private folder outside the public web folder.');$rel=str_replace('\\','/',substr($f->getPathname(),strlen($src)+1));if(preg_match('/[\r\n\x00]/',$rel))throw new RuntimeException('A filename contains unsupported characters.');$items[]=['local'=>$f->getPathname(),'remote'=>rtrim($dest,'/').'/'.$rel,'relative'=>$kind.'/'.$rel,'bytes'=>$f->getSize()];}
 }
 if(!$items)throw new RuntimeException('The package has no upload files.');
 $sum=$package.'/SHA256SUMS.txt';if(!is_file($sum))throw new RuntimeException('Package checksums are missing.');$checks=[];foreach(file($sum,FILE_IGNORE_NEW_LINES) as $line)if(preg_match('/^([a-f0-9]{64})\s+\*?(.+)$/',$line,$m))$checks[$m[2]]=$m[1];
 foreach($items as $i){$rel=str_replace('\\','/',substr($i['local'],strlen($package)+1));if(!isset($checks[$rel])||!hash_equals($checks[$rel],hash_file('sha256',$i['local'])))throw new RuntimeException('Package checksum failed: '.$i['relative']);}
 return $items;
}

function tf_sftp_replace(object $c,string $temp,string $remote): void {
 try {if($c->posix_rename($temp,$remote))return;}catch(\RuntimeException $e){if(!str_contains($e->getMessage(),"Extension 'posix-rename@openssh.com' is not supported"))throw $e;}
 if(!$c->file_exists($remote)){if($c->rename($temp,$remote))return;throw new RuntimeException('Cannot activate uploaded file: '.$remote);}
 $backup=$temp.'.previous';if(!$c->rename($remote,$backup))throw new RuntimeException('Cannot preserve the existing remote file: '.$remote);
 if(!$c->rename($temp,$remote)){$c->rename($backup,$remote);throw new RuntimeException('Cannot replace remote file: '.$remote);}
 $c->delete($backup);
}
