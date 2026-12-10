<?php
declare(strict_types=1);
function rp_target(array $s): string {return hash('sha256',json_encode(array_intersect_key($s,array_flip(['protocol','host','port','username','publicPath','privatePath','deploymentRoot'])),JSON_UNESCAPED_SLASHES));}
function rp_id(string $id): string {if(!preg_match('/^[a-f0-9]{24}$/D',$id))throw new RuntimeException('Invalid Publish recovery ID.');return $id;}
function rp_store(string $jobdir): string {$base=dirname($jobdir,2).'/releases';if(!is_dir($base)&&!mkdir($base,0700,true))throw new RuntimeException('Cannot create the local recovery folder.');return $base;}
function rp_history(string $base): array {$rows=[];foreach(glob($base.'/releases/*/manifest.json')?:[] as $file){$m=tf_read($file);if(empty($m['touched']))continue;$rows[]=['id'=>$m['id'],'createdAt'=>$m['createdAt'],'status'=>$m['status'],'host'=>$m['host'],'publicPath'=>$m['publicPath'],'target'=>$m['target'],'files'=>count($m['touched'])];}usort($rows,fn($a,$b)=>strcmp($b['createdAt'],$a['createdAt'])?:strcmp($b['id'],$a['id']));return array_slice($rows,0,20);}
// Walk existing parents before listing a file. This also handles new nested FTPS paths.
function rp_info(TlfRemoteFiles $r,string $path,array &$cache): ?array {if($path==='/')return ['type'=>'dir'];$parent=ff_remote_parent($path);if(!array_key_exists($parent,$cache)){if($parent!=='/'){ $info=rp_info($r,$parent,$cache);if(!$info){$cache[$parent]=[];return null;}if($info['type']!=='dir')throw new RuntimeException('Remote parent is not a folder: '.$parent);} $cache[$parent]=$r->listing($parent);}foreach($cache[$parent] as $row)if($row['name']===basename($path))return $row;return null;}
function rp_download(TlfRemoteFiles $r,string $remote,string $local,array $info): string {if($info['type']!=='file')throw new RuntimeException('Publish cannot replace a folder or symbolic link: '.$remote);$r->get($remote,$local);clearstatcache(true,$local);if(filesize($local)!==$info['size'])throw new RuntimeException('Remote file changed while reading: '.$remote);$hash=hash_file('sha256',$local);if($hash===false)throw new RuntimeException('Cannot verify the downloaded file.');return $hash;}
function rp_hash(TlfRemoteFiles $r,string $remote,string $jobdir,array &$cache): ?string {$info=rp_info($r,$remote,$cache);if(!$info)return null;$tmp=$jobdir.'/compare-'.bin2hex(random_bytes(8));try{return rp_download($r,$remote,$tmp,$info);}finally{@unlink($tmp);}}
function rp_copy(string $from,string $to): void {if(!copy($from,$to))throw new RuntimeException('Cannot save a local Publish backup. Check free disk space and folder permissions.');@chmod($to,0600);}
function rp_summary(array $m): array {$rows=[];$counts=['add'=>0,'replace'=>0,'unchanged'=>0];foreach($m['items'] as $i){$counts[$i['change']]++;$rows[]=['path'=>$i['relative'],'destination'=>$i['remote'],'change'=>$i['change'],'bytes'=>$i['bytes']];}return ['id'=>$m['id'],'status'=>$m['status'],'target'=>$m['target'],'counts'=>$counts,'rows'=>$rows,'host'=>$m['host'],'publicPath'=>$m['publicPath'],'backupFiles'=>$counts['replace'],'createdAt'=>$m['createdAt']];}
// A previous review is history, not proof that the current package was uploaded.
function rp_current_package(array $pub, array $lines, string $root, string $engine, string $theme,bool $verifySignature=true): string {
 $token='';foreach($lines as $line)if(str_starts_with($line,'buildToken='))$token=trim(substr($line,11));
 if($token==='')$token=(string)@filemtime($root.'/storage/rp/build-state.txt');
 if(($lines[0]??'')!=='success'||($pub['status']??'')!=='success'||$token===''||($pub['buildToken']??'')!==$token||($verifySignature&&!twf_build_signature_current($lines,$engine,$theme)))return '';
 $package=realpath((string)($pub['packageRoot']??''));$allowed=realpath($root.'/storage/deployment/packages');
 return $package&&$allowed&&str_starts_with($package,$allowed.DIRECTORY_SEPARATOR)?$package:'';
}
function rp_current_review(array $manifest,array $settings,string $package): bool {
 return $package!==''&&$manifest&&$settings&&($manifest['package']??'')===$package&&hash_equals((string)($manifest['target']??''),rp_target($settings));
}
function rp_current_transfer(array $state,string $package): array {
 if(!in_array($state['operation']??'',['review','upload'],true))return $state;
 if(in_array($state['status']??'',['running','awaiting-trust'],true))return $state;
 return $package!==''&&($state['package']??'')===$package?$state:[];
}
function rp_package_digest(array $items): string {$proof=[];foreach($items as $i)$proof[$i['relative']]=hash_file('sha256',$i['local']);ksort($proof);return hash('sha256',json_encode($proof));}
function rp_review(array $job,string $dir,array &$state,callable $save): array {
 $s=$job['settings'];$id=basename($dir);$base=rp_store($dir).'/'.$id;if(!mkdir($base,0700))throw new RuntimeException('Cannot create Publish review.');mkdir($base.'/before',0700);mkdir($base.'/after',0700);
 $r=new TlfRemoteFiles($s,$job['password'],$dir);$cache=[];$items=tf_plan($job['package'],$s);$m=['id'=>$id,'createdAt'=>(new DateTimeImmutable())->format('Y-m-d\TH:i:s.uP'),'target'=>rp_target($s),'host'=>$s['host'],'publicPath'=>$s['publicPath'],'package'=>$job['package'],'packageDigest'=>rp_package_digest($items),'status'=>'preparing','items'=>[],'touched'=>[]];$state['total']=count($items);$state['bytesTotal']=array_sum(array_column($items,'bytes'));$save();
 try {foreach(array_filter([$s['publicPath'],$s['privatePath']]) as $path){$info=rp_info($r,$path,$cache);if(!$info||$info['type']!=='dir')throw new RuntimeException('Remote destination folder does not exist: '.$path);}
 foreach($items as $n=>$i){tf_cancel($dir);$state['file']=$i['relative'];$state['message']='Checking and backing up '.$i['relative'];$save();$payload=$base.'/after/'.$n;rp_copy($i['local'],$payload);
 if($i['relative']==='public/_bwp/forms/runtime-path.php'){if($s['deploymentRoot']==='')throw new RuntimeException('Set the forms runtime folder before reviewing.');if(file_put_contents($payload,"<?php\nreturn ".var_export(rtrim($s['deploymentRoot'],'/'),true).";\n")===false)throw new RuntimeException('Cannot prepare the forms runtime path.');}
 $new=hash_file('sha256',$payload);$info=rp_info($r,$i['remote'],$cache);$old=null;if($info)$old=rp_download($r,$i['remote'],$base.'/before/'.$n,$info);$change=$old===null?'add':($old===$new?'unchanged':'replace');if($change==='unchanged')@unlink($base.'/before/'.$n);
 $m['items'][]=['index'=>$n,'relative'=>$i['relative'],'remote'=>$i['remote'],'bytes'=>filesize($payload),'before'=>$old,'after'=>$new,'change'=>$change,'reviewedMtime'=>(int)($info['mtime']??0)];$state['done']++;$state['bytesDone']+=$i['bytes'];$save();
 }$m['status']='reviewed';tf_write($base.'/manifest.json',$m);tf_write(dirname($dir,2).'/review.json',['id'=>$id]);return rp_summary($m);
 }finally{$r->disconnect();}
}
function rp_release(array $job,string $dir,array &$state,callable $save,bool $restore=false): void {
 $id=rp_id((string)($job['releaseId']??''));$base=rp_store($dir).'/'.$id;$file=$base.'/manifest.json';$m=tf_read($file);$s=$job['settings'];if(!$m||!hash_equals($m['target'],rp_target($s)))throw new RuntimeException('The hosting destination differs from this review or backup. Restore the original hosting settings first.');
 if(!$restore&&($m['status']!=='reviewed'||$m['package']!==$job['package']))throw new RuntimeException('Review the current Publish package before uploading.');
 if(!$restore&&!hash_equals($m['packageDigest'],rp_package_digest(tf_plan($job['package'],$s))))throw new RuntimeException('The Publish package changed since review. Review again before uploading.');
 if($restore&&!in_array($m['status'],['uploading','uploaded','restoring'],true))throw new RuntimeException('This backup has no changes to restore.');
 if($restore){foreach(rp_history(dirname($dir,2)) as $other)if($other['target']===$m['target']&&$other['id']!==$id&&$other['createdAt']>$m['createdAt']&&$other['status']!=='restored')throw new RuntimeException('Restore newer Publish changes for this destination first.');}
 $chosen=$restore?array_values(array_filter($m['items'],fn($i)=>in_array($i['index'],$m['touched'],true))):array_values(array_filter($m['items'],fn($i)=>$i['change']!=='unchanged'));
 // Verify all reviewed local payloads, and fully hash all files to be written.
 // Unchanged files are never written. Reuse their reviewed hash only when the
 // remote listing still reports the same size and known modification time.
 // Missing/changed metadata (including old review manifests) falls back to hashing.
 $r=new TlfRemoteFiles($s,$job['password'],$dir);$cache=[];$tasks=[];$state['total']=count($chosen);$state['bytesTotal']=0;$state['phase']='verify';$state['checked']=0;$state['checkTotal']=count($restore?$chosen:$m['items']);$state['metadataOnly']=0;$save();
 try {
 foreach($restore?$chosen:$m['items'] as $i){tf_cancel($dir);$state['file']=$i['relative'];$state['message']=($restore?'Checking restore destination ':'Checking reviewed destination ').$i['relative'];$save();
 $local=$base.'/'.($restore?'before':'after').'/'.$i['index'];$expected=$restore?$i['before']:$i['after'];if($expected!==null&&(!is_file($local)||!hash_equals($expected,(string)hash_file('sha256',$local))))throw new RuntimeException('Local recovery file is missing or damaged: '.$i['relative']);
 if(!$restore&&$i['change']==='replace'){
  $backup=$base.'/before/'.$i['index'];
  if(!is_file($backup)||!hash_equals($i['before'],(string)hash_file('sha256',$backup)))throw new RuntimeException('Local recovery backup is missing or damaged: '.$i['relative']);
 }
 $current=null;
 if(!$restore&&$i['change']==='unchanged'&&(int)($i['reviewedMtime']??0)>0){
  $info=rp_info($r,$i['remote'],$cache);
  if($info&&$info['type']==='file'&&$info['size']===$i['bytes']&&($info['mtime']??0)===$i['reviewedMtime']){
   $current=$i['before'];$state['metadataOnly']++;
  }else{$current=rp_hash($r,$i['remote'],$dir,$cache);}
 }else{$current=rp_hash($r,$i['remote'],$dir,$cache);}
 $state['checked']++;$save();
 if(!$restore){if($current!==$i['before'])throw new RuntimeException('Remote file changed since review: '.$i['relative'].'. Review again before uploading.');if($i['change']==='unchanged')continue;}
 else {if($current===$i['before'])continue;if($current!==$i['after'])throw new RuntimeException('Restore blocked: remote file changed after Publish: '.$i['relative'].'. Download the changed file before deciding how to recover.');}
 $tasks[]=$i;$state['bytesTotal']+=$expected===null?0:filesize($local);
 }
 $state['total']=count($tasks);$state['phase']='transfer';$state['transferStartedAt']=date(DATE_ATOM);$m['status']=$restore?'restoring':'uploading';tf_write($file,$m);$state['recoveryId']=$id;$save();
 foreach($tasks as $i){tf_cancel($dir);$fresh=[];$expectedCurrent=$restore?$i['after']:$i['before'];if(rp_hash($r,$i['remote'],$dir,$fresh)!==$expectedCurrent)throw new RuntimeException('Remote file changed during transfer: '.$i['relative'].'. Operation stopped to protect that change.');$state['file']=$i['relative'];$state['message']=($restore?'Restoring ':'Uploading ').$i['relative'];$state['fileBytesDone']=0;$state['fileBytesTotal']=0;$save();
 if(!$restore&&!in_array($i['index'],$m['touched'],true)){$m['touched'][]=$i['index'];tf_write($file,$m);}
 $expected=$restore?$i['before']:$i['after'];$local=$base.'/'.($restore?'before':'after').'/'.$i['index'];
 if($expected===null){$count=0;$r->remove($i['remote'],$count);}else {if(!$restore){$parent=ff_remote_parent($i['remote']);$missing=[];$probeCache=[];while($parent!=='/'&&!rp_info($r,$parent,$probeCache)){$missing[]=$parent;$parent=ff_remote_parent($parent);}foreach(array_reverse($missing) as $folder){$r->createPublishFolder($folder);$m['createdFolders'][]=$folder;tf_write($file,$m);}}
 $byteBase=$state['bytesDone'];$size=filesize($local);$state['fileBytesTotal']=$size;$save();$last=0;$progress=function($n)use(&$state,$save,$dir,$byteBase,&$last,$size){tf_cancel($dir);if(microtime(true)-$last>.3){$state['fileBytesDone']=min($size,max(0,(int)$n));$state['bytesDone']=$byteBase+$state['fileBytesDone'];$save();$last=microtime(true);}};$r->put($local,$i['remote'],$progress);$state['bytesDone']=$byteBase+$size;$state['fileBytesDone']=$size;$save();}
 $verify=[];if(rp_hash($r,$i['remote'],$dir,$verify)!==$expected)throw new RuntimeException('Transferred file verification failed: '.$i['relative']);$state['done']++;$save();
 }
 if($restore){
  $folders=array_unique($m['createdFolders']??[]);usort($folders,fn($a,$b)=>strlen($b)<=>strlen($a));$kept=[];$state['phase']='cleanup';$state['foldersDone']=0;$state['foldersTotal']=count($folders);$state['file']='';$state['message']='Checking and removing empty Publish folders…';$save();
  foreach($folders as $folder){tf_cancel($dir);$state['message']='Checking empty Publish folder: '.$folder;$save();try{$fresh=[];$info=rp_info($r,$folder,$fresh);if(!$info)continue;
   // Recovery may remove only recorded descendants, never either destination root.
   $owned=false;foreach(array_filter([$s['publicPath'],$s['privatePath']]) as $root)if(str_starts_with($folder,rtrim($root,'/').'/')&&$folder!==$root)$owned=true;
   if(!$owned||$info['type']!=='dir'||$r->listing($folder)){$kept[]=$folder;continue;}
   try{$r->removeEmptyPublishFolder($folder);}catch(RuntimeException $e){tf_cancel($dir);$kept[]=$folder;}
  }finally{$state['foldersDone']++;$save();}}$m['retainedFolders']=$kept;$state['retainedFolders']=$kept;
 }
 $state['phase']='finalize';$state['file']='';$state['message']=$restore?'Saving verified recovery result…':'Saving verified publish result…';$save();
 $m['status']=$restore?'restored':'uploaded';$m['finishedAt']=date(DATE_ATOM);tf_write($file,$m);$state['message']=$restore?'Previous file contents restored. New files and empty folders created by this Publish were removed.'.(!empty($m['retainedFolders'])?' Some folders were retained; see the result details.':''):('Uploaded changes verified. Recovery backup is available.'.($state['metadataOnly']?' '.$state['metadataOnly'].' unchanged files checked by size and modification time, not downloaded again.':''));
 }finally{$r->disconnect();}
}
