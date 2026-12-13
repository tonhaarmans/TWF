<?php
declare(strict_types=1);
function twf_build_lock(string $dir) {
    $handle = @fopen($dir.'/build-active.lock', 'c+');
    if (!$handle) return false;
    if (!flock($handle, LOCK_EX | LOCK_NB)) { fclose($handle); return false; }
    return $handle;
}
function twf_build_is_active(string $dir): bool {
    $handle = twf_build_lock($dir);
    if (!$handle) return true;
    fclose($handle);
    return false;
}

function qa_write(string $file,array $data):void {
    $text=json_encode($data,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
    if(file_put_contents($file,$text,LOCK_EX)!==strlen($text))throw new RuntimeException('Cannot write build progress. Check disk space and permissions.');
}
function qa_read(string $file):array {
    $h=@fopen($file,'rb');
    if(!$h)return [];
    try{return flock($h,LOCK_SH)?json_decode(stream_get_contents($h),true)?:[]:[];}
    finally{fclose($h);}
}
function qa_phase(string $phase):void {
    if(!isset($GLOBALS['qaJob']))return;
    $base=$GLOBALS['qaJob'];
    clearstatcache();
    if(is_file($base.'.cancel')){
        $dir=dirname($base);
        file_put_contents($dir.'/build-state.txt',"cancelled\r\n",LOCK_EX);
        @unlink($dir.'/build-output.txt');
        @unlink($dir.'/build-error.txt');
        respond(['ok'=>false,'cancelled'=>true,'error'=>'Build cancelled. Build again before publishing.'],409);
    }
    qa_write($base.'.status',['phase'=>$phase]);
}
function qa_generate(string $engine,string $id,string $dir):array {
    $log=$dir.'/generator-current.log';
    $env=getenv();
    unset($env['PHPRC'],$env['PHP_INI_SCAN_DIR']);
    $env['PATH']=$engine.'\\runtime\\php;C:\\Windows\\System32;C:\\Windows';
    $proc=@proc_open([$engine.'/runtime/php/php.exe',$engine.'/bin/publish-project.php',$id],
        [0=>['file','NUL','r'],1=>['file',$log,'w'],2=>['redirect',1]],$pipes,$engine.'/bin',$env,['bypass_shell'=>true]);
    if(!$proc)return ['ok'=>false,'exitCode'=>126,'output'=>'Could not start the website generator.'];
    $cancelled=false;
    while(($s=proc_get_status($proc))['running']){
        clearstatcache();
        if(!$cancelled && isset($GLOBALS['qaJob']) && is_file($GLOBALS['qaJob'].'.cancel')){
            $cancelled=proc_terminate($proc);
        }
        usleep(150000);
    }
    $close=proc_close($proc);
    $code=$s['exitcode']>=0?$s['exitcode']:$close;
    clearstatcache();
    $out=(string)@file_get_contents($log,false,null,max(0,(int)@filesize($log)-262144));
    @unlink($log);
    if($cancelled)$out='Build cancelled. Build again before publishing.';
    return ['ok'=>!$cancelled && $code===0,'exitCode'=>$code,'output'=>trim($out),'cancelled'=>$cancelled];
}
