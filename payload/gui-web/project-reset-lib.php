<?php
declare(strict_types=1);
function tlf_reset_paths():array {return ['media-library.json','images/library','gallery.json','factory-pages.json','images/gallery','images/document-cover','build','dist','generated','cache','forms.php','storage/rp/gallery-uploads','storage/rp/build-state.txt','storage/rp/inspector-build.json','storage/rp/preflight-state.json','storage/rp/preview-state.txt','storage/rp/local-production-state.txt','storage/rp/publish-state.json','storage/rp/asset-map.json'];}
function tlf_reset_preview(array $p):array {
 $cfg=read_json_file($p['root'].'/project.json')?:[];$paths=[];foreach(tlf_reset_paths() as $rel)if(file_exists($p['root'].'/'.$rel))$paths[]=$rel;
 return ['name'=>$cfg['name']??$p['id'],'source'=>$p['source'],'remove'=>$paths,'message'=>'Keep the source and project name. Reset theme to Default and all project settings to defaults. Remove media library, galleries, TLF-created pages and builds. A recovery copy is created first.'];
}
function tlf_reset_project(array $p,array $data):array {
 $root=$p['root'];$cfg=read_json_file($root.'/project.json');if(!$cfg)throw new RuntimeException('Invalid project configuration.');
 if((string)($data['confirmName']??'')!==(string)($cfg['name']??$p['id']))throw new RuntimeException('Type the project name exactly to confirm the reset.');
 $graph=read_json_file($root.'/graph.json');if(!$graph)throw new RuntimeException('The source graph is missing. Reset stopped.');
 $managed=read_json_file($root.'/factory-pages.json')?:[];$ids=[];foreach($managed['nodes']??[] as $n)$ids[(string)$n['id']]=true;
 $graph['nodes']=array_values(array_filter($graph['nodes']??[],fn($n)=>!isset($ids[(string)$n['id']])));
 $graph['relations']=array_values(array_filter($graph['relations']??[],fn($r)=>!isset($ids[(string)($r['from']??'')])&&!isset($ids[(string)($r['to']??'')])));
 if(($cfg['content_source']??'')==='blank'&&!$graph['nodes'])$graph['nodes']=[['id'=>'home','title'=>$cfg['name']??'Home','pageDefined'=>true,'published'=>true,'home'=>true,'content'=>'','contentFormat'=>'html','status'=>'published','type'=>'page','url'=>'/']];
 // Keep the source configuration and locator fields; presentation/settings are rebuilt.
 $next=[];foreach(['schema_version','project_id','name','content_source','content_mode','graph_file','created_at','source','source_path','source_root','source_file','brain','import','source_config','source_html','authored_source','migration','multilingual_documents','documentation_sections'] as $key)if(array_key_exists($key,$cfg))$next[$key]=$cfg[$key];
 $next['project_type']=($cfg['content_source']??'')==='blank'?'empty':'default';$next['theme']='default';$next['preview']=['port'=>8787];$next['updated_at']=gmdate('c');
 $backup=$root.'/storage/rp/project-reset-backups/'.date('Ymd-His').'-'.bin2hex(random_bytes(4));if(!mkdir($backup,0775,true))throw new RuntimeException('Could not create reset recovery point.');
 if(!copy($root.'/project.json',$backup.'/project.json')||!copy($root.'/graph.json',$backup.'/graph.json'))throw new RuntimeException('Could not preserve the source and settings. Reset stopped.');
 $moved=[];
 try{
  tlf_document_write_json($backup.'/next-project.json',$next);tlf_document_write_json($backup.'/next-graph.json',$graph);
  foreach(tlf_reset_paths() as $rel){$from=$root.'/'.$rel;if(!file_exists($from))continue;$to=$backup.'/removed/'.$rel;@mkdir(dirname($to),0775,true);if(!rename($from,$to))throw new RuntimeException('Could not preserve '.$rel.'. Close Preview and try again.');$moved[]=$rel;}
  tlf_document_write_json($root.'/graph.json',$graph);tlf_document_write_json($root.'/project.json',$next);
 }catch(Throwable $e){$errors=[];foreach(array_reverse($moved) as $rel){@mkdir(dirname($root.'/'.$rel),0775,true);if(!rename($backup.'/removed/'.$rel,$root.'/'.$rel))$errors[]=$rel;}if(!copy($backup.'/project.json',$root.'/project.json'))$errors[]='project.json';if(!copy($backup.'/graph.json',$root.'/graph.json'))$errors[]='graph.json';if($errors)throw new RuntimeException('Reset recovery needs attention: '.implode(', ',$errors).'. Recovery: '.$backup,0,$e);throw $e;}
 rp_invalidate_after_source_change($p);return ['message'=>'Project reset. Source retained; settings restored to defaults. Run Preflight → Build → Preview.','recovery'=>$backup];
}
