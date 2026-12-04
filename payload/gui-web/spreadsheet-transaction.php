<?php
declare(strict_types=1);
/** Preserve the active spreadsheet import if any subsequent activation step fails. */
function tlf_spreadsheet_snapshot(string $project,string $managed,string $backup): array {
    $targets=[$project.'/graph.json',$project.'/storage/rp/spreadsheet-source.json',$managed];
    foreach(glob($project.'/source/*')?:[] as $file)if(is_file($file)&&in_array(strtolower(pathinfo($file,PATHINFO_EXTENSION)),['csv','xlsx','ods'],true))$targets[]=$file;
    foreach(['build-state.txt','preflight-state.json','preview-state.txt','local-production-state.txt','publish-state.json'] as $file)$targets[]=$project.'/storage/rp/'.$file;
    $saved=[];
    foreach(array_unique($targets) as $i=>$target){
        if(is_dir($target)||is_link($target))throw new RuntimeException('Cannot replace spreadsheet import file: '.$target);
        $copy=null;
        if(is_file($target)){
            if(!is_dir($backup)&&!mkdir($backup,0775,true))throw new RuntimeException('Could not create spreadsheet recovery folder.');
            $copy=$backup.'/restore-'.$i;
            if(!copy($target,$copy)||hash_file('sha256',$target)!==hash_file('sha256',$copy))throw new RuntimeException('Could not verify spreadsheet recovery copy.');
        }
        $saved[$target]=$copy;
    }
    return $saved;
}
function tlf_spreadsheet_restore(array $saved): array {
    $errors=[];
    foreach($saved as $target=>$copy){
        if($copy!==null){if(!@copy($copy,$target)||hash_file('sha256',$copy)!==@hash_file('sha256',$target))$errors[]=basename($target);}
        elseif(is_file($target)&&!@unlink($target))$errors[]=basename($target);
    }
    return $errors;
}
