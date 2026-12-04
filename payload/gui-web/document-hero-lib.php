<?php
declare(strict_types=1);

function tlf_document_hero_options(array $p): array {
    $labels=[];$graph=read_json_file($p['root'].'/graph.json')?:[];
    foreach($graph['nodes']??[] as $node) {
        if(preg_match_all('~<img\b[^>]*\bsrc="/images/document/([a-f0-9]{64}\.(?:png|jpg|gif|webp))"[^>]*\balt="([^"]*)"~i',(string)($node['content']??''),$m,PREG_SET_ORDER)) {
            foreach($m as $match)$labels[$match[1]]=html_entity_decode($match[2],ENT_QUOTES|ENT_HTML5,'UTF-8');
        }
    }
    $images=[];
    foreach(glob($p['root'].'/images/document/*')?:[] as $file) {
        $name=basename($file);
        if(!is_file($file) || !preg_match('/^[a-f0-9]{64}\.(png|jpg|gif|webp)$/',$name))continue;
        $label='Image '.(count($images)+1);if(!empty($labels[$name]))$label.=' — '.$labels[$name];
        $images[]=['id'=>$name,'label'=>$label,'preview'=>'api.php?action=document-image-preview&projectId='.rawurlencode($p['id']).'&image='.rawurlencode($name)];
    }
    $cfg=read_json_file($p['root'].'/project.json')?:[];
    $hero=is_array($cfg['document_hero']??null)?$cfg['document_hero']:['mode'=>'fallback','scope'=>'home','alt'=>''];
    if(($hero['mode']??'fallback')!=='fallback')$hero['preview']='api.php?action=document-image-preview&projectId='.rawurlencode($p['id']).'&cover=1';
    return ['images'=>$images,'selection'=>$hero];
}

