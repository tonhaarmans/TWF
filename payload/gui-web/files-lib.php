<?php
declare(strict_types=1);
const TLF_EDIT_LIMIT=2097152;
// Hosting paths always use POSIX separators, including on Windows.
function ff_remote_parent(string $path): string {$path=rtrim(str_replace('\\','/',$path),'/');$slash=strrpos($path,'/');return $slash===false||$slash===0?'/':substr($path,0,$slash);}

function ff_name(string $s): string {if($s===''||$s==='.'||$s==='..'||preg_match('~[/\\\\\r\n\x00]~',$s))throw new RuntimeException('Use a filename without slashes or line breaks.');return $s;}
function ff_remote(string $parent,string $name): string {return rtrim(tf_path($parent),'/').'/'.ff_name($name);}
function ff_local(string $path,bool $directory=false): string {if(preg_match('/[\x00\r\n]/',$path))throw new RuntimeException('Invalid local path.');$real=realpath($path);if($real===false||($directory&&!is_dir($real)))throw new RuntimeException('Local '.($directory?'folder':'path').' not found: '.$path);return $real;}
function ff_local_item(string $dir,string $name): string {$path=ff_local($dir,true).DIRECTORY_SEPARATOR.ff_name($name);if(is_link($path))throw new RuntimeException('Symbolic links cannot be transferred or edited.');return $path;}
function ff_row(string $name,string $type,int $bytes,int $mtime): array {return ['name'=>$name,'type'=>$type,'size'=>$bytes,'mtime'=>$mtime];}
function ff_sort(array $rows): array {usort($rows,fn($a,$b)=>($a['type']==='dir'?0:1)<=>($b['type']==='dir'?0:1)?:strnatcasecmp($a['name'],$b['name']));return $rows;}
function ff_list_local(string $path): array {$path=ff_local($path,true);$rows=[];foreach(new DirectoryIterator($path) as $f){if($f->isDot())continue;$rows[]=ff_row($f->getFilename(),$f->isLink()?'link':($f->isDir()?'dir':'file'),$f->isFile()?$f->getSize():0,$f->getMTime());}return ['side'=>'local','path'=>$path,'parent'=>dirname($path),'rows'=>ff_sort($rows)];}
function ff_text(string $text): string {if(strlen($text)>TLF_EDIT_LIMIT)throw new RuntimeException('The text editor supports files up to 2 MB.');if(str_contains($text,"\0")||!preg_match('//u',$text))throw new RuntimeException('This is a binary file or is not UTF-8 text. Download it to edit with another program.');return $text;}
function ff_text_result(string $text,string $path,string $side): array {ff_text($text);return ['side'=>$side,'path'=>$path,'text'=>$text,'sha256'=>hash('sha256',$text),'newline'=>str_contains($text,"\r\n")?'crlf':'lf'];}
function ff_changed(string $old,string $hash): void {if($hash===''||!hash_equals(hash('sha256',$old),$hash))throw new RuntimeException('The file changed since you opened it. Reopen it before saving to avoid overwriting another change.');}
function ff_save_text(array $c): string {$text=ff_text((string)($c['text']??''));if(($c['newline']??'lf')==='crlf')$text=str_replace("\n","\r\n",str_replace("\r\n","\n",$text));return $text;}
function ff_remove_local(string $path): void {if(is_link($path)||is_file($path)){if(!unlink($path))throw new RuntimeException('Cannot delete local file: '.$path);return;}if(!is_dir($path))throw new RuntimeException('Local item no longer exists.');foreach(new DirectoryIterator($path) as $f)if(!$f->isDot())ff_remove_local($f->getPathname());if(!rmdir($path))throw new RuntimeException('Cannot delete local folder: '.$path);}
function ff_local_action(array $c,string $root,string $engine): array {
 $op=(string)($c['op']??'list');$path=(string)($c['path']??'');
 if($op==='list'){$pub=tf_read($root.'/storage/rp/publish-state.json');if($path===''){$candidates=[(string)($pub['packageRoot']??'').'/UPLOAD-PUBLIC-CONTENTS',$root.'/dist/deploy/public',$root.'/dist',$root];foreach($candidates as $candidate)if(is_dir($candidate)){$path=$candidate;break;}}$r=ff_list_local($path);$r['bookmarks']=['Project folder'=>$root,'Materials archive (@materials)'=>$root.'/@materials','Built website'=>$root.'/dist/deploy/public','TLF folder'=>$engine];if(!empty($pub['packageRoot']))$r['bookmarks']['Publish package']=$pub['packageRoot'].'/UPLOAD-PUBLIC-CONTENTS';return $r;}
 $path=ff_local($path,true);
 if($op==='mkdir'){$target=$path.DIRECTORY_SEPARATOR.ff_name((string)($c['name']??''));if(file_exists($target)||!mkdir($target,0755))throw new RuntimeException('Cannot create local folder; it may already exist.');}
 elseif($op==='rename'){$old=ff_local_item($path,(string)($c['name']??''));$new=$path.DIRECTORY_SEPARATOR.ff_name((string)($c['newName']??''));if(file_exists($new)||!rename($old,$new))throw new RuntimeException('Cannot rename local item; the destination may already exist.');}
 elseif($op==='delete'){foreach($c['names']??[] as $name)ff_remove_local(ff_local_item($path,(string)$name));}
 elseif($op==='read'){$file=ff_local_item($path,(string)($c['name']??''));if(!is_file($file)||filesize($file)>TLF_EDIT_LIMIT)throw new RuntimeException('Choose a text file up to 2 MB.');$text=file_get_contents($file);if($text===false)throw new RuntimeException('Cannot read local file.');return ff_text_result($text,$file,'local');}
 elseif($op==='write'){$file=ff_local_item($path,(string)($c['name']??''));if(!is_file($file)||filesize($file)>TLF_EDIT_LIMIT)throw new RuntimeException('Choose a text file up to 2 MB.');$old=file_get_contents($file);if($old===false)throw new RuntimeException('Cannot read local file.');ff_changed($old,(string)($c['sha256']??''));$tmp=$file.'.tlf-edit-'.bin2hex(random_bytes(8));if(file_put_contents($tmp,ff_save_text($c),LOCK_EX)===false)throw new RuntimeException('Cannot save local file.');@chmod($tmp,fileperms($file)&0777);if(!rename($tmp,$file)){@unlink($tmp);throw new RuntimeException('Cannot replace local file.');}}
 else throw new RuntimeException('Unknown local file action.');return ff_list_local($path);
}
function ff_ftp_rows(string $raw): array {
 $rows=[];foreach(preg_split('/\r?\n/',$raw) as $line){if(trim($line)==='')continue;$facts=[];$name='';$type='file';$bytes=0;$mtime=0;
 if(preg_match('/^((?:[A-Za-z0-9.]+=[^;]*;)+) (.+)$/',$line,$m)){foreach(explode(';',$m[1]) as $fact){if(!str_contains($fact,'='))continue;[$k,$v]=explode('=',$fact,2);$facts[strtolower($k)]=$v;} $name=$m[2];$t=strtolower($facts['type']??'file');if(in_array($t,['cdir','pdir'],true))continue;$type=$t==='dir'?'dir':(str_contains($t,'slink')?'link':'file');$bytes=(int)($facts['size']??0);$stamp=$facts['modify']??'';if(preg_match('/^\d{14}/',$stamp)){$dt=DateTimeImmutable::createFromFormat('!YmdHis',substr($stamp,0,14),new DateTimeZone('UTC'));$mtime=$dt?$dt->getTimestamp():0;}$facts=[];}
 elseif(preg_match('/^([dl-])[rwxstST-]{9}\s+\d+\s+\S+\s+\S+\s+(\d+)\s+([A-Za-z]{3}\s+\d{1,2}\s+[\d:]{4,5})\s+(.+)$/',$line,$m)){$type=$m[1]==='d'?'dir':($m[1]==='l'?'link':'file');$bytes=(int)$m[2];$name=$type==='link'?explode(' -> ',$m[4])[0]:$m[4];$mtime=strtotime($m[3])?:0;}
 elseif(preg_match('/^(\d{2}-\d{2}-\d{2,4})\s+(\d{2}:\d{2}[AP]M)\s+(<DIR>|\d+)\s+(.+)$/i',$line,$m)){$type=strtoupper($m[3])==='<DIR>'?'dir':'file';$bytes=$type==='file'?(int)$m[3]:0;$name=$m[4];$mtime=strtotime($m[1].' '.$m[2])?:0;}
 else throw new RuntimeException('The FTPS server returned an unsupported folder listing. Use SFTP or your external file-transfer client.');
 if($name==='.'||$name==='..')continue;ff_name($name);$rows[]=ff_row($name,$type,$bytes,$mtime);
 }return ff_sort($rows);
}
final class TlfRemoteFiles {
 private ?object $sftp=null;
 public function __construct(private array $settings,private string $password,private string $jobdir,private bool $cleanupMode=false){if($settings['protocol']==='sftp')$this->sftp=tf_sftp($settings,$password);}
 public function listing(string $path): array {
  $path=tf_path($path);tf_cancel($this->jobdir);
  if($this->sftp){$raw=$this->sftp->rawlist($path);if($raw===false)throw new RuntimeException('Cannot open remote folder: '.$path);$rows=[];foreach($raw as $name=>$item){if($name==='.'||$name==='..')continue;ff_name((string)$name);$type=($item['type']??0)===2?'dir':(($item['type']??0)===3?'link':'file');$rows[]=ff_row((string)$name,$type,(int)($item['size']??0),(int)($item['mtime']??0));}return ff_sort($rows);}
  try {$raw=tf_curl($this->settings,$this->password,rtrim($path,'/').'/', $this->jobdir,null,[],null,['request'=>'MLSD','maxTime'=>$this->cleanupMode?30:1800]);}
  catch(RuntimeException $e){if(str_contains($e->getMessage(),'FTPS failed (21)')||str_contains($e->getMessage(),'500')||str_contains($e->getMessage(),'502'))$raw=tf_curl($this->settings,$this->password,rtrim($path,'/').'/', $this->jobdir,null,[],null,['request'=>'LIST','maxTime'=>$this->cleanupMode?30:1800]);else throw $e;}
  return ff_ftp_rows($raw);
 }
 public function info(string $path): ?array {$path=tf_path($path);if($path==='/')return ff_row('/','dir',0,0);if($this->sftp){$row=$this->sftp->lstat($path);if($row===false)return null;return ff_row(basename($path),($row['type']??0)===2?'dir':(($row['type']??0)===3?'link':'file'),(int)($row['size']??0),(int)($row['mtime']??0));}foreach($this->listing(ff_remote_parent($path)) as $row)if($row['name']===basename($path))return $row;return null;}
 public function mkdir(string $path): void {
  $path=tf_path($path);if($path==='/')return;$info=$this->info($path);if($info){if($info['type']!=='dir')throw new RuntimeException('Remote folder name is already used by a file: '.$path);return;}
  if($this->sftp){if(!$this->sftp->mkdir($path,0755,true))throw new RuntimeException('Cannot create remote folder: '.$path);}
  else tf_curl($this->settings,$this->password,rtrim(ff_remote_parent($path),'/').'/', $this->jobdir,null,[],null,['commands'=>['MKD '.$path]]);
 }
 public function rename(string $from,string $to): void {if($this->info($to))throw new RuntimeException('The remote destination already exists: '.$to);if($this->sftp){if(!$this->sftp->rename($from,$to))throw new RuntimeException('Cannot rename remote item.');}else tf_curl($this->settings,$this->password,rtrim(ff_remote_parent($from),'/').'/', $this->jobdir,null,[],null,['commands'=>['RNFR '.$from,'RNTO '.$to]]);}
 // Exclusive creation: only a successful MKD establishes Publish ownership.
 public function createPublishFolder(string $path): void {
  $path=tf_path($path);tf_cancel($this->jobdir);
  if($this->sftp){if(!$this->sftp->mkdir($path,0755,false))throw new RuntimeException('Cannot create Publish folder: '.$path);}
  else tf_curl($this->settings,$this->password,rtrim(ff_remote_parent($path),'/').'/', $this->jobdir,null,[],null,['commands'=>['MKD '.$path]]);
 }
 // Never recurse here: the server refuses RMD if a file arrived after listing.
 public function removeEmptyPublishFolder(string $path): void {
  $path=tf_path($path);tf_cancel($this->jobdir);
  if($path==='/')throw new RuntimeException('Cannot remove the server root.');
  if($this->sftp){if(!$this->sftp->rmdir($path))throw new RuntimeException('Cannot remove empty Publish folder: '.$path);}
  else tf_curl($this->settings,$this->password,rtrim(ff_remote_parent($path),'/').'/', $this->jobdir,null,[],null,['commands'=>['RMD '.$path]]);
 }
 public function remove(string $path,int &$count): void {tf_cancel($this->jobdir);if(++$count>20000)throw new RuntimeException('Too many items for one delete operation.');$info=$this->info($path);if(!$info)throw new RuntimeException('Remote item no longer exists: '.$path);
  if($info['type']==='dir'){foreach($this->listing($path) as $row)$this->remove(ff_remote($path,$row['name']),$count);if($this->sftp){if(!$this->sftp->rmdir($path))throw new RuntimeException('Cannot delete remote folder: '.$path);}else tf_curl($this->settings,$this->password,rtrim(ff_remote_parent($path),'/').'/', $this->jobdir,null,[],null,['commands'=>['RMD '.$path]]);}
  elseif($this->sftp){if(!$this->sftp->delete($path,false))throw new RuntimeException('Cannot delete remote file: '.$path);}else tf_curl($this->settings,$this->password,rtrim(ff_remote_parent($path),'/').'/', $this->jobdir,null,[],null,['commands'=>['DELE '.$path]]);
 }
 public function get(string $remote,string $local,?callable $progress=null,?int $limit=null): void {tf_cancel($this->jobdir);if($this->sftp){if(!$this->sftp->get($remote,$local,0,-1,$progress))throw new RuntimeException('Cannot download remote file: '.$remote);}else tf_curl($this->settings,$this->password,$remote,$this->jobdir,null,[],$progress,array_filter(['download'=>$local,'maxBytes'=>$limit],fn($v)=>$v!==null));if($limit!==null&&filesize($local)>$limit)throw new RuntimeException('The text editor supports files up to 2 MB.');}
 public function read(string $path): string {$info=$this->info($path);if(!$info||$info['type']!=='file'||$info['size']>TLF_EDIT_LIMIT)throw new RuntimeException('Choose a regular text file up to 2 MB.');$local=$this->jobdir.'/remote-edit.txt';try{$this->get($path,$local,null,TLF_EDIT_LIMIT);$text=file_get_contents($local);if($text===false)throw new RuntimeException('Cannot read downloaded text.');return ff_text($text);}finally{@unlink($local);}}
 // Remove only this attempt's staging file, not the live destination or a replacement backup.
 private function cleanupUploadPart(string $temp): void {
  // A cancelled SFTP callback can leave unread replies. Close the old channel first.
  try{$this->disconnect();}finally{$this->sftp=null;}
  $cleanupDir=$this->jobdir.'/cleanup-'.bin2hex(random_bytes(8));
  if(!mkdir($cleanupDir,0700))throw new RuntimeException('Cannot create cleanup context.');
  $clean=null;
  try {
   $clean=new self($this->settings,$this->password,$cleanupDir,true);
   // Exact filename only; never recurse, never remove the live file.
   $row=$clean->info($temp);
   if($row){if($row['type']!=='file')throw new RuntimeException('Staging path is not a regular file.');$clean->removeUploadPart($temp);}
   if($clean->info($temp))throw new RuntimeException('Staging file still exists.');
  }finally{if($clean)$clean->disconnect();@rmdir($cleanupDir);}
 }
 private function removeUploadPart(string $temp): void {
  if($this->sftp){if(!$this->sftp->delete($temp,false))throw new RuntimeException('Cannot delete staging file.');}
  else tf_curl($this->settings,$this->password,rtrim(ff_remote_parent($temp),'/').'/', $this->jobdir,null,[],null,['commands'=>['DELE '.$temp],'maxTime'=>30]);
 }
 public function put(string $local,string $remote,?callable $progress=null): void {
  $temp=$remote.'.tlf-'.basename($this->jobdir).'-'.bin2hex(random_bytes(8)).'.part';tf_cancel($this->jobdir);
  try {
   if($this->sftp){if(!$this->sftp->put($temp,$local,\phpseclib3\Net\SFTP::SOURCE_LOCAL_FILE,-1,-1,$progress))throw new RuntimeException('Cannot upload file: '.$remote);if($this->sftp->filesize($temp)!==filesize($local))throw new RuntimeException('Remote size verification failed: '.$remote);tf_cancel($this->jobdir);tf_sftp_replace($this->sftp,$temp,$remote);}
   else tf_curl($this->settings,$this->password,$temp,$this->jobdir,$local,['-RNFR '.$temp,'-RNTO '.$remote],$progress);
  }catch(Throwable $e){
   try{$this->cleanupUploadPart($temp);}
   catch(Throwable $cleanup){throw new RuntimeException($e->getMessage().' Temporary upload could not be removed or verified: '.$temp.'. Refresh the server folder and remove this staging file only if present.',0,$e);}
   throw $e;
  }
 }
 public function disconnect(): void {if($this->sftp)$this->sftp->disconnect();}
}
// Reject private directory components before any remote mutation.
function ff_private_path(string $path): bool {foreach(preg_split('~[\\\\/]+~',$path) as $part)if(str_starts_with($part,'@'))return true;return false;}
function ff_upload_plan(string $local,array $names,string $remote,string $jobdir): array {
 $local=ff_local($local,true);if(ff_private_path($local)||ff_private_path($remote))throw new RuntimeException("Private @ folders cannot be uploaded.");$plan=[];$walk=function($from,$to)use(&$walk,&$plan,$jobdir){tf_cancel($jobdir);if(ff_private_path(dirname($from))||ff_private_path(dirname($to))||(is_dir($from)&&ff_private_path($from)))throw new RuntimeException("Private @ folders cannot be uploaded. Select public files only.");if(count($plan)>=20000)throw new RuntimeException('Select fewer files (maximum 20,000 items).');if(is_link($from))throw new RuntimeException('Symbolic links cannot be transferred.');if(is_dir($from)){$plan[]=['type'=>'dir','local'=>$from,'remote'=>$to,'size'=>0];foreach(new DirectoryIterator($from) as $f)if(!$f->isDot())$walk($f->getPathname(),ff_remote($to,$f->getFilename()));}elseif(is_file($from))$plan[]=['type'=>'file','local'=>$from,'remote'=>$to,'size'=>filesize($from)];else throw new RuntimeException('Local item no longer exists: '.$from);};
 foreach($names as $name)$walk(ff_local_item($local,(string)$name),ff_remote($remote,(string)$name));return $plan;
}
function ff_download_plan(TlfRemoteFiles $remote,string $path,array $names,string $local,string $jobdir): array {
 $local=ff_local($local,true);$plan=[];$walk=function($from,$to)use(&$walk,&$plan,$remote,$jobdir){tf_cancel($jobdir);if(count($plan)>=20000)throw new RuntimeException('Select fewer files (maximum 20,000 items).');$info=$remote->info($from);if(!$info||$info['type']==='link')throw new RuntimeException('Missing remote file or symbolic link: '.$from);if(is_link($to))throw new RuntimeException('Local symbolic links cannot be replaced.');$plan[]=['type'=>$info['type'],'local'=>$to,'remote'=>$from,'size'=>$info['size'],'mtime'=>$info['mtime']];if($info['type']==='dir')foreach($remote->listing($from) as $row)$walk(ff_remote($from,$row['name']),$to.DIRECTORY_SEPARATOR.ff_name($row['name']));};
 foreach($names as $name)$walk(ff_remote($path,(string)$name),$local.DIRECTORY_SEPARATOR.ff_name((string)$name));return $plan;
}
function ff_remote_action(array $c,array $s,string $password,string $dir,array &$state,callable $save): array {
 $op=(string)($c['op']??'list');$path=tf_path((string)($c['path']??$s['publicPath']));$r=new TlfRemoteFiles($s,$password,$dir);
 try {
  if($op==='list')return ['side'=>'remote','path'=>$path,'parent'=>ff_remote_parent($path),'rows'=>$r->listing($path)];
  if($op==='mkdir')$r->mkdir(ff_remote($path,(string)($c['name']??'')));
  elseif($op==='rename')$r->rename(ff_remote($path,(string)($c['name']??'')),ff_remote($path,(string)($c['newName']??'')));
  elseif($op==='delete'){$count=0;foreach($c['names']??[] as $name)$r->remove(ff_remote($path,(string)$name),$count);}
  elseif($op==='read')return ff_text_result($r->read(ff_remote($path,(string)($c['name']??''))),ff_remote($path,(string)$c['name']),'remote');
  elseif($op==='write'){$file=ff_remote($path,(string)($c['name']??''));$old=$r->read($file);ff_changed($old,(string)($c['sha256']??''));$local=$dir.'/edited-text.txt';file_put_contents($local,ff_save_text($c));try{$r->put($local,$file);}finally{@unlink($local);}}
  elseif(in_array($op,['upload','download'],true)){
   $names=$c['names']??[];if(!$names)throw new RuntimeException('Select at least one file or folder.');$local=ff_local((string)($c['localPath']??''),true);$upload=$op==='upload';$plan=$upload?ff_upload_plan($local,$names,$path,$dir):ff_download_plan($r,$path,$names,$local,$dir);$overwrite=!empty($c['overwrite']);
   foreach($plan as $i){tf_cancel($dir);if($i['type']==='dir'){if($upload)$r->mkdir($i['remote']);elseif(!is_dir($i['local'])&&!mkdir($i['local'],0755,true))throw new RuntimeException('Cannot create local folder: '.$i['local']);}
    elseif($upload){$existing=$r->info($i['remote']);if($existing&&($existing['type']!=='file'||!$overwrite))throw new RuntimeException('Remote destination exists: '.$i['remote'].'. Allow replacement or choose another folder.');}
    elseif(file_exists($i['local'])&&(!is_file($i['local'])||!$overwrite))throw new RuntimeException('Local destination exists: '.$i['local'].'. Allow replacement or choose another folder.');
   }
   $files=array_values(array_filter($plan,fn($i)=>$i['type']==='file'));$state['total']=count($files);$state['bytesTotal']=array_sum(array_column($files,'size'));$state['phase']='transfer';$state['transferStartedAt']=date(DATE_ATOM);$save();
   foreach($files as $i){tf_cancel($dir);$state['file']=$upload?$i['remote']:$i['local'];$state['message']=($upload?'Uploading ':'Downloading ').basename($state['file']);$base=$state['bytesDone'];$size=$i['size'];$state['fileBytesTotal']=$size;$state['fileBytesDone']=0;$last=0;$progress=function($n)use(&$state,$save,$base,&$last,$dir,$size){tf_cancel($dir);if(microtime(true)-$last>.3){$state['fileBytesDone']=min($size,max(0,(int)$n));$state['bytesDone']=$base+$state['fileBytesDone'];$save();$last=microtime(true);}};$save();
    if($upload)$r->put($i['local'],$i['remote'],$progress);else{$tmp=$i['local'].'.tlf-'.basename($dir).'.part';try{$r->get($i['remote'],$tmp,$progress);clearstatcache(true,$tmp);if(filesize($tmp)!==$i['size'])throw new RuntimeException('Downloaded size differs from the selected remote file.');if(!$overwrite&&file_exists($i['local']))throw new RuntimeException('Local destination appeared while downloading. Refresh and try again.');if(!rename($tmp,$i['local']))throw new RuntimeException('Cannot replace local destination.');if($i['mtime']>0)@touch($i['local'],$i['mtime']);}finally{@unlink($tmp);}}
    $state['done']++;$state['fileBytesDone']=$size;$state['bytesDone']=$base+$size;$save();
   }
   $state['phase']='refresh';$state['message']='Refreshing file lists…';$save();
   return ['side'=>'both','remote'=>['side'=>'remote','path'=>$path,'parent'=>ff_remote_parent($path),'rows'=>$r->listing($path)],'local'=>ff_list_local($local),'transferred'=>count($files)];
  }else throw new RuntimeException('Unknown remote file action.');
  return ['side'=>'remote','path'=>$path,'parent'=>ff_remote_parent($path),'rows'=>$r->listing($path)];
 }finally{$r->disconnect();}
}
