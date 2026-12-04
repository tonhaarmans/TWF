<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/core/ProjectFavicon.php';
require_once dirname(__DIR__).'/app/core/MaterialsArchive.php';
function tlf_favicon_options(array $p): array {
    $cfg=read_json_file($p['root'].'/project.json')?:[];
    $mode=(string)($cfg['favicon']??'tlf');
    $files=ProjectFavicon::files(dirname(__DIR__),$p['root']);
    return ['mode'=>$mode,'demo'=>in_array(($cfg['name']??''), ['TLF Demo', 'TWF Demo'], true),'preview'=>isset($files['png'])?'api.php?action=favicon-preview&projectId='.rawurlencode($p['id']):''];
}
function tlf_favicon_save(array $p,array $data,array $upload): array {
    $mode=(string)($data['mode']??'theme');
    if(!in_array($mode,['theme','none','tlf','brain','custom'],true))throw new RuntimeException('Invalid favicon choice.');
    $cfg=read_json_file($p['root'].'/project.json');if(!$cfg)throw new RuntimeException('Invalid project settings.');
    $raw=null;
    if($mode==='custom'){
        if((int)($upload['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE && ($cfg['favicon']??'')==='custom'){
            $raw=@file_get_contents($p['root'].'/images/favicon/icon.png');
        } else {
            if((int)($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || !is_uploaded_file((string)($upload['tmp_name']??'')))throw new RuntimeException('Choose an image for your favicon.');
            if(filesize($upload['tmp_name'])>256*1024)throw new RuntimeException('The generated favicon is too large.');
            $raw=file_get_contents($upload['tmp_name']);
        }
        $size=is_string($raw)?@getimagesizefromstring($raw):false;
        if(!$size || ($size['mime']??'')!=='image/png' || $size[0]!==128 || $size[1]!==128)throw new RuntimeException('Choose a valid image. TWF creates a 128 × 128 PNG favicon.');
    }
    $root=$p['root'];$target=$root.'/images/favicon';
    if($mode==='custom'){
        $original=$_FILES['original']??[];
        if(($original['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE){
            if(($original['error']??-1)!==UPLOAD_ERR_OK||!is_uploaded_file((string)($original['tmp_name']??''))||filesize($original['tmp_name'])>8*1024*1024)throw new RuntimeException('Original favicon upload could not be preserved.');
            $name=preg_replace('/[^a-zA-Z0-9._-]/','_',basename(str_replace('\\','/',(string)($original['name']??'image'))));
            MaterialsArchive::preserveFile($root,'images/favicon/source-'.($name?:'image'),$original['tmp_name']);
        }
        foreach(['icon.png','icon.ico'] as $name)if(is_file($target.'/'.$name))MaterialsArchive::preserveFile($root,'images/favicon/'.$name,$target.'/'.$name);
    }
    $backup=$root.'/storage/rp/favicon-backups/'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(4));
    if(!mkdir($backup,0775,true))throw new RuntimeException('Could not create favicon recovery folder.');
    if(!copy($root.'/project.json',$backup.'/project.json'))throw new RuntimeException('Could not preserve favicon settings.');
    $stage=$backup.'/next-icons';mkdir($stage,0775,true);
    if($raw!==null){
        // Modern ICO supports a PNG payload; one square 128px image.
        $ico=pack('vvv',0,1,1).pack('CCCCvvVV',128,128,0,0,1,32,strlen($raw),22).$raw;
        if(file_put_contents($stage.'/icon.png',$raw,LOCK_EX)===false || file_put_contents($stage.'/icon.ico',$ico,LOCK_EX)===false)throw new RuntimeException('Could not save favicon files.');
    }
    $cfg['favicon']=$mode;$cfg['updated_at']=gmdate('c');
    tlf_document_write_json($backup.'/next-project.json',$cfg);
    $moved=false;$installed=false;
    try {
        if($mode==='custom'){
            @mkdir($root.'/images',0775,true);
            if(is_dir($target)){if(!rename($target,$backup.'/previous-icons'))throw new RuntimeException('Could not preserve previous favicon.');$moved=true;}
            if(!rename($stage,$target))throw new RuntimeException('Could not activate favicon.');$installed=true;
        }
        if(!unlink($root.'/project.json') || !rename($backup.'/next-project.json',$root.'/project.json'))throw new RuntimeException('Could not activate favicon settings.');
    } catch(Throwable $e){
        $failed=[];
        if($installed){try{rp_remove_tree_permanently($target);}catch(Throwable){$failed[]='new favicon';}}
        if($moved&&!rename($backup.'/previous-icons',$target))$failed[]='previous favicon';
        if(!copy($backup.'/project.json',$root.'/project.json'))$failed[]='settings';
        if($failed)throw new RuntimeException('Favicon recovery needs attention: '.implode(', ',$failed).'. Recovery folder: '.$backup,0,$e);
        throw $e;
    }
    rp_invalidate_after_source_change($p);
    return ['message'=>'Favicon saved. Build website, then open Preview.']+tlf_favicon_options($p);
}