function tlf_document_hero_save(array $p,array $data,array $upload): array {
    $mode=(string)($data['mode']??'fallback');$scope=(string)($data['scope']??'home');$alt=trim((string)($data['alt']??''));
    if(!in_array($mode,['fallback','document','upload','library','theme'],true) || !in_array($scope,['home','all'],true))throw new RuntimeException('Invalid main image selection.');
    if(strlen($alt)>2000)throw new RuntimeException('Image description is too long.');
    $cfg=read_json_file($p['root'].'/project.json');if(!$cfg)throw new RuntimeException('Invalid project configuration.');
    $raw=null;$selected=(string)($data['image']??'');$old=$cfg['document_hero']??[];
    if($mode==='theme'){
        $selected=(string)($data['themeImage']??'');
        $theme=(string)($data['theme']??'');
        if($selected==='' && ($old['mode']??'')==='theme'){
            $path=(string)($old['path']??'');
            if(!preg_match('~^images/document-cover/main\.(png|jpg|gif|webp)$~',$path)||!is_file($p['root'].'/'.$path))throw new RuntimeException('Choose an available theme hero.');
            $raw=file_get_contents($p['root'].'/'.$path);$selected=(string)($old['themeImage']??'');$data['theme']=(string)($old['theme']??'');
        } else {
        if($theme!==(string)($cfg['theme']??''))throw new RuntimeException('Save the selected theme before choosing its main image.');
        $item=theme_media_preview_file(dirname(__DIR__),$theme,$selected);
        $raw=file_get_contents($item['path']);
        if(strtolower(pathinfo($item['path'],PATHINFO_EXTENSION))==='svg'){
            if((int)($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || !is_uploaded_file((string)($upload['tmp_name']??'')))throw new RuntimeException('The SVG hero could not be converted. Choose it again and retry.');
            if(filesize($upload['tmp_name'])>8*1024*1024)throw new RuntimeException('Converted hero exceeds 8 MB.');
            $raw=file_get_contents($upload['tmp_name']);
        }
        }
    }
    if($mode==='library'){$selected=(string)($data['media']??'');$raw=file_get_contents(tlf_media_path($p,$selected));}
    if($mode==='document') {
        if($selected==='' && ($old['mode']??'')==='document') {
            $path=(string)($old['path']??'');
            if(!preg_match('~^images/document-cover/main\.(png|jpg|gif|webp)$~',$path) || !is_file($p['root'].'/'.$path))throw new RuntimeException('Choose an image from the document.');
            $raw=file_get_contents($p['root'].'/'.$path);$selected=(string)($old['sourceImage']??'');
        } else {
            if(!preg_match('/^[a-f0-9]{64}\.(png|jpg|gif|webp)$/',$selected) || !is_file($p['root'].'/images/document/'.$selected))throw new RuntimeException('Choose an available document image.');
            $raw=file_get_contents($p['root'].'/images/document/'.$selected);
        }
    }
    if($mode==='upload') {
        if((int)($upload['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE && ($old['mode']??'')==='upload') {
            $path=(string)($old['path']??'');
            if(!preg_match('~^images/document-cover/main\.(png|jpg|gif|webp)$~',$path) || !is_file($p['root'].'/'.$path))throw new RuntimeException('Choose an image to upload.');
            $raw=file_get_contents($p['root'].'/'.$path);
        } else {
            if((int)($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || !is_uploaded_file((string)($upload['tmp_name']??'')))throw new RuntimeException('Image upload failed. Choose PNG, JPEG, GIF or WebP.');
            if(filesize($upload['tmp_name'])>8*1024*1024)throw new RuntimeException('Main image exceeds the 8 MB upload limit.');
            $raw=file_get_contents($upload['tmp_name']);
        }
    }
    $ext='';
    if($mode!=='fallback') {
        if(!is_string($raw) || strlen($raw)>20*1024*1024)throw new RuntimeException('The selected image is too large or unreadable.');
        $size=@getimagesizefromstring($raw);$ext=['image/png'=>'png','image/jpeg'=>'jpg','image/gif'=>'gif','image/webp'=>'webp'][$size['mime']??'']??'';
        if(!$ext || !$size)throw new RuntimeException('Choose a valid PNG, JPEG, GIF or WebP image.');
        if($size[0]>20000 || $size[1]>20000 || $size[0]*$size[1]>100000000)throw new RuntimeException('Main image exceeds the dimension limit.');
    }
    $images=$p['root'].'/images';if(!is_dir($images) && !mkdir($images,0775,true))throw new RuntimeException('Could not create image folder.');
    $stage=$images.'/.document-cover-'.bin2hex(random_bytes(8));
    if(!mkdir($stage,0775,true))throw new RuntimeException('Could not stage main image.');
    $target=$images.'/document-cover';$moved=false;$installed=false;
    $backups=$p['root'].'/storage/rp/document-cover-backups';
    if(!is_dir($backups) && !mkdir($backups,0775,true)){@rmdir($stage);throw new RuntimeException('Could not create image recovery folder.');}
    $backup=$backups.'/'.date('Ymd-His').'-'.bin2hex(random_bytes(4));
    if(!mkdir($backup,0775,true)){@rmdir($stage);throw new RuntimeException('Could not create image recovery point.');}
    try {
        if(!copy($p['root'].'/project.json',$backup.'/project.json'))throw new RuntimeException('Could not preserve project settings.');
        if($ext!=='' && file_put_contents($stage.'/main.'.$ext,$raw,LOCK_EX)===false)throw new RuntimeException('Could not stage main image.');
        $hero=['mode'=>$mode,'scope'=>$scope,'alt'=>$alt,'path'=>$ext!==''?'images/document-cover/main.'.$ext:'','sourceMedia'=>$mode==='library'?$selected:'','sourceImage'=>$mode==='document'?$selected:'','themeImage'=>$mode==='theme'?$selected:'','theme'=>$mode==='theme'?(string)$data['theme']:''];
        $cfg['document_hero']=$hero;$cfg['updated_at']=gmdate('c');
        tlf_document_write_json($backup.'/next-project.json',$cfg);
        if(is_dir($target)){if(!rename($target,$backup.'/images'))throw new RuntimeException('Could not preserve previous main image.');$moved=true;}
        if(!rename($stage,$target))throw new RuntimeException('Could not activate main image.');$installed=true;
        // Windows cannot replace an open destination reliably; recovery covers the gap.
        if(!unlink($p['root'].'/project.json') || !rename($backup.'/next-project.json',$p['root'].'/project.json'))throw new RuntimeException('Could not activate image settings.');
    } catch(Throwable $e) {
        $failed=[];
        if($installed){try{rp_remove_tree_permanently($target);}catch(Throwable $restore){$failed[]='image';}}
        if($moved && !rename($backup.'/images',$target))$failed[]='previous image';
        if(is_file($backup.'/project.json') && !copy($backup.'/project.json',$p['root'].'/project.json'))$failed[]='project settings';
        if(is_dir($stage)){try{rp_remove_tree_permanently($stage);}catch(Throwable $restore){}}
        if($failed)throw new RuntimeException('Image restore needs attention: '.implode(', ',$failed).'. Recovery folder: '.$backup,0,$e);
        throw $e;
    }
    rp_invalidate_after_source_change($p);
    return ['message'=>'Main image saved. Run Preflight → Build → Preview.','selection'=>$hero];
}
