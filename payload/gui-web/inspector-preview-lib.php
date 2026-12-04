<?php
declare(strict_types=1);
// Inspector metadata is deliberately independent of preview approval and publish state.
function twf_inspector_input_stamp(array $p): string {
    $root=$p['root']; $entries=[];
    try {
        $add=static function(string $file) use ($root,&$entries):void {
            if(!is_file($file)||is_link($file))return;
            $rel=str_replace('\\','/',substr($file,strlen($root)+1));
            $size=filesize($file);$mtime=filemtime($file);
            if($size===false||$mtime===false)throw new RuntimeException('Cannot inspect input');
            $ext=strtolower(pathinfo($file,PATHINFO_EXTENSION));
            $digest=in_array($ext,['json','md','html','htm','txt','css','js','xml','csv','opml'],true)?hash_file('sha256',$file):'';
            if($digest===false)throw new RuntimeException('Cannot inspect input');
            $entries[$rel]=[$size,$mtime,$digest];
        };
        foreach(glob($root.'/*.json')?:[] as $file)if(basename($file)!=='ASSET-AUDIT-REPORT.json')$add($file);
        foreach(['images','media','site-assets','data','content','documents','brain/export','brain/raw'] as $dir){
            $path=$root.'/'.$dir;if(!is_dir($path)||is_link($path))continue;
            foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path,FilesystemIterator::SKIP_DOTS)) as $file)if($file->isFile()&&!$file->isLink())$add($file->getPathname());
        }
        ksort($entries,SORT_STRING);return hash('sha256',serialize($entries));
    }catch(Throwable $e){return '';}
}
function twf_inspector_metadata(array $p,array $bs):array {
    $home=$p['root'].'/dist/deploy/public/index.html';
    if(!is_file($home))return ['available'=>false,'status'=>'none','builtAt'=>'','key'=>''];
    $contract=read_json_file($p['root'].'/storage/rp/static-build.json')?:[];
    $builtAt=(string)($contract['builtAt']??'');
    if($builtAt===''&&($stamp=@filemtime($home)))$builtAt=gmdate('c',$stamp);
    $saved=read_json_file($p['root'].'/storage/rp/inspector-build.json')?:[];
    $current=false;
    if($bs['status']==='success'&&($saved['token']??'')!==''&&($saved['token']??'')===($bs['token']??'')){
        $stamp=twf_inspector_input_stamp($p);
        $current=$stamp!==''&&hash_equals((string)($saved['inputs']??''),$stamp);
    }
    return ['available'=>true,'status'=>$current?'current':'outdated','builtAt'=>$builtAt,'key'=>$builtAt.'|'.($saved['token']??'')];
}
function twf_inspector_record_build(array $p,string $token):void {
    $stamp=twf_inspector_input_stamp($p);
    if($stamp==='')return;
    $file=$p['root'].'/storage/rp/inspector-build.json';
    // Metadata failure must not turn a successful website build into a failed build.
    @file_put_contents($file,json_encode(['token'=>$token,'inputs'=>$stamp]),LOCK_EX);
}
